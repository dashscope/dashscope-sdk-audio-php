<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Fun-ASR / Qwen-Audio-ASR / Paraformer 实时语音识别（WebSocket task 双工协议）。
 * 对应 C# 版 DashScope.Speech.FunAsrSpeechTranscriber。
 */

namespace DashScope\Speech;

use DashScope\Internal\TaskProtocolConnection;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ModelRouting;

final class FunAsrTranscriberOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/inference';
    public ?string $workspaceId = null;
    /** 默认 qwen-audio-3.1-asr-flash-streaming（持续下发中间结果）。 */
    public string $model = 'qwen-audio-3.1-asr-flash-streaming';
    public string $format = 'pcm';
    public int $sampleRate = 16000;
    public ?bool $semanticPunctuationEnabled = null;
    public ?int $maxSentenceSilence = null;
    public ?bool $multiThresholdModeEnabled = null;
    /**
     * 是否返回中间结果。-message 型默认不发，必须显式置 true；
     * streaming / fun-asr-realtime 无论 true/false 都会发。
     */
    public ?bool $intermediateResultEnabled = null;
    public ?bool $disfluencyRemovalEnabled = null;
    public ?bool $keepDialect = null;
    public ?bool $heartbeat = null;
    public ?string $vocabularyId = null;
    /** 即时热词：词 → 权重（1~5，50=超级热词）。 */
    public ?array $vocabulary = null;
    public ?array $languageHints = null;
    public ?float $speechNoiseThreshold = null;
    public ?string $specialWordFilter = null;
    /** 逃生通道：JSON 对象文本，属性平铺合并进 payload.parameters。 */
    public ?string $extraParametersJson = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    /** 等待 task-finished 超时；长音频要按内容时长放大。 */
    public float $stopTimeout = 30.0;
}

/** 词级时间戳。 */
final class RecognitionWord
{
    public function __construct(
        public int $beginTimeMs,
        public ?int $endTimeMs,
        public string $text,
        public string $punctuation = '',
        public ?bool $fixed = null,
        public ?string $speakerId = null,
    ) {}
}

/** 一句识别结果（中间或最终）。 */
final class RecognitionSentence
{
    /** @param RecognitionWord[] $words */
    public function __construct(
        public int $sentenceId = 0,
        public int $beginTimeMs = 0,
        public ?int $endTimeMs = null,
        public string $text = '',
        public bool $isBegin = false,
        public bool $isEnd = false,
        public int $channelId = 0,
        public ?string $speakerId = null,
        public array $words = [],
        public ?string $stashText = null,
    ) {}

    public static function fromOutput(?array $output): ?self
    {
        // 服务端冗余的嵌套 output.output 不取，直接读 payload.output.sentence
        $s = $output['sentence'] ?? null;
        if (!is_array($s)) {
            if (!isset($output['text'])) return null;
            $s = $output;
        }
        $words = [];
        foreach (($s['words'] ?? []) as $w) {
            $words[] = new RecognitionWord(
                (int)($w['begin_time'] ?? 0),
                isset($w['end_time']) ? (int)$w['end_time'] : null,
                (string)($w['text'] ?? ''),
                (string)($w['punctuation'] ?? ''),
                isset($w['fixed']) ? (bool)$w['fixed'] : null,
                isset($w['speaker_id']) ? (string)$w['speaker_id'] : null,
            );
        }
        return new self(
            sentenceId: (int)($s['sentence_id'] ?? 0),
            beginTimeMs: (int)($s['begin_time'] ?? 0),
            endTimeMs: isset($s['end_time']) ? (int)$s['end_time'] : null,
            text: (string)($s['text'] ?? ''),
            isBegin: (bool)($s['sentence_begin'] ?? false),
            isEnd: (bool)($s['sentence_end'] ?? false),
            channelId: (int)($s['channel_id'] ?? 0),
            speakerId: isset($s['speaker_id']) ? (string)$s['speaker_id'] : null,
            words: $words,
            stashText: $s['stash']['text'] ?? null,
        );
    }
}

/**
 * 实时语音识别客户端。同步阻塞模型 + 回调：
 * start() → sendAudio()（或 transcribePcmFile()）→ stop()。
 */
final class FunAsrSpeechTranscriber
{
    public FunAsrTranscriberOptions $options;
    /** @var callable|null */ public $onStarted = null;
    /** @var callable|null fn(RecognitionSentence, array|null $rawPayload) */ public $onSentenceBegin = null;
    /** @var callable|null fn(RecognitionSentence, array|null $rawPayload) */ public $onPartialResult = null;
    /** @var callable|null fn(RecognitionSentence, array|null $rawPayload) */ public $onSentenceEnd = null;
    /** @var callable|null fn(?float $usageDurationSeconds, ?array $payload) */ public $onCompleted = null;
    /** @var callable|null fn(\DashScope\Support\ErrorEventArgs) */ public $onFailed = null;

    private TaskProtocolConnection $conn;
    private int $state = 0; // 0=Created 1=Started 2=Stopping/Stopped
    private bool $completedRaised = false;

