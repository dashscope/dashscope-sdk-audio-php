<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 离线单元自检：payload 组包、命名规则、收尾三态、帧编解码、本地拦截。
 * 不联网、不需要 Key —— 与 C# 仓库的 tests/ 同一职责：先把「报文写错」挡在真机之前。
 */

require __DIR__ . '/../autoload.php';

use DashScope\Internal\FrameCodec;
use DashScope\Qwen\QwenLiveConversation;
use DashScope\Qwen\QwenLiveConversationOptions;
use DashScope\Qwen\QwenLiveTranslateOptions;
use DashScope\Qwen\QwenLiveTranslator;
use DashScope\Qwen\QwenRealtimeConversation;
use DashScope\Qwen\QwenRealtimeConversationOptions;
use DashScope\Speech\CosyVoiceSpeechSynthesizer;
use DashScope\Speech\CosyVoiceSynthesizerOptions;
use DashScope\Speech\FunAsrSpeechTranscriber;
use DashScope\Speech\FunAsrTranscriberOptions;
use DashScope\Speech\SambertSpeechSynthesizer;
use DashScope\Speech\SambertSynthesizerOptions;
use DashScope\Support\Auth;
use DashScope\Support\DashScopeException;
use DashScope\Support\ModelRouting;
use DashScope\Transcription\FileTranscriberOptions;
use DashScope\Transcription\FileTranscriptionRequest;
use DashScope\Transcription\FlashFileTranscriberOptions;
use DashScope\Transcription\FlashTranscriptionRequest;
use DashScope\Transcription\FunAsrFileTranscriber;
use DashScope\Transcription\FunAsrFlashFileTranscriber;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$name}\n";
    } else {
        $fail++;
        echo "  ✗ {$name}\n";
    }
}

function throws(string $name, callable $fn, ?int $code = null): void
{
    try {
        $fn();
        ok($name, false);
    } catch (DashScopeException $e) {
        ok($name, $code === null || $e->getCode() === $code);
    }
}

echo "== FrameCodec ==\n";
$frame = FrameCodec::encode(FrameCodec::OP_TEXT, '白日依山尽');
$buf = $frame;
$decoded = FrameCodec::tryDecode($buf);
ok('文本帧 encode→decode 往返一致', $decoded !== null && $decoded['data'] === '白日依山尽' && $decoded['op'] === 1 && $buf === '');
$big = random_bytes(70000);
$buf2 = FrameCodec::encode(FrameCodec::OP_BINARY, $big);
$d2 = FrameCodec::tryDecode($buf2);
ok('64 位长度帧往返一致', $d2 !== null && $d2['data'] === $big);
// 服务端帧不带掩码：手工拼一帧 126 扩展长度
$payload = str_repeat('x', 300);
$raw = chr(0x81) . chr(126) . pack('n', strlen($payload)) . $payload;
$buf3 = $raw;
$d3 = FrameCodec::tryDecode($buf3);
ok('未掩码服务端帧可解', $d3 !== null && $d3['data'] === $payload);
$buf4 = substr($raw, 0, 10);
ok('数据不完整返回 null 且不动缓冲', FrameCodec::tryDecode($buf4) === null && $buf4 === substr($raw, 0, 10));

echo "== 模型命名规则 ==\n";
ok('fun-asr-realtime 是实时族', ModelRouting::isRealtimeTranscriptionModel('fun-asr-realtime'));
ok('fun-asr-realtime-2026-02-28 快照同族', ModelRouting::isRealtimeTranscriptionModel('fun-asr-realtime-2026-02-28'));
ok('fun-asr 是异步文件族', ModelRouting::isAsyncFileTransModel('fun-asr'));
ok('fun-asr-flash 是 Flash 族', ModelRouting::isFlashFileTransModel('fun-asr-flash-2026-06-15'));
ok('fun-asr 不算 Flash 族（互为前缀不能 substring）', !ModelRouting::isFlashFileTransModel('fun-asr'));
ok('qwen-audio-3.1-asr-flash 是 Flash', ModelRouting::isFlashFileTransModel('qwen-audio-3.1-asr-flash'));
ok('qwen-audio-3.1-asr-flash-streaming 是实时而非 Flash', ModelRouting::isRealtimeTranscriptionModel('qwen-audio-3.1-asr-flash-streaming'));
ok('cosyvoice 合成族', ModelRouting::isCosyVoiceModel('cosyvoice-v3-flash'));
ok('qwen-audio tts 变体族', ModelRouting::isQwenAudioTtsModel('qwen-audio-3.1-tts-plus'));
ok('sambert 判定：-v1 结尾', ModelRouting::isSambertModel('sambert-zhimiao-emo-v1') && !ModelRouting::isSambertModel('sambert-zhichu-v2'));
ok('omni realtime 判定', ModelRouting::isQwenOmniRealtimeModel('qwen3.5-omni-plus-realtime')
    && !ModelRouting::isQwenOmniRealtimeModel('qwen-audio-3.1-realtime-plus'));
