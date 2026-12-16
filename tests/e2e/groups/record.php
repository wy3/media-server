<?php

declare(strict_types=1);

/**
 * 录像进程 E2E 测试组：control 任务调度 / 多 worker 单 owner / 按流录像开关 / 故障重派 / 回放。
 *
 * 覆盖：
 *   1. 开关关闭 → 不录像（无分段文件、无索引）
 *   2. 开关开启 → 录像（分段落盘、索引写入、ffprobe 校验 H.264 + AAC、ffmpeg 全量解码）
 *   3. 多 worker 单 owner（只有一个 worker 接受任务）
 *   4. owner 故障重派（epoch 递增）
 *   5. playback 进程池回放（HTTP 200、ffprobe 校验、全量解码）
 *
 * 前置：WSL/Linux，ffmpeg / ffprobe 可用。
 * 用法（WSL）：php tests/e2e/groups/record.php
 *             php tests/e2e/run.php record
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

e2e_init_work();

// ── 环境准备：清空录像目录 ──
foreach (glob(E2E_RECORD_DIR . "/*") as $f) {
    if (is_dir($f)) {
        foreach (glob($f . "/*") as $sub) @unlink($sub);
        @rmdir($f);
    } else {
        @unlink($f);
    }
}

/**
 * 某 path 的分段文件列表（与 RecorderManager::sanitizePath 一致：/live/x → live_x）。
 *
 * @param string $path 流路径
 */
function segments(string $path): array
{
    $dir = E2E_RECORD_DIR . "/" . str_replace("/", "_", ltrim($path, "/"));
    return is_dir($dir) ? (glob($dir . "/*.mp4") ?: []) : [];
}

/**
 * 等待分段落盘（返回稳定后的文件列表）。
 *
 * @param string $path 流路径
 * @param int $count 期望数量
 */
function wait_segments(string $path, int $count, float $timeout = 20.0): array
{
    $got = [];
    e2e_wait_until(function () use ($path, $count, &$got) {
        $got = segments($path);
        return count($got) >= $count;
    }, $timeout, "segments for $path not ready (got " . count($got) . ")");
    usleep(500000);
    return segments($path);
}

/**
 * 录像索引查询。
 *
 * @param string $sql SQL
 */
