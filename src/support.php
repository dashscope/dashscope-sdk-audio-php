<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 基础支撑：错误码、异常、SDK 标识、鉴权解析、模型族路由。
 * 语义与 C# 版（src/DashScope/Errors.cs、ModelRouting.cs）逐条对齐，
 * 240xxx 错误码段与 C++ NUI SDK 一致。
 */

namespace DashScope\Support;

final class ErrorCode
{
    public const SUCCESS = 0;
    public const CONFIG_INVALID = 240001;        // 配置无效
    public const ILLEGAL_PARAM = 240002;         // 参数非法
    public const STATE_INVALID = 240014;         // 当前状态不允许该调用
    public const UPDATE_AUDIO_ERROR = 240051;    // 音频推送过快
    public const NETWORK_ERROR = 240062;         // 网络错误
    public const SOCKET_CLOSED = 240069;         // Socket 被关闭
    public const AUTH_FAILED = 240070;           // 鉴权失败
    public const HTTP_SEND_FAILED = 240072;      // HTTP 发送失败
    public const HTTP_RECEIVE_FAILED = 240073;   // HTTP 响应体为空
    public const HTTP_RESPONSE_INVALID = 240074; // HTTP 响应非法
    public const HTTP_SERVER_ERROR = 240075;     // 服务端返回错误
    public const SERVER_ERROR = 240080;          // 百炼 task-failed / error 事件
    public const CONNECTION_TIMEOUT = 240091;    // 连接超时
    public const START_TIMEOUT = 240092;         // 等待 task-started / session.created 超时
    public const STOP_TIMEOUT = 240093;          // 等待 task-finished / session.finished 超时
}

/** DashScope SDK 统一异常。 */
class DashScopeException extends \RuntimeException
{
    /** @param string|null $serverErrorCode 服务端字符串错误码（如 InvalidParameter） */
    public function __construct(
        int $code,
        string $message,
        public readonly ?string $serverErrorCode = null,
        public readonly ?string $serverErrorMessage = null,
        public readonly ?string $taskId = null,
        public readonly ?string $requestId = null,
        ?\Throwable $previous = null,
    ) {
        // code 复用 \Exception 自带的只读语义入口 getCode()，不能重复声明属性
        parent::__construct(
            $serverErrorCode === null ? $message : "{$message} (server_error_code={$serverErrorCode})",
            $code,
            $previous,
        );
    }

    public function __toString(): string
    {
        return sprintf(
            '[DashScopeException Code=%d ServerCode=%s TaskId=%s] %s',
            $this->code,
            $this->serverErrorCode ?? '-',
            $this->taskId ?? $this->requestId ?? '-',
            $this->getMessage(),
        );
    }
}

/** 错误回调参数（onFailed 回调收到的对象）。 */
final class ErrorEventArgs
{
    public function __construct(
        public readonly int $code,
        public readonly ?string $serverErrorCode = null,
        public readonly ?string $serverErrorMessage = null,
        public readonly ?string $taskId = null,
        public readonly ?\Throwable $innerException = null,
    ) {}
}

/** SDK 版本与客户端标识（对应 C# 的 DashScopeInfo）。 */
final class Info
{
    public const VERSION = '1.2.0';

    public const SDK_CLIENT_HEADER = 'x-dashscope-sdk-client';

    /** 与其他语言 SDK 同形：<语言>-sdk/<版本>/<模态>，本 SDK 只做音频。 */
    public static function sdkClient(): string
    {
        return 'php-sdk/' . self::VERSION . '/audio';
    }

    public static function userAgent(): string
    {
        $platform = match (PHP_OS_FAMILY) {
            'Darwin' => 'macos',
            'Windows' => 'windows',
            'Linux' => 'linux',
            default => 'unknown',
        };
        $arch = php_uname('m') ?: 'unknown';
        return sprintf(
            'dashscope/nui-php;version/%s;platform/%s;framework/php%s;arch/%s',
            self::VERSION, $platform, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $arch,
        );
    }
}

/** API Key 解析与地址校验（对应 C# 的 DashScopeAuth）。 */
final class Auth
{
    public const ENV_API_KEY = 'DASHSCOPE_API_KEY';

