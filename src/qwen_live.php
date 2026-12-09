<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Qwen-Audio-Live 全双工语音会话（qwen-audio-*-live 专用事件方言，单连接会话）。
 * 对应 C# 版 DashScope.Qwen.QwenLiveConversation、Ruby 版 DashScope::Qwen::Live。
 *
 * 与 *-realtime 对话面同为 api-ws/v1/realtime 端点，但事件词汇完全不同（第三套方言）：
 * 上行 session.input_audio.append、收尾 session.close（回执 session.closed，携带最终计费秒数）；
 * session.update 必须携带前台模型 session.model 与任务委派 session.delegation，缺一服务端直接拒绝。
 *
 * 已验证事实（默认空间通用域名，与 C#/Ruby 版同一批验证）：
 * - 前台模型二选一：qwen-audio-4.0-realtime-preview（配 turn_detection.type=duplex）、
 *   qwen-audio-3.1-realtime-flash（配 server_vad；发 duplex 报「不支持该轮次模式」）。
 * - delegation=none 时会话能建、输入能转写，但模型永不开口——要用 client 或 responses。
 * - 音色跟前台模型走：4.0 用 live 音色（yunshu/xiaoman/wanfeng/qingyou/poxiao/maiya/wulong/xuesong），
 *   3.1 用 _v3.1 合成音色；跨线报 Unsupported voice。
 * - 按会话秒数计费（连接后即计，不足 3 秒按 3 秒），token 账单只出现在 responses 后台事件里。
 */

namespace DashScope\Qwen;

use DashScope\Internal\QwenEventFrames;
use DashScope\Internal\QwenRealtimeChannel;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ErrorEventArgs;
use DashScope\Support\ModelRouting;

/**
 * Qwen-Audio-Live 全双工语音会话：与 *-realtime 对话面同为 realtime 端点，但属第三套事件方言
 * （session.input_audio.append 上行、session.close 收尾并以 session.closed 为终态回执）。
 * 模型名不匹配家族时本地拦截并指路。
 */
final class QwenLiveConversation
{
    public QwenLiveConversationOptions $options;
    /** @var callable|null fn(?string $sessionId) */ public $onSessionReady = null;
    /** @var callable|null fn(string $delta, ?int $startMs, ?int $endMs) 用户语音转写（增量） */ public $onUserTranscriptDelta = null;
    /** @var callable|null fn(string $delta, ?int $startMs, ?int $endMs) 前台回复字幕（增量，流式） */ public $onAssistantTextDelta = null;
    /** @var callable|null fn(string $pcmBytes, ?int $startMs, ?int $endMs) 24k 单声道 16bit PCM 分片 */ public $onAssistantAudioChunk = null;
    /** @var callable|null fn(QwenLiveDelegationSummary $summary, array $root) 任务派发 */ public $onDelegationCreated = null;
    /** @var callable|null fn(string $innerType, array $root) responses 委派的后台 Responses 流转发 */ public $onBackendEvent = null;
    /** @var callable|null fn(string $callId, ?string $name, ?string $argumentsJson) 前台函数调用 */ public $onFunctionCall = null;
    /** @var callable|null fn(QwenLiveUsageSummary $usage) 会话激活后约每 5s 上报累计计费秒 */ public $onUsageUpdated = null;
    /** @var callable|null fn(string $reason, ?QwenLiveUsageSummary $usage) 终态回执（最终计费定稿） */ public $onClosed = null;
    /** @var callable|null fn(?string $type, array $root) */ public $onRawEvent = null;
    /** @var callable|null fn(\DashScope\Support\ErrorEventArgs) */ public $onError = null;
    /** @var QwenLiveUsageSummary|null 只读用量：session.usage.updated 的瞬时值与 session.closed 的最终值 */
    public ?QwenLiveUsageSummary $usage = null;

    private QwenRealtimeChannel $channel;
    private int $state = 0;

