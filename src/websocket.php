<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 纯 PHP WebSocket 客户端（RFC 6455），零第三方依赖——对齐 C# 版「仅用基础类库」的约束。
 * 阻塞式 + 超时轮询模型：readFrame($timeout) 到时间没帧就返回 null，由上层状态机循环 pump。
 */

namespace DashScope\Internal;

use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\Info;

final class FrameCodec
{
    public const OP_CONT = 0x0;
    public const OP_TEXT = 0x1;
    public const OP_BINARY = 0x2;
    public const OP_CLOSE = 0x8;
    public const OP_PING = 0x9;
    public const OP_PONG = 0xA;

    /** 客户端→服务端：一律带掩码。 */
    public static function encode(int $opcode, string $payload): string
    {
        $head = chr(0x80 | $opcode);
        $n = strlen($payload);
        if ($n < 126) {
            $head .= chr(0x80 | $n);
        } elseif ($n < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $n);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $n);
        }
        $key = random_bytes(4);
        return $head . $key . ($n > 0 ? $payload ^ substr(str_repeat($key, intdiv($n, 4) + 1), 0, $n) : '');
    }

    /**
     * 从缓冲区里取一帧（服务端帧不掩码；容错处理带掩码的帧）。
     * @return array{op:int,fin:bool,data:string}|null 数据不完整返回 null
     */
    public static function tryDecode(string &$buffer): ?array
    {
        $len = strlen($buffer);
        if ($len < 2) return null;
        $b0 = ord($buffer[0]);
        $b1 = ord($buffer[1]);
        $fin = ($b0 & 0x80) !== 0;
        $op = $b0 & 0x0F;
        $masked = ($b1 & 0x80) !== 0;
        $n = $b1 & 0x7F;
        $off = 2;
        if ($n === 126) {
            if ($len < $off + 2) return null;
            $n = unpack('n', substr($buffer, $off, 2))[1];
            $off += 2;
        } elseif ($n === 127) {
            if ($len < $off + 8) return null;
            $n = unpack('J', substr($buffer, $off, 8))[1];
            $off += 8;
        }
        $key = '';
        if ($masked) {
            if ($len < $off + 4) return null;
            $key = substr($buffer, $off, 4);
            $off += 4;
        }
        if ($len < $off + $n) return null;
        $payload = substr($buffer, $off, $n);
        if ($masked && $n > 0) {
            $payload ^= substr(str_repeat($key, intdiv($n, 4) + 1), 0, $n);
        }
        $buffer = substr($buffer, $off + $n);
        return ['op' => $op, 'fin' => $fin, 'data' => $payload];
    }
}

final class WebSocket
{
    private const OP_EOF = -1;

    /** @var resource|null */
    private $sock = null;
    private string $rbuf = '';
    private bool $closed = false;
    /** 分片消息累积 */
    private int $fragOp = -1;
    private string $fragBuf = '';

    public static function now(): float
    {
        return microtime(true);
    }

