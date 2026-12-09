<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Qwen 音频实时对话（OpenAI Realtime 风格事件协议，单连接会话）。
 * 对应 C# 版 DashScope.Qwen.QwenRealtimeConversation。
 * 上行 16k 单声道 16bit PCM（base64 内嵌）；下行应答音频 24k PCM。
 */

namespace DashScope\Qwen;

use DashScope\Internal\QwenEventFrames;
use DashScope\Internal\QwenRealtimeChannel;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ModelRouting;

final class QwenRealtimeConversationOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/realtime';
    public ?string $workspaceId = null;
    /** 模型名经 URL query 下发，不进 session。 */
    public string $model = 'qwen-audio-3.1-realtime-plus';
    public array $modalities = ['text', 'audio'];
    /** 对话音色与合成线不通用；qwen3.8-omni 必须显式给（Tina/Serena/Dylan 已验证）。 */
    public ?string $voice = null;
    public ?bool $enableSpeechEmotion = null;
    public ?string $instructions = null;
    public ?int $maxHistoryTurns = null;
    /** function call 工具定义（JSON 数组文本，原样透传）。 */
    public ?string $toolsJson = null;
    /** server_vad | smart_turn | push_to_talk */
    public string $turnDetectionMode = 'server_vad';
    public ?float $vadThreshold = null;
    public ?int $vadSilenceMs = null;
    /** null = 按模型名自动判定（qwen-audio 发完即断 / omni 只关连接 / 其余等回执）。 */
    public ?string $finishMode = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    public float $stopTimeout = 10.0;
}

final class QwenResponseSummary
{
    public function __construct(
        public ?string $status = null,
        public ?string $failureReason = null,
        public ?int $totalTokens = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $audioInputTokens = null,
        public ?int $audioOutputTokens = null,
    ) {}
}

/**
 * Qwen 音频实时对话客户端（会话事件协议，单连接多轮复用）。
 *
 * 上行 16k 单声道 16bit PCM；下行应答音频 24k PCM。送完音频补 ≥1 秒静音让服务端
 * VAD 判尾，并在本轮 response.done 之后再 finish()。
 */
final class QwenRealtimeConversation
{
    public QwenRealtimeConversationOptions $options;
    /** @var callable|null fn(?string $sessionId) */ public $onSessionReady = null;
    /** @var callable|null fn(int $audioMs, ?string $itemId) */ public $onUserSpeechStarted = null;
    /** @var callable|null fn(int $audioMs, ?string $itemId) */ public $onUserSpeechStopped = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onUserTranscriptUpdated = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onUserTranscriptCompleted = null;
    /** @var callable|null fn(string $delta, ?string $itemId) */ public $onAssistantTextDelta = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onAssistantTextCompleted = null;
    /** @var callable|null fn(string $pcmBytes) 24k 单声道 16bit PCM 分片 */ public $onAssistantAudioChunk = null;
    /** @var callable|null */ public $onAssistantAudioCompleted = null;
    /** @var callable|null fn(string $callId, ?string $name, ?string $argumentsJson) */ public $onFunctionCall = null;
    /** @var callable|null fn(QwenResponseSummary) */ public $onResponseCompleted = null;
    /** @var callable|null fn(?string $type, array $root) */ public $onRawEvent = null;
    /** @var callable|null fn(\DashScope\Support\ErrorEventArgs) */ public $onError = null;

    private QwenRealtimeChannel $channel;
    private int $state = 0;

    public function __construct(?QwenRealtimeConversationOptions $options = null)
    {
        $this->options = $options ?? new QwenRealtimeConversationOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        if (ModelRouting::isQwenAudioLiveModel($this->options->model)) {
            throw new DashScopeException(
                ErrorCode::ILLEGAL_PARAM,
                "{$this->options->model} 是 Live 全双工方言（session.input_audio.append / session.close），" .
                '请改用 DashScope\Qwen\QwenLiveConversation。'
            );
        }
        $this->channel = new QwenRealtimeChannel(
            self::buildUrl($this->options->url, $this->options->model),
            Auth::resolveApiKey($this->options->apiKey),
            $this->options->workspaceId,
            $this->options->connectTimeout,
        );
        $this->channel->onServerEvent = fn(?string $type, array $root) => $this->handleServerEvent($type, $root);
        $this->channel->onFault = function ($args): void {
            if ($this->onError) ($this->onError)($args);
        };
    }

