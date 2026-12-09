<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 百炼录音文件转写·异步两段式（HTTPS 提交 + 轮询 + 下载结果 JSON）。
 * 对应 C# 版 DashScope.Transcription.FunAsrFileTranscriber：
 * fun-asr / paraformer* / qwen-audio-*-asr-flash-filetrans 一族。
 */

namespace DashScope\Transcription;

use DashScope\Internal\Http;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ModelRouting;

final class FileTranscriberOptions
{
    public ?string $apiKey = null;
    public string $url = 'https://dashscope.aliyuncs.com/api/v1/services/audio/asr/transcription';
    public ?string $workspaceId = null;
    /** 查询接口限流 20 QPS/账号，长音频请放宽。 */
    public float $pollInterval = 0.5;
    public float $completionTimeout = 600.0;
    public float $httpTimeout = 30.0;
}

/** 转写请求（对应 C# FileTranscriptionRequest）。 */
final class FileTranscriptionRequest
{
    public string $model = 'qwen-audio-3.1-asr-flash-filetrans';
    /** @var string[] 公网可访问的音频 URL */
    public array $fileUrls = [];
    public ?array $channelId = null;
    public ?string $vocabularyId = null;
    public ?array $vocabulary = null;
    public ?array $languageHints = null;
    public ?string $specialWordFilter = null;
    public ?bool $diarizationEnabled = null;
    public ?int $speakerCount = null;
    public ?bool $keepDialect = null;
    /** 上下文条目（JSON 对象数组，原样放进 input.context）。 */
    public ?array $context = null;
    public ?string $extraParametersJson = null;
}

/** 提交回执。 */
final class FileTranscriptionSubmission
{
    public function __construct(
        public string $requestId,
        public string $taskId,
        public ?string $taskStatus,
        public ?array $raw = null,
    ) {}
}

/** 单个文件的子任务结果。 */
final class FileTranscriptionSubtask
{
    public function __construct(
        public string $fileUrl = '',
        public ?string $subtaskStatus = null,
        public ?string $transcriptionUrl = null,
        public ?string $code = null,
        public ?string $message = null,
    ) {}

    public function isSucceeded(): bool
    {
        return $this->subtaskStatus === 'SUCCEEDED';
    }
}

/** 任务查询结果。 */
final class FileTranscriptionResult
{
    /** @param FileTranscriptionSubtask[] $results */
    public function __construct(
        public ?string $requestId = null,
        public string $taskId = '',
        public ?string $taskStatus = null,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $submitTime = null,
        public ?string $scheduledTime = null,
        public ?string $endTime = null,
        public ?int $usageDurationSeconds = null,
        public array $results = [],
        public ?array $raw = null,
    ) {}

    public function isTerminal(): bool
    {
        return in_array($this->taskStatus, ['SUCCEEDED', 'FAILED', 'CANCELED', 'UNKNOWN'], true);
    }

    public static function fromNode(array $node, string $fallbackTaskId): self
    {
        $output = $node['output'] ?? null;
        if (!is_array($output)) {
            throw new DashScopeException(
                ErrorCode::HTTP_SERVER_ERROR,
                "查询任务缺少 output 节点，TaskId={$fallbackTaskId}",
                taskId: $fallbackTaskId,
            );
        }
        $results = [];
        foreach (($output['results'] ?? []) as $item) {
            $results[] = new FileTranscriptionSubtask(
                fileUrl: (string)($item['file_url'] ?? ''),
                subtaskStatus: $item['subtask_status'] ?? null,
                transcriptionUrl: $item['transcription_url'] ?? null,
                code: $item['code'] ?? null,
                message: $item['message'] ?? null,
            );
        }
        return new self(
            requestId: $node['request_id'] ?? null,
            taskId: $output['task_id'] ?? $fallbackTaskId,
            taskStatus: $output['task_status'] ?? null,
            code: $output['code'] ?? null,
            message: $output['message'] ?? null,
            submitTime: $output['submit_time'] ?? null,
            scheduledTime: $output['scheduled_time'] ?? null,
            endTime: $output['end_time'] ?? null,
            usageDurationSeconds: isset($node['usage']['duration']) ? (int)$node['usage']['duration'] : null,
            results: $results,
            raw: $node,
        );
    }
}

