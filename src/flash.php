<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 百炼录音文件转写·Flash（单次同步 HTTPS，可选 SSE 流式）。
 * 对应 C# 版 DashScope.Transcription.FunAsrFlashFileTranscriber：
 * 走 multimodal-generation 端点，报文形态与异步两段式不同，模型名不能互换。
 */

namespace DashScope\Transcription;

use DashScope\Internal\Http;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ModelRouting;

final class FlashFileTranscriberOptions
{
    public ?string $apiKey = null;
    public string $url = 'https://dashscope.aliyuncs.com/api/v1/services/aigc/multimodal-generation/generation';
    public ?string $workspaceId = null;
    /** 同步等待整段识别完成，默认 2 分钟。 */
    public float $httpTimeout = 120.0;
}

final class FlashTranscriptionRequest
{
    public string $model = 'qwen-audio-3.1-asr-flash';
    /** 公网 URL / data: URI / 本地文件路径（自动读盘转 Base64 Data URI）。 */
    public string $audio = '';
    public string $format = 'wav';
    /** 本地裸 PCM/WAV 必须给；协议上是字符串下发。 */
    public ?int $sampleRate = null;
    public ?string $vocabularyId = null;
    public ?array $vocabulary = null;
    public ?array $languageHints = null;
    public ?bool $keepDialect = null;
    public ?bool $speakerDiarizationEnabled = null;
    /** 上下文消息 [['role'=>'user'|'assistant','text'=>'…'],…]，自动置于音频消息之前。 */
    public ?array $context = null;
    public ?string $extraParametersJson = null;
}

/** 词级时间戳。 */
final class FlashWord
{
    public function __construct(
        public int $beginTimeMs,
        public ?int $endTimeMs,
        public string $text,
        public string $punctuation = '',
        public ?bool $fixed = null,
    ) {}
}

/** 句子结果（output.sentence）。 */
final class FlashSentence
{
    /** @param FlashWord[] $words */
    public function __construct(
        public int $sentenceId = 0,
        public bool $sentenceEnd = false,
        public int $beginTimeMs = 0,
        public ?int $endTimeMs = null,
        public string $text = '',
        public int $channelId = 0,
        public array $words = [],
    ) {}

    public static function fromNode(array $s): self
    {
        $words = [];
        foreach (($s['words'] ?? []) as $w) {
            $words[] = new FlashWord(
                (int)($w['begin_time'] ?? 0),
                isset($w['end_time']) ? (int)$w['end_time'] : null,
                (string)($w['text'] ?? ''),
                (string)($w['punctuation'] ?? ''),
                isset($w['fixed']) ? (bool)$w['fixed'] : null,
            );
        }
        return new self(
            sentenceId: (int)($s['sentence_id'] ?? 0),
            sentenceEnd: (bool)($s['sentence_end'] ?? false),
            beginTimeMs: (int)($s['begin_time'] ?? 0),
            endTimeMs: isset($s['end_time']) ? (int)$s['end_time'] : null,
            text: (string)($s['text'] ?? ''),
            channelId: (int)($s['channel_id'] ?? 0),
            words: $words,
        );
    }
}

final class FlashTranscriptionResult
{
    public function __construct(
        public string $requestId,
        public string $text,
        public FlashSentence $sentence,
        public ?int $usageDurationSeconds = null,
        public ?array $raw = null,
    ) {}
}

final class FunAsrFlashFileTranscriber
{
    public FlashFileTranscriberOptions $options;
    private string $apiKey;
    private Http $http;

    public function __construct(?FlashFileTranscriberOptions $options = null)
    {
        $this->options = $options ?? new FlashFileTranscriberOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        $this->apiKey = Auth::resolveApiKey($this->options->apiKey);
        $this->http = new Http($this->options->httpTimeout);
    }

    /** 单次同步转写，返回句终固化的最终结果。 */
    public function transcribe(FlashTranscriptionRequest $request): FlashTranscriptionResult
    {
        $body = $this->buildRequestBody($request, sse: false);
        $node = $this->http->requestJson(
            'POST', $this->options->url, $this->apiKey, $this->options->workspaceId, $body,
            ['X-DashScope-SSE' => 'disable'],
        );
        $output = $node['output'] ?? null;
        $sentenceNode = $output['sentence'] ?? null;
        // 成功判定：output.sentence.sentence_end 必须存在且为 true
        if (!is_array($output) || !is_array($sentenceNode) || ($sentenceNode['sentence_end'] ?? null) !== true) {
            throw new DashScopeException(
                ErrorCode::HTTP_SERVER_ERROR,
                'Flash 转写未返回句终结果（sentence_end!=true）。原文: '
                . substr(json_encode($node, JSON_UNESCAPED_UNICODE), 0, 256),
                requestId: $node['request_id'] ?? null,
            );
        }
        return new FlashTranscriptionResult(
            requestId: (string)($node['request_id'] ?? ''),
            text: (string)($output['text'] ?? ''),
            sentence: FlashSentence::fromNode($sentenceNode),
            usageDurationSeconds: isset($node['usage']['duration']) ? (int)$node['usage']['duration'] : null,
            raw: $node,
        );
    }

