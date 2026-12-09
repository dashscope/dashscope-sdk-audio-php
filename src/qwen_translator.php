<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * Qwen 实时翻译（OpenAI Realtime 风格事件协议）。
 * 对应 C# 版 DashScope.Qwen.QwenLiveTranslator：恒为服务端 VAD 流水线，
 * 上行 16k/8k PCM（base64 内嵌），下行原文转写、译文增量与译文语音。
 */

namespace DashScope\Qwen;

use DashScope\Internal\QwenEventFrames;
use DashScope\Internal\QwenRealtimeChannel;
use DashScope\Internal\WebSocket;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ErrorCode;
use DashScope\Support\ErrorEventArgs;
use DashScope\Support\ModelRouting;

final class QwenLiveTranslateOptions
{
    public ?string $apiKey = null;
    public string $url = 'wss://dashscope.aliyuncs.com/api-ws/v1/realtime';
    public ?string $workspaceId = null;
    public string $model = 'qwen3.5-livetranslate-flash-realtime';
    public array $modalities = ['text', 'audio'];
    /** qwen3.8 必须显式给音色（默认 Chelsie 被拒；Serena/Ethan/Dylan/Ryan/longanqian 已验证）。 */
    public ?string $voice = null;
    public ?bool $enableVoiceClone = null;
    public string $voiceCloneFrequency = 'once';
    public int $sampleRate = 16000;
    public string $inputAudioFormat = 'pcm';
    public ?string $outputAudioFormat = null;
    /** 内部识别模型；与 sourceLanguage 都为 null 时关闭源语音转写。 */
    public ?string $transcriptionModel = 'qwen3-asr-flash-realtime';
    public ?string $sourceLanguage = null;
    public string $targetLanguage = 'en';
    public ?bool $skipSameLanguageText = null;
    public ?bool $skipSameLanguageAudio = null;
    /** 翻译热词（源词 → 译词）。 */
    public ?array $corpusPhrases = null;
    public ?float $vadThreshold = 0.5;
    public int $vadSilenceMs = 1000;
    public ?bool $enableDebugInfo = null;
    public ?string $finishMode = null;
    public float $connectTimeout = 10.0;
    public float $startTimeout = 10.0;
    public float $stopTimeout = 10.0;
}

final class QwenLiveTranslator
{
    public QwenLiveTranslateOptions $options;
    /** @var callable|null fn(?string $sessionId) */ public $onSessionReady = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onSourceTranscriptUpdated = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onSourceTranscriptCompleted = null;
    /** @var callable|null fn(string $delta, ?string $itemId) */ public $onTranslationTextDelta = null;
    /** @var callable|null fn(string $text, ?string $itemId) */ public $onTranslationCompleted = null;
    /** @var callable|null fn(string $pcmBytes) 译文语音（24k 单声道 16bit PCM） */ public $onTranslatedAudioChunk = null;
    /** @var callable|null */ public $onAudioCompleted = null;
    /** @var callable|null fn(?string $type, array $root) */ public $onRawEvent = null;
    /** @var callable|null fn(ErrorEventArgs) */ public $onError = null;

    private QwenRealtimeChannel $channel;
    private int $state = 0;

    public function __construct(?QwenLiveTranslateOptions $options = null)
    {
        $this->options = $options ?? new QwenLiveTranslateOptions();
        Auth::ensureDashScopeUrl($this->options->url);
        $this->channel = new QwenRealtimeChannel(
            QwenRealtimeConversation::buildUrl($this->options->url, $this->options->model),
            Auth::resolveApiKey($this->options->apiKey),
            $this->options->workspaceId,
            $this->options->connectTimeout,
        );
        $this->channel->onServerEvent = fn(?string $type, array $root) => $this->handleServerEvent($type, $root);
        $this->channel->onFault = function ($args): void {
            if ($this->onError) ($this->onError)($args);
        };
    }

    /** 会话 ID（onSessionReady 后可取，未建立时为 null）。 */
    public function sessionId(): ?string
    {
        return $this->channel->sessionId;
    }

    public function connect(): void
    {
        if ($this->state !== 0) {
            throw new DashScopeException(ErrorCode::STATE_INVALID, '会话已建立或已释放。');
        }
        $this->channel->connect(self::buildSessionUpdate($this->options), $this->options->startTimeout);
        $this->state = 1;
        if ($this->onSessionReady) ($this->onSessionReady)($this->channel->sessionId);
    }

    public function appendAudio(string $pcm): void
    {
        $this->channel->sendRawEvent(
            QwenEventFrames::build('input_audio_buffer.append', ['audio' => base64_encode($pcm)]));
    }

    /** 上行一帧图像（视频翻译）。 */
    public function appendImage(string $imageBase64): void
    {
        $this->channel->sendRawEvent(
            QwenEventFrames::build('input_image_buffer.append', ['image' => $imageBase64]));
    }

    public function sendRawEvent(string $frameJson): void
    {
        $this->channel->sendRawEvent($frameJson);
    }