ok('收尾三态：qwen-audio→发完即断 / omni→只关 / livetranslate→等回执',
    ModelRouting::getRealtimeFinishMode('qwen-audio-3.1-realtime-plus') === ModelRouting::FINISH_WITHOUT_WAIT
    && ModelRouting::getRealtimeFinishMode('qwen3.8-omni-flash-realtime') === ModelRouting::CLOSE_ONLY
    && ModelRouting::getRealtimeFinishMode('qwen3.5-livetranslate-flash-realtime') === ModelRouting::FINISH_WAIT);

echo "== 鉴权与地址护栏 ==\n";
throws('拒绝老 NLS 网关地址', fn() => Auth::ensureDashScopeUrl('wss://nls-gateway.cn-shanghai.aliyuncs.com/ws/v1'), 240001);
ok('maas 专属域名放行', (function () { try { Auth::ensureDashScopeUrl('wss://x.cn-beijing.maas.aliyuncs.com/api-ws/v1/inference'); return true; } catch (Throwable) { return false; } })());
putenv('DASHSCOPE_API_KEY');
throws('缺 Key 报 240002', fn() => Auth::resolveApiKey(null), 240002);
putenv('DASHSCOPE_API_KEY=sk-env-test');
ok('环境变量兜底取到 Key', Auth::resolveApiKey(null) === 'sk-env-test');

echo "== ASR run-task payload ==\n";
$p = FunAsrSpeechTranscriber::buildRunTaskPayload((function () {
    $o = new FunAsrTranscriberOptions();
    $o->model = 'fun-asr-flash-8k-realtime';
    $o->sampleRate = 8000;
    $o->maxSentenceSilence = 800;
    $o->speechNoiseThreshold = -2.0; // ≤ -2 不下发
    $o->vocabulary = ['百炼' => 5];
    return $o;
})());
$json = json_encode($p, JSON_UNESCAPED_UNICODE);
ok('task_group/task/function 固定值', $p['task_group'] === 'audio' && $p['task'] === 'asr' && $p['function'] === 'recognition');
ok('空 input 序列化为 {}', str_contains($json, '"input":{}'));
ok('参数落位', $p['parameters']['sample_rate'] === 8000 && $p['parameters']['max_sentence_silence'] === 800);
ok('speech_noise_threshold ≤ -2 被过滤', !isset($p['parameters']['speech_noise_threshold']));
ok('即时热词落位', ($p['parameters']['vocabulary']['百炼'] ?? null) === 5);

echo "== CosyVoice run-task payload ==\n";
$cp = CosyVoiceSpeechSynthesizer::buildRunTaskPayload((function () {
    $o = new CosyVoiceSynthesizerOptions();
    $o->model = 'cosyvoice-v2';
    $o->voice = 'longxiaochun_v2';
    $o->bitRate = 32;
    $o->seed = 7;
    return $o;
})());
ok('文本不在 run-task 里（duplex 方言）', $cp['input'] instanceof stdClass || $cp['input'] === [] || (array)$cp['input'] === []);
ok('音色与格式下发', $cp['parameters']['voice'] === 'longxiaochun_v2' && $cp['parameters']['format'] === 'pcm');
ok('bit_rate/seed 落位', $cp['parameters']['bit_rate'] === 32 && $cp['parameters']['seed'] === 7);
ok('未开启的 aigc 字段不下发', !isset($cp['parameters']['aigc_propagator']));

