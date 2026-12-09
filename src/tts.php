<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Qwen-Audio-TTS / CosyVoice 流式语音合成（WebSocket task 双工协议）。
 * 对应 C# 版 DashScope.Speech.CosyVoiceSpeechSynthesizer。
 */

namespace DashScope\Speech;

use DashScope\Internal\TaskProtocolConnection;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;

final class CosyVoiceSynthesizerOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/inference';
    public ?string $workspaceId = null;
    /** 音色表按模型线走：换 model 必须同时换 voice，否则服务端报 Engine error [411]/[418]。 */
    public string $model = 'qwen-audio-3.1-tts-flash';
    public string $voice = 'longanfengyue_v3.1';
    /** pcm / wav / mp3 / opus。 */
    public string $format = 'pcm';
    public int $sampleRate = 22050;
    public ?int $volume = null;
    public ?float $rate = null;
    public ?float $pitch = null;
    public ?int $bitRate = null;
    public ?int $seed = null;
    /** SSML 只在一次性整段合成时生效，流式送文本路径不解析。 */
    public ?bool $enableSsml = null;
    public ?bool $wordTimestampEnabled = null;
    public ?array $languageHints = null;
    public ?string $instruction = null;
    public ?bool $enableAigcTag = null;
    public ?string $aigcPropagator = null;
    public ?string $aigcPropagateId = null;
    public ?string $hotFixJson = null;
    public ?bool $enableMarkdownFilter = null;
    public ?string $extraParametersJson = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    public float $stopTimeout = 10.0;
}

/** 句子合成进度事件（phase: begin/synthesis/end）。billedCharacters 在 qwen-audio 线只是附带计数，账单请看 usageText()。 */
final class SynthesisSentenceEventArgs
{
    public function __construct(
        public string $phase,
        public int $sentenceIndex,
        public ?string $originalText,
        public ?string $normalizedText,
        public ?int $billedCharacters,
        public mixed $words,
    ) {}
}

final class CosyVoiceSpeechSynthesizer
{
    public CosyVoiceSynthesizerOptions $options;
    /** @var callable|null */ public $onStarted = null;
    /** @var callable|null fn(string $bytes) */ public $onAudio = null;
    /** @var callable|null fn(SynthesisSentenceEventArgs) */ public $onSentence = null;
    /** @var callable|null */ public $onCompleted = null;
    /** @var callable|null fn(\DashScope\Support\ErrorEventArgs) */ public $onFailed = null;

    /**
     * 计费回执（task-finished 的 usage 原文）。stop()/synthesize() 返回后可用。
     * qwen-audio-*-tts-* 按 token 计费：含 input_tokens/output_tokens/total_tokens（附 characters）；
     * cosyvoice-* 只有 characters。文本形态见 usageText()。
     */
    public ?array $usage = null;

    private TaskProtocolConnection $conn;
    private int $state = 0;
    private bool $completedRaised = false;

    public function __construct(?CosyVoiceSynthesizerOptions $options = null)
    {
        $this->options = $options ?? new CosyVoiceSynthesizerOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        $this->conn = new TaskProtocolConnection(
            $this->options->url,
            Auth::resolveApiKey($this->options->apiKey),
            $this->options->workspaceId,
            $this->options->connectTimeout,
        );
        $this->conn->onBinary = function (string $bytes): void {
            if ($this->onAudio) ($this->onAudio)($bytes);
        };
        $this->conn->onResultGenerated = function (?array $payload): void {
            $handler = $this->onSentence;
            if ($handler === null) return;
            $output = $payload['output'] ?? [];
            $type = $output['type'] ?? null;
            $phase = match ($type) {
                'sentence-begin' => 'begin',
                'sentence-synthesis' => 'synthesis',
                'sentence-end' => 'end',
                default => null,
            };
            if ($phase === null) return;
            $handler(new SynthesisSentenceEventArgs(
                phase: $phase,
                sentenceIndex: (int)($output['sentence']['index'] ?? 0),
                originalText: $output['original_text'] ?? null,
                normalizedText: $output['normalized_text'] ?? null,
                billedCharacters: $phase === 'end' ? (int)($payload['usage']['characters'] ?? 0) : null,
                words: $output['sentence']['words'] ?? null,
            ));
        };
        $this->conn->onFault = function ($args): void {
            if ($this->onFailed) ($this->onFailed)($args);
        };
    }

    /** 任务 ID（start() 受理后可取，服务端排障请携带）。 */
    public function taskId(): string
    {
        return $this->conn->taskId;
    }