    public function __construct(?QwenLiveConversationOptions $options = null)
    {
        $this->options = $options ?? new QwenLiveConversationOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        if (!ModelRouting::isQwenAudioLiveModel($this->options->model)) {
            throw new DashScopeException(
                ErrorCode::ILLEGAL_PARAM,
                "{$this->options->model} 不是 qwen-audio-*-live 模型。" .
                'qwen-audio-*-realtime 请改用 DashScope\Qwen\QwenRealtimeConversation。'
            );
        }
        if ($this->options->delegation === 'responses' && trim((string)$this->options->responsesModel) === '') {
            throw new DashScopeException(
                ErrorCode::ILLEGAL_PARAM,
                'delegation = responses 必须同时给出 responsesModel（后台模型，如 qwen4-max）。'
            );
        }
        $this->channel = new QwenRealtimeChannel(
            QwenRealtimeConversation::buildUrl($this->options->url, $this->options->model),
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

    /** live 方言收尾恒为「发 session.close 等 session.closed」，finishMode 可覆盖。 */
    public function finishMode(): string
    {
        return $this->options->finishMode ?? ModelRouting::FINISH_WAIT;
    }

    /** 建连、等 session.created 并下发 session.update（必带前台模型与委派）。 */
    public function connect(): void
    {
        if ($this->state !== 0) {
            throw new DashScopeException(ErrorCode::STATE_INVALID, '会话已建立或已释放。');
        }
        $this->channel->connect(self::buildSessionUpdate($this->options), $this->options->startTimeout);
        $this->state = 1;
        if ($this->onSessionReady) ($this->onSessionReady)($this->channel->sessionId);
    }

    /** 上行一帧 16k 单声道 16bit PCM（live 方言事件名与对话面不同）。duplex 会话须持续喂帧维持时间线。 */
    public function appendAudio(string $pcm): void
    {
        $this->channel->sendRawEvent(
            QwenEventFrames::build('session.input_audio.append', ['audio' => base64_encode($pcm)]));
    }

    /** 临时静音上行（回执 session.input_audio.muted）。 */
    public function muteInput(): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::simple('session.input_audio.mute'));
    }