    public static function resolveApiKey(?string $apiKey): string
    {
        $key = ($apiKey === null || trim($apiKey) === '')
            ? (getenv(self::ENV_API_KEY) ?: '')
            : $apiKey;
        if (trim((string)$key) === '') {
            throw new DashScopeException(
                ErrorCode::ILLEGAL_PARAM,
                '未提供 API Key：请设置 options["apiKey"]，或配置环境变量 ' . self::ENV_API_KEY . '。'
            );
        }
        return trim((string)$key);
    }

    /** 本 SDK 只实现百炼（DashScope）协议；老 NLS 网关地址一律拒绝。 */
    public static function ensureDashScopeUrl(string $url): void
    {
        $lower = strtolower($url);
        if (!str_contains($lower, 'dashscope') && !str_contains($lower, 'maas')) {
            throw new DashScopeException(
                ErrorCode::CONFIG_INVALID,
                '本 SDK 仅支持百炼(DashScope)协议，不支持老 NLS 网关。'
                . 'url 需为 dashscope.aliyuncs.com 或 {WorkspaceId}.{region}.maas.aliyuncs.com 形式。'
            );
        }
    }
}

/**
 * 百炼模型名族判定与协议差异集中处（与 C# ModelRouting 同一套命名规则）。
 * 基名 + 可选日期后缀（仅数字与短横线）精确匹配；qwen-audio 的版本段为数字与点。
 */
final class ModelRouting
{
    public const FINISH_WAIT = 'finish_and_wait';            // 发 session.finish 并等回执
    public const FINISH_WITHOUT_WAIT = 'finish_without_wait'; // 发 session.finish 后直接断
    public const CLOSE_ONLY = 'close_only';                   // 只关连接（omni 系会拒绝 session.finish）

    public static function matchWithDate(string $model, string $basis): bool
    {
        if ($model === $basis) return true;
        if (strlen($model) <= strlen($basis) + 1) return false;
        if (!str_starts_with($model, $basis)) return false;
        if ($model[strlen($basis)] !== '-') return false;
        for ($i = strlen($basis) + 1, $n = strlen($model); $i < $n; $i++) {
            $c = $model[$i];
            if ($c !== '-' && ($c < '0' || $c > '9')) return false;
        }
        return true;
    }

    /** qwen-audio-<版本>-<suffix>[-日期]；版本段为数字与点且以数字结尾。 */
    public static function matchQwenAudio(string $model, string $suffix): bool
    {
        $basis = self::tryQwenAudioBasis($model);
        return $basis !== null && self::matchWithDate($model, $basis . '-' . $suffix);
    }

    /** qwen-audio 系列 + 作品变体（如 -realtime-plus）。 */
    public static function matchQwenAudioVariant(string $model, string $suffix): bool
    {
        if (self::matchQwenAudio($model, $suffix)) return true;
        $basis = self::tryQwenAudioBasis($model);
        if ($basis === null) return false;
        $head = $basis . '-' . $suffix;
        if (strlen($model) <= strlen($head) + 1) return false;
        if (!str_starts_with($model, $head . '-')) return false;
        for ($i = strlen($head) + 1, $n = strlen($model); $i < $n; $i++) {
            $c = $model[$i];
            $ok = ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9') || $c === '-';
            if (!$ok) return false;
        }
        return true;
    }

    public static function isFunAsrRealtimeModel(string $model): bool
    {
        return self::matchWithDate($model, 'fun-asr-realtime');
    }

    /** task 双工协议的实时听写模型：fun-asr-realtime* / qwen-audio-*-asr-flash-streaming / -message。 */
    public static function isRealtimeTranscriptionModel(string $model): bool
    {
        return self::isFunAsrRealtimeModel($model)
            || self::matchQwenAudio($model, 'asr-flash-streaming')
            || self::matchQwenAudio($model, 'asr-flash-message');
    }

    /** 异步两段式文件转写模型（命名规则，不等于服务端有货）。 */
    public static function isAsyncFileTransModel(string $model): bool
    {
        return self::matchQwenAudio($model, 'asr-flash-filetrans')
            || self::matchWithDate($model, 'fun-asr')
            || self::matchWithDate($model, 'fun-asr-mtl');
    }

