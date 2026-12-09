#!/usr/bin/env python3
# Copyright (c) Alibaba, Inc. and its affiliates.
"""派生「公有云百炼文档 PHP 端」11 篇（结构对齐 C# 端）。

事实源全部从本仓库现取，不手抄：
  bin/dashscope models      真机验证清单（可用性 / 默认值 / 反例 / 备注）
  src/*.php                 公开 API 面（类、方法、属性、回调、结果对象）
  usage.md                  功能使用示例（示例代码唯一来源）

产物落 dist/公有云百炼文档PHP端/，生成后自动跑自检：
覆盖率（清单每个名字都要有归属页）、禁用词（内部口吻 / CLI 开关残留）、
围栏配平、每个样例 php -l。任何一项不过直接非零退出。
"""
import re
import subprocess
import sys
import tempfile
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
OUT = REPO / "dist" / "公有云百炼文档PHP端"
USAGE = (REPO / "usage.md").read_text()

# ---------------------------------------------------------------- 事实源

def parse_models():
    out = subprocess.run(["php", "bin/dashscope", "models"],
                         capture_output=True, text=True, cwd=REPO).stdout
    rows, face = [], None
    for line in out.splitlines():
        m = re.match(r"  (\w+)  （dashscope ", line)
        if m:
            face = m.group(1)
            continue
        m = re.match(r"\s+([★ ✗]) (\S+)\s{2,}(.*)$", line)
        if m and face:
            rows.append({"face": face, "model": m.group(2),
                         "mark": m.group(1), "note": m.group(3).strip()})
    return rows

ROWS = parse_models()
if not ROWS:
    sys.exit("models 清单解析为空")
DEFAULT = {}
for r in ROWS:
    if r["mark"] == "★":
        DEFAULT[r["face"]] = r["model"]

CONN_GLOSS = {
    "apiKey": "百炼 API Key（sk-xxx）。未设置时读取环境变量 DASHSCOPE_API_KEY。",
    "url": "服务地址（本 SDK 只接受百炼 DashScope 域名，业务空间专属域名可整体替换）。",
    "workspaceId": "业务空间 ID（X-DashScope-WorkSpace 头），可选。",
    "connectTimeout": "WebSocket 建连超时（秒）。",
    "startTimeout": "等待 task-started / session.created 超时（秒）。",
    "stopTimeout": "等待 task-finished / session.finished 超时（秒）。",
    "pollInterval": "轮询间隔（秒）。百炼查询接口限流 20 QPS/账号。",
    "completionTimeout": "等待任务终结的总超时（秒）。",
    "httpTimeout": "单次 HTTP 请求超时（秒）。",
    "extraParametersJson": "自定义扩展通道：JSON 对象文本，属性平铺合并进 payload.parameters。",
}

# 结果对象/事件属性词表（与 Ruby 端 GLOSS+FIELD_GLOSS 同口径，驼峰形态）
PROPERTY_GLOSS = {
    "requestId": "服务端 request_id，排障用。",
    "taskId": "任务 ID。",
    "taskStatus": "任务状态（PENDING/RUNNING/SUCCEEDED/FAILED…）。",
    "subtaskStatus": "子任务状态。",
    "fileUrl": "对应的音频文件地址。",
    "transcriptionUrl": "结果 JSON 的预签名下载地址（下载不带 Authorization/Content-Type）。",
    "properties": "音频属性（格式/声道/采样率/时长）。",
    "transcripts": "各声道转写结果数组。",
    "text": "文本。",
    "sentences": "句子数组（含时间戳与词级信息）。",
    "sentenceId": "句子序号。",
    "sentenceIndex": "句子序号，从 0 开始。",
    "beginTimeMs": "起始时间（毫秒）。",
    "endTimeMs": "结束时间（毫秒），中间结果可能为 null。",
    "channelId": "声道号。",
    "words": "词级/字级时间戳数组。",
    "punctuation": "词后标点。",
    "fixed": "false 表示时间戳后续仍可能修正（仅中间结果）。",
    "speakerId": "说话人编号（未开分离为 null）。",
    "stashText": "下一句预备文本（句尾报文携带）。",
    "isBegin": "是否句首报文。",
    "isEnd": "是否句尾报文（文本已固化）。",
    "usageDurationSeconds": "已处理音频时长（秒）。",
    "submitTime": "提交时间。",
    "scheduledTime": "调度时间。",
    "endTime": "结束时间。",
    "status": "response.status（completed/failed/incomplete）。",
    "failureReason": "非 completed 时的可读原因。",
    "code": "服务端错误码。",
    "message": "服务端错误描述。",
    "raw": "回执 JSON 原文。",
    "totalTokens": "总 token 数。",
    "inputTokens": "输入 token 数。",
    "outputTokens": "输出 token 数。",
    "audioInputTokens": "音频输入 token 数。",
    "audioOutputTokens": "音频输出 token 数。",
    "characters": "计费字符数。",
    "phase": "句子进度阶段（begin/synthesis/end）。",
    "originalText": "原始文本。",
    "normalizedText": "归一化后的文本。",
    "billedCharacters": "计费字符数（qwen-audio 线为附带计数，账单看 usageText()）。",
    "timestamps": "字级/音素级时间戳数组。",
    "delegationId": "任务委派 ID（来自 session.delegation.created）。",
    "offsetMs": "任务派发时的会话时间偏移（毫秒）。",
    "context": "任务上下文（原样 JSON 对象）。",
    "frontModel": "Live 前台语音模型（session.update 的 `session.model`）：qwen-audio-4.0-realtime-preview（duplex）/ qwen-audio-3.1-realtime-flash（server_vad）。",
    "delegation": "Live 任务委派方式：client 由应用执行 / responses 交后台模型 / none 仅静默转写（模型不开口）。",
    "responsesModel": "responses 委派的后台模型 ID（如 qwen4-max），delegation = responses 时必填。",
    "seconds": "累计会话秒数（不足 3 秒按 3 秒），session.closed 时为最终定稿。",
    "contextUsageRatio": "上下文窗口占用比例。",
}

