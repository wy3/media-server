<?php

declare(strict_types=1);

/**
 * 自动拉流（relay）E2E 测试组：远端 HTTP-FLV 源 → relay 拉流 → 本地流注册 → 本地拉流校验。
 *
 * 覆盖：
 *   1. 本地 HTTP-FLV 源站提供 video/x-flv 流（模拟远端源）
 *   2. admin.relay.save 保存拉流配置（http-flv、autoStart=true）
 *   3. admin.relay.start 启动拉流
 *   4. 本地流路径注册到注册表（admin.list 出现）
 *   5. admin.relay.list 状态 RUNNING、视频/音频编码识别
 *   6. 从 play 端口拉本地流（HTTP-FLV）：ffprobe 校验 H.264 + AAC，ffmpeg 全量解码
 *   7. admin.relay.stop 停止拉流：本地流从注册表消失
 *
 * 前置：WSL/Linux，ffmpeg / ffprobe 可用。
 * 用法（WSL）：php tests/e2e/groups/relay.php
 *             php tests/e2e/run.php relay
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

e2e_init_work();

const E2E_ORIGIN_PORT = 28190;

// ── 生成远端 FLV 样本（H.264 + AAC，8 秒） ──
echo "== 准备远端 FLV 样本 ==\n";
$sample = E2E_SAMPLE_DIR . "/relay_origin.flv";
e2e_make_flv_sample(["codec" => "h264", "video" => true, "audio" => true, "duration" => 8], $sample);
if (!is_file($sample) || filesize($sample) < 1000) {
    fwrite(STDERR, "远端 FLV 样本生成失败: {$sample}\n");
    exit(1);
}
echo "  sample: " . filesize($sample) . " bytes\n";

// ── 启动本地源站（独立进程，模拟远端 HTTP-FLV 直播源） ──
$originCmd = escapeshellarg(PHP_BINARY) . " " . escapeshellarg(E2E_BASE . "/lib/flv_origin.php")
    . " " . E2E_ORIGIN_PORT . " " . escapeshellarg($sample) . " 8";
$originDesc = [1 => ["file", E2E_LOG_DIR . "/origin.log", "w"], 2 => ["file", E2E_LOG_DIR . "/origin.log", "a"]];
$originProc = proc_open($originCmd, $originDesc, $originPipes);
if (!is_resource($originProc)) {
    fwrite(STDERR, "origin start failed\n");
    exit(1);
}
$GLOBALS["e2e_procs"]["origin"] = $originProc;

// ── 启动服务：control + relay + play ──
echo "== 启动服务 ==\n";
e2e_start_proc("control", ["control", (string)E2E_CONTROL_PORT, "127.0.0.1"], [
    "MP_REGISTRY_DB" => E2E_RECORD_DIR . "/registry.db",
]);
e2e_start_proc("relay", ["relay", "127.0.0.1:" . E2E_CONTROL_PORT]);
e2e_start_proc("play", [
    "play", (string)E2E_RTMP_PULL_PORT, (string)E2E_HTTP_PULL_PORT, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1", "127.0.0.1",
]);

try {
    e2e_wait_port(E2E_ORIGIN_PORT);
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PULL_PORT);
    e2e_wait_port(E2E_HTTP_PULL_PORT);
    e2e_wait_until(function () {
        return str_contains(e2e_log("relay"), "Start success");
    }, 15, "relay worker not started");
    sleep(2);
    echo "  services ready\n";

    $sourceId = "e2e_relay_src";
    $localPath = "/live/e2e_relay_local";
    $originUrl = "http://127.0.0.1:" . E2E_ORIGIN_PORT . "/live/origin.flv";

    // ── 用例 1：保存拉流配置 ──
    echo "== 用例 1: 保存拉流配置 ==\n";
    $save = e2e_reg_request("admin.relay.save", ["source" => [
        "id" => $sourceId,
        "name" => "e2e-relay",
        "type" => "http-flv",
        "url" => $originUrl,
        "localPath" => $localPath,
        "autoStart" => true,
        "audioPolicy" => "use",
    ]]);
    e2e_check("admin.relay.save 成功", $save !== null && ($save["ok"] ?? false) === true, json_encode($save));

    // ── 用例 2：启动拉流 ──
    echo "== 用例 2: 启动拉流 ==\n";
    $start = e2e_reg_request("admin.relay.start", ["id" => $sourceId]);
    e2e_check("admin.relay.start 成功", $start !== null && ($start["ok"] ?? false) === true, json_encode($start));

    // ── 用例 3：本地流注册到注册表 ──
    echo "== 用例 3: 本地流注册 ==\n";
    e2e_wait_until(function () use ($localPath) {
        $r = e2e_reg_request("admin.list");
        return in_array($localPath, e2e_reg_stream_paths($r), true);
    }, 20, "local stream not registered: " . $localPath);
    e2e_check("本地流路径注册到注册表", true);

    // ── 用例 4：拉流状态与编码识别 ──
    echo "== 用例 4: 拉流状态 ==\n";
    e2e_wait_until(function () use ($sourceId) {
        $r = e2e_reg_request("admin.relay.list");
        foreach (($r["sources"] ?? []) as $s) {
            if (($s["id"] ?? "") === $sourceId) {
                return ($s["status"] ?? "") === "RUNNING"
                    && ($s["videoCodecName"] ?? "") === "H264"
                    && ($s["audioCodecName"] ?? "") === "AAC";
            }
        }
        return false;
    }, 25, "relay source not RUNNING with codecs");
    $r = e2e_reg_request("admin.relay.list");
    $src = null;
    foreach (($r["sources"] ?? []) as $s) {
        if (($s["id"] ?? "") === $sourceId) {
            $src = $s;
        }
    }
    e2e_check("relay 状态 RUNNING", ($src["status"] ?? "") === "RUNNING", json_encode($src));
    e2e_check("relay 识别视频编码 H264", ($src["videoCodecName"] ?? "") === "H264", json_encode($src["videoCodecName"] ?? null));
    e2e_check("relay 识别音频编码 AAC", ($src["audioCodecName"] ?? "") === "AAC", json_encode($src["audioCodecName"] ?? null));

    // ── 用例 5：从 play 端口拉本地流校验 ──
    echo "== 用例 5: 本地拉流校验 ==\n";
    $out = E2E_WORK . "/relay_pull.flv";
    $probeFile = E2E_WORK . "/relay_pull.mp4";
    [$status, $size] = e2e_pull_httpflv($localPath, $out);
    e2e_check("本地拉流 HTTP 200", $status === 200, "status={$status}");
    e2e_check("拉流产物非空", $size > 0, "size={$size}");
    if ($size > 0) {
        $cmd = "ffmpeg -y -loglevel error -f flv -i " . escapeshellarg($out)
            . " -c copy " . escapeshellarg($probeFile) . " 2>&1";
        exec($cmd, $o, $code);
        if ($code !== 0) {
            e2e_fail("flv remux failed: " . implode("\n", $o));
        }
        $tracks = e2e_probe($probeFile);
        e2e_check("视频轨道 = h264", ($tracks["video"] ?? "") === "h264", json_encode($tracks));
        e2e_check("音频轨道 = aac", ($tracks["audio"] ?? "") === "aac", json_encode($tracks));
        $errs = e2e_decode_errors($probeFile);
        e2e_check("全量解码无错误", $errs === 0, "errors={$errs}");
    }
    @unlink($out);
    @unlink($probeFile);

    // ── 用例 6：停止拉流 ──
    echo "== 用例 6: 停止拉流 ==\n";
    $stop = e2e_reg_request("admin.relay.stop", ["id" => $sourceId]);
    e2e_check("admin.relay.stop 成功", $stop !== null && ($stop["ok"] ?? false) === true, json_encode($stop));
    e2e_wait_until(function () use ($localPath) {
        $r = e2e_reg_request("admin.list");
        return !in_array($localPath, e2e_reg_stream_paths($r), true);
    }, 10, "local stream still registered after stop");
    e2e_check("停止后本地流从注册表消失", true);
} catch (Throwable $e) {
    e2e_error($e->getMessage());
} finally {
    e2e_stop_all();
    @unlink($sample);
}

$failures = $GLOBALS["e2e_failures"];
echo $failures === 0 ? "ALL CASES PASSED\n" : "{$failures} FAILURE(S)\n";
if (realpath($_SERVER["SCRIPT_FILENAME"]) === realpath(__FILE__)) {
    exit($failures === 0 ? 0 : 1);
}
