<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 百炼推理通道（wss://…/api-ws/v1/inference）的 run-task / continue-task / finish-task
 * 任务协议封装。移植自 C# 版 TaskProtocolConnection，状态与判错语义一致：
 *  - streaming 方言：duplex（CosyVoice/Fun-ASR 边送边处理）与 out（Sambert 一次性交文本）；
 *  - 本端主动断连不得伪装成「服务端关闭」；故障每个连接只上报一次。
 */

namespace DashScope\Internal;

use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ErrorEventArgs;

final class TaskProtocolConnection
{
    /** @var callable|null fn(?array $payload) 收到 result-generated */
    public $onResultGenerated = null;
    /** @var callable|null fn(string $bytes) 收到二进制音频帧 */
    public $onBinary = null;
    /** @var callable|null fn(ErrorEventArgs) 任务失败或意外断连 */
    public $onFault = null;

    public readonly string $taskId;

    private ?WebSocket $ws = null;
    private bool $started = false;
    private bool $finished = false;
    private bool $finishSent = false;
    private bool $localClose = false;
    private bool $faultReported = false;
    private ?array $finishedPayload = null;
    private ?DashScopeException $fault = null;

    public function __construct(
        private readonly string $url,
        private readonly string $apiKey,
        private readonly ?string $workspaceId,
        private readonly float $connectTimeout,
    ) {
        $this->taskId = bin2hex(random_bytes(16)); // 32 位无连字符 UUID，与 C# 版一致
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    /** 建连并发送 run-task，等待 task-started。 */
    public function start(array $payload, float $startTimeout, string $streaming = 'duplex'): void
    {
        $ws = new WebSocket();
        $ws->connect($this->url, $this->apiKey, $this->workspaceId, $this->connectTimeout);
        $this->ws = $ws;

        $frame = json_encode([
            'header' => ['action' => 'run-task', 'task_id' => $this->taskId, 'streaming' => $streaming],
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ws->sendText($frame);

        $this->waitUntil(fn() => $this->started || $this->fault !== null, $startTimeout,
            ErrorCode::START_TIMEOUT, "等待 task-started 超时（{$startTimeout}s），TaskId={$this->taskId}");
        if (!$this->started) {
            throw $this->fault; // 保留 task-failed 的服务端原文
        }
    }

    public function sendText(string $frame): void
    {
        $this->requireOpen()->sendText($frame);
    }

    public function sendBinary(string $bytes): void
    {
        $this->requireOpen()->sendBinary($bytes);
    }

    /** 发送 finish-task 并等待 task-finished；重复调用直接复用同一次结果。 */
    public function finish(?string $inputDirective, float $stopTimeout): ?array
    {
        if (!$this->finishSent) {
            $this->finishSent = true;
            $payloadIn = $inputDirective === null ? new \stdClass() : ['directive' => $inputDirective];
            $frame = json_encode([
                'header' => ['action' => 'finish-task', 'task_id' => $this->taskId, 'streaming' => 'duplex'],
                'payload' => ['input' => $payloadIn],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->requireOpen()->sendText($frame);
        }
        return $this->awaitFinished($stopTimeout);
    }

    /** 什么都不发，只等 task-finished（Sambert 单发方言：收尾由服务端驱动）。 */
    public function waitFinished(float $stopTimeout): ?array
    {
        return $this->awaitFinished($stopTimeout);
    }

    /** 直接断开：不发协议帧。挂起中的等待会以「任务已取消」结束。幂等。 */
    public function cancel(): void
    {
        $this->localClose = true;
        if (!$this->started || !$this->finished) {
            $this->fault ??= new DashScopeException(ErrorCode::SOCKET_CLOSED, '任务已取消。', taskId: $this->taskId);
        }
        $this->ws?->close();
        $this->ws = null;
    }

    public function dispose(): void
    {
        $this->localClose = true;
        $this->ws?->close();
        $this->ws = null;
    }

    /** 读一帧并分发；没有数据就返回。所有等待循环都靠它驱动。 */
    public function pump(float $timeout = 0.05): void
    {
        if ($this->ws === null) return;
        $frame = $this->ws->readFrame($timeout);
        if ($frame === null) return;
        if ($frame['op'] === -1) {
            $this->handleClosed();
            return;
        }
        if ($frame['op'] === 2) { // 二进制音频
            if ($this->onBinary !== null) ($this->onBinary)($frame['data']);
            return;
        }
        $node = json_decode($frame['data'], true);
        if (!is_array($node)) return;
        $event = $node['header']['event'] ?? null;
        $payload = $node['payload'] ?? null;
        switch ($event) {
            case 'task-started':
                $this->started = true;
                break;
            case 'result-generated':
                if ($this->started && $this->onResultGenerated !== null) {
                    ($this->onResultGenerated)($payload);
                }
                break;
            case 'task-finished':
                $this->finished = true;
                $this->finishedPayload = $payload;
                break;
            case 'task-failed':
                $serverCode = $node['header']['error_code'] ?? null;
                $serverMsg = $node['header']['error_message'] ?? null;
                $this->fault ??= new DashScopeException(
                    ErrorCode::SERVER_ERROR,
                    '服务端任务失败: ' . ($serverMsg ?? '未知错误'),
                    serverErrorCode: $serverCode,
                    serverErrorMessage: $serverMsg,
                    taskId: $this->taskId,
                );
                $this->started = false; // 阻断后续发送语义
                $this->reportFault($this->fault, $serverCode, $serverMsg);
                break;
            default:
                break;
        }
    }

    private function awaitFinished(float $stopTimeout): ?array
    {
        $this->waitUntil(fn() => $this->finished || $this->fault !== null, $stopTimeout,
            ErrorCode::STOP_TIMEOUT, "等待 task-finished 超时（{$stopTimeout}s），TaskId={$this->taskId}");
        if (!$this->finished) {
            throw $this->fault;
        }
        return $this->finishedPayload;
    }

    private function waitUntil(callable $pred, float $timeout, int $code, string $message): void
    {
        $deadline = WebSocket::now() + $timeout;
        while (!$pred()) {
            if (WebSocket::now() > $deadline) {
                if ($this->fault !== null) throw $this->fault; // 已有真实原因就透出它
                throw new DashScopeException($code, $message, taskId: $this->taskId);
            }
            $this->pump(0.05);
        }
    }

    private function handleClosed(): void
    {
        if ($this->localClose) return; // 本端主动关，不算故障（C# 同款坑位注释）
        if ($this->finished) return;
        $this->fault ??= new DashScopeException(
            ErrorCode::SOCKET_CLOSED,
            "连接被服务端关闭，TaskId={$this->taskId}",
            taskId: $this->taskId,
        );
        $this->reportFault($this->fault, null, null);
    }

    private function reportFault(DashScopeException $ex, ?string $serverCode, ?string $serverMsg): void
    {
        if ($this->faultReported) return;
        $this->faultReported = true;
        if ($this->onFault !== null) {
            ($this->onFault)(new ErrorEventArgs(
                $ex->getCode(), $serverCode, $serverMsg ?? $ex->getMessage(), $this->taskId, $ex,
            ));
        }
    }

    private function requireOpen(): WebSocket
    {
        if ($this->ws === null || $this->ws->isClosed()) {
            throw $this->fault ?? new DashScopeException(
                ErrorCode::STATE_INVALID, "连接未建立或已关闭，TaskId={$this->taskId}", taskId: $this->taskId);
        }
        return $this->ws;
    }
}
