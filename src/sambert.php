<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Sambert 语音合成（同一条百炼推理通道，streaming=out 单发方言）。
 * 对应 C# 版 DashScope.Speech.SambertSpeechSynthesizer：
 * 文本在 run-task 的 payload.input.text 一次性交完，没有 continue-task / finish-task，
 * 收尾由服务端驱动；发音人 = 模型名（报文里没有 voice 参数）；仅支持华北2（北京）地域。
 */

namespace DashScope\Speech;

use DashScope\Internal\TaskProtocolConnection;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;

final class SambertSynthesizerOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/inference';
    public ?string $workspaceId = null;
    /** 发音人就是模型名本身（平台在册 43 个 sambert-*-v1）。 */
    public string $model = 'sambert-zhichu-v1';
    /** pcm / wav（服务端默认）/ mp3。 */
    public string $format = 'wav';
    /** 8000/16000(默认)/22050/24000；48k 发音人可传 48000，不匹配时服务端升降采样。 */
    public int $sampleRate = 16000;
    public ?int $volume = null;
    public ?float $rate = null;
    public ?float $pitch = null;
    public ?bool $wordTimestampEnabled = null;
    /** 须与 wordTimestampEnabled=true 搭配，单独开启无效。 */
    public ?bool $phonemeTimestampEnabled = null;
    public ?string $extraParametersJson = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    /** 服务端送完音频自行收尾；长文本按约 4 字/秒估，默认给足余量。 */
    public float $stopTimeout = 120.0;
}

/** 字级/音素级时间戳事件（result-generated 帧）。 */
final class SambertSentenceEventArgs
{
    public function __construct(
        public ?int $beginTimeMs,
        public ?int $endTimeMs,
        /** @var array|null sentence.words 原文（开启音素级时元素内含 phonemes 数组） */
        public mixed $words,
        public ?int $billedCharacters,
    ) {}
}

final class SambertSpeechSynthesizer
{
    public SambertSynthesizerOptions $options;
    /** @var callable|null */ public $onStarted = null;
    /** @var callable|null fn(string $bytes) */ public $onAudio = null;
    /** @var callable|null fn(SambertSentenceEventArgs) */ public $onTimestamps = null;
    /** @var callable|null */ public $onCompleted = null;
    /** @var callable|null fn(\DashScope\Support\ErrorEventArgs) */ public $onFailed = null;

    /** 计费回执（task-finished 的 usage）。waitFinished()/synthesize() 返回后可用；Sambert 只有 characters。 */
    public ?array $usage = null;

    private ?TaskProtocolConnection $conn = null;
    private int $state = 0;
    private bool $completedRaised = false;

    public function __construct(?SambertSynthesizerOptions $options = null)
    {
        $this->options = $options ?? new SambertSynthesizerOptions();
        Auth::ensureDashScopeUrl($this->options->url);
    }

    /** 任务 ID（尚未建连时为 null；服务端排障请携带）。 */
    public function taskId(): ?string
    {
        return $this->conn?->taskId;
    }

