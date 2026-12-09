# 百炼（DashScope）语音 SDK · PHP 接入说明

**文档版本 1.2.0** ｜ 发布日期 2026-12-02

本文档面向在 PHP 服务端集成百炼语音能力的开发者。运行时要求：PHP ≥ 8.1，扩展 `json`、`openssl`；
零第三方依赖。能力与 C# 版一一对应，真机验证清单用 `php bin/dashscope models` 现取。

## 配置 API Key

```bash
export DASHSCOPE_API_KEY=sk-xxxxxxxx
```

未显式传 `apiKey` 时 SDK 读取环境变量。生产环境建议由服务端签发临时凭证后再下发，不要硬编码长期 Key。

## 访问地址

| 协议 | 地址 | 用途 |
| --- | --- | --- |
| `wss://dashscope.aliyuncs.com/api-ws/v1/inference` | 任务协议 | 实时识别 / 两路合成 |
| `wss://dashscope.aliyuncs.com/api-ws/v1/realtime?model=…` | 会话事件协议 | 实时对话 / 实时翻译 / Live 全双工 |
| `https://dashscope.aliyuncs.com/api/v1/services/audio/asr/transcription` | 异步两段式 | 录音文件转写（提交+轮询） |
| `https://dashscope.aliyuncs.com/api/v1/services/aigc/multimodal-generation/generation` | 单次同步/SSE | 录音文件转写（Flash） |

**重要** 华北2（北京）地域建议使用业务空间专属域名（`{WorkspaceId}.cn-beijing.maas.aliyuncs.com`），
替换各 Options 的 `url` 即可；Sambert 仅支持北京地域。

## 功能使用

### 实时语音识别

```php
$o = new DashScope\Speech\FunAsrTranscriberOptions();
$o->model = 'qwen-audio-3.1-asr-flash-streaming';
$asr = new DashScope\Speech\FunAsrSpeechTranscriber($o);
$asr->onSentenceEnd = fn($s) => print("[定稿] {$s->text}\n");
$sentences = $asr->transcribePcmFile('speech_16k.pcm');   // 16k 单声道 16bit，20ms/帧节奏
```

### 流式语音合成

```php
$o = new DashScope\Speech\CosyVoiceSynthesizerOptions();
$o->model = 'qwen-audio-3.1-tts-flash';
$o->voice = 'longanfengyue_v3.1';      // 音色与模型必须同代际
$pcm = (new DashScope\Speech\CosyVoiceSpeechSynthesizer($o))
    ->synthesize(['今天天气不错。', '适合出门走走。']);
```

**计费口径（qwen-audio-*-tts-* 按 token 计费）** `qwen-audio-*-tts-*` 按 **token** 计费：task-finished 回执的 usage
含 `input_tokens / output_tokens / total_tokens`（附带 `characters`）；`cosyvoice-*` 与 Sambert 按字符计费，
回执只有 `characters`。合成完成后从 `$tts->usage`（数组原文）与 `$tts->usageText()`（如「字符 26，token 14+32=46」）读取。

### Sambert 语音合成

```php
$o = new DashScope\Speech\SambertSynthesizerOptions();
$o->model = 'sambert-zhichu-v1';       // 发音人 = 模型名，无 voice 参数
$o->format = 'wav';
$o->sampleRate = 48000;
$wav = (new DashScope\Speech\SambertSpeechSynthesizer($o))->synthesize('白日依山尽，黄河入海流。');
```

**说明** Sambert 为单发协议：文本在 run-task 中一次性上行，一段文本一个任务，再合成请新建实例。
把 `sambert-*` 交给 `CosyVoiceSpeechSynthesizer` 会被服务端拒绝
（`InvalidParameter: Request text is invalid!`）。

**计费** Sambert 按字符计费：收尾后 `$tts->usage['characters']` / `usageText()`（如「字符 13」）。

### 录音文件转写（异步两段式）

```php
$req = new DashScope\Transcription\FileTranscriptionRequest();
$req->model = 'fun-asr';
$req->fileUrls = ['https://example.com/a.wav'];
foreach ((new DashScope\Transcription\FunAsrFileTranscriber())->transcribe($req) as $out) {
    echo $out->file->text();
}
```

### 录音文件转写（Flash）

```php
$req = new DashScope\Transcription\FlashTranscriptionRequest();
$req->audio = 'local.pcm';             // 本地文件自动转 Data URI；裸 PCM 必须给 sampleRate
$req->format = 'pcm';
$req->sampleRate = 16000;
echo (new DashScope\Transcription\FunAsrFlashFileTranscriber())->transcribe($req)->text;
```

### 实时语音对话 / 实时翻译

见 `bin/dashscope` 的 `chat` / `translate` 分支：`connect()` → 按 20ms 帧推流并在推送间隙
`pump()` 收事件；**对话面送完音频要补 ≥1 秒静音**让服务端 VAD 判尾（实测不补整轮悬着），
以 `onResponseCompleted`（`response.done`）判本轮结束再 `finish()`。翻译面 `finish()` 会把
最后一段冲出来，无需补静音。对话面示例：