    /** 会话 ID（onSessionReady 后可取，未建立时为 null）。 */
    public function sessionId(): ?string
    {
        return $this->channel->sessionId;
    }

    /** 收尾方式按模型族自动判定（发完即断 / 只关连接 / 等回执）；options->finishMode 可覆盖。 */
    public function finishMode(): string
    {
        return $this->options->finishMode ?? ModelRouting::getRealtimeFinishMode($this->options->model);
    }

    /** 建连、等 session.created 并下发 session.update。 */
    public function connect(): void
    {
        if ($this->state !== 0) {
            throw new DashScopeException(ErrorCode::STATE_INVALID, '会话已建立或已释放。');
        }
        $this->channel->connect(self::buildSessionUpdate($this->options), $this->options->startTimeout);
        $this->state = 1;
        if ($this->onSessionReady) ($this->onSessionReady)($this->channel->sessionId);
    }

    /** 上行一帧音频（内部 base64 后以 input_audio_buffer.append 发送）。送完文件请补 ~1s 静音再收尾。 */
    public function appendAudio(string $pcm): void
    {
        $this->channel->sendRawEvent(
            QwenEventFrames::build('input_audio_buffer.append', ['audio' => base64_encode($pcm)]));
    }

    /** push-to-talk：提交当前输入缓冲。 */
    public function commitAudio(): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::simple('input_audio_buffer.commit'));
    }

    /** push-to-talk：触发模型应答；以 onResponseCompleted（response.done）判本轮结束。 */
    public function createResponse(?array $responseOptions = null): void
    {
        $body = $responseOptions === null ? [] : ['response' => $responseOptions];
        $this->channel->sendRawEvent(QwenEventFrames::build('response.create', $body));
    }

    public function sendItem(array $item): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::build('conversation.item.create', ['item' => $item]));
    }

    /** 便捷方法：回传工具调用结果。发出后 SDK 不替你 createResponse。 */
    public function sendFunctionCallOutput(string $callId, string $outputJson): void
    {
        $this->sendItem(['type' => 'function_call_output', 'call_id' => $callId, 'output' => $outputJson]);
    }

    /** 逃生通道：透传任意事件帧。 */
    public function sendRawEvent(string $frameJson): void
    {
        $this->channel->sendRawEvent($frameJson);
    }

    /** 收取并分发至多一帧事件（最多阻塞 $timeout 秒）。 */
    public function pump(float $timeout = 0.05): void
    {
        $this->channel->pump($timeout);
    }

    /** 持续收事件直到 $pred 为真或超时。供示例 CLI 与便捷封装使用。 */
    public function pumpUntil(callable $pred, float $timeout): void
    {
        $deadline = \DashScope\Internal\WebSocket::now() + $timeout;
        while (!$pred()) {
            if (\DashScope\Internal\WebSocket::now() > $deadline) return;
            $this->channel->pump(0.05);
        }
    }

    /** 优雅收尾：按 finishMode 发 session.finish 并决定是否等回执，然后断开。 */
    public function finish(): void
    {
        if ($this->state === 2) return;
        $this->channel->finish(QwenEventFrames::simple('session.finish'), $this->finishMode(), $this->options->stopTimeout);
        $this->state = 2;
    }

    /** 立即断开（不发协议帧，丢弃在途结果）。 */
    public function abort(): void
    {
        $this->channel->abort();
        $this->state = 2;
    }

    public function __destruct()
    {
        $this->channel->abort();
    }

    private function handleServerEvent(?string $type, array $root): void
    {
        switch ($type) {
            case 'input_audio_buffer.speech_started':
                if ($this->onUserSpeechStarted) ($this->onUserSpeechStarted)((int)($root['audio_start_ms'] ?? 0), $root['item_id'] ?? null);
                return;
            case 'input_audio_buffer.speech_stopped':
                if ($this->onUserSpeechStopped) ($this->onUserSpeechStopped)((int)($root['audio_end_ms'] ?? 0), $root['item_id'] ?? null);
                return;
            // 协议怪癖：增量文本常在 stash 字段而非 text，自动兜底
            case 'conversation.item.input_audio_transcription.delta':
            case 'conversation.item.input_audio_transcription.text':
                $text = $root['text'] ?? '';
                if ($text === '' || $text === null) $text = $root['stash'] ?? '';
                if ($this->onUserTranscriptUpdated) ($this->onUserTranscriptUpdated)((string)$text, $root['item_id'] ?? null);
                return;
            case 'conversation.item.input_audio_transcription.completed':
                if ($this->onUserTranscriptCompleted) ($this->onUserTranscriptCompleted)((string)($root['transcript'] ?? ''), $root['item_id'] ?? null);
                return;
            case 'response.audio_transcript.delta':
            case 'response.text.delta':
                if ($this->onAssistantTextDelta) ($this->onAssistantTextDelta)((string)($root['delta'] ?? ''), $root['item_id'] ?? null);
                return;
            case 'response.audio_transcript.text':
            case 'response.text.text':
                if ($this->onAssistantTextDelta) ($this->onAssistantTextDelta)((string)($root['text'] ?? ''), $root['item_id'] ?? null);
                return;
            case 'response.audio_transcript.done':
            case 'response.text.done':
                if ($this->onAssistantTextCompleted) {
                    ($this->onAssistantTextCompleted)(
                        (string)($root['transcript'] ?? $root['text'] ?? ''),
                        $root['item_id'] ?? null,
                    );
                }
                return;
            case 'response.audio.delta':
                $b64 = $root['delta'] ?? null;
                if (is_string($b64) && $b64 !== '' && $this->onAssistantAudioChunk) {
                    ($this->onAssistantAudioChunk)(base64_decode($b64));
                }
                return;
            case 'response.audio.done':
                if ($this->onAssistantAudioCompleted) ($this->onAssistantAudioCompleted)();
                return;
            case 'response.done':
                $this->handleResponseDone($root);
                return;
            case 'error':
                if ($this->onError) {
                    ($this->onError)(new \DashScope\Support\ErrorEventArgs(
                        ErrorCode::SERVER_ERROR,
                        $root['error']['code'] ?? null,
                        $root['error']['message'] ?? null,
                        $this->channel->sessionId,
                    ));
                }
                return;
            default:
                if ($this->onRawEvent) ($this->onRawEvent)($type, $root);
        }
    }

    private function handleResponseDone(array $root): void
    {
        $response = $root['response'] ?? [];
        foreach (($response['output'] ?? []) as $item) {
            if (($item['type'] ?? null) === 'function_call' && $this->onFunctionCall) {
                ($this->onFunctionCall)(
                    (string)($item['call_id'] ?? ''),
                    $item['name'] ?? null,
                    $item['arguments'] ?? null,
                );
            }
        }
        if ($this->onResponseCompleted) {
            $usage = $response['usage'] ?? [];
            ($this->onResponseCompleted)(new QwenResponseSummary(
                status: $response['status'] ?? null,
                failureReason: QwenEventFrames::failureReason($response),
                totalTokens: $usage['total_tokens'] ?? null,
                inputTokens: $usage['input_tokens'] ?? null,
                outputTokens: $usage['output_tokens'] ?? null,
                audioInputTokens: $usage['input_tokens_details']['audio_tokens'] ?? null,
                audioOutputTokens: $usage['output_tokens_details']['audio_tokens'] ?? null,
            ));
        }
    }

    public static function buildUrl(string $baseUrl, string $model): string
    {
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return "{$baseUrl}{$sep}model=" . rawurlencode($model);
    }

    public static function buildSessionUpdate(QwenRealtimeConversationOptions $o): string
    {
        $session = array_filter([
            'modalities' => $o->modalities,
            'voice' => $o->voice,
            'enable_speech_emotion' => $o->enableSpeechEmotion,
            'instructions' => $o->instructions,
            'max_history_turns' => $o->maxHistoryTurns,
        ], static fn($v) => $v !== null);
        if ($o->toolsJson !== null) {
            $tools = json_decode($o->toolsJson, true);
            if (is_array($tools)) $session['tools'] = $tools;
        }
        // push-to-talk 必须显式 null（协议三态，省略字段不等于关闭）
        $session['turn_detection'] = match ($o->turnDetectionMode) {
            'push_to_talk' => null,
            'smart_turn' => ['type' => 'smart_turn'],
            default => array_filter([
                'type' => 'server_vad',
                'threshold' => $o->vadThreshold,
                'silence_duration_ms' => $o->vadSilenceMs ?? 800,
            ], static fn($v) => $v !== null),
        };
        return QwenEventFrames::build('session.update', ['session' => $session]);
    }
}
