<?php

declare(strict_types=1);

/**
 * 推流 E2E 测试组：RTMP / HTTP-FLV / WS-FLV 三种推流方式 × H.264 / H.265 编码。
 *
 * 每种组合验证：
 *   1. 推流期间 control 注册表出现该流（admin.list）
 *   2. ingest 日志记录流创建
 *   3. HTTP-FLV / WS-FLV 路径 ingest 记录序列头（AVC / HEVC）
 *      （RTMP 路径解析序列头但不打该日志，由 pull 组校验媒体面）
 *
 * 前置：WSL/Linux，ffmpeg 6.x+。
 * 用法（WSL）：php tests/e2e/groups/push.php
 *             php tests/e2e/run.php push
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

e2e_init_work();

// ── 启动服务：一次性拉起全套（start.php 统一管理进程生命周期） ──
echo "== 启动服务 ==\n";
e2e_start_all();
try {
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PUSH_PORT);
    e2e_wait_port(E2E_HTTP_PUSH_PORT);
    echo "  services ready\n";

    // ── 用例矩阵：推流方式 × 编码 ──
    $CASES = [
        ["name" => "rtmp_h264", "mode" => "rtmp", "codec" => "h264", "video" => true, "audio" => true, "duration" => 5],
        ["name" => "rtmp_h265", "mode" => "rtmp", "codec" => "h265", "video" => true, "audio" => true, "duration" => 5],
        ["name" => "httpflv_h264", "mode" => "http", "codec" => "h264", "video" => true, "audio" => true, "duration" => 5],
        ["name" => "httpflv_h265", "mode" => "http", "codec" => "h265", "video" => true, "audio" => true, "duration" => 5],
        ["name" => "wsflv_h264", "mode" => "ws", "codec" => "h264", "video" => true, "audio" => true, "duration" => 3],
        ["name" => "wsflv_h265", "mode" => "ws", "codec" => "h265", "video" => true, "audio" => true, "duration" => 3],
    ];

    foreach ($CASES as $case) {
        $name = $case["name"];
        echo "==== [{$name}] {$case["mode"]} 推流 {$case["codec"]} ====\n";
        $path = "/live/e2e_" . $name;
        try {
            $during = function () use ($path) {
                e2e_wait_until(function () use ($path) {
                    $r = e2e_reg_request("admin.list");
                    return in_array($path, e2e_reg_stream_paths($r), true);
                }, 10, "stream not registered: " . $path);
            };
            if ($case["mode"] === "ws") {
                e2e_push_wsflv_case($path, $case, $during);
            } else {
                e2e_push($path, $case, $case["mode"] === "rtmp" ? E2E_RTMP_PUSH_PORT : E2E_HTTP_PUSH_PORT, $case["mode"], $during);
            }
            e2e_check("注册表出现 {$path}", true);

            $log = e2e_log("ingest");
            if ($case["mode"] === "rtmp") {
                // RTMP 推流走 RtmpInvokeHandlerTrait::onPublish，日志是 [rtmp publish] + streamName
                // streamName 不含 app 前缀（app=live 单独记录）
                $name = basename($path);
                e2e_check("ingest 记录流创建", str_contains($log, '[rtmp publish]') && str_contains($log, '"streamName":"' . $name . '"'), "log missing rtmp publish for $path");
            } else {
                e2e_check("ingest 记录流创建", str_contains($log, "stream " . $path . " created") || str_contains($log, "publisher " . $path), "log missing stream created");
            }

            // 序列头日志：仅 FlvPublisherStream（HTTP-FLV / WS-FLV）记录；按路径匹配避免命中历史用例
            if ($case["mode"] !== "rtmp") {
                $seq = $path . " recv " . ($case["codec"] === "h265" ? "hevc" : "avc") . " sequence";
                e2e_check("ingest 记录 " . ($case["codec"] === "h265" ? "HEVC" : "AVC") . " 序列头", str_contains($log, $seq), "log missing: " . $seq);
            }
        } catch (Throwable $e) {
            e2e_error($e->getMessage());
        }
        echo "\n";
    }
} finally {
    e2e_stop_all();
}

$failures = $GLOBALS["e2e_failures"];
echo $failures === 0 ? "ALL " . count($CASES) . " CASE(S) PASSED\n" : "{$failures} FAILURE(S)\n";
if (realpath($_SERVER["SCRIPT_FILENAME"]) === realpath(__FILE__)) {
    exit($failures === 0 ? 0 : 1);
}
