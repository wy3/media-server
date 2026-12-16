<?php

declare(strict_types=1);

/**
 * 拉流 E2E 测试组：RTMP / HTTP-FLV / WS-FLV 三种拉流方式 × H.264 / H.265 编码。
 *
 * 每种组合验证：
 *   1. 推流（HTTP-FLV 推流端口）
 *   2. 拉流：ffmpeg（RTMP）/ curl（HTTP-FLV）/ WebSocket 客户端（WS-FLV）从 play 进程拉流
 *   3. ffprobe 校验产物轨道（视频编码 + AAC 音频）
 *   4. ffmpeg 全量解码
 *
 * 前置：WSL/Linux，ffmpeg 6.x+。
 * 用法（WSL）：php tests/e2e/groups/pull.php
 *             php tests/e2e/run.php pull
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

e2e_init_work();

// ── 启动服务：control + ingest + play ──
echo "== 启动服务 ==\n";
e2e_start_proc("control", ["control", (string)E2E_CONTROL_PORT, "127.0.0.1"], [
    "MP_REGISTRY_DB" => E2E_RECORD_DIR . "/registry.db",
]);
e2e_start_proc("ingest", [
    "ingest", (string)E2E_RTMP_PUSH_PORT, (string)E2E_HTTP_PUSH_PORT, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1", "127.0.0.1",
]);
e2e_start_proc("play", [
    "play", (string)E2E_RTMP_PULL_PORT, (string)E2E_HTTP_PULL_PORT, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1", "127.0.0.1",
]);

try {
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PUSH_PORT);
    e2e_wait_port(E2E_RTMP_PULL_PORT);
    e2e_wait_port(E2E_HTTP_PULL_PORT);
    echo "  services ready\n";

    // ── 用例矩阵：拉流方式 × 编码 ──
    $CASES = [
        ["name" => "rtmp_h264", "codec" => "h264"],
        ["name" => "rtmp_h265", "codec" => "h265"],
        ["name" => "httpflv_h264", "codec" => "h264"],
        ["name" => "httpflv_h265", "codec" => "h265"],
        ["name" => "wsflv_h264", "codec" => "h264"],
        ["name" => "wsflv_h265", "codec" => "h265"],
    ];

    foreach ($CASES as $case) {
        $name = $case["name"];
        echo "==== [{$name}] {$case["codec"]} 拉流 ====\n";
        $path = "/live/e2e_pull_" . $name;
        $out = E2E_WORK . "/" . $name . ".out";
        $probeFile = E2E_WORK . "/" . $name . ".probe.mp4";
        $spec = ["codec" => $case["codec"], "video" => true, "audio" => true, "duration" => 8];
        $p = null;
        try {
            $p = e2e_push_start($path, $spec, E2E_HTTP_PUSH_PORT, "http");

            // 等本用例首帧写入 shm（ingest 日志出现本路径的序列头），
            // 确保 play 进程的 ShmStreamDirectory 布局已就绪
            $seq = $path . " recv " . ($case["codec"] === "h265" ? "hevc" : "avc") . " sequence";
            e2e_wait_until(function () use ($seq) {
                return str_contains(e2e_log("ingest"), $seq);
            }, 10, "sequence header not written: " . $path);

            if (str_starts_with($name, "rtmp_")) {
                $out .= ".mp4";
                e2e_pull_rtmp($path, $out);
            } elseif (str_starts_with($name, "httpflv_")) {
                [$status, $size] = e2e_pull_httpflv($path, $out);
                e2e_check("HTTP 拉流 200", $status === 200, "status={$status}");
                e2e_check("拉流产物非空", $size > 0, "size={$size}");
            } else {
                [$status, $size] = e2e_pull_wsflv($path, $out);
                e2e_check("WS 拉流收到数据", $size > 0, "size={$size}");
            }

            // RTMP 拉流产物是 mp4；HTTP/WS 拉流产物是 FLV 字节流，需 -f flv 转封装后再探测
            if (str_starts_with($name, "httpflv_") || str_starts_with($name, "wsflv_")) {
                $cmd = "ffmpeg -y -loglevel error -f flv -i " . escapeshellarg($out)
                    . " -c copy " . escapeshellarg($probeFile) . " 2>&1";
                exec($cmd, $o, $code);
                if ($code !== 0) {
                    e2e_fail("flv remux failed: " . implode("\n", $o));
                }
            } else {
                $probeFile = $out;
            }

            $tracks = e2e_probe($probeFile);
            $expectCodec = $case["codec"] === "h265" ? "hevc" : "h264";
            e2e_check("视频轨道 = " . $expectCodec, ($tracks["video"] ?? "") === $expectCodec, json_encode($tracks));
            e2e_check("音频轨道 = aac", ($tracks["audio"] ?? "") === "aac", json_encode($tracks));

            $errs = e2e_decode_errors($probeFile);
            e2e_check("全量解码无错误", $errs === 0, "errors={$errs}");
        } catch (Throwable $e) {
            e2e_error($e->getMessage());
        } finally {
            if ($p !== null && is_resource($p)) {
                e2e_push_wait($p, $spec);
            }
            @unlink($out);
            @unlink($probeFile);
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