def php_api(fname, cls):
    """从 src 文件里抽取一个类的公开面（docblock 可选，无则取连接参数词表）。"""
    src = (REPO / "src" / fname).read_text()
    # 必须按整行精确锚定：index("class X") 会被前缀遮蔽名吞掉
    # （"class QwenRealtimeConversation" 先命中 Options，抽出错误类体、接口节整段变空）。
    m = re.search(rf"^final class {re.escape(cls)}\s*$", src, re.M)
    if not m:
        raise ValueError(f"{fname}: 找不到 final class {cls}")
    i = m.start()
    nxt = re.search(r"\nfinal class \w+", src[i + 10:])
    body = src[i: i + 10 + (nxt.start() if nxt else len(src))]
    # 类摘要只认紧贴 class 行的那个 docblock：从窗口左端起匹配会抓到上一个成员的注释，
    # 把整段类体喷成「摘要」。
    summary = ""
    mds = list(re.finditer(r"/\*\*(.*?)\*/", src[:i], re.S))
    if mds:
        last = mds[-1]
        if re.fullmatch(r"(?s)[\s]*(?:(?:final|abstract|readonly)[\s]+)*", src[last.end():i]):
            summary = clean_doc(last.group(1))
    props, callbacks, methods = [], [], []
    # 单行 docblock 与声明同排（`/** @var callable|null */ public $onStarted = null;`）时先拆成两行，
    # 否则收集循环会等不到「行尾的 */」而把整段类体吞进注释缓冲。
    lines = []
    for raw_l in body.splitlines():
        s = raw_l.strip()
        if s.startswith("/**") and "*/" in s[3:]:
            close = s.index("*/") + 2
            lines.append(s[:close])
            if s[close:].strip():
                lines.append(s[close:].strip())
        else:
            lines.append(s)
    pending = None
    j = 0
    while j < len(lines):
        l = lines[j].strip()
        if l.startswith("/**"):
            docbuf = []
            while j < len(lines) and not lines[j].strip().endswith("*/"):
                docbuf.append(lines[j].strip())
                j += 1
            docbuf.append(lines[j].strip() if j < len(lines) else "")
            pending = "\n".join(docbuf)
        # 普通属性以 ; 收尾，构造器提升属性（结果对象全靠它）以 , 收尾；回调可不写类型（public $usage;）
        m = re.match(r"public (?:readonly )?(?:(\??\\?[\w\\\\|]+(?:\[\])?)\s+)?\$(\w+)(?: = ([^,;]*))?[;,]\s*$", l)
        if m and not l.startswith("public static"):
            typ, name, default = m.groups()
            if name.startswith("on") or (pending and "@var callable" in pending):
                callbacks.append({"name": name, "summary": callable_desc(pending or "") or "见方法说明"})
            else:
                props.append({"name": name, "type": (typ or "mixed").strip(), "default": (default or "").strip(),
                              "summary": (clean_doc(pending) if pending else "")
                                         or CONN_GLOSS.get(name, "") or PROPERTY_GLOSS.get(name, "")})
            pending = None
        elif l and not l.startswith(("*", "@", "/", "public")):
            pending = None
        if l.startswith("public function") or l.startswith("public static function"):
            # 签名可能折行：拼到右括号闭合为止
            depth = l.count("(") - l.count(")")
            k = j
            full = l
            while depth > 0 and k + 1 < len(lines):
                k += 1
                full += " " + lines[k].strip()
                depth = full.count("(") - full.count(")")
            mm = re.match(r"public (?:static )?function (\w+)\((.*)\)", full)
            if mm and mm.group(1) not in ("__construct", "__destruct"):
                methods.append({"name": mm.group(1), "summary": clean_doc(pending) if pending else "",
                                "sig": f"public function {mm.group(1)}({re.sub(r'\s+', ' ', mm.group(2)).strip()})"})
            pending = None
        j += 1
    return {"name": cls, "summary": summary, "props": props,
            "callbacks": callbacks, "methods": methods}

def clean_doc(c):
    out = []
    for l in c.splitlines():
        l = re.sub(r"^[/*\s]+", "", l.strip())
        l = re.sub(r"[/*\s]+$", "", l)
        if not l or l.startswith("@"):
            continue
        out.append(l)
    text = " ".join(out)
    # 「对应 C# 版 …」这类移植注记只该存在于源码，不该出现在客户文档里
    text = re.sub(r"对应 [CDMS]#?\S+ 版[\s\S]{0,60}?(?:。\s*|$)", " ", text)
    # 括号内的跨语言对照（「（字段与 C# 版 … 对齐；…）」「（对应 C# X）」）整括去掉，保留正文
    text = re.sub(r"[（(][^（()）]*?(?:C#|C\+\+|Ruby|Java|Python)[^（()）]*?[)）]", "", text)
    return re.sub(r"\s+", " ", text).strip()

def callable_desc(comment):
    m = re.search(r"@var callable\|?(?:null)? ?(?:fn\(([^\)]*)\))?(.*)", comment, re.S)
    if not m:
        return ""
    sig = f"参数：{m.group(1)}。" if m.group(1) else ""
    return sig + clean_doc(m.group(2))

# usage.md 示例抽取：某小节里的全部 php 围栏

def usage_samples(heading):
    m = re.search(rf"^### {re.escape(heading)}\n(.*?)(?=^### |^## |\Z)", USAGE, re.M | re.S)
    if not m:
        sys.exit(f"usage.md 找不到小节：{heading}")
    return re.findall(r"```php\n(.*?)```", m.group(1), re.S)

# ---------------------------------------------------------------- 措辞清洗（客户向）

POLISH = [
    ("真机", "线上环境"), ("实测", "已验证"), ("demo", "示例工程"),
]

def polish(t):
    for a, b in POLISH:
        t = t.replace(a, b)
    return t

# ---------------------------------------------------------------- 页面配置

FACE_CN = {"asr": "实时语音识别", "tts": "流式语音合成", "sambert": "Sambert 语音合成",
           "filetrans": "录音文件转写（异步）", "flash": "录音文件转写（Flash）",
           "chat": "实时语音对话", "translate": "实时翻译", "live": "全双工语音会话（Live）"}

def rows_for(face, only=None, skip=None):
    out = [r for r in ROWS if r["face"] == face]
    if only:
        out = [r for r in out if only(r["model"])]
    if skip:
        out = [r for r in out if skip(r["model"])]
    return out