    /** 建连并发送携带全文本的 run-task，等待 task-started。一个实例只跑一个任务。 */
    public function start(string $text): void
    {
        if (trim($text) === '') {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, '待合成文本不能为空。');
        }
        if ($this->state !== 0) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                '当前状态不允许 start()：一个实例只跑一个任务，再合成请新建实例。');
        }
        $conn = new TaskProtocolConnection(
            $this->options->url,
            Auth::resolveApiKey($this->options->apiKey),
            $this->options->workspaceId,
            $this->options->connectTimeout,
        );
        $conn->onBinary = function (string $bytes): void {
            if ($this->onAudio) ($this->onAudio)($bytes);
        };
        $conn->onResultGenerated = function (?array $payload): void {
            $handler = $this->onTimestamps;
            if ($handler === null) return;
            $sentence = $payload['output']['sentence'] ?? [];
            $handler(new SambertSentenceEventArgs(
                beginTimeMs: isset($sentence['begin_time']) ? (int)$sentence['begin_time'] : null,
                endTimeMs: isset($sentence['end_time']) ? (int)$sentence['end_time'] : null,
                words: $sentence['words'] ?? null,
                billedCharacters: isset($payload['usage']['characters']) ? (int)$payload['usage']['characters'] : null,
            ));
        };
        $conn->onFault = function ($args): void {
            if ($this->onFailed) ($this->onFailed)($args);
        };
        $this->conn = $conn;
        try {
            // 与 CosyVoice 的分水岭：streaming=out + 文本随 run-task 一次交完
            $conn->start(self::buildRunTaskPayload($this->options, $text), $this->options->startTimeout, 'out');
        } catch (\Throwable $e) {
            $this->state = 0;
            $conn->dispose();
            throw $e;
        }
        $this->state = 1;
        if ($this->onStarted) ($this->onStarted)();
    }

    /** 等服务端送完音频（task-finished）。经 synthesize()/stream() 调用时无需手动调。 */
    public function waitFinished(): void
    {
        $conn = $this->conn ?? throw new DashScopeException(ErrorCode::STATE_INVALID, '任务未启动（先 start()）。');
        $payload = $conn->waitFinished($this->options->stopTimeout);
        $this->usage = $payload['usage'] ?? null; // Sambert 按字符计费：usage 只有 characters
        $this->raiseCompleted();
    }

    /** 计费回执文本（同 CosyVoice 形态；Sambert 为「字符 N」）。 */
    public function usageText(): ?string
    {
        return CosyVoiceSpeechSynthesizer::formatUsage($this->usage);
    }

    /** 立即终止：直接断开。幂等。 */
    public function cancel(): void
    {
        $this->conn?->cancel();
    }

    /** 便捷方法：一次提交整段文本，逐块回调音频分片，服务端收尾后返回。 */
    public function stream(string $text, callable $onChunk): void
    {
        $prev = $this->onAudio;
        $this->onAudio = function (string $bytes) use ($onChunk, $prev): void {
            $onChunk($bytes);
            if ($prev) ($prev)($bytes);
        };
        try {
            $this->start($text);
            $this->waitFinished();
        } finally {
            $this->onAudio = $prev;
        }
    }

    /** 便捷方法：一次提交整段文本，返回完整音频字节。 */
    public function synthesize(string $text): string
    {
        $out = '';
        $this->stream($text, function (string $chunk) use (&$out): void {
            $out .= $chunk;
        });
        return $out;
    }

    public function dispose(): void
    {
        $this->conn?->dispose();
    }

    public function __destruct()
    {
        $this->conn?->dispose();
    }

    private function raiseCompleted(): void
    {
        if ($this->completedRaised) return;
        $this->completedRaised = true;
        if ($this->onCompleted) ($this->onCompleted)();
    }

    public static function buildRunTaskPayload(SambertSynthesizerOptions $o, string $text): array
    {
        $params = array_filter([
            'text_type' => 'PlainText',
            'format' => $o->format,
            'sample_rate' => $o->sampleRate,
            'volume' => $o->volume !== null && $o->volume >= 0 ? $o->volume : null,
            'rate' => $o->rate !== null && $o->rate > 0 ? $o->rate : null,
            'pitch' => $o->pitch !== null && $o->pitch > 0 ? $o->pitch : null,
            'word_timestamp_enabled' => $o->wordTimestampEnabled ?? false,
            'phoneme_timestamp_enabled' => $o->phonemeTimestampEnabled ?? false,
        ], static fn($v) => $v !== null);
        if ($o->extraParametersJson !== null) {
            $extra = json_decode($o->extraParametersJson, true);
            if (is_array($extra)) $params = array_merge($extra + $params, array_diff_key($params, $extra));
        }
        return [
            'task_group' => 'audio',
            'task' => 'tts',
            'function' => 'SpeechSynthesizer',
            'model' => $o->model,
            'input' => ['text' => $text], // Sambert 唯一允许的送文本位置
            'parameters' => $params,      // 注意：没有 voice
        ];
    }
}