    public function __construct(?FunAsrTranscriberOptions $options = null)
    {
        $this->options = $options ?? new FunAsrTranscriberOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        // 与 C# 版一致：清单外的模型名不拦截，原名下发由服务端判定（新模型上线前也能用）
        $this->conn = new TaskProtocolConnection(
            $this->options->url,
            Auth::resolveApiKey($this->options->apiKey),
            $this->options->workspaceId,
            $this->options->connectTimeout,
        );
        $this->conn->onResultGenerated = function (?array $payload): void {
            $sentence = RecognitionSentence::fromOutput($payload['output'] ?? null);
            if ($sentence === null) return;
            if ($sentence->isEnd) {
                if ($this->onSentenceEnd) ($this->onSentenceEnd)($sentence, $payload);
            } elseif ($sentence->isBegin) {
                if ($this->onSentenceBegin) ($this->onSentenceBegin)($sentence, $payload);
            } elseif ($this->onPartialResult) {
                ($this->onPartialResult)($sentence, $payload);
            }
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

    /** 建立连接、发送 run-task 并等待 task-started。 */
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

    /** 上送一帧二进制音频（建议 20ms/帧实时节奏，如 16k 单声道 16bit 为 640 字节）。 */
    public function sendAudio(string $pcm): void
    {
        if ($this->state !== 1) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                '识别任务未就绪（需 start() 成功后、stop() 之前送音频）');
        }
        $this->conn->sendBinary($pcm);
    }

    /** 运行中经 continue-task 追加上下文（payload.input.context）。 */
    public function sendContext(array $context): void
    {
        $this->conn->sendText(json_encode([
            'header' => ['action' => 'continue-task', 'task_id' => $this->conn->taskId, 'streaming' => 'duplex'],
            'payload' => ['input' => ['context' => $context]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 正常收尾：发 finish-task，持续收取剩余句尾，直到 task-finished。重复调用安全。 */
    public function stop(): void
    {
        if ($this->state !== 1 && $this->state !== 2) {
            throw new DashScopeException(ErrorCode::STATE_INVALID,
                "当前状态不允许 stop()（TaskId={$this->conn->taskId}）");
        }
        $this->state = 2;
        $payload = $this->conn->finish(null, $this->options->stopTimeout);
        if (!$this->completedRaised) {
            $this->completedRaised = true;
            $duration = isset($payload['usage']['duration']) ? (float)$payload['usage']['duration'] : null;
            if ($this->onCompleted) ($this->onCompleted)($duration, $payload);
        }
    }

    /** 立即终止：不发 finish-task、丢弃在途结果。幂等。 */
    public function cancel(): void
    {
        $this->conn->cancel();
        $this->state = 0;
    }

    /**
     * 便捷方法：把整段 PCM 文件按帧送完并正常收尾，返回全部固化句子。
     * $realtime=false 时不等待发送节奏（更快，但收尾超时请相应放大）。
     */
    public function transcribePcmFile(string $path, int $frameMilliseconds = 20, bool $realtime = true): array
    {
        if (!is_file($path)) {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, "音频文件不存在：{$path}");
        }
        $sentences = [];
        $prev = $this->onSentenceEnd;
        $this->onSentenceEnd = function ($s, $raw) use (&$sentences, $prev): void {
            $sentences[] = $s;
            if ($prev) ($prev)($s, $raw);
        };
        $frameBytes = max(2, intdiv($this->options->sampleRate, 1000) * $frameMilliseconds * 2);
        try {
            $this->start();
            $fh = fopen($path, 'rb');
            while (!feof($fh)) {
                $frame = fread($fh, $frameBytes);
                if ($frame === '' || $frame === false) break;
                $this->sendAudio($frame);
                if ($realtime) usleep($frameMilliseconds * 1000);
            }
            fclose($fh);
            $this->stop();
        } finally {
            $this->onSentenceEnd = $prev;
        }
        return $sentences;
    }

    /** 释放连接（stop/cancel 之后再调用安全）。 */
    public function dispose(): void
    {
        $this->conn->dispose();
    }

    public function __destruct()
    {
        $this->conn->dispose();
    }

    /** 组 run-task payload（字段与 C# 版 BuildRunTaskPayload 逐一对齐；null 一律不下发）。 */
    public static function buildRunTaskPayload(FunAsrTranscriberOptions $o): array
    {
        $params = array_filter([
            'format' => $o->format,
            'sample_rate' => $o->sampleRate,
            'semantic_punctuation_enabled' => $o->semanticPunctuationEnabled,
            'max_sentence_silence' => $o->maxSentenceSilence,
            'multi_threshold_mode_enabled' => $o->multiThresholdModeEnabled,
            'intermediate_result_enabled' => $o->intermediateResultEnabled,
            'disfluency_removal_enabled' => $o->disfluencyRemovalEnabled,
            'keep_dialect' => $o->keepDialect,
            'heartbeat' => $o->heartbeat,
            'vocabulary_id' => $o->vocabularyId,
            'vocabulary' => $o->vocabulary !== null && $o->vocabulary !== [] ? $o->vocabulary : null,
            'language_hints' => $o->languageHints !== null && $o->languageHints !== [] ? $o->languageHints : null,
            'speech_noise_threshold' => $o->speechNoiseThreshold !== null && $o->speechNoiseThreshold > -2
                ? $o->speechNoiseThreshold : null,
            'special_word_filter' => $o->specialWordFilter,
        ], static fn($v) => $v !== null);
        if ($o->extraParametersJson !== null) {
            $extra = json_decode($o->extraParametersJson, true);
            if (is_array($extra)) $params = array_merge($params, $extra);
        }
        return [
            'task_group' => 'audio',
            'task' => 'asr',
            'function' => 'recognition',
            'model' => $o->model,
            'input' => new \stdClass(),
            'parameters' => $params,
        ];
    }
}