echo "== Sambert run-task payload（单发方言的核心差异）==\n";
$sp = SambertSpeechSynthesizer::buildRunTaskPayload((function () {
    $o = new SambertSynthesizerOptions();
    $o->model = 'sambert-zhichu-v1';
    $o->format = 'mp3';
    $o->sampleRate = 48000;
    $o->wordTimestampEnabled = true;
    return $o;
})(), '床前明月光');
$sjson = json_encode($sp, JSON_UNESCAPED_UNICODE);
ok('input.text 一次性携带全文本', ($sp['input']['text'] ?? null) === '床前明月光');
ok('报文里没有 voice', !str_contains($sjson, '"voice"'));
ok('text_type 固定 PlainText', $sp['parameters']['text_type'] === 'PlainText');
ok('时间戳开关默认 false 显式下发', $sp['parameters']['word_timestamp_enabled'] === true && $sp['parameters']['phoneme_timestamp_enabled'] === false);

echo "== Qwen session.update ==\n";
$su = json_decode(QwenRealtimeConversation::buildSessionUpdate((function () {
    $o = new QwenRealtimeConversationOptions();
    $o->modalities = ['audio'];
    $o->voice = 'Tina';
    $o->turnDetectionMode = 'push_to_talk';
    return $o;
})()), true);
ok('event_id/type 在位', $su['type'] === 'session.update' && strlen($su['event_id']) === 32);
ok('push-to-talk 显式 null（协议三态）', array_key_exists('turn_detection', $su['session']) && $su['session']['turn_detection'] === null);
ok('modalities 落位', $su['session']['modalities'] === ['audio']);
$su2 = json_decode(QwenRealtimeConversation::buildSessionUpdate((function () {
    $o = new QwenRealtimeConversationOptions();
    $o->turnDetectionMode = 'server_vad';
    $o->vadThreshold = 0.5;
    return $o;
})()), true);
ok('server_vad 默认静音 800ms', $su2['session']['turn_detection']['type'] === 'server_vad'
    && $su2['session']['turn_detection']['silence_duration_ms'] === 800);
$tu = json_decode(QwenLiveTranslator::buildSessionUpdate((function () {
    $o = new QwenLiveTranslateOptions();
    $o->sourceLanguage = 'zh';
    $o->targetLanguage = 'en';
    $o->corpusPhrases = ['百炼' => 'Bailian'];
    return $o;
})()), true);
ok('翻译面：识别模型+语种+热词', $tu['session']['input_audio_transcription']['model'] === 'qwen3-asr-flash-realtime'
    && $tu['session']['translation']['language'] === 'en'
    && ($tu['session']['translation']['corpus']['phrases']['百炼'] ?? null) === 'Bailian');
ok('URL 拼 model query', QwenRealtimeConversation::buildUrl('wss://h/api-ws/v1/realtime', 'm-1') === 'wss://h/api-ws/v1/realtime?model=m-1');

echo "== Live 全双工方言 ==\n";
$lv1 = json_decode(QwenLiveConversation::buildSessionUpdate((function () {
    $o = new QwenLiveConversationOptions();
    $o->frontModel = 'qwen-audio-3.1-realtime-flash';
    $o->delegation = 'responses';
    $o->responsesModel = 'qwen4-max';
    $o->voice = 'longanfengyue_v3.1';
    $o->turnDetectionMode = 'server_vad';
    return $o;
})()), true);
ok('session.model + delegation.responses 必选落位',
    $lv1['session']['model'] === 'qwen-audio-3.1-realtime-flash'
    && $lv1['session']['delegation']['type'] === 'responses'
    && $lv1['session']['delegation']['responses']['model'] === 'qwen4-max');
ok('server_vad 默认静音 800ms', $lv1['session']['turn_detection']['type'] === 'server_vad'
    && $lv1['session']['turn_detection']['silence_duration_ms'] === 800);
$lv2 = json_decode(QwenLiveConversation::buildSessionUpdate(new QwenLiveConversationOptions()), true);
ok('默认 4.0 前端 + duplex + client 委派', $lv2['session']['turn_detection']['type'] === 'duplex'
    && $lv2['session']['delegation']['type'] === 'client' && !array_key_exists('voice', $lv2['session']));
