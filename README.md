# DashScope Speech SDK for PHP

[![License](https://img.shields.io/badge/license-Apache%202.0-blue.svg)](LICENSE)

English | [中文](README_zh.md)

PHP implementation of the speech capabilities of Alibaba Cloud Model Studio
(DashScope). Architecture and artifacts are aligned with the official C# /
Ruby SDKs: **zero third-party dependencies** (pure `stream_socket_client` /
`file_get_contents`, only `ext-json` + `ext-openssl` required), synchronous
blocking + callback model, the same 240xxx error-code contract and
model-family routing rules, and the same set of on-device verified facts.

## Capabilities

| Capability | Class | Transport |
| --- | --- | --- |
| Real-time speech recognition | `DashScope\Speech\FunAsrSpeechTranscriber` | WebSocket full-duplex, task protocol |
| Streaming text-to-speech | `DashScope\Speech\CosyVoiceSpeechSynthesizer` | WebSocket full-duplex, task protocol |
| Sambert TTS | `DashScope\Speech\SambertSpeechSynthesizer` | WebSocket, task protocol (one-shot dialect) |
| File transcription (async) | `DashScope\Transcription\FunAsrFileTranscriber` | HTTPS submit + polling |
| File transcription (flash) | `DashScope\Transcription\FunAsrFlashFileTranscriber` | HTTPS single call (optional SSE) |
| Real-time voice conversation | `DashScope\Qwen\QwenRealtimeConversation` | WebSocket, session events |
| Full-duplex voice session (Live) | `DashScope\Qwen\QwenLiveConversation` | WebSocket, Live event dialect |
| Real-time translation | `DashScope\Qwen\QwenLiveTranslator` | WebSocket, session events |

The authoritative model availability list and defaults come straight from the
CLI: `php bin/dashscope models` (★ = default, ✗ = known unavailable).

## Requirements & installation

PHP ≥ 8.1 with `ext-json` and `ext-openssl`. No Composer packages are
required by the SDK itself.

```bash
composer require dashscope/dashscope-sdk-audio-php
```

If the package is not yet indexed on Packagist, declare the repository in your
`composer.json` first:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/dashscope/dashscope-sdk-audio-php" }
]
```

Without Composer, simply require the in-repo autoloader:

```php
require '/path/to/dashscope-php/autoload.php';
```

API key: `export DASHSCOPE_API_KEY=sk-...` (create one in the
[Model Studio console](https://bailian.console.aliyun.com/)), or set the
`apiKey` property on any Options object.

## Quick start

```php
use DashScope\Speech\SambertSpeechSynthesizer;
use DashScope\Speech\SambertSynthesizerOptions;

// Sambert one-shot synthesis (voice = model name, no voice param; Beijing region only)
$o = new SambertSynthesizerOptions();
$o->model = 'sambert-zhichu-v1';
$o->format = 'wav';
$o->sampleRate = 48000;
file_put_contents('out.wav', (new SambertSpeechSynthesizer($o))->synthesize('白日依山尽，黄河入海流。'));
```

```php
use DashScope\Speech\CosyVoiceSpeechSynthesizer;
use DashScope\Speech\CosyVoiceSynthesizerOptions;

// Streaming TTS: feed a player chunk by chunk (voice must match the model generation)
$o = new CosyVoiceSynthesizerOptions();
$o->model = 'qwen-audio-3.1-tts-flash';
$o->voice = 'longanfengyue_v3.1';
(new CosyVoiceSpeechSynthesizer($o))->streamAudio(
    ['今天天气不错。', '适合出门走走。'],
    fn (string $chunk) => $player->feed($chunk)
);
```

```php
use DashScope\Speech\FunAsrSpeechTranscriber;

// Real-time recognition
$asr = new FunAsrSpeechTranscriber();
$asr->onSentenceEnd = function ($s) { echo "[final] {$s->text}\n"; };
$sentences = $asr->transcribePcmFile('speech_16k.pcm');
```

```php
use DashScope\Transcription\FunAsrFileTranscriber;
use DashScope\Transcription\FileTranscriptionRequest;

// File transcription (async two-phase)
$req = new FileTranscriptionRequest();
$req->model = 'fun-asr';
$req->fileUrls = ['https://example.com/a.wav'];
$outputs = (new FunAsrFileTranscriber())->transcribe($req);
```

Long-lived session capabilities (conversation / translation / Live) are driven
by callbacks plus an event pump (`pump` / `pumpUntil`). See `bin/dashscope`
for complete runnable examples.

## Sample CLI

```bash
export DASHSCOPE_API_KEY=sk-xxx
php bin/dashscope sambert --text "白日依山尽。" --sample-rate 48000 --output s.wav
php bin/dashscope tts     --text "今天天气不错。" --output t.pcm --sample-rate 16000 --format pcm
php bin/dashscope asr     --audio t.pcm
php bin/dashscope flash   --audio t.pcm --format pcm --sample-rate 16000
php bin/dashscope filetrans --model fun-asr --file-url https://example.com/a.wav
php bin/dashscope chat    --audio ask16k.pcm --output r.pcm      # auto voice + 1.6s trailing silence
php bin/dashscope live    --audio ask16k.pcm --output r24k.pcm   # full-duplex session, billed per session second
php bin/dashscope translate --audio ask16k.pcm --source zh --target en
php bin/dashscope models  [--face asr|tts|sambert|filetrans|flash|chat|live|translate] [--names-only]
```

## Behavior aligned with the C# / Ruby SDKs

- Error codes 240001–240093 share the same semantics;
  `DashScope\Support\DashScopeException` carries
  `serverErrorCode / serverErrorMessage / taskId / requestId`.
- **Sambert one-shot dialect**: `streaming="out"`, the full text rides in the
  run-task `payload.input.text`, no continue/finish, voice = model name.
  Passing `sambert-*` to the `tts` command is intercepted locally with
  guidance.
- **Three finish modes for Realtime**: `qwen-audio-*-realtime` closes right
  after `session.finish`; omni models only close the connection; others wait
  for `session.finished`. Chosen automatically by model name, overridable.
- **Live dialect** (`qwen-audio-3.1-live`, `QwenLiveConversation`): same
  `/api-ws/v1/realtime` endpoint, completely different event vocabulary —
  `session.input_audio.append` upstream, `session.close` → `session.closed`
  to finish; `session.update` must carry the front model
  (4.0-preview+duplex or 3.1-flash+server_vad) and `delegation` (`none` stays
  silent); voice follows the front model; billed per session second (min 3s).
  Model names are mutually exclusive with the conversation surface, enforced
  locally in both directions.
- **Split billing for synthesis**: `qwen-audio-*-tts-*` bills by tokens
  (task-finished usage carries `input_tokens/output_tokens/total_tokens`);
  `cosyvoice-*` and Sambert bill by characters. Exposed via `usage` /
  `usageText()` after the task finishes.
- **Conversation requires trailing silence ≥ silence_duration_ms after the last
  audio frame** (the CLI adds 1.6s), otherwise the turn never ends.
- **Downloading transcription results sends no Authorization and no
  Content-Type on GET**: OSS presigned v1 covers Content-Type in the signature,
  so the extra header yields `SignatureDoesNotMatch`.
- **HTTP uses `Bearer`, the WS handshake uses `bearer`**: the gateway treats
  the two case variants differently; both are set verbatim.

## Testing

```bash
php tests/run.php   # offline self-check: payloads / naming rules / frame codec / local guards (no network, no key)
```

## Repository layout

```
autoload.php               zero-Composer PSR-4-style autoloader
src/support.php            error codes / exception / auth / model routing
src/websocket.php          RFC6455 pure-PHP client (handshake, masking, fragments, ping/pong)
src/task_protocol.php      run-task / continue-task / finish-task state machine (duplex & out dialects)
src/qwen_channel.php       OpenAI Realtime-style event channel (three finish modes)
src/http.php               Model Studio gateway HTTPS + SSE (stream implementation)
src/asr.php  src/tts.php  src/sambert.php
src/qwen_conversation.php  src/qwen_live.php  src/qwen_translator.php
src/filetrans.php  src/flash.php
bin/dashscope              sample CLI (8 capabilities + on-device verified model list)
tests/run.php              offline self-check
```

## License

Apache License 2.0 — see [LICENSE](LICENSE) and [NOTICE](NOTICE).