```php
$chat = new DashScope\Qwen\QwenRealtimeConversation(
    (function () { $o = new DashScope\Qwen\QwenRealtimeConversationOptions();
        $o->model = 'qwen-audio-3.1-realtime-plus'; $o->voice = 'longanfengyue_v3.1'; return $o; })());
$done = false;
$chat->onAssistantTextDelta = fn($d, $item) => print($d);
$chat->onResponseCompleted = function ($s) use (&$done) { $done = true; };
$chat->connect();
$audio = file_get_contents('ask16k.pcm');
foreach (str_split($audio, 640) as $frame) { $chat->appendAudio($frame); $chat->pump(0.02); }
for ($i = 0; $i < 8; $i++) { $chat->appendAudio(str_repeat("\0", 6400)); $chat->pump(0.2); } // 补静音判尾
$chat->pumpUntil(45, fn() => $done);
$chat->finish();
```

翻译面同型：`QwenLiveTranslator` 送完音频直接 `finish()`（会冲出最后一段，无需补静音）。

### 全双工语音会话（Live）

```php
$o = new DashScope\Qwen\QwenLiveConversationOptions();   // qwen-audio-3.1-live 专用方言
$o->frontModel = 'qwen-audio-4.0-realtime-preview';
$o->voice = 'yunshu';
$o->delegation = 'client';     // none 模型不开口；responses 需 responsesModel
$live = new DashScope\Qwen\QwenLiveConversation($o);
$live->onAssistantTextDelta = fn($t, $s, $e) => print($t);
$buf = '';
$live->onAssistantAudioChunk = function ($pcm, $s, $e) use (&$buf) { $buf .= $pcm; };
$live->connect();
$audio = file_get_contents('ask16k.pcm');
foreach (str_split($audio, 1280) as $frame) { $live->appendAudio($frame); $live->pump(0.04); }
for ($i = 0; $i < 25; $i++) { $live->appendAudio(str_repeat("\0", 1280)); $live->pump(0.04); } // 尾部补 ~1s 静音帮助判尾
$t0 = microtime(true);
while (microtime(true) - $t0 < 30) $live->pump(0.1);   // duplex 回复流式返回，等字幕/音频收完再收尾
$live->finish();                                       // session.close → session.closed（最终计费秒数）
echo "计费 {$live->usage->seconds}s（按会话秒，最少 3s）\n";
```

## 错误处理

所有失败统一抛 `DashScope\Support\DashScopeException`：

| Code | 含义 | Code | 含义 |
| --- | --- | --- | --- |
| 240001 | 配置无效 | 240073 | HTTP 响应体为空 |
| 240002 | 参数非法 | 240074 | HTTP 响应非法 |
| 240014 | 状态不允许该调用 | 240075 | 服务端返回错误（HTTP 面） |
| 240062 | 网络错误 | 240080 | 百炼服务端错误（task-failed / error 事件） |
| 240069 | Socket 被关闭 | 240091 | 连接超时 |
| 240070 | 鉴权失败 | 240092 | 等待 task-started / session.created 超时 |
| 240072 | HTTP 发送失败 | 240093 | 等待 task-finished / session.finished 超时 |

服务端字符串错误码（`InvalidParameter` 等）在 `serverErrorCode` / `serverErrorMessage`；
排障请携带 `taskId` / `sessionId`。

## 使用限制

- 上行音频：单声道 16 bit PCM，16 kHz（电话场景 8 kHz 并用带 `8k` 的模型，声明值必须与真实音频一致——
  服务端不校验，不符会静默吞字）。
- 实时对话/翻译收尾按模型族自动分流，可用 `finishMode` 覆盖；请在**本轮应答结束后**再收尾。
- `qwen-audio-3.1-tts-next`（Audiogen）服务端不稳定且必须带 `text_prompt`（经 `extraParametersJson`），
  详见 C# 版文档同节说明。
- 本 SDK 不含本地编解码、唤醒/VAD/AEC 等端侧能力；只实现百炼（DashScope）协议。

## 版本与兼容性

- 1.2.0：新增 **Qwen-Audio-Live 全双工语音会话**（`qwen-audio-3.1-live`，`DashScope\Qwen\QwenLiveConversation`）：
  第三套事件方言（`session.input_audio.append` / `session.close`），前台模型 + 任务委派（client/responses），
  按会话秒计费。已验证闭环：TTS 问句 → Live 语音回答 → ASR 复核一致。
- 1.1.1：合成计费口径修正——qwen-audio-*-tts-* 按 token 计费，SDK 透出 task-finished 的 usage
  （`usage` / `usageText()`；C# 对应 `Usage` 属性与 `SynthesisUsage`）。
- 1.1.0：首个 PHP 版本，能力面对齐 C# 版 1.1.0（7 项能力，含 Sambert 单发方言）。
- 包 id：composer `dashscope/dashscope-sdk-audio-php`；命名空间 `DashScope\`。