    /** Flash 单次同步文件转写模型。 */
    public static function isFlashFileTransModel(string $model): bool
    {
        return self::matchQwenAudio($model, 'asr-flash')
            || self::matchWithDate($model, 'fun-asr-flash');
    }

    public static function isCosyVoiceModel(string $model): bool
    {
        return str_starts_with($model, 'cosyvoice-');
    }

    public static function isQwenAudioTtsModel(string $model): bool
    {
        return self::matchQwenAudioVariant($model, 'tts');
    }

    /**
     * Sambert：同一条百炼通道，但 streaming=out 单发协议——文本必须在 run-task 的
     * payload.input.text 一次交完，无 continue/finish，无 voice 参数（发音人=模型名）。
     * 按 CosyVoice 的 duplex 方言硬调会得到 InvalidParameter: Request text is invalid!
     */
    public static function isSambertModel(string $model): bool
    {
        return str_starts_with($model, 'sambert-') && str_ends_with($model, '-v1');
    }

    public static function isQwenAudioRealtimeModel(string $model): bool
    {
        return self::matchQwenAudioVariant($model, 'realtime');
    }

    /** qwen-audio-*-live 全双工会话线（第三套事件方言，见 QwenLiveConversation）。 */
    public static function isQwenAudioLiveModel(string $model): bool
    {
        return self::matchQwenAudioVariant($model, 'live');
    }

    public static function isQwenOmniRealtimeModel(string $model): bool
    {
        if (!str_starts_with($model, 'qwen')) return false;
        if (!str_contains($model, '-omni-')) return false;
        return self::hasStage($model, 'realtime') || self::hasStage($model, 'latest');
    }

    public static function isQwenAsrRealtimeModel(string $model): bool
    {
        return self::matchWithDate($model, 'qwen3-asr-flash-realtime')
            || (str_starts_with($model, 'qwen') && str_contains($model, '-asr-') && self::hasStage($model, 'realtime'));
    }

    public static function isQwenLiveTranslateRealtimeModel(string $model): bool
    {
        return self::matchWithDate($model, 'qwen3-livetranslate-flash-realtime')
            || self::matchWithDate($model, 'qwen3.5-livetranslate-flash-realtime')
            || (str_starts_with($model, 'qwen') && str_contains($model, '-livetranslate-') && self::hasStage($model, 'realtime'));
    }

    /** 按模型名推断 Realtime 会话收尾方式（实测各族服务端行为不同）。 */
    public static function getRealtimeFinishMode(string $model): string
    {
        if (self::isQwenAudioRealtimeModel($model)) return self::FINISH_WITHOUT_WAIT;
        if (self::isQwenOmniRealtimeModel($model)) return self::CLOSE_ONLY;
        return self::FINISH_WAIT;
    }

    private static function tryQwenAudioBasis(string $model): ?string
    {
        $prefix = 'qwen-audio-';
        if (!str_starts_with($model, $prefix)) return null;
        $i = strlen($prefix);
        $lastWasDigit = false;
        $n = strlen($model);
        while ($i < $n) {
            $c = $model[$i];
            if ($c >= '0' && $c <= '9') {
                $lastWasDigit = true;
                $i++;
            } elseif ($c === '.' && $lastWasDigit && $i + 1 < $n && $model[$i + 1] >= '0' && $model[$i + 1] <= '9') {
                $lastWasDigit = false;
                $i++;
            } else {
                break;
            }
        }
        if ($i === strlen($prefix) || !$lastWasDigit) return null;
        if ($i >= $n || $model[$i] !== '-') return null;
        return substr($model, 0, $i);
    }

    private static function hasStage(string $model, string $stage): bool
    {
        $head = '-' . $stage;
        $k = strpos($model, $head);
        while ($k !== false) {
            $end = $k + strlen($head);
            if ($end === strlen($model) || $model[$end] === '-') return true;
            $k = strpos($model, $head, $end);
        }
        return false;
    }
}