function db_rows(string $sql): array
{
    $db = E2E_RECORD_DIR . "/recordings.db";
    if (!is_file($db)) return [];
    $pdo = new PDO("sqlite:" . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 设置按流录像开关。
 *
 * @param string $path 流路径
 * @param bool $enabled 是否录像
 */
function set_switch(string $path, bool $enabled): void
{
    $r = e2e_reg_request("admin.record.set", ["path" => $path, "enabled" => $enabled]);
    if ($r === null || !($r["ok"] ?? false)) {
        e2e_fail("admin.record.set failed for $path");
    }
}

/**
 * HTTP 下载回放，返回 [状态码, 字节数]。
 *
 * @param string $path 流路径
 * @param int $start 起始毫秒
 * @param int $end 结束毫秒
 * @param string $out 输出文件
 */
function playback(string $path, int $start, int $end, string $out): array
{
    $url = "http://127.0.0.1:" . E2E_PLAYBACK_PORT . "/playback/" . ltrim($path, "/") . "?start={$start}&end={$end}";
    $ctx = stream_context_create(["http" => ["timeout" => 30, "ignore_errors" => true]]);
    $data = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match("/HTTP\/\S+\s+(\d+)/", $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    if ($data !== false) file_put_contents($out, $data);
    return [$status, strlen((string)$data)];
}

// ── 启动服务 ──
echo "== 启动服务 ==\n";
e2e_start_proc("control", ["control", (string)E2E_CONTROL_PORT, "127.0.0.1"], [
    "MP_REGISTRY_DB" => E2E_RECORD_DIR . "/registry.db",
]);
e2e_start_proc("ingest", [
    "ingest", (string)E2E_RTMP_PUSH_PORT, (string)E2E_HTTP_PUSH_PORT, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1", "127.0.0.1",
]);
e2e_start_proc("record1", ["record", E2E_RECORD_DIR, "127.0.0.1:" . E2E_CONTROL_PORT, "1"]);
e2e_start_proc("record2", ["record", E2E_RECORD_DIR, "127.0.0.1:" . E2E_CONTROL_PORT, "2"]);
e2e_start_proc("playback", ["playback", (string)E2E_PLAYBACK_PORT, "127.0.0.1", E2E_RECORD_DIR]);

try {
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PUSH_PORT);
    e2e_wait_port(E2E_PLAYBACK_PORT);
    e2e_wait_until(function () {
        return str_contains(e2e_log("record1"), "Start success") && str_contains(e2e_log("record2"), "Start success");
    }, 15, "record workers not started");
    // 等 worker 完成 record.register
    e2e_wait_until(function () {
        return str_contains(e2e_log("record1"), "handshake ok") && str_contains(e2e_log("record2"), "handshake ok");
    }, 10, "record workers not registered");
    echo "  services ready\n";

    // ── 用例 1：开关关闭 → 不录像 ──
    echo "== 用例 1: 关闭录像后推流 ==\n";
    $p1 = "/live/flow_off";
    set_switch($p1, false);
    e2e_push($p1, ["codec" => "h264", "video" => true, "audio" => false, "duration" => 4], E2E_RTMP_PUSH_PORT, "rtmp");
    sleep(2);
    e2e_check("关闭后无分段文件", segments($p1) === [], json_encode(segments($p1)));
    $rows = db_rows("select * from segments where stream_path=" . (new PDO("sqlite::memory:"))->quote($p1));
    e2e_check("关闭后索引无记录", count($rows) === 0, "rows=" . count($rows));

    // ── 用例 2：开关开启 → 录像 ──
    echo "== 用例 2: 开启录像后推流 ==\n";
    $p2 = "/live/flow_on";
    set_switch($p2, true);
    e2e_push($p2, ["codec" => "h264", "video" => true, "audio" => true, "duration" => 6], E2E_RTMP_PUSH_PORT, "rtmp");
    $segs = wait_segments($p2, 1);
    e2e_check("开启后生成分段", count($segs) >= 1, "segments=" . count($segs));
    $tracks = e2e_probe($segs[0]);
    e2e_check("分段含 H.264", ($tracks["video"] ?? "") === "h264", json_encode($tracks));
    e2e_check("分段含 AAC", ($tracks["audio"] ?? "") === "aac", json_encode($tracks));
    $decodeErrors = e2e_decode_errors($segs[0]);
    e2e_check("分段可全量解码", $decodeErrors === 0, "errors={$decodeErrors}");
    $rows = db_rows("select * from segments where stream_path=" . (new PDO("sqlite::memory:"))->quote($p2));
    e2e_check("索引写入成功", count($rows) >= 1, "rows=" . count($rows));

    // ── 用例 3：多 worker 单 owner ──
    echo "== 用例 3: 多 worker 单 owner ==\n";
    $p3 = "/live/flow_owner";
    e2e_push($p3, ["codec" => "h264", "video" => true, "audio" => false, "duration" => 5], E2E_RTMP_PUSH_PORT, "rtmp");
    $segs = wait_segments($p3, 1);
    e2e_check("仅一份分段文件", count($segs) === 1, "segments=" . count($segs));
    $t1 = e2e_log("record1");
    $t2 = e2e_log("record2");
    $owners = (str_contains($t1, "task accepted $p3@") ? 1 : 0) + (str_contains($t2, "task accepted $p3@") ? 1 : 0);
    e2e_check("只有一个 worker 接受任务", $owners === 1, "owners=" . $owners);

    // ── 用例 4：故障重派 ──
    echo "== 用例 4: owner 故障重派 ==\n";
    $p4 = "/live/flow_failover";
    $spec4 = ["codec" => "h264", "video" => true, "audio" => false, "duration" => 55];
    $cmd = e2e_ffmpeg_push_cmd($spec4, "rtmp://127.0.0.1:" . E2E_RTMP_PUSH_PORT . $p4);
    $desc = [1 => ["file", E2E_LOG_DIR . "/ffmpeg4.log", "a"], 2 => ["file", E2E_LOG_DIR . "/ffmpeg4.log", "a"]];
    $p4proc = proc_open($cmd, $desc, $pipes);
    if (!is_resource($p4proc)) e2e_fail("ffmpeg4 start failed");
    try {
        e2e_wait_until(function () use ($p4) {
            return str_contains(e2e_log("record1"), "task accepted $p4@") || str_contains(e2e_log("record2"), "task accepted $p4@");
        }, 12, "no worker accepted failover task");
        $owner = str_contains(e2e_log("record1"), "task accepted $p4@") ? "record1" : "record2";
        echo "  owner={$owner}\n";
        $taskId = null;
        if (preg_match("#task accepted (" . preg_quote($p4, "#") . "@\S+) epoch=1#", e2e_log($owner), $m)) {
            $taskId = $m[1];
        }
        if ($taskId === null) e2e_fail("cannot find failover taskId");
        // record.task.failed 是 fire-and-forget（mid=0），不等回复
        $s = @fsockopen("127.0.0.1", E2E_CONTROL_PORT, $e, $es, 2);
        if ($s === false) e2e_fail("cannot connect to control for task.failed");
        fwrite($s, json_encode(["mid" => 0, "op" => "hello", "role" => "admin"]) . "\n");
        usleep(100000);
        fwrite($s, json_encode(["mid" => 0, "op" => "record.task.failed", "taskId" => $taskId, "epoch" => 1, "reason" => "TEST_SIMULATED"]) . "\n");
        usleep(100000);
        fclose($s);
        e2e_wait_until(function () use ($p4) {
            $t = e2e_log("record1") . e2e_log("record2");
            return str_contains($t, "task accepted $p4@") && str_contains($t, "epoch=2");
        }, 20, "task not reassigned with epoch=2");
        e2e_check("故障后重派 epoch=2", true);
    } finally {
        if (is_resource($p4proc)) {
            proc_terminate($p4proc);
            proc_close($p4proc);
        }
    }

    // ── 用例 5：playback 进程池回放 ──
    echo "== 用例 5: playback 进程池回放 ==\n";
    $rows = db_rows("select * from segments where stream_path=" . (new PDO("sqlite::memory:"))->quote($p2) . " order by start asc");
    if (!$rows) e2e_fail("no segments for playback");
    $start = (int)$rows[0]["start"];
    $end = (int)$rows[0]["end"];
    $out = E2E_WORK . "/playback.mp4";
    [$status, $size] = playback($p2, $start, $end, $out);
    e2e_check("回放 HTTP 200", $status === 200, "status={$status}");
    e2e_check("回放响应非空", $size > 0, "size={$size}");
    if ($size > 0) {
        $tracks = e2e_probe($out);
        e2e_check("回放含 H.264", ($tracks["video"] ?? "") === "h264", json_encode($tracks));
        e2e_check("回放含 AAC", ($tracks["audio"] ?? "") === "aac", json_encode($tracks));
        $err = e2e_decode_errors($out);
        e2e_check("回放可全量解码", $err === 0, "errors={$err}");
    }
} catch (Throwable $e) {
    e2e_error($e->getMessage());
} finally {
    e2e_stop_all();
}

$failures = $GLOBALS["e2e_failures"];
echo $failures === 0 ? "ALL CASES PASSED\n" : "{$failures} FAILURE(S)\n";
if (realpath($_SERVER["SCRIPT_FILENAME"]) === realpath(__FILE__)) {
    exit($failures === 0 ? 0 : 1);
}