PAGES = [
    {"num": "11", "title": "Qwen-Audio-ASR-Streaming_Fun-ASR-Realtime实时语音识别PHP SDK",
     "face": "asr", "only": lambda m: m.startswith(("qwen-audio", "fun-asr")),
     "cls": ("asr.php", "FunAsrSpeechTranscriber"), "opts": "FunAsrTranscriberOptions",
     "results": ["RecognitionSentence", "RecognitionWord"],
     "section": "实时语音识别",
     "lead": "本文档提供了Qwen-Audio-ASR-Streaming与Fun-ASR-Realtime实时语音识别PHP SDK的详细使用指南，"
             "帮助您将音频流实时转换为文本。",
     "steps": [
         "创建 `FunAsrSpeechTranscriber` 实例并订阅回调。",
         "调用 `start()` 建连并发送 `run-task`，等待 `task-started`。",
         "`onStarted` 之后调用 `sendAudio()` 持续上行音频帧（建议 20ms/帧）。",
         "在 `onSentenceBegin` / `onPartialResult` / `onSentenceEnd` 中获取中间与最终结果。",
         "音频送完调用 `stop()`，等待 `task-finished`（即 `onCompleted`）。",
         "整段文件也可直接用 `transcribePcmFile()`。",
     ],
     "limits": [
         "上行音频建议单声道 16 bit PCM；`format` 可声明 pcm/wav/mp3/opus/speex/aac。"
         "SDK 不校验声道数，双声道不会被拒绝，但多轨混音结果不保证，仍请按单声道准备。",
         "推送可以快于实时，但长音频要放大 `stopTimeout`，否则收尾等待超时、结果不完整。",
         "8 kHz 模型只接受 8000 Hz 音频；服务端不校验 `sampleRate`，与真实音频不符不报错、静默吞字。",
         "`*-message` 默认只回定稿，要中间结果必须显式 `intermediateResultEnabled = true`。",
     ]},
    {"num": "12", "title": "Paraformer实时语音识别PHP SDK",
     "face": "asr", "only": lambda m: m.startswith("paraformer-realtime"),
     "cls": ("asr.php", "FunAsrSpeechTranscriber"), "opts": "FunAsrTranscriberOptions",
     "results": ["RecognitionSentence", "RecognitionWord"],
     "section": "实时语音识别",
     "lead": "本文档提供了Paraformer实时语音识别PHP SDK的详细使用指南，帮助您将音频流实时转换为文本。",
     "steps": [
         "创建实例并把 `model` 设为 `paraformer-realtime-v2`（或 8k 款）。",
         "`start()` 建连，`sendAudio()` 上行音频，`onSentenceEnd` 收定稿。",
         "`stop()` 收尾等待 `onCompleted`。",
     ],
     "limits": [
         "`paraformer-realtime-8k-v2` 仅支持 8000 Hz 采样率。",
         "该代模型会把「百炼」识别成「百练」，固定名词建议热词或改用 Qwen-Audio-ASR。",
         "协议与参数面与 Qwen-Audio-ASR / Fun-ASR 完全一致，只换模型名；新接入优先选 3.1 线。",
     ]},
    {"num": "13", "title": "语音合成Qwen-Audio-TTS_CosyVoice PHP SDK",
     "face": "tts", "cls": ("tts.php", "CosyVoiceSpeechSynthesizer"),
     "opts": "CosyVoiceSynthesizerOptions", "results": ["SynthesisSentenceEventArgs"],
     "section": "流式语音合成",
     "lead": "本文档提供了Qwen-Audio-TTS与CosyVoice语音合成PHP SDK的详细使用指南，帮助您将文本合成为语音。",
     "steps": [
         "创建 `CosyVoiceSpeechSynthesizer` 实例并订阅回调。",
         "`start()` 建连并发送 `run-task`。",
         "`sendText()` 分段送文本；整段文本直接用 `synthesize()`。",
         "`onAudio` 收音频分片，`onSentence` 收句进度与时间戳。",
         "文本送完 `stop()`，等待 `onCompleted`；随后 `usage` / `usageText()` 读取计费回执。",
         "需要中断当前句子但保留连接用 `cancelKeepConnection()`。",
     ],
     "limits": [
         "音色与模型必须同代际同线：`qwen-audio-3.1-tts-*` 只认带 `_v3.1` 后缀音色，"
         "`qwen-audio-3.0-tts-*` 用裸名；跨线服务端报 Engine error [411]/[418]。",
         "计费分两口径：`qwen-audio-*-tts-*` 按 token 计费——收尾后 `usage` 含 "
         "`input_tokens/output_tokens/total_tokens`（附带 characters）；`cosyvoice-*` 按字符计费，"
         "只有 `characters`。`usageText()` 输出如「字符 26，token 14+32=46」。",
         "`qwen-audio-3.1-tts-next` 是音频生成形态：脚本经 `extraParametersJson` 的 text_prompt 传入，"
         "明显更慢、可能不回 task-finished，需放大 `stopTimeout` 并以已收字节判完成；该型号服务端不稳定，投产必须带重试。",
         "`cosyvoice-v3.5-*` 只接受声音克隆/声音设计得到的音色 ID，系统音色一律失败。",
         "SSML 只在一次性整段合成时生效，流式送文本路径不解析。",
     ]},
    {"num": "14", "title": "语音合成Sambert PHP SDK",
     "face": "sambert", "cls": ("sambert.php", "SambertSpeechSynthesizer"),
     "opts": "SambertSynthesizerOptions", "results": ["SambertSentenceEventArgs"],
     "section": "Sambert 语音合成",
     "lead": "本文档提供了Sambert语音合成PHP SDK的详细使用指南，帮助您将整段文本一次性合成为语音。",
     "steps": [
         "创建 `SambertSpeechSynthesizer` 实例（发音人 = 模型名，无 voice 参数）。",
         "`synthesize($text)` 一次交完整文本并拿回全部音频；边收边播传块给 `synthesize`。",
         "字级/音素级时间戳开 `wordTimestampEnabled` / `phonemeTimestampEnabled`，"
         "从 `onTimestamps` 接收。",
         "收尾由服务端驱动：音频收完即 `onCompleted`；随后 `usage` 读取计费回执。",
     ],
     "limits": [
         "仅支持华北2（北京）地域。",
         "文本一次性全量上行：协议没有 continue-task / finish-task，一个实例一个任务。",
         "`sambert-*` 交给 `CosyVoiceSpeechSynthesizer`（duplex 方言）会被服务端拒绝："
         "`InvalidParameter: Request text is invalid!`。",
         "采样率 8000/16000(默认)/22050/24000；48 kHz 发音人建议 48000，不匹配时服务端升降采样。",
         "音素级时间戳须与字级同开，单独开无效。",
         "按字符计费：`usage['characters']` / `usageText()`（如「字符 13」）。",
         "非中文发音人请按该语言书写文本（`sambert-beth-v1` 等已用英文文本验证）。",
     ]},
    {"num": "15", "title": "Qwen-Audio-ASR-Flash-Filetrans_Fun-ASR非实时语音识别PHP SDK",
     "face": "filetrans", "only": lambda m: not m.startswith("paraformer"),
     "cls": ("filetrans.php", "FunAsrFileTranscriber"), "opts": "FileTranscriberOptions",
     "results": ["FileTranscriptionSubmission", "FileTranscriptionResult",
                 "FileTranscriptionSubtask", "TranscriptionFile"],
     "section": "录音文件转写（异步两段式）",
     "lead": "本文档提供了Qwen-Audio-ASR-Flash-Filetrans与Fun-ASR录音文件转写（异步两段式）PHP SDK的详细使用指南，"
             "用于将长录音文件离线转写为文本。",
     "steps": [
         "创建 `FunAsrFileTranscriber` 实例。",
         "`submit()` 提交任务，立即拿到 `task_id`。",
         "`waitCompletion()` 轮询到终态；或直接 `transcribe()` 一步做完「提交→轮询→下载」。",
         "`download()` 下载并解析结果 JSON（预签名地址，SDK 不发 Authorization 也不带 Content-Type）。",
         "排队中的任务可 `cancelTask()` 取消。",
     ],
     "limits": [
         "HTTPS 提交+轮询，不是 WebSocket；`url` 传 wss 会被拒绝。",
         "查询接口限流 20 QPS/账号，长音频放宽 `pollInterval`。",
         "取消只对排队中的任务有效。",
         "实时识别名字（*-streaming / *-message）传到这一面会被本地拦下并指路。",
     ]},
    {"num": "16", "title": "Paraformer非实时语音识别PHP SDK",
     "face": "filetrans", "only": lambda m: m.startswith("paraformer"),
     "cls": ("filetrans.php", "FunAsrFileTranscriber"), "opts": "FileTranscriberOptions",
     "results": ["FileTranscriptionResult", "TranscriptionFile"],
     "section": "录音文件转写（异步两段式）",
     "lead": "本文档提供了Paraformer录音文件转写PHP SDK的详细使用指南，用于将长录音文件离线转写为文本。",
     "steps": [
         "创建 `FunAsrFileTranscriber`，请求 `model` 设为 `paraformer-v2`（或 8k 款）。",
         "`submit()` → `waitCompletion()` → `download()`，或用 `transcribe()` 一步到位。",
     ],
     "limits": [
         "`paraformer-8k-v2` 只处理 8 kHz 电话录音。",
         "说话人分离请用 Fun-ASR，Paraformer 不接这个开关。",
         "与 Qwen-Audio-ASR-Flash-Filetrans 同一套参数与流程；新接入优先选 3.1 线。",
     ]},
    {"num": "17", "title": "非实时语音识别（Qwen-Audio-ASR-Flash_Fun-ASR-Flash）PHP SDK",
     "face": "flash", "cls": ("flash.php", "FunAsrFlashFileTranscriber"),
     "opts": "FlashFileTranscriberOptions",
     "results": ["FlashTranscriptionResult", "FlashSentence", "FlashWord"],
     "section": "录音文件转写（Flash）",
     "lead": "本文档提供了短音频一次提交获取识别结果PHP SDK的详细使用指南，适用于无需轮询的同步转写场景。",
     "steps": [
         "创建 `FunAsrFlashFileTranscriber` 实例。",
         "构造 `FlashTranscriptionRequest`：`audio` 支持公网 URL、Data URI、本地文件（自动转 Data URI）。",
         "`transcribe()` 一次拿到完整结果；`transcribeStreaming()` 走 SSE 逐帧回调。",
     ],
     "limits": [
         "这一面走 multimodal-generation 端点，模型名与异步两段式不能互换（SDK 本地拦截并指路）。",
         "同步等待整段识别，`httpTimeout` 默认 2 分钟；长音频用异步两段式。",
         "本地裸 PCM/WAV 必须同时给 `sampleRate`。",
     ]},
    {"num": "18", "title": "Qwen-Audio-Realtime实时语音对话PHP SDK",
     "face": "chat", "cls": ("qwen_conversation.php", "QwenRealtimeConversation"),
     "opts": "QwenRealtimeConversationOptions", "results": ["QwenResponseSummary"],
     "section": "实时语音对话 / 实时翻译",
     "lead": "本文档提供了Qwen-Audio-Realtime与Qwen-Omni-Realtime实时语音对话PHP SDK的详细使用指南，"
             "帮助您实现全双工语音对话与函数调用。",
     "steps": [
         "创建 `QwenRealtimeConversation` 实例并订阅回调。",
         "`connect()` 建连（模型名经 URL query 下发），等待 `onSessionReady`。",
         "`appendAudio()` 持续上行；推送间隙用 `pump()` / `pumpUntil()` 收事件。",
         "在 `onUserTranscriptCompleted`、`onAssistantTextDelta`、`onAssistantAudioChunk` 取回结果；"
         "模型请求工具时在 `onFunctionCall` 用 `sendFunctionCallOutput()` 回传。",
         "本轮 `onResponseCompleted`（response.done）之后再 `finish()`；`abort()` 立即断开。",
     ],
     "limits": [
         "音频以 Base64 塞在 JSON 事件里上行，体积比二进制帧多约三分之一。",
         "多轮复用一条连接；请在应答结束后再收尾，`session.finish` 一经发出服务端即停止下发本轮剩余数据。",
         "收尾按模型族自动判定：qwen-audio 线发 finish 即断、omni 系只关连接、其余等回执；"
         "`finishMode` 可覆盖。",
         "送完音频请补 ≥1 秒静音：服务端 VAD 靠静音判尾，不补则整轮悬着（已验证）。",
         "`qwen-audio-*-realtime` 建议显式音色（服务端默认音色不可靠，不给会被判不存在）；"
         "`qwen3.8-omni-flash-realtime` 必须显式音色（已验证 Tina/Serena/Dylan）。",
         "omni 老快照 `qwen3-omni-flash-realtime-2025-09-15` 服务端 VAD 不起本轮，"
         "需 `turnDetectionMode = push_to_talk`。",
         "图像输入本批验证只覆盖音频链路；需要上行视频帧请用 `sendRawEvent()` 自行发送。",
     ]},
    {"num": "19", "title": "Qwen-LiveTranslate实时翻译PHP SDK",
     "face": "translate", "cls": ("qwen_translator.php", "QwenLiveTranslator"),
     "opts": "QwenLiveTranslateOptions", "results": [],
     "samples": ['''$opts = new DashScope\\Qwen\\QwenLiveTranslateOptions();
$opts->sourceLanguage = 'zh';
$opts->targetLanguage = 'en';
$tr = new DashScope\\Qwen\\QwenLiveTranslator($opts);
$tr->onTranslationCompleted = fn($text, $item) => print("[译文] $text\\n");
$tr->connect();
$audio = file_get_contents('ask16k.pcm');
foreach (str_split($audio, 640) as $frame) { $tr->appendAudio($frame); $tr->pump(0.02); }
$tr->finish(); // 翻译面靠 finish 冲尾，不补静音也有完整译文'''],
     "lead": "本文档提供了Qwen-LiveTranslate实时翻译PHP SDK的详细使用指南，用于实时音视频/语音翻译。",
     "steps": [
         "创建 `QwenLiveTranslator`，设置源/目标语种。",
         "`connect()` 建连等待 `onSessionReady`。",
         "`appendAudio()` 持续上行；视频场景可 `appendImage()`。",
         "在 `onSourceTranscriptUpdated` 取原文、`onTranslationTextDelta`/`onTranslatedAudioChunk` 取译文与译文语音。",
         "结束调用 `finish()`，等待 `session.finished`。",
     ],
     "limits": [
         "`qwen3.8-livetranslate-flash-realtime` 必须显式 voice（默认音色被拒；"
         "已验证 Serena/Ethan/Dylan/Ryan/longanqian）。",
         "内部识别模型默认 qwen3-asr-flash-realtime，可经 `transcriptionModel` 更换。",
         "音频末尾不需要补静音：`finish()` 会把最后一段冲出来。",
     ]},
    {"num": "20", "title": "Qwen-Audio-Live全双工语音会话PHP SDK",
     "face": "live", "cls": ("qwen_live.php", "QwenLiveConversation"),
     "opts": "QwenLiveConversationOptions",
     "results": ["QwenLiveDelegationSummary", "QwenLiveUsageSummary"],
     "section": "全双工语音会话（Live）",
     "lead": "本文档提供了Qwen-Audio-Live全双工语音会话PHP SDK的详细使用指南，"
             "帮助您搭建前台语音交互与后台任务委派并行的一体化会话。",
     "steps": [
         "创建 `QwenLiveConversation`（`model` 为 `qwen-audio-*-live`；`frontModel` 与 `delegation` 必配）。",
         "`connect()` 建连发送 `session.update`，等待 `onSessionReady`。",
         "`appendAudio()` 以 `session.input_audio.append` 上行 16k PCM；输入转写从 `onUserTranscriptDelta` 读取。",
         "前台回复：字幕 `onAssistantTextDelta`、24k 音频 `onAssistantAudioChunk`。",
         "client 委派：`onDelegationCreated` 收任务，`sendThinking()` / `sendInstruction()` / "
         "`sendCommentary()` 回传进度、追问与结果；前台函数经 `onFunctionCall` + `sendFunctionCallOutput()` 回传。",
         "responses 委派：`appendBackendItem()` / `createBackendResponse()`，后台事件从 `onBackendEvent` 读。",
         "`muteInput()` / `unmuteInput()` 临时静音上行。",
         "`finish()` 发 `session.close` 等 `session.closed`（最终计费秒数随回执落地 `usage`）；`abort()` 立即断。",
     ],
     "limits": [
         "这一面是第三套事件方言：`session.input_audio.append` 上行、`session.close` 收尾，"
         "与 `qwen-audio-*-realtime` 对话面（`input_audio_buffer.append` / `session.finish`）互不通用；"
         "名字传错一面会被 SDK 本地拦截并指路。",
         "`session.update` 必须携带前台模型 `session.model` 与 `delegation`，缺一服务端直接拒绝。",
         "前台模型二选一：`qwen-audio-4.0-realtime-preview` 配 `duplex`；"
         "`qwen-audio-3.1-realtime-flash` 只支持 `server_vad`（发 `duplex` 报「不支持该轮次模式」）。",
         "`delegation = none` 会话能建立、输入能转写，但模型永不开口；要对话用 `client` 或 `responses`。",
         "音色跟前台模型走：4.0 用 live 音色（yunshu/xiaoman/wanfeng/qingyou/poxiao/maiya/wulong/xuesong，"
         "默认 yunshu）；3.1 用 `_v3.1` 合成音色（服务端默认 longanqian_v3.1）；跨线报 `Unsupported voice`。",
         "上行 16 kHz、下行 24 kHz 单声道 PCM16LE，均无 WAV 头；`session.output_audio.delta` 带 start/end 毫秒。",
         "按**会话秒**计费（连接后即计，不足 3 秒按 3 秒）：`usage->seconds` 约每 5s 经 "
         "`session.usage.updated` 刷新，`session.closed` 定稿；`responses` 模式的后台 token 在 "
         "`response.event` 内层 usage。",
         "文本项（`sendUserText()`）服务端接受但不触发前台语音回复；要回答请上行音频问句。",
         "duplex 回复为流式，建议字幕连续 3s 不再增长后再 `finish()`——提前 close 会掐断本轮。",
         "官方仅声明业务空间专属域名（`{WorkspaceId}.cn-beijing.maas.aliyuncs.com`）；已验证通用域名 "
         "`dashscope.aliyuncs.com` 默认空间亦可，投产建议专属域名。",
     ]},
]