    public function pump(float $timeout = 0.05): void
    {
        $this->channel->pump($timeout);
    }

    public function pumpUntil(callable $pred, float $timeout): void
    {
        $deadline = WebSocket::now() + $timeout;
        while (!$pred()) {
            if (WebSocket::now() > $deadline) return;
            $this->channel->pump(0.05);
        }
    }

    /**
     * 收尾：发 session.finish 并等 session.finished（翻译面服务端认这个回执）。
     * 实测无需在音频尾补静音——finish 会把最后一段冲出来。
     */
    public function finish(): void
    {
        if ($this->state === 2) return;
        $mode = $this->options->finishMode
            ?? ModelRouting::getRealtimeFinishMode($this->options->model);
        $this->channel->finish(QwenEventFrames::simple('session.finish'), $mode, $this->options->stopTimeout);
        $this->state = 2;
    }

    public function abort(): void
    {
        $this->channel->abort();
        $this->state = 2;
    }

    public function __destruct()
    {
        $this->channel->abort();
    }

    private function handleServerEvent(?string $type, array $root): void
    {
        switch ($type) {
            case 'conversation.item.input_audio_transcription.delta':
            case 'conversation.item.input_audio_transcription.text':
                $text = $root['text'] ?? '';
                if ($text === '' || $text === null) $text = $root['stash'] ?? '';
                if ($this->onSourceTranscriptUpdated) ($this->onSourceTranscriptUpdated)((string)$text, $root['item_id'] ?? null);
                return;
            case 'conversation.item.input_audio_transcription.completed':
                if ($this->onSourceTranscriptCompleted) ($this->onSourceTranscriptCompleted)((string)($root['transcript'] ?? ''), $root['item_id'] ?? null);
                return;
            case 'response.audio_transcript.delta':
            case 'response.text.delta':
                if ($this->onTranslationTextDelta) ($this->onTranslationTextDelta)((string)($root['delta'] ?? ''), $root['item_id'] ?? null);
                return;
            case 'response.audio_transcript.done':
            case 'response.text.done':
                if ($this->onTranslationCompleted) {
                    ($this->onTranslationCompleted)(
                        (string)($root['transcript'] ?? $root['text'] ?? ''),
                        $root['item_id'] ?? null,
                    );
                }
                return;
            case 'response.audio.delta':
                $b64 = $root['delta'] ?? null;
                if (is_string($b64) && $b64 !== '' && $this->onTranslatedAudioChunk) {
                    ($this->onTranslatedAudioChunk)(base64_decode($b64));
                }
                return;
            case 'response.audio.done':
                if ($this->onAudioCompleted) ($this->onAudioCompleted)();
                return;
            case 'error':
                if ($this->onError) {
                    ($this->onError)(new ErrorEventArgs(
                        ErrorCode::SERVER_ERROR,
                        $root['error']['code'] ?? null,
                        $root['error']['message'] ?? null,
                        $this->channel->sessionId,
                    ));
                }
                return;
            default:
                if ($this->onRawEvent) ($this->onRawEvent)($type, $root);
        }
    }

    public static function buildSessionUpdate(QwenLiveTranslateOptions $o): string
    {
        $session = array_filter([
            'modalities' => $o->modalities,
            'voice' => $o->voice,
            'sample_rate' => $o->sampleRate,
            'input_audio_format' => $o->inputAudioFormat,
            'output_audio_format' => $o->outputAudioFormat,
            'enable_debug_info' => $o->enableDebugInfo,
        ], static fn($v) => $v !== null);
        if ($o->enableVoiceClone !== null) {
            $session['enable_voice_clone'] = $o->enableVoiceClone;
            if ($o->enableVoiceClone === true) {
                $session['voice_clone_options'] = ['frequency' => $o->voiceCloneFrequency];
            }
        }
        if ($o->transcriptionModel !== null || $o->sourceLanguage !== null) {
            $session['input_audio_transcription'] = array_filter([
                'model' => $o->transcriptionModel,
                'language' => $o->sourceLanguage,
            ], static fn($v) => $v !== null);
        }
        // 翻译场景恒为 server_vad（无 push-to-talk 分支）
        $session['turn_detection'] = array_filter([
            'type' => 'server_vad',
            'threshold' => $o->vadThreshold,
            'silence_duration_ms' => $o->vadSilenceMs,
        ], static fn($v) => $v !== null);
        $translation = array_filter(['language' => $o->targetLanguage], static fn($v) => $v !== null);
        $skip = array_filter([
            'skip_text' => $o->skipSameLanguageText,
            'skip_audio' => $o->skipSameLanguageAudio,
        ], static fn($v) => $v !== null);
        if ($skip !== []) {
            $translation['same_language_skip_options'] = $skip;
        }
        if ($o->corpusPhrases !== null && $o->corpusPhrases !== []) {
            $translation['corpus'] = ['phrases' => (object)$o->corpusPhrases];
        }
        $session['translation'] = $translation;
        return QwenEventFrames::build('session.update', ['session' => $session]);
    }
}
