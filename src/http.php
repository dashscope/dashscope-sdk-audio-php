<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 百炼网关 HTTPS 封装（stream 实现，零依赖）：转写两面的提交/轮询/取消/SSE。
 * 鉴权与身份头与 C# 版 DashScopeHttp 对齐：HTTP 用大写 Bearer；下载服务端给出的
 * 预签名 URL 时 apiKey 传 null——不发 Authorization，避免把 Key 泄露给存储域。
 */

namespace DashScope\Internal;

use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\Info;

final class Http
{
    public function __construct(private readonly float $timeout) {}

    /**
     * 普通请求：返回解码后的 JSON（数组）。
     * @param array<string,string> $extraHeaders
     */
    public function requestJson(
        string $method,
        string $url,
        ?string $apiKey,
        ?string $workspaceId,
        ?string $jsonBody = null,
        array $extraHeaders = [],
    ): array {
        [$status, $body] = $this->send($method, $url, $apiKey, $workspaceId, $jsonBody, $extraHeaders);
        if ($status >= 400) {
            throw self::fromHttp($status, $body);
        }
        if (trim($body) === '') {
            throw new DashScopeException(ErrorCode::HTTP_RECEIVE_FAILED, "HTTP 响应体为空：{$method} {$url}");
        }
        $node = json_decode($body, true);
        if (!is_array($node)) {
            throw new DashScopeException(
                ErrorCode::HTTP_RESPONSE_INVALID,
                'HTTP 响应不是合法 JSON: ' . substr($body, 0, 256),
            );
        }
        return $node;
    }

    /**
     * SSE 流式请求：逐帧回调 data: 行的 JSON（event:error 时抛异常）。
     * @param callable(array $frame):void $onFrame
     */
    public function requestSse(
        string $url,
        ?string $apiKey,
        ?string $workspaceId,
        string $jsonBody,
        callable $onFrame,
        array $extraHeaders = [],
    ): void {
        [$status, $body] = $this->send('POST', $url, $apiKey, $workspaceId, $jsonBody,
            $extraHeaders + ['Accept' => 'text/event-stream'], streaming: true);
        if ($status >= 400) {
            throw self::fromHttp($status, is_string($body) ? $body : '');
        }
        $resource = $body; // streaming=true 时 send 返回打开的流
        $eventType = null;
        $data = null;
        while (!feof($resource)) {
            $line = fgets($resource, 1 << 16);
            if ($line === false) break;
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($data !== null) {
                    if ($eventType === 'error') {
                        fclose($resource);
                        throw self::fromHttp(200, $data);
                    }
                    $node = json_decode($data, true);
                    if (is_array($node)) $onFrame($node);
                }
                $eventType = null;
                $data = null;
                continue;
            }
            if (str_starts_with($line, 'event:')) {
                $eventType = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data = trim(substr($line, 5));
            }
            // id: 与 :HTTP_STATUS 注释行忽略
        }
        fclose($resource);
    }

    /** @return array{0:int,1:string|resource} */
    private function send(
        string $method,
        string $url,
        ?string $apiKey,
        ?string $workspaceId,
        ?string $jsonBody,
        array $extraHeaders,
        bool $streaming = false,
    ): array {
        $headers = [
            'user-agent: ' . Info::userAgent(),
            Info::SDK_CLIENT_HEADER . ': ' . Info::sdkClient(),
        ];
        if ($apiKey !== null) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        if ($workspaceId !== null && $workspaceId !== '') {
            $headers[] = 'X-DashScope-WorkSpace: ' . $workspaceId;
        }
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        foreach ($extraHeaders as $k => $v) {
            $headers[] = "{$k}: {$v}";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $jsonBody ?? '',
            'timeout' => $this->timeout,
            'ignore_errors' => true, // 4xx/5xx 也要读进 body 里解析 code/message
        ]]);
        if ($streaming) {
            $resource = @fopen($url, 'rb', false, $context);
            if ($resource === false) {
                throw new DashScopeException(ErrorCode::HTTP_SEND_FAILED, "HTTP 请求失败：{$method} {$url}");
            }
            $status = 200;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $status = (int)$m[1];
                    break;
                }
            }
            return [$status, $resource];
        }
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new DashScopeException(ErrorCode::HTTP_SEND_FAILED, "HTTP 请求失败：{$method} {$url}");
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int)$m[1];
            }
        }
        return [$status, $body];
    }

    /** HTTP 层错误 → 异常。401/403 判鉴权失败，其余带服务端 code/message。 */
    public static function fromHttp(int $status, string $body): DashScopeException
    {
        $node = json_decode($body, true);
        $code = is_array($node) ? ($node['code'] ?? null) : null;
        $message = is_array($node) ? ($node['message'] ?? null) : null;
        $requestId = is_array($node) ? ($node['request_id'] ?? null) : null;
        $errCode = $status === 401 || $status === 403 ? ErrorCode::AUTH_FAILED : ErrorCode::HTTP_SERVER_ERROR;
        return new DashScopeException(
            $errCode,
            "HTTP {$status}: " . ($message ?? substr($body, 0, 256)),
            serverErrorCode: $code,
            serverErrorMessage: $message,
            requestId: is_string($requestId) ? $requestId : null,
        );
    }
}