# 每页模型行
def page_rows(pg):
    sel = {"only": pg.get("only")}
    rows = rows_for(pg["face"], only=pg.get("only"))
    ok = [r for r in rows if r["mark"] != "✗"]
    bad = [r for r in rows if r["mark"] == "✗"]
    return ok, bad

# ---------------------------------------------------------------- 渲染

def table(headers, rows):
    out = ["| " + " | ".join(f"**{h}**" for h in headers) + " |",
           "| " + " | ".join("---" for _ in headers) + " |"]
    out += ["| " + " | ".join(c.replace("\n", " ") for c in r) + " |" for r in rows]
    return "\n".join(out)

def fence(lang, code):
    return f"```{lang}\n{code.strip()}\n```"

def ver_line():
    # 版本单一来源 = src/support.php 的 Info::VERSION；usage.md 版本行必须与之一致，
    # 对不上直接失败，杜绝三处各写各的。
    vm = re.search(r"public const VERSION = '([\d.]+)';", (REPO / "src/support.php").read_text())
    if not vm:
        sys.exit("src/support.php 抽不到 Info::VERSION")
    m = re.search(r"\*\*文档版本 ([\d.]+)\*\* ｜ 发布日期 (\S+)", USAGE)
    if not m:
        sys.exit("usage.md 找不到版本行")
    if m.group(1) != vm.group(1):
        sys.exit(f"版本不一致：Info::VERSION={vm.group(1)} ≠ usage.md 文档版本={m.group(1)}")
    return f"**文档版本 {vm.group(1)}** ｜ 发布日期 {m.group(2)}"

