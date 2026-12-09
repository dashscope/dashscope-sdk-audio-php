# DashScope 语音 SDK · PHP 版

[![License](https://img.shields.io/badge/license-Apache%202.0-blue.svg)](LICENSE)

[English](README.md) | 中文

阿里云百炼（DashScope）语音能力的 PHP 实现。架构与产物对齐官方 C# 版：
**零第三方依赖**（纯 `stream_socket_client` / `file_get_contents`，仅需 `ext-json` + `ext-openssl`），
同步阻塞 + 回调模型，同一套 240xxx 错误码与模型族路由规则。

## 能力矩阵

| 能力 | 类 | 通信方式 | 说明 |
| --- | --- | --- | --- |
| 实时语音识别 | `DashScope\Speech\FunAsrSpeechTranscriber` | WebSocket 全双工·任务协议 | run-task / continue-task / finish-task |
| 流式语音合成 | `DashScope\Speech\CosyVoiceSpeechSynthesizer` | WebSocket 全双工·任务协议 | 文本分片上行，二进制音频下行 |
| Sambert 语音合成 | `DashScope\Speech\SambertSpeechSynthesizer` | WebSocket·任务协议（单发式） | `streaming=out`，文本一次交完；仅华北2（北京） |
| 录音文件转写（异步） | `DashScope\Transcription\FunAsrFileTranscriber` | HTTPS 提交 + 轮询 | 支持说话人分离 |
| 录音文件转写（Flash） | `DashScope\Transcription\FunAsrFlashFileTranscriber` | HTTPS 单次调用（可 SSE） | 本地文件自动转 Data URI |
| 实时语音对话 | `DashScope\Qwen\QwenRealtimeConversation` | WebSocket·会话事件协议 | OpenAI Realtime 风格；函数调用 |
| 全双工语音会话（Live） | `DashScope\Qwen\QwenLiveConversation` | WebSocket·Live 事件方言 | 任务委派（client/responses）；按会话秒计费 |
| 实时翻译 | `DashScope\Qwen\QwenLiveTranslator` | WebSocket·会话事件协议 | 支持译文语音与视频帧上行 |

模型族的可用集、默认值与真机结论以 `bin/dashscope models` 现取为准（★=默认，✗=已知不可用别去试）。

## 安装

SDK 托管于 GitHub：[dashscope/dashscope-sdk-audio-php](https://github.com/dashscope/dashscope-sdk-audio-php)。

```bash
# composer（推荐）
composer require dashscope/dashscope-sdk-audio-php
```

若包尚未收录 Packagist，可在项目 `composer.json` 中声明 VCS 仓库后同上安装：

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/dashscope/dashscope-sdk-audio-php" }
]
```

```php
// 或不用 composer：直接 require 仓库里的 autoload.php
require '/path/to/dashscope-php/autoload.php';
```

要求 PHP ≥ 8.1。API Key 走 `DASHSCOPE_API_KEY` 环境变量或各 Options 的 `apiKey` 字段。

## 快速上手

```php
use DashScope\Speech\SambertSpeechSynthesizer;
use DashScope\Speech\SambertSynthesizerOptions;

$o = new SambertSynthesizerOptions();
$o->model = 'sambert-zhichu-v1';   // 发音人 = 模型名，无 voice 参数
$o->format = 'wav';
$o->sampleRate = 48000;
file_put_contents('out.wav', (new SambertSpeechSynthesizer($o))->synthesize('白日依山尽，黄河入海流。'));
```

```php
use DashScope\Speech\CosyVoiceSpeechSynthesizer;
use DashScope\Speech\CosyVoiceSynthesizerOptions;

$o = new CosyVoiceSynthesizerOptions();
$o->model = 'qwen-audio-3.1-tts-flash';
$o->voice = 'longanfengyue_v3.1';          // 音色必须与模型同代际
$bytes = (new CosyVoiceSpeechSynthesizer($o))->synthesize(['今天天气不错。', '适合出门走走。']);
```

识别、对话、会话（Live）、翻译等长连接能力用回调 + 事件泵（`pump`/`pumpUntil`），示例见 `bin/dashscope` 源码。

## 示例 CLI

```bash
export DASHSCOPE_API_KEY=sk-xxx
php bin/dashscope sambert --text "白日依山尽。" --sample-rate 48000 --output s.wav
php bin/dashscope tts     --text "今天天气不错。" --output t.pcm --sample-rate 16000 --format pcm
php bin/dashscope asr     --audio t.pcm
php bin/dashscope flash   --audio t.pcm --format pcm --sample-rate 16000
php bin/dashscope filetrans --model fun-asr --file-url https://example.com/a.wav
php bin/dashscope chat    --audio ask16k.pcm --output r.pcm      # 尾部自动补 1.6s 静音判尾
php bin/dashscope live    --audio ask16k.pcm --output r24k.pcm    # 全双工会话，按会话秒计费
php bin/dashscope translate --audio ask16k.pcm --source zh --target en
php bin/dashscope models  [--face asr|tts|sambert|filetrans|flash|chat|live|translate] [--names-only]
```

## 与 C# 版的行为对齐要点

- **错误码**：240001–240093 与 C#/C++ NUI 同段语义；`DashScope\Support\DashScopeException` 携带
  `serverErrorCode / serverErrorMessage / taskId / requestId`。
- **Sambert 单发方言**：`header.streaming="out"`、文本在 run-task 的 `payload.input.text` 一次交完，
  无 continue/finish，发音人=模型名；拿 CosyVoice duplex 方言调它会得到
  `InvalidParameter: Request text is invalid!`（`tts` 命令已在本地拦截并指路）。
- **Realtime 收尾三态**：`qwen-audio-*-realtime` 发 `session.finish` 即断；omni 系只关连接
  （发 finish 会被判 Invalid value）；其余等 `session.finished`。按模型名自动判定，可覆盖。
- **Live 第三方言**（`qwen-audio-3.1-live`，`QwenLiveConversation`）：同为 `/api-ws/v1/realtime` 端点但事件词汇
  完全不同——`session.input_audio.append` 上行、`session.close`→`session.closed` 收尾；`session.update` 必带前台模型
  （4.0-preview+duplex 或 3.1-flash+server_vad）与 `delegation`（none 实测模型不开口）；音色跟前台模型走；
  按会话秒计费（最少 3s）。与对话面名字互斥，SDK 本地双向拦截；通道把 `session.closed` 也视为终态回执
  （live 方言服务端发完不立刻关连接，等到即主动断开）。
- **合成计费分口径**：`qwen-audio-*-tts-*` 按 token 计费（task-finished 的 usage 含
  `input_tokens/output_tokens/total_tokens`，`characters` 只是附带计数），`cosyvoice-*` 与 Sambert
  按字符计费。SDK 收尾后经 `usage` / `usageText()` 透出（`CosyVoiceSpeechSynthesizer::formatUsage()` 为纯函数）。
- **对话面送完音频必须补 ≥ silence_duration_ms 的静音**（CLI 补 1.6s）：VAD 靠静音判尾，
  不补则整轮悬着——这是 C# 侧实测结论，PHP 不再重蹈。
- **下载 transcription_url 不带 Authorization、GET 不带 Content-Type**：OSS 预签名把 Content-Type
  计入签名串，多带这一个头就是 `SignatureDoesNotMatch`；鉴权在 URL 签名里。
- **HTTP 用 `Bearer`、WS 握手用 `bearer`**：网关大小写语义不同，逐字对齐 C# 实现。

## 测试

```bash
php tests/run.php   # 离线自检：payload 组包 / 命名规则 / 帧编解码 / 本地拦截（不联网、不需要 Key）
```

## 目录结构

```
src/support.php        错误码 / 异常 / 鉴权 / 模型族路由
src/websocket.php      RFC6455 纯 PHP 客户端（握手、掩码、分片、ping/pong）
src/task_protocol.php  run-task / continue-task / finish-task 状态机（duplex 与 out 两种方言）
src/qwen_channel.php   OpenAI Realtime 风格事件通道（收尾三态）
src/http.php           百炼网关 HTTPS + SSE（stream 实现）
src/asr.php  src/tts.php  src/sambert.php
src/qwen_conversation.php  src/qwen_live.php  src/qwen_translator.php
src/filetrans.php  src/flash.php
bin/dashscope          示例 CLI（8 能力 + models 真机验证清单）
tests/run.php          离线自检
```
