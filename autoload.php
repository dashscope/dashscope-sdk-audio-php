<?php
// Copyright (c) Alibaba, Inc. and its affiliates.
/**
 * 不经 composer 时的手工装载入口：require 本文件即可 use DashScope\…
 * （composer 环境用 vendor/autoload.php，classmap 覆盖同批文件。）
 */

foreach ([
    'support.php',
    'websocket.php',
    'task_protocol.php',
    'qwen_channel.php',
    'http.php',
    'asr.php',
    'tts.php',
    'sambert.php',
    'qwen_conversation.php',
    'qwen_live.php',
    'qwen_translator.php',
    'filetrans.php',
    'flash.php',
] as $f) {
    require_once __DIR__ . '/src/' . $f;
}