# 测试专用/内部钩子：public 是为了 tests 能直接断报文，不该出现在客户文档里。
INTERNAL_API = lambda name: bool(re.match(r"build[A-Z]", name)) or name == "formatUsage"

def domain_note():
    return ("**重要** 阿里云百炼为华北2（北京）地域推出了业务空间专属域名，能够为推理请求提供"
            "卓越的性能和更高的稳定性，建议从 `dashscope.aliyuncs.com` 迁移至 "
            "`{WorkspaceId}.cn-beijing.maas.aliyuncs.com`。`{WorkspaceId}` 需替换为真实的 "
            "Workspace ID，现有域名仍可正常使用。")

def conn_defaults():
    return ("`composer.json` 依赖 `dashscope/dashscope-sdk-audio-php`（或仓库内 `require autoload.php`），"
            "API Key 走环境变量 `DASHSCOPE_API_KEY` 或构造参数 `apiKey:`。")

def render_page(pg):
    fname = pg["file"]
    clsinfo = php_api(*pg["cls"])
    optsinfo = None
    for f in ["support.php", "asr.php", "tts.php", "sambert.php", "qwen_conversation.php",
              "qwen_live.php", "qwen_translator.php", "filetrans.php", "flash.php"]:
        try:
            if f == pg["cls"][0]:
                optsinfo = php_api(f, pg["opts"])
        except (SystemExit, ValueError):
            pass
    ok, bad = page_rows(pg)
    conn_names = {"apiKey", "url", "workspaceId", "connectTimeout", "startTimeout",
                  "stopTimeout", "pollInterval", "completionTimeout", "httpTimeout", "timeout"}
    conn = [p for p in optsinfo["props"] if p["name"] in conn_names] if optsinfo else []
    eff = [p for p in optsinfo["props"] if p["name"] not in conn_names] if optsinfo else []
    parts = [f"# {pg['title']}", "", ver_line(), "", domain_note(), ""]
    parts += ["## 快速开始", "", "1. 获取并配置 API Key（端侧勿硬编码长期 Key）。",
              "2. 安装 SDK：" + conn_defaults(), "3. 命令行示例工程可直接验证本页链路：", "",
              fence("bash", pg["cli"]), "", "### 调用步骤", ""]
    for i, s in enumerate(pg["steps"], 1):
        parts.append(f"{i}.  {s}")
    parts += ["", "## 请求参数", ""]
    if conn:
        parts += ["### 连接与控制参数", "", table(["参数", "类型", "默认值", "说明"],
                  [[f"`{p['name']}`", f"`{p['type']}`", f"`{p['default'] or '—'}`", p["summary"] or "—"]
                   for p in conn]), ""]
    if eff:
        parts += ["### 效果参数", "", table(["参数", "类型", "默认值", "说明"],
                  [[f"`{p['name']}`", f"`{p['type']}`", f"`{p['default'] or '—'}`", p["summary"] or "—"]
                   for p in eff]), ""]
    parts += ["## 支持的模型", "",
              "下表为本 SDK 已验证可用的模型（★ 为默认值），新增/下线以控制台模型列表为准。", "",
              table(["模型", "已验证说明"], [[f"`{r['model']}`", r["note"]] for r in ok]), ""]
    parts += ["## 关键接口", "", f"### {clsinfo['name']}", "", clsinfo["summary"] or "", ""]
    for m in clsinfo["methods"]:
        if m["name"] == "__destruct" or INTERNAL_API(m["name"]):
            continue
        parts += [f"#### {m['name']}", "", m["summary"] or "", "",
                  fence("php-decl", m["sig"]), ""]
    if clsinfo["callbacks"]:
        parts += ["### 回调", "", table(["回调属性", "说明"],
                  [[f"`{c['name']}`", c["summary"] or "触发时机见方法说明"] for c in clsinfo["callbacks"]]), ""]
    for rn in pg["results"]:
        try:
            ri = next(x for x in (php_api(pg["cls"][0], rn),) if x)
            parts += ["### 结果对象", ""] if rn == pg["results"][0] else []
            parts += [f"#### {rn}", "", ri["summary"] or "", "",
                      table(["属性", "类型", "说明"],
                            [[f"`{p['name']}`", f"`{p['type']}`", p["summary"] or "—"] for p in ri["props"]]), ""]
        except SystemExit:
            raise
        except ValueError:
            sys.exit(f"{pg['file']}: 结果类 {rn} 在 {pg['cls'][0]} 里找不到（PAGES 配置过期）")
        if ri["props"] and not any(p["summary"] for p in ri["props"]):
            sys.exit(f"{pg['file']}: {rn} 属性说明全空——词表缺条目")
    samples = pg.get("samples") or usage_samples(pg["section"])
    parts += ["## 示例代码", ""]
    for s in samples[:2]:
        parts += [fence("php", s), ""]
    parts += ["## 使用限制", ""] + [f"- {l}" for l in pg["limits"]] + [""]
    parts += ["## 常见问题", ""]
    parts += [f"- `{r['model']}` 不可用：{r['note']}" for r in bad] or ["- 本页模型均已验证可用。"]
    parts.append("")
    return polish("\n".join(parts))