    /** 解除静音（回执 session.input_audio.unmuted）。 */
    public function unmuteInput(): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::simple('session.input_audio.unmute'));
    }

    /** 用户文本经 session.item.create 写入。已验证：文本项不会触发前台语音回复，
     *  需要开口的场景请上行音频；回传前台函数结果请用 sendFunctionCallOutput。 */
    public function sendUserText(string $text): void
    {
        $this->sendItem(['role' => 'user', 'type' => 'message',
                         'content' => [['type' => 'input_text', 'text' => $text]]]);
    }

    public function sendItem(array $item): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::build('session.item.create', ['item' => $item]));
    }

    /** 前台函数结果回传（onFunctionCall 收到后回）。 */
    public function sendFunctionCallOutput(string $callId, string $outputJson): void
    {
        $this->sendItem(['type' => 'function_call_output', 'call_id' => $callId, 'output' => $outputJson]);
    }

    /** client 委派三件套：进度 / 追问 / 结果，delegationId 取自 onDelegationCreated。 */
    public function sendThinking(string $delegationId, string $content, ?int $startMs = null, ?int $endMs = null): void
    {
        $this->appendWithDelegation('session.thinking.append', $delegationId, $content, $startMs, $endMs);
    }

    public function sendInstruction(string $delegationId, string $content, ?int $startMs = null, ?int $endMs = null): void
    {
        $this->appendWithDelegation('session.instruction.append', $delegationId, $content, $startMs, $endMs);
    }

    public function sendCommentary(?string $delegationId = null, ?string $content = null,
                                   ?string $errorMessage = null, ?int $startMs = null, ?int $endMs = null): void
    {
        $body = array_filter(['content' => $content, 'start_ms' => $startMs, 'end_ms' => $endMs],
                             static fn($v) => $v !== null);
        if ($delegationId !== null) $body['delegation_id'] = $delegationId;
        if ($errorMessage !== null) $body['error'] = ['message' => $errorMessage];
        $this->channel->sendRawEvent(QwenEventFrames::build('session.commentary.append', $body));
    }

    /** responses 委派：后台输入项（后台事件从 onBackendEvent 读）。 */
    public function appendBackendItem(array $item): void
    {
        $this->channel->sendRawEvent(QwenEventFrames::build('response.item.create', ['item' => $item]));
    }

    /** responses 委派：启动后台生成。 */
    public function createBackendResponse(?array $responseOptions = null): void
    {
        $body = $responseOptions === null ? [] : ['response' => $responseOptions];
        $this->channel->sendRawEvent(QwenEventFrames::build('response.create', $body));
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

    /** 收尾：发 session.close，等 session.closed（最终 usage.seconds 在其报文里），然后断开。 */
    public function finish(): void
    {
        if ($this->state === 2) return;
        $this->channel->finish(QwenEventFrames::simple('session.close'), $this->finishMode(), $this->options->stopTimeout);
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

    /** live 方言的 session.update：session.model（前台模型）与 session.delegation 为必选。 */
    public static function buildSessionUpdate(QwenLiveConversationOptions $o): string
    {
        $session = array_filter([
            'model' => $o->frontModel,
            'modalities' => ($o->modalities === null || $o->modalities === []) ? null : $o->modalities,
            'voice' => $o->voice,
            'instructions' => $o->instructions,
        ], static fn($v) => $v !== null);
        if ($o->toolsJson !== null) {
            $tools = json_decode($o->toolsJson, true);
            if (is_array($tools)) $session['tools'] = $tools;
        }
        switch ($o->turnDetectionMode) {
            case null:
                break; // 省略字段，取服务端默认（duplex）
            case 'server_vad':
                $session['turn_detection'] = array_filter([
                    'type' => 'server_vad',
                    'threshold' => $o->vadThreshold,
                    'silence_duration_ms' => $o->vadSilenceMs ?? 800,
                ], static fn($v) => $v !== null);
                break;
            default:
                $session['turn_detection'] = ['type' => 'duplex'];
        }
        $delegation = ['type' => (string)$o->delegation];
        if ($o->delegation === 'responses') $delegation['responses'] = ['model' => $o->responsesModel];
        $session['delegation'] = $delegation;
        return QwenEventFrames::build('session.update', ['session' => $session]);
    }

    private function appendWithDelegation(string $type, string $delegationId, string $content,
                                         ?int $startMs, ?int $endMs): void
    {
        $body = array_filter(
            ['delegation_id' => $delegationId, 'content' => $content, 'start_ms' => $startMs, 'end_ms' => $endMs],
            static fn($v) => $v !== null);
        $this->channel->sendRawEvent(QwenEventFrames::build($type, $body));
    }

    private function handleServerEvent(?string $type, array $root): void
    {
        switch ($type) {
            case 'session.input_audio.muted':
            case 'session.input_audio.unmuted':
                if ($this->onRawEvent) ($this->onRawEvent)($type, $root);
                return;
            case 'session.input_transcript.delta':
                if ($this->onUserTranscriptDelta) ($this->onUserTranscriptDelta)((string)($root['delta'] ?? ''), $root['start_ms'] ?? null, $root['end_ms'] ?? null);
                return;
            case 'session.output_transcript.delta':
                if ($this->onAssistantTextDelta) ($this->onAssistantTextDelta)((string)($root['delta'] ?? ''), $root['start_ms'] ?? null, $root['end_ms'] ?? null);
                return;
            case 'session.output_audio.delta':
                $b64 = $root['delta'] ?? null;
                if (is_string($b64) && $b64 !== '' && $this->onAssistantAudioChunk) {
                    ($this->onAssistantAudioChunk)(base64_decode($b64), $root['start_ms'] ?? null, $root['end_ms'] ?? null);
                }
                return;
            case 'session.delegation.created':
                $summary = new QwenLiveDelegationSummary(
                    delegationId: $root['delegation_id'] ?? null,
                    taskId: $root['task_id'] ?? null,
                    summary: $root['summary'] ?? null,
                    offsetMs: $root['offset_ms'] ?? null,
                    context: $root['context'] ?? null,
                );
                if ($this->onDelegationCreated) ($this->onDelegationCreated)($summary, $root);
                return;
            case 'session.event':
                $this->handleFrontendEvent($root);
                return;
            case 'response.event':
                $inner = $root['event'] ?? [];
                // 后台模型 token 账单随内层 response.completed 返回，从 onBackendEvent 自行读取。
                if ($this->onBackendEvent) ($this->onBackendEvent)((string)($inner['type'] ?? ''), $root);
                return;
            case 'session.usage.updated':
                $this->usage = new QwenLiveUsageSummary(
                    seconds: $root['usage']['seconds'] ?? null,
                    contextUsageRatio: $root['context_window']['usage_ratio'] ?? null,
                );
                if ($this->onUsageUpdated) ($this->onUsageUpdated)($this->usage);
                return;
            case 'session.closed':
                $this->usage = new QwenLiveUsageSummary(
                    seconds: $root['usage']['seconds'] ?? null,
                    contextUsageRatio: $this->usage?->contextUsageRatio,
                );
                if ($this->onClosed) ($this->onClosed)((string)($root['reason'] ?? ''), $this->usage);
                return;
            case 'error':
                if ($this->onError) {
                    ($this->onError)(new ErrorEventArgs(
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

    private function handleFrontendEvent(array $root): void
    {
        $event = $root['event'] ?? [];
        $item = $event['item'] ?? [];
        if (($item['type'] ?? null) === 'function_call' && $this->onFunctionCall) {
            ($this->onFunctionCall)(
                (string)($item['call_id'] ?? ''),
                $item['name'] ?? null,
                $item['arguments'] ?? null,
            );
        } elseif ($this->onRawEvent) {
            ($this->onRawEvent)('session.event:' . ($event['type'] ?? ''), $root);
        }
    }
}

final class QwenLiveConversationOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/realtime';
    public ?string $workspaceId = null;
    /** Live 入口模型，经 URL query 下发；只有 qwen-audio-*-live 家族可用。 */
    public string $model = 'qwen-audio-3.1-live';
    /** Live 前台语音模型（session.update 的 session.model，必选）。 */
    public string $frontModel = 'qwen-audio-4.0-realtime-preview';
    /** duplex / server_vad；null = 省略该字段，取服务端默认（duplex）。3.1 前台只支持 server_vad。 */
    public ?string $turnDetectionMode = 'duplex';
    /** client / responses / none（none 时模型不开口，仅留作调试）；必选。 */
    public string $delegation = 'client';
    /** responses 委派的后台模型 ID（如 qwen4-max），delegation = responses 时必填。 */
    public ?string $responsesModel = null;
    public array $modalities = ['text', 'audio'];
    /** 音色跟前台模型走：4.0 用 live 音色（默认 yunshu），3.1 用 _v3.1 合成音色；跨线报 Unsupported voice。 */
    public ?string $voice = null;
    /** 系统提示词。 */
    public ?string $instructions = null;
    /** 前台函数工具定义（JSON 数组文本，原样透传）。 */
    public ?string $toolsJson = null;
    /** server_vad 能量阈值（float，缺省不下发）。 */
    public ?float $vadThreshold = null;
    /** server_vad 静音判尾毫秒，缺省 800。 */
    public ?int $vadSilenceMs = null;
    /** null = live 方言恒为「发 session.close 等 session.closed」。 */
    public ?string $finishMode = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    public float $stopTimeout = 10.0;
}

/** session.delegation.created 的任务派发摘要。 */
final class QwenLiveDelegationSummary
{
    public function __construct(
        public ?string $delegationId = null,
        public ?string $taskId = null,
        /** 任务摘要文本。 */
        public ?string $summary = null,
        public ?int $offsetMs = null,
        public ?array $context = null,
    ) {}
}

/** 计费用量：session.usage.updated 的瞬时值与 session.closed 的最终值。 */
final class QwenLiveUsageSummary
{
    public function __construct(
        public ?float $seconds = null,
        public ?float $contextUsageRatio = null,
    ) {}
}