    /** 建立 TCP/TLS 连接并完成 WebSocket 升级握手。鉴权头与 C# 版逐字段一致。 */
    public function connect(string $url, string $apiKey, ?string $workspaceId, float $timeoutSec): void
    {
        $parts = parse_url($url);
        $secure = ($parts['scheme'] ?? '') === 'wss';
        if (!$secure && ($parts['scheme'] ?? '') !== 'ws') {
            throw new DashScopeException(ErrorCode::CONFIG_INVALID, "url 必须是 ws:// 或 wss://：{$url}");
        }
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $ctx = stream_context_create([
            'ssl' => [
                'SNI_enabled' => true,
                'peer_name' => $host,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $sock = @stream_socket_client(
            ($secure ? 'ssl://' : 'tcp://') . "{$host}:{$port}",
            $errno, $errstr, $timeoutSec, STREAM_CLIENT_CONNECT, $ctx,
        );
        if ($sock === false) {
            throw new DashScopeException(
                ErrorCode::CONNECTION_TIMEOUT,
                "WebSocket 连接失败（{$timeoutSec}s 内未建成）: {$errstr}",
            );
        }
        stream_set_timeout($sock, max(1, (int)ceil($timeoutSec)));
        $this->sock = $sock;

        $key = base64_encode(random_bytes(16));
        $headers = [
            "GET {$path} HTTP/1.1",
            "Host: {$host}",
            'Upgrade: websocket',
            'Connection: Upgrade',
            "Sec-WebSocket-Key: {$key}",
            'Sec-WebSocket-Version: 13',
            // 与 C++/C# 一致：bearer 全小写，百炼网关按原样校验
            'Authorization: bearer ' . $apiKey,
            'user-agent: ' . Info::userAgent(),
            Info::SDK_CLIENT_HEADER . ': ' . Info::sdkClient(),
        ];
        if ($workspaceId !== null && $workspaceId !== '') {
            $headers[] = 'X-DashScope-WorkSpace: ' . $workspaceId;
        }
        $this->writeAll(implode("\r\n", $headers) . "\r\n\r\n");

        // 读握手响应头（直到空行），整体受 timeoutSec 约束
        $deadline = self::now() + $timeoutSec;
        $resp = '';
        while (!str_contains($resp, "\r\n\r\n")) {
            if (self::now() > $deadline) {
                throw new DashScopeException(ErrorCode::CONNECTION_TIMEOUT, 'WebSocket 握手响应超时');
            }
            $chunk = fgets($this->sock, 4096);
            if ($chunk === false) {
                throw new DashScopeException(ErrorCode::NETWORK_ERROR, 'WebSocket 握手被中断: ' . substr($resp, 0, 120));
            }
            $resp .= $chunk;
        }
        $statusLine = strtok($resp, "\r\n") ?: '';
        if (!preg_match('#HTTP/1\.[01] (\d{3})#', $statusLine, $m)) {
            throw new DashScopeException(ErrorCode::NETWORK_ERROR, "WebSocket 握手响应无法解析: {$statusLine}");
        }
        $status = (int)$m[1];
        if ($status !== 101) {
            $code = $status === 401 || $status === 403 ? ErrorCode::AUTH_FAILED : ErrorCode::NETWORK_ERROR;
            throw new DashScopeException($code, "WebSocket 握手失败: HTTP {$status}");
        }
        // 握手响应体之后不应有残留字节；真有机房会带，这里把多读的字节留在缓冲
        $extra = substr($resp, strpos($resp, "\r\n\r\n") + 4);
        if ($extra !== '') {
            $this->rbuf = $extra;
        }
    }

    public function sendText(string $text): void
    {
        $this->writeAll(FrameCodec::encode(FrameCodec::OP_TEXT, $text));
    }

    public function sendBinary(string $bytes): void
    {
        $this->writeAll(FrameCodec::encode(FrameCodec::OP_BINARY, $bytes));
    }

    /**
     * 取一条完整消息（文本/二进制，自动续接分片、自动回 pong）。
     * @return array{op:int,data:string}|null 超时无数据返回 null；连接结束返回 ['op'=>-1]
     */
    public function readFrame(float $timeout): ?array
    {
        if ($this->sock === null || $this->closed) {
            return ['op' => self::OP_EOF, 'data' => ''];
        }
        $deadline = self::now() + $timeout;
        while (true) {
            while (($frame = FrameCodec::tryDecode($this->rbuf)) !== null) {
                switch ($frame['op']) {
                    case FrameCodec::OP_PING:
                        $this->writeAll(FrameCodec::encode(FrameCodec::OP_PONG, $frame['data']));
                        continue 2;
                    case FrameCodec::OP_PONG:
                        continue 2;
                    case FrameCodec::OP_CLOSE:
                        $this->closed = true;
                        return ['op' => self::OP_EOF, 'data' => ''];
                    case FrameCodec::OP_CONT:
                        $this->fragBuf .= $frame['data'];
                        if ($frame['fin']) {
                            $out = ['op' => $this->fragOp, 'data' => $this->fragBuf];
                            $this->fragOp = -1;
                            $this->fragBuf = '';
                            return $out;
                        }
                        continue 2;
                    default: // TEXT / BINARY
                        if ($frame['fin']) {
                            return ['op' => $frame['op'], 'data' => $frame['data']];
                        }
                        $this->fragOp = $frame['op'];
                        $this->fragBuf = $frame['data'];
                        continue 2;
                }
            }
            $left = $deadline - self::now();
            if ($left <= 0) return null;

            $read = [$this->sock];
            $write = $except = null;
            $sec = (int)$left;
            $usec = (int)(fmod($left, 1.0) * 1e6);
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready === false) {
                // 流被信号打断等：按超时处理，下一次读操作再暴露真实错误
                return null;
            }
            if ($ready === 0) return null;

            $chunk = @fread($this->sock, 65536);
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                if (!empty($meta['timed_out'])) continue; // 底层流超时标记，重选
                $this->closed = true;
                return ['op' => self::OP_EOF, 'data' => ''];
            }
            $this->rbuf .= $chunk;
        }
    }

    public function isClosed(): bool
    {
        return $this->closed || $this->sock === null;
    }

    /** 尽力发 close 帧后断掉；不抛异常。 */
    public function close(): void
    {
        if ($this->sock === null) return;
        if (!$this->closed) {
            try {
                $this->writeAll(FrameCodec::encode(FrameCodec::OP_CLOSE, pack('n', 1000)));
            } catch (\Throwable) {
                // 断开过程中的异常一律忽略
            }
        }
        $this->closed = true;
        @fclose($this->sock);
        $this->sock = null;
    }

    private function writeAll(string $bytes): void
    {
        if ($this->sock === null || $this->closed) {
            throw new DashScopeException(ErrorCode::SOCKET_CLOSED, '连接已不可用，本帧未能发出');
        }
        $n = strlen($bytes);
        $written = 0;
        while ($written < $n) {
            $w = @fwrite($this->sock, substr($bytes, $written));
            if ($w === false || $w === 0) {
                $this->closed = true;
                throw new DashScopeException(ErrorCode::SOCKET_CLOSED, "连接已不可用，本帧未能发出（已写 {$written}/{$n}）");
            }
            $written += $w;
        }
    }
}