def render_public():
    parts = ["# PHP SDK 接入与通用约定", "",
             "本篇是各能力调用文档的共同前提：如何引入 SDK、配置凭证与访问地址、"
             "各套协议形态、计费口径、错误码与全量模型清单。各能力的接口与示例见对应篇。", "",
             ver_line(), "", domain_note(), ""]
    parts += ["## 功能介绍", "",
              table(["能力", "类", "通信方式", "说明"],
                    [["实时语音识别", "`DashScope\\Speech\\FunAsrSpeechTranscriber`", "WebSocket 全双工·任务协议", "持续输入音频流，返回中间与最终结果"],
                     ["流式语音合成", "`DashScope\\Speech\\CosyVoiceSpeechSynthesizer`", "WebSocket 全双工·任务协议", "输入文本，流式返回音频"],
                     ["Sambert 语音合成", "`DashScope\\Speech\\SambertSpeechSynthesizer`", "WebSocket·任务协议（单发式）", "文本一次交完，流式返回音频；仅华北2（北京）"],
                     ["录音文件转写（异步）", "`DashScope\\Transcription\\FunAsrFileTranscriber`", "HTTPS 提交 + 轮询", "长音频离线转写，支持说话人分离"],
                     ["录音文件转写（Flash）", "`DashScope\\Transcription\\FunAsrFlashFileTranscriber`", "HTTPS 单次调用（可 SSE）", "短音频一次提交获取结果"],
                     ["实时语音对话", "`DashScope\\Qwen\\QwenRealtimeConversation`", "WebSocket·会话事件协议", "全双工语音对话，支持函数调用"],
                     ["全双工语音会话（Live）", "`DashScope\\Qwen\\QwenLiveConversation`", "WebSocket·Live 事件方言", "全双工语音会话，前台+后台任务委派（client/responses）"],
                     ["实时翻译", "`DashScope\\Qwen\\QwenLiveTranslator`", "WebSocket·会话事件协议", "实时音视频/语音翻译"]]), ""]
    parts += ["## 安装与运行要求", "",
              "PHP ≥ 8.1（ext-json、ext-openssl），零第三方依赖（纯 stream_socket_client 实现 WebSocket）。", "",
              fence("bash", "composer require dashscope/dashscope-sdk-audio-php\n\n# 或仓库内直接装载\nrequire '/path/to/dashscope_php/autoload.php';"), ""]
    parts += ["## 配置 API Key", "",
              fence("bash", "export DASHSCOPE_API_KEY=sk-xxxxxxxx"), "",
              "未显式传 `apiKey` 时 SDK 读取环境变量。", ""]
    parts += ["## 协议形态", "",
              "- **任务协议**（识别、合成）：`/api-ws/v1/inference` 上 `run-task` → `continue-task` → `finish-task`，一条连接一个任务。",
              "- **任务协议·单发式**（Sambert）：同一条通道，但 `header.streaming=out`，文本在 run-task 的 `payload.input.text` 一次交完，无 continue/finish。",
              "- **会话事件协议**（对话、翻译）：`/api-ws/v1/realtime?model=…` 上的事件流，一条连接承载一个会话并跨轮复用。",
              "- **Live 事件方言**（全双工语音会话）：同一 `/api-ws/v1/realtime` 端点，但事件词汇完全不同——"
              "收发音频走 `session.input_audio.append` / `session.output_audio.delta`，收尾 `session.close`。", ""]
    parts += ["## 计费口径", "",
              "- `qwen-audio-*-tts-*`（3.0/3.1 线）按 **token** 计费：task-finished 的 usage 含 "
              "`input_tokens/output_tokens/total_tokens`（附带 characters 计数）。",
              "- `cosyvoice-*` 与 Sambert 按**字符**计费：usage 只有 `characters`。",
              "- SDK 收尾后经 `usage`（原文）与 `usageText()`（如「字符 26，token 14+32=46」）透出。",
              "- `qwen-audio-*-live` 按**会话秒**计费（连接后即计，不足 3 秒按 3 秒）：`$live->usage->seconds`，"
              "`session.closed` 定稿；token 账单仅在 `responses` 后台事件出现。", ""]
    parts += ["## 全量模型清单（逐条验证）", "",
              table(["能力", "模型", "结论", "说明"],
                    [[FACE_CN[r["face"]], f"`{r['model']}`",
                      ("默认可用 ★" if r["mark"] == "★" else ("可用" if r["mark"] == " " else "不可用 ✗")),
                      r["note"]] for r in ROWS]), "",
              "`php bin/dashscope models [--face …] [--names-only]` 可现取同一张表。", ""]
    parts += ["## 错误码", ""]
    ec = re.findall(r"/\*\* (.*?)\*/\s*public const (\w+) = (\d+);", (REPO / "src/support.php").read_text())
    if not ec:
        ec = [(c or ("成功" if n == "SUCCESS" else ""), n, v) for n, v, c in
              re.findall(r"public const (\w+) = (\d+);\s*(?://\s*(.*?))?\s*$",
                         (REPO / "src/support.php").read_text(), re.M)]
    if not ec:
        sys.exit("错误码抽取为空")
    parts += [table(["常量", "数值", "说明"], [[f"`{n}`", v, clean_doc(c)] for c, n, v in ec]), ""]
    parts += ["## 收尾与取消", "",
              "- 识别/合成：`stop()`（正常收尾，可重复调用）与 `cancel()`（立即断连、丢弃在途）。",
              "- Sambert 无 finish 指令，服务端送完自动收尾；显式等待用 `waitFinished()`。",
              "- 对话/翻译：`finish()` 按模型族自动选择收尾方式；`abort()` 直接断。",
              "- Live：`finish()` 发 `session.close` 并等 `session.closed`（携带最终计费秒数，等到即主动断开）；`abort()` 直接断。",
              "- 对话面请在**本轮应答结束后**再收尾，`session.finish` 一经发出服务端即停发本轮剩余数据。", ""]
    parts += ["## 本 SDK 不适用的模型", "",
              "下列名字平台在册或曾被使用，但报文形态与本 SDK 实现不同，硬调会被拒绝：", "",
              table(["能力", "模型", "原因"],
                    [[FACE_CN[r["face"]], f"`{r['model']}`", r["note"]] for r in ROWS if r["mark"] == "✗"]), ""]
    parts += ["## 各能力调用文档", ""]
    parts += ["| 能力 | 文档 |", "| --- | --- |"]
    for pg in PAGES:
        parts.append(f"| {pg['title'].replace('PHP SDK', '').rstrip()} | [{pg['title']}]({quote(pg['file'])}) |")
    parts.append("")
    return polish("\n".join(parts))