    public function start(): void
    {
        if ($this->state !== 0) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                "当前状态不允许 start()（TaskId={$this->conn->taskId}）");
        }
        $this->conn->start(self::buildRunTaskPayload($this->options), $this->options->startTimeout);
        $this->state = 1;
        if ($this->onStarted) ($this->onStarted)();
    }

    /** 上送一段待合成文本（continue-task + payload.input.text）。 */
    public function sendText(string $text): void
    {
        if ($this->state !== 1) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                '合成任务未就绪（需 start() 成功后、stop() 之前送文本）');
        }
        $this->conn->sendText(json_encode([
            'header' => ['action' => 'continue-task', 'task_id' => $this->conn->taskId, 'streaming' => 'duplex'],
            'payload' => ['input' => ['text' => $text]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 正常收尾：发 finish-task，等剩余音频下发完（task-finished）。重复调用安全且不重放事件。 */
    public function stop(): void
    {
        if ($this->state !== 1 && $this->state !== 2) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                "当前状态不允许 stop()（TaskId={$this->conn->taskId}）");
        }
        $this->state = 2;
        $payload = $this->conn->finish(null, $this->options->stopTimeout);
        $this->usage = $payload['usage'] ?? null;
        $this->raiseCompleted();
    }

    /** 取消当前句子但保留连接（finish-task + directive=cancel）。 */
    public function cancelKeepConnection(): void
    {
        $payload = $this->conn->finish('cancel', $this->options->stopTimeout);
        $this->usage = $payload['usage'] ?? null;
        $this->raiseCompleted();
    }

    /** 立即终止：直接断开，不发协议帧、不产生事件。幂等。 */
    public function cancel(): void
    {
        $this->conn->cancel();
        $this->state = 0;
    }

    /**
     * 便捷方法：流式合成多段文本，逐段回调音频分片。
     * $sendInterval 为相邻分片推送间隔（秒），模拟真实流式输入节奏；传 0 立即全部发送。
     */
    public function streamAudio(array $segments, callable $onChunk, float $sendInterval = 0.2): void
    {
        $prev = $this->onAudio;
        $this->onAudio = function (string $bytes) use ($onChunk, $prev): void {
            $onChunk($bytes);
            if ($prev) ($prev)($bytes);
        };
        try {
            $this->start();
            foreach ($segments as $seg) {
                $this->sendText((string)$seg);
                if ($sendInterval > 0) usleep((int)($sendInterval * 1e6));
            }
            $this->stop();
        } finally {
            $this->onAudio = $prev;
        }
    }

    /** 便捷方法：一次性合成多段文本，返回拼接后的完整音频字节。 */
    public function synthesize(array $segments, float $sendInterval = 0.2): string
    {
        $out = '';
        $this->streamAudio($segments, function (string $chunk) use (&$out): void {
            $out .= $chunk;
        }, $sendInterval);
        return $out;
    }

    public function dispose(): void
    {
        $this->conn->dispose();
    }

    public function __destruct()
    {
        $this->conn->dispose();
    }

    /**
     * 计费回执的人类可读形态：「字符 26，token 14+32=46」（qwen-audio 线，按 token 计费）
     * 或「字符 13」（cosyvoice 线，按字符计费）；无回执返回 null。
     */
    public function usageText(): ?string
    {
        return self::formatUsage($this->usage);
    }

    public static function formatUsage(?array $usage): ?string
    {
        if ($usage === null) return null;
        $s = isset($usage['characters']) ? "字符 {$usage['characters']}" : null;
        if (isset($usage['input_tokens'], $usage['output_tokens'], $usage['total_tokens'])) {
            $s .= ($s === null ? '' : '，') . "token {$usage['input_tokens']}+{$usage['output_tokens']}={$usage['total_tokens']}";
        }
        return $s;
    }

    private function raiseCompleted(): void
    {
        if ($this->completedRaised) return;
        $this->completedRaised = true;
        if ($this->onCompleted) ($this->onCompleted)();
    }

    public static function buildRunTaskPayload(CosyVoiceSynthesizerOptions $o): array
    {
        $params = array_filter([
            'text_type' => 'PlainText', // 协议固定值
            'voice' => $o->voice,
            'format' => $o->format,
            'sample_rate' => $o->sampleRate,
            'volume' => $o->volume !== null && $o->volume >= 0 ? $o->volume : null,
            'rate' => $o->rate !== null && $o->rate > 0 ? $o->rate : null,
            'pitch' => $o->pitch !== null && $o->pitch > 0 ? $o->pitch : null,
            'bit_rate' => $o->bitRate !== null && $o->bitRate > 0 ? $o->bitRate : null,
            'seed' => $o->seed !== null && $o->seed >= 0 ? $o->seed : null,
            'enable_ssml' => $o->enableSsml,
            'word_timestamp_enabled' => $o->wordTimestampEnabled,
            'language_hints' => $o->languageHints !== null && $o->languageHints !== [] ? $o->languageHints : null,
            'instruction' => $o->instruction,
            'enable_aigc_tag' => $o->enableAigcTag,
            'aigc_propagator' => $o->enableAigcTag === true ? $o->aigcPropagator : null,
            'aigc_propagate_id' => $o->enableAigcTag === true ? $o->aigcPropagateId : null,
            'enable_markdown_filter' => $o->enableMarkdownFilter,
        ], static fn($v) => $v !== null);
        if ($o->hotFixJson !== null) {
            $hf = json_decode($o->hotFixJson, true);
            if (is_array($hf)) $params['hot_fix'] = $hf;
        }
        if ($o->extraParametersJson !== null) {
            $extra = json_decode($o->extraParametersJson, true);
            if (is_array($extra)) $params = array_merge($params, $extra);
        }
        return [
            'task_group' => 'audio',
            'task' => 'tts',
            'function' => 'SpeechSynthesizer',
            'model' => $o->model,
            'input' => new \stdClass(), // duplex 方言：input 恒为空，文本走 continue-task
            'parameters' => $params,
        ];
    }
}