/** 下载后的结果文件：一个文件一条。transcripts 内为各声道文本与句/词时间戳。 */
final class TranscriptionFile
{
    public function __construct(
        public string $fileUrl = '',
        public ?array $properties = null,
        /** @var array[] transcripts 原文（channel_id / text / sentences[]） */
        public array $transcripts = [],
        public ?array $raw = null,
    ) {}

    /** 首选声道的完整文本。 */
    public function text(int $channel = 0): string
    {
        return (string)($this->transcripts[$channel]['text'] ?? '');
    }
}

/** 子任务 + 已下载结果文件的组合。 */
final class FileTranscriptionOutput
{
    public function __construct(
        public FileTranscriptionSubtask $subtask,
        public TranscriptionFile $file,
    ) {}
}

final class FunAsrFileTranscriber
{
    public FileTranscriberOptions $options;
    private string $apiKey;
    private string $tasksBase;
    private Http $http;

    public function __construct(?FileTranscriberOptions $options = null)
    {
        $this->options = $options ?? new FileTranscriberOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        $this->apiKey = Auth::resolveApiKey($this->options->apiKey);
        $parts = parse_url($this->options->url);
        $this->tasksBase = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/api/v1/tasks';
        $this->http = new Http($this->options->httpTimeout);
    }

    /** 提交任务，立即返回 task_id。 */
    public function submit(FileTranscriptionRequest $request): FileTranscriptionSubmission
    {
        if ($request->model === '') {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, '缺少 model。');
        }
        if ($request->fileUrls === []) {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM, '缺少 file_urls。');
        }
        if (ModelRouting::isFlashFileTransModel($request->model)) {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM,
                "模型 {$request->model} 属于 Flash 单次同步协议，请使用 FunAsrFlashFileTranscriber。");
        }
        if (ModelRouting::isRealtimeTranscriptionModel($request->model)
            && !ModelRouting::isAsyncFileTransModel($request->model)) {
            throw new DashScopeException(ErrorCode::ILLEGAL_PARAM,
                "模型 {$request->model} 只在实时语音识别（task 双工协议）上存在，不做录音文件转写："
                . '本客户端请把 model 换成 qwen-audio-<版本>-asr-flash-filetrans 或 fun-asr / paraformer-v2，'
                . '边说边出字改用 FunAsrSpeechTranscriber。');
        }
        $node = $this->http->requestJson(
            'POST', $this->options->url, $this->apiKey, $this->options->workspaceId,
            self::buildSubmitBody($request),
            ['X-DashScope-Async' => 'enable'], // 异步任务声明头，缺了就是同步调用
        );
        $taskId = $node['output']['task_id'] ?? null;
        if (!isset($node['output']) || !is_string($taskId) || $taskId === '') {
            throw new DashScopeException(ErrorCode::HTTP_RESPONSE_INVALID,
                '提交转写任务缺少 output.task_id', requestId: $node['request_id'] ?? null);
        }
        return new FileTranscriptionSubmission(
            requestId: (string)($node['request_id'] ?? ''),
            taskId: $taskId,
            taskStatus: $node['output']['task_status'] ?? null,
            raw: $node,
        );
    }

    /** 单次查询任务状态。 */
    public function query(string $taskId): FileTranscriptionResult
    {
        $node = $this->http->requestJson(
            'GET', "{$this->tasksBase}/" . rawurlencode($taskId),
            $this->apiKey, $this->options->workspaceId,
        );
        return FileTranscriptionResult::fromNode($node, $taskId);
    }

    /** 轮询直到任务终态；$onStatus 每次查询回调一次。 */
    public function waitCompletion(
        string $taskId,
        ?callable $onStatus = null,
        ?float $timeout = null,
        ?float $pollInterval = null,
    ): FileTranscriptionResult {
        $deadline = microtime(true) + ($timeout ?? $this->options->completionTimeout);
        $interval = $pollInterval ?? $this->options->pollInterval;
        while (true) {
            $result = $this->query($taskId);
            if ($onStatus !== null) $onStatus($result);
            if ($result->isTerminal()) return $result;
            if (microtime(true) + $interval > $deadline) {
                throw new DashScopeException(ErrorCode::STOP_TIMEOUT,
                    "等待任务终结超时，TaskId={$taskId}", taskId: $taskId);
            }
            usleep((int)($interval * 1e6));
        }
    }

    /**
     * 下载并解析 transcription_url 指向的结果 JSON。
     * 该地址是服务端生成的 OSS 预签名 URL，不带 Authorization（鉴权在 URL 签名里）。
     */
    public function download(string $transcriptionUrl): TranscriptionFile
    {
        $node = $this->http->requestJson('GET', $transcriptionUrl, null, null);
        return new TranscriptionFile(
            fileUrl: (string)($node['file_url'] ?? ''),
            properties: $node['properties'] ?? null,
            transcripts: $node['transcripts'] ?? [],
            raw: $node,
        );
    }

    /** 一站式：提交 → 轮询 → 下载全部成功子任务。 */
    public function transcribe(FileTranscriptionRequest $request, ?callable $onStatus = null): array
    {
        $submission = $this->submit($request);
        $result = $this->waitCompletion($submission->taskId, $onStatus);
        if ($result->taskStatus !== 'SUCCEEDED') {
            throw new DashScopeException(
                ErrorCode::HTTP_SERVER_ERROR,
                "转写任务未成功：{$result->taskStatus} {$result->message}",
                serverErrorCode: $result->code,
                serverErrorMessage: $result->message,
                taskId: $result->taskId,
            );
        }
        $outputs = [];
        $firstError = null;
        foreach ($result->results as $subtask) {
            if ($subtask->isSucceeded() && $subtask->transcriptionUrl !== null) {
                $outputs[] = new FileTranscriptionOutput($subtask, $this->download($subtask->transcriptionUrl));
            } else {
                $firstError ??= new DashScopeException(
                    ErrorCode::HTTP_SERVER_ERROR,
                    "子任务失败: " . ($subtask->message ?? $subtask->code ?? $subtask->subtaskStatus),
                    serverErrorCode: $subtask->code,
                    serverErrorMessage: $subtask->message,
                    taskId: $result->taskId,
                );
            }
        }
        if ($outputs === []) {
            throw $firstError ?? new DashScopeException(
                ErrorCode::HTTP_SERVER_ERROR, '任务成功但没有任何子任务结果。', taskId: $result->taskId);
        }
        return $outputs;
    }

    /** 取消排队中的任务（仅 PENDING 可取消）。 */
    public function cancelTask(string $taskId): void
    {
        $this->http->requestJson(
            'POST', "{$this->tasksBase}/" . rawurlencode($taskId) . '/cancel',
            $this->apiKey, $this->options->workspaceId,
        );
    }

    public static function buildSubmitBody(FileTranscriptionRequest $r): string
    {
        $input = array_filter([
            'file_urls' => $r->fileUrls !== [] ? $r->fileUrls : null,
            'context' => $r->context !== null && $r->context !== [] ? $r->context : null,
        ], static fn($v) => $v !== null);
        // parameters 恒输出：workspace 专属域名下缺失会导致识别阶段失败
        $params = array_filter([
            'channel_id' => $r->channelId ?? [0],
            'vocabulary_id' => $r->vocabularyId,
            'vocabulary' => $r->vocabulary !== null && $r->vocabulary !== [] ? $r->vocabulary : null,
            'language_hints' => $r->languageHints !== null && $r->languageHints !== [] ? $r->languageHints : null,
            'special_word_filter' => $r->specialWordFilter,
            'diarization_enabled' => $r->diarizationEnabled,
            'speaker_count' => $r->speakerCount !== null && $r->speakerCount >= 2 ? $r->speakerCount : null,
            'keep_dialect' => $r->keepDialect,
        ], static fn($v) => $v !== null);
        if ($r->extraParametersJson !== null) {
            $extra = json_decode($r->extraParametersJson, true);
            if (is_array($extra)) $params = array_merge($params, $extra);
        }
        return json_encode(
            ['model' => $r->model, 'input' => $input, 'parameters' => $params],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