    /**
     * SSE 流式转写：逐帧回调（sentence_end=true 的帧为终态）。
     * 音频 <1 分钟时服务端可能只返回最终一帧。
     */
    public function transcribeStreaming(FlashTranscriptionRequest $request, callable $onResult): void
    {
        $body = $this->buildRequestBody($request, sse: true);
        $this->http->requestSse(
            $this->options->url, $this->apiKey, $this->options->workspaceId, $body,
            function (array $node) use ($onResult): void {
                $output = $node['output'] ?? [];
                $sentenceNode = $output['sentence'] ?? null;
                if (!is_array($sentenceNode)) return;
                $onResult(new FlashTranscriptionResult(
                    requestId: (string)($node['request_id'] ?? ''),
                    text: (string)($output['text'] ?? ''),
                    sentence: FlashSentence::fromNode($sentenceNode),
                    usageDurationSeconds: isset($node['usage']['duration']) ? (int)$node['usage']['duration'] : null,
                    raw: $node,
                ));
            },
            ['X-DashScope-SSE' => 'enable'],
        );
    }

    private function buildRequestBody(FlashTranscriptionRequest $r, bool $sse): string
    {
        if ($r->model === '') {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, '缺少 model。');
        }
        if ($r->audio === '') {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, '缺少 audio。');
        }
        if (!ModelRouting::isFlashFileTransModel($r->model)) {
            $hint = ModelRouting::isRealtimeTranscriptionModel($r->model)
                ? '该名字只在实时语音识别（task 双工协议）上存在，请改用 FunAsrSpeechTranscriber。'
                : '将走异步报文并必然失败；异步两段式请改用 FunAsrFileTranscriber。';
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM,
                "模型 {$r->model} 命名不符合 Flash 规则（qwen-audio-<版本>-asr-flash[-日期] 或 fun-asr-flash[-日期]）；{$hint}");
        }
        $audioData = self::resolveAudioData($r);

        $messages = [];
        // 上下文在前，含 input_audio 的 user 消息必须最后
        foreach (($r->context ?? []) as $c) {
            $role = ($c['role'] ?? 'user') === 'user' ? 'user' : 'assistant';
            $messages[] = [
                'role' => $role,
                'content' => [[
                    'type' => $role === 'user' ? 'input_text' : 'text',
                    'text' => (string)($c['text'] ?? ''),
                ]],
            ];
        }
        $messages[] = [
            'role' => 'user',
            'content' => [['type' => 'input_audio', 'input_audio' => ['data' => $audioData]]],
        ];

        // parameters 恒输出（workspace 专属域名要求）
        $params = array_filter([
            'format' => $r->format,
            'sample_rate' => $r->sampleRate !== null && $r->sampleRate > 0 ? (string)$r->sampleRate : null,
            'vocabulary_id' => $r->vocabularyId,
            'vocabulary' => $r->vocabulary !== null && $r->vocabulary !== [] ? $r->vocabulary : null,
            'language_hints' => $r->languageHints !== null && $r->languageHints !== [] ? $r->languageHints : null,
            'keep_dialect' => $r->keepDialect,
            'speaker_diarization_enabled' => $r->speakerDiarizationEnabled,
        ], static fn($v) => $v !== null);
        if ($r->extraParametersJson !== null) {
            $extra = json_decode($r->extraParametersJson, true);
            if (is_array($extra)) $params = array_merge($params, $extra);
        }
        return json_encode([
            'model' => $r->model,
            'input' => ['messages' => $messages],
            'parameters' => $params,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** URL/Data URI 原样透传；本地文件读盘转 data:audio/<format>;base64,…；都不是就原样下发（由服务端报错）。 */
    public static function resolveAudioData(FlashTranscriptionRequest $r): string
    {
        $audio = trim($r->audio);
        if (preg_match('#^(https?://|data:)#i', $audio)) return $audio;
        if (!is_file($audio)) return $audio;
        $mime = 'audio/' . ($r->format !== '' ? trim($r->format) : 'wav');
        return "data:{$mime};base64," . base64_encode((string)file_get_contents($audio));
    }
}