def quote(name):
    return name.replace("#", "%23").replace(" ", "%20")

# 每页的 CLI 验证命令
CLI = {
    "11": 'php bin/dashscope asr --audio speech_16k.pcm --model qwen-audio-3.1-asr-flash-streaming',
    "12": 'php bin/dashscope asr --audio speech_16k.pcm --model paraformer-realtime-v2',
    "13": 'php bin/dashscope tts --text "你好。" --output out.wav --model qwen-audio-3.1-tts-flash',
    "14": 'php bin/dashscope sambert --text "你好。" --output out.wav --model sambert-zhichu-v1',
    "15": 'php bin/dashscope filetrans --model fun-asr --file-url https://example.com/a.wav',
    "16": 'php bin/dashscope filetrans --model paraformer-v2 --file-url https://example.com/a.wav',
    "17": 'php bin/dashscope flash --audio https://example.com/a.wav --model qwen-audio-3.1-asr-flash',
    "18": 'php bin/dashscope chat --audio ask16k.pcm --output response.pcm',
    "19": 'php bin/dashscope translate --audio ask16k.pcm --source zh --target en',
    "20": 'php bin/dashscope live --audio ask16k.pcm --output response_24k.pcm',
}

def main():
    OUT.mkdir(parents=True, exist_ok=True)
    files = {}
    for pg in PAGES:
        pg["file"] = f"{pg['num']}-{pg['title']}.md"
        pg["cli"] = CLI[pg["num"]]
        files[pg["file"]] = render_page(pg)
    files["00-PHP SDK 接入与通用约定.md"] = render_public()
    problems = []
    for name, text in files.items():
        (OUT / name).write_text(text)
        if text.count("```") % 2:
            problems.append(f"{name}: 围栏不配平")
        outside = re.sub(r"```.*?```", "", text, flags=re.S)
        outside = "\n".join(l for l in outside.splitlines() if not l.startswith("|"))
        outside = re.sub(r"`[^`\n]*`", "", outside)  # 行内代码里的 --flag 是合法引用
        if re.search(r"--[a-z][a-z-]+", outside):
            problems.append(f"{name}: 正文残留 CLI 开关 {re.findall(r'--[a-z][a-z-]+', outside)[:3]}")
        if re.search(r"实测|真机|demo(?!\w)|TODO|FIXME|C#|C\+\+", outside):
            problems.append(f"{name}: 内部口吻残留")
        # 表头之后一行都没有 = 抽取器空转，必须挡下来（曾经静默出过 17 张空表）
        tbls = text.splitlines()
        for i in range(len(tbls) - 1):
            if re.fullmatch(r"\|( :?-{2,}:? \|)+", tbls[i]) and not tbls[i + 1].startswith("|"):
                problems.append(f"{name} 第 {i + 1} 行: 空表格")
        # 接口声明块：逐行须是 public function 签名（不跑 php -l——非完整脚本）
        for i, block in enumerate(re.findall(r"```php-decl\n(.*?)```", text, re.S)):
            for line in block.strip().splitlines():
                if line.strip() and not re.match(r"^(public function.+|//.*|[\w\\?|, ]*\$\w+.*)$", line.strip()):
                    problems.append(f"{name} 声明块{i}: 非法签名行 {line[:60]!r}")
        # 每个可执行 php 样例做语法检查
        for i, code in enumerate(re.findall(r"```php\n(.*?)```", text, re.S)):
            with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False) as f:
                f.write("<?php\n" + code)
                tmp = f.name
            r = subprocess.run(["php", "-l", tmp], capture_output=True, text=True)
            if r.returncode:
                problems.append(f"{name} 样例{i}: php -l 失败: {r.stdout.strip()[:120]}")
            Path(tmp).unlink(missing_ok=True)
    # 覆盖率：清单里每个名字都要出现在某个页面
    all_text = "\n".join(files.values())
    missing = [r["model"] for r in ROWS if f"`{r['model']}`" not in all_text]
    if missing:
        problems.append(f"清单名字缺归属页: {missing}")
    # 每能力页硬门禁：主类接口条目、回调、示例代码不许为空（18 页曾整节空着静默出厂），
    # 内部测试钩子不许泄漏进客户文档。
    for pg in PAGES:
        text = files[pg["file"]]
        main_cls = re.search(rf"### {pg['cls'][1]}\n(.*?)(?=\n### |\Z)", text, re.S)
        if not main_cls or "####" not in main_cls.group(1):
            problems.append(f"{pg['file']}: 主类 {pg['cls'][1]} 的接口条目为空")
        sm = re.search(r"## 示例代码\n(.*?)(?=\n## )", text, re.S)
        if not sm or "```php" not in sm.group(1):
            problems.append(f"{pg['file']}: 示例代码节为空")
        if re.search(r"^#### (?:build[A-Z]\w*|formatUsage)$", text, re.M):
            problems.append(f"{pg['file']}: 内部测试钩子泄漏进客户文档")
    n = len(files)
    print(f"  写出 {OUT} 共 {n} 篇")
    if problems:
        for p in problems:
            print("  ✗", p)
        sys.exit(1)
    print(f"  自检通过：{n} 篇；清单 {len(ROWS)} 行全覆盖；样例语法全部 ok")

if __name__ == "__main__":
    main()
