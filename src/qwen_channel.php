<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Qwen Realtime 通道（wss://…/api-ws/v1/realtime?model=…）：OpenAI Realtime 风格事件协议，
 * 同时承载 Live 方言（其终态回执为 session.closed）。
 * 连接后等 session.created，再下发 session.update；收尾三态（等回执 / 发完即断 / 只关连接）
 * 与 C# 版 QwenRealtimeChannel 一致——这些差异全部来自真机实测。
 */

namespace DashScope\Internal;

use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ErrorEventArgs;
use DashScope\Support\ModelRouting;

final class QwenEventFrames
{
    public static function simple(string $type): string
    {
        return json_encode(['event_id' => self::id(), 'type' => $type],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function build(string $type, array $body): string
    {
        return json_encode(['event_id' => self::id(), 'type' => $type] + $body,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 从 response.done 的 response 对象提取可读收尾原因（status_details/error/incomplete_details，
     * 形态不固定，合并成一行供诊断）。
     */
    public static function failureReason(?array $response): ?string
    {
        if ($response === null) return null;
        $parts = [];
        $add = function (string $name, mixed $v) use (&$parts): void {
            if (is_string($v) && $v !== '') $parts[] = "{$name}={$v}";
        };
        $details = $response['status_details'] ?? null;
        $add('status_details', is_string($details) ? $details : null);
        if (is_array($details)) {
            $add('type', $details['type'] ?? null);
            $add('reason', $details['reason'] ?? null);
            $add('message', $details['message'] ?? null);
            $inner = $details['error'] ?? null;
            if (is_array($inner)) {
                $add('error_code', $inner['code'] ?? null);
                $add('error_message', $inner['message'] ?? null);
            }
        }
        $error = $response['error'] ?? null;
        if (is_array($error)) {
            $add('error_code', $error['code'] ?? null);
            $add('error_message', $error['message'] ?? null);
        }
        $add('incomplete_reason', $response['incomplete_details']['reason'] ?? null);
        return $parts === [] ? null : implode('; ', $parts);
    }

    private static function id(): string
    {
        return bin2hex(random_bytes(16));
    }
}

final class QwenRealtimeChannel
{
    /** @var callable|null fn(?string $type, array $root) 全部服务端事件 */
    public $onServerEvent = null;
    /** @var callable|null fn(ErrorEventArgs) */
    public $onFault = null;

    public ?string $sessionId = null;

    private ?WebSocket $ws = null;
    private bool $created = false;
    private bool $sessionFinished = false;
    private bool $closed = false;
    private bool $localClose = false;
    private bool $finishSent = false;
    private bool $faultReported = false;
    private ?DashScopeException $fault = null;

    public function __construct(
        private readonly string $url,
        private readonly string $apiKey,
        private readonly ?string $workspaceId,
        private readonly float $connectTimeout,
    ) {}

    /** 建连、等 session.created，随后下发 session.update（null 表示跳过）。 */
    public function connect(?string $sessionUpdateFrame, float $startTimeout): void
    {
        $ws = new WebSocket();
        $ws->connect($this->url, $this->apiKey, $this->workspaceId, $this->connectTimeout);
        $this->ws = $ws;

        $deadline = WebSocket::now() + $startTimeout;
        while (!$this->created && $this->fault === null) {
            if (WebSocket::now() > $deadline) {
                throw new DashScopeException(
                    ErrorCode::START_TIMEOUT,
                    "等待 session.created 超时（{$startTimeout}s）: {$this->url}",
                );
            }
            $this->pump(0.05);
        }
        if (!$this->created) {
            throw $this->fault;
        }
        if ($sessionUpdateFrame !== null) {
            $ws->sendText($sessionUpdateFrame);
        }
    }

    public function sendRawEvent(string $frame): void
    {
        if ($this->ws === null || $this->ws->isClosed()) {
            throw $this->fault ?? new DashScopeException(
                ErrorCode::STATE_INVALID, '连接未建立或已关闭。', taskId: $this->sessionId);
        }
        $this->ws->sendText($frame);
    }

    /**
     * 按收尾方式结束：CloseOnly 只关连接；FinishWithoutWait 发 session.finish 后直接断；
     * FinishAndWait 发完等终态回执（对话面 session.finished / live 面 session.closed，
     * 服务端以断连代替回执时也按正常结束收敛）。
     */
    public function finish(string $finishFrame, string $mode, float $stopTimeout): void
    {
        if ($this->ws === null || $this->closed) return;

        if ($mode !== ModelRouting::CLOSE_ONLY && !$this->finishSent) {
            $this->finishSent = true;
            try {
                $this->ws->sendText($finishFrame);
            } catch (DashScopeException $e) {
                if (in_array($e->getCode(), [ErrorCode::SOCKET_CLOSED, ErrorCode::NETWORK_ERROR], true)) {
                    return; // 发送即发现已断，等同 finish 生效
                }
                throw $e;
            }
        }
        if ($mode !== ModelRouting::FINISH_WAIT) {
            $this->abort();
            return;
        }
        $deadline = WebSocket::now() + $stopTimeout;
        while (!$this->sessionFinished && !$this->closed) {
            if (WebSocket::now() > $deadline) {
                throw new DashScopeException(
                    ErrorCode::STOP_TIMEOUT,
                    "等待 session.finished 超时（{$stopTimeout}s），SessionId={$this->sessionId}",
                );
            }
            $this->pump(0.05);
        }
        // 已发 session.finish 后服务端用关连接代替回执：closed 即视为正常结束，不透出断连异常
        if ($this->sessionFinished) {
            $this->abort();
        }
    }

    /** 立即断开（不发协议帧）。 */
    public function abort(): void
    {
        $this->localClose = true;
        $this->fault ??= new DashScopeException(ErrorCode::SOCKET_CLOSED, '会话已取消。', taskId: $this->sessionId);
        $this->ws?->close();
        $this->ws = null;
    }

    public function pump(float $timeout = 0.05): void
    {
        if ($this->ws === null) return;
        $frame = $this->ws->readFrame($timeout);
        if ($frame === null) return;
        if ($frame['op'] === -1) {
            $this->handleClosed();
            return;
        }
        $root = json_decode($frame['data'], true);
        if (!is_array($root)) return;
        $type = $root['type'] ?? null;
        switch ($type) {
            case 'session.created':
                $this->sessionId = $root['session']['id'] ?? null;
                $this->created = true;
                break;
            case 'session.finished':
                $this->sessionFinished = true;
                break;
            // live 方言（session.close）以 session.closed 为终态回执，且服务端发完不会立刻关连接：
            // FINISH_WAIT 等到它即主动断开，否则收尾必超时。
            case 'session.closed':
                $this->sessionFinished = true;
                break;
            case 'error':
                // 建连阶段的 error 让 connect 立即失败；会话中的 error 由 onServerEvent 转发上层
                $this->fault ??= new DashScopeException(
                    ErrorCode::SERVER_ERROR,
                    '服务端错误: ' . ($root['error']['message'] ?? 'unknown'),
                    serverErrorCode: $root['error']['code'] ?? null,
                    serverErrorMessage: $root['error']['message'] ?? null,
                    taskId: $this->sessionId,
                );
                if (!$this->created) {
                    // 只有建连阶段把它当致命故障；会话中 error 事件不算断连
                }
                break;
            default:
                break;
        }
        if ($this->onServerEvent !== null) {
            ($this->onServerEvent)($type, $root);
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    private function handleClosed(): void
    {
        $this->closed = true;
        // 本端主动断 / 已发 session.finish 后的断连都是预期行为，不上报故障
        if ($this->localClose || $this->finishSent) {
            $this->sessionFinished = true;
            return;
        }
        $this->fault ??= new DashScopeException(
            ErrorCode::SOCKET_CLOSED, '连接被服务端关闭。', taskId: $this->sessionId);
        $pending = !$this->created || !$this->sessionFinished;
        if ($pending && !$this->faultReported) {
            $this->faultReported = true;
            if ($this->onFault !== null) {
                ($this->onFault)(new ErrorEventArgs(
                    $this->fault->getCode(), null, $this->fault->getMessage(), $this->sessionId, $this->fault,
                ));
            }
        }
    }
}