$lv3 = json_decode(QwenLiveConversation::buildSessionUpdate((function () {
    $o = new QwenLiveConversationOptions();
    $o->turnDetectionMode = null;
    return $o;
})()), true);
ok('turn_detection 省略=取服务端默认', !array_key_exists('turn_detection', $lv3['session']));
ok('live 族名判定（含变体快照，不误伤 realtime）',
    ModelRouting::isQwenAudioLiveModel('qwen-audio-3.1-live')
    && ModelRouting::isQwenAudioLiveModel('qwen-audio-3.1-live-2026-11-20')
    && !ModelRouting::isQwenAudioLiveModel('qwen-audio-3.1-realtime-plus'));
throws('对话面收到 live 名字被本地拦截', function () {
    $o = new QwenRealtimeConversationOptions();
    $o->model = 'qwen-audio-3.1-live';
    new QwenRealtimeConversation($o);
}, 240002);
throws('live 面收到非 live 名字被本地拦截', function () {
    $o = new QwenLiveConversationOptions();
    $o->model = 'qwen-audio-3.1-realtime-plus';
    new QwenLiveConversation($o);
}, 240002);
throws('responses 委派缺后台模型被拦', function () {
    $o = new QwenLiveConversationOptions();
    $o->delegation = 'responses';
    new QwenLiveConversation($o);
}, 240002);

echo "== 转写两面本地拦截 ==\n";
$api = function () { putenv('DASHSCOPE_API_KEY=sk-env-test'); };
$api();
throws('异步面拒绝 Flash 名字', function () use ($api) {
    $api();
    $c = new FunAsrFileTranscriber(new FileTranscriberOptions());
    $r = new FileTranscriptionRequest();
    $r->model = 'qwen-audio-3.1-asr-flash';
    $r->fileUrls = ['https://x/a.wav'];
    $c->submit($r);
}, 240002);
throws('异步面拒绝实时名字（给换客户端的指路）', function () use ($api) {
    $api();
    $c = new FunAsrFileTranscriber(new FileTranscriberOptions());
    $r = new FileTranscriptionRequest();
    $r->model = 'fun-asr-realtime';
    $r->fileUrls = ['https://x/a.wav'];
    $c->submit($r);
}, 240002);
$body = json_decode(FunAsrFileTranscriber::buildSubmitBody((function () {
    $r = new FileTranscriptionRequest();
    $r->model = 'fun-asr';
    $r->fileUrls = ['https://x/a.wav'];
    $r->diarizationEnabled = true;
    return $r;
})()), true);
ok('提交体：parameters 恒输出 + 说话人分离', isset($body['parameters']) && $body['parameters']['diarization_enabled'] === true
    && $body['parameters']['channel_id'] === [0]);
ok('Flash 面本地文件转 Data URI', (function () {
    $tmp = tempnam(sys_get_temp_dir(), 't') . '.wav';
    file_put_contents($tmp, 'RIFF....WAVEfake');
    $r = new FlashTranscriptionRequest();
    $r->audio = $tmp;
    $r->format = 'wav';
    $data = FunAsrFlashFileTranscriber::resolveAudioData($r);
    unlink($tmp);
    return str_starts_with($data, 'data:audio/wav;base64,');
})());
throws('Flash 面拒绝异步名字', function () use ($api) {
    $api();
    $c = new FunAsrFlashFileTranscriber(new FlashFileTranscriberOptions());
    $r = new FlashTranscriptionRequest();
    $r->model = 'fun-asr';
    $r->audio = 'https://x/a.wav';
    (function () use ($c, $r) {
        $ref = new ReflectionMethod($c, 'buildRequestBody');
        $ref->invoke($c, $r, false);
    })();
}, 240002);

echo "== 计费回执格式化 ==";
ok('qwen-audio 形态：字符+token',
    CosyVoiceSpeechSynthesizer::formatUsage(['input_tokens' => 14, 'output_tokens' => 32, 'total_tokens' => 46, 'characters' => 26])
    === '字符 26，token 14+32=46');
ok('cosyvoice 形态：仅字符', CosyVoiceSpeechSynthesizer::formatUsage(['characters' => 13]) === '字符 13');

echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail === 0 ? 0 : 1);
