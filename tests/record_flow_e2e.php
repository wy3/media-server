<?php

declare(strict_types=1);

/**
 * 录像全链路集成测试。
 *
 * 覆盖：control 任务调度 / 多 worker 单 owner / 按流录像开关 /
 *       故障重派 / playback 进程池回放。
 *
 * 前置：
 *   - 必须在 WSL / Linux 下运行（本项目所有操作约定在 WSL，Windows 下禁止跑）
 *   - ffmpeg / ffprobe 可用，端口空闲；脚本自动启停所有进程
 * 用法（WSL）：php tests/record_flow_e2e.php
 */

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

const RTMP_PORT = 19335;
const INGEST_HTTP_PORT = 18181;
const REGISTRY_PORT = 19090;
const PLAYBACK_PORT = 18083;

const BASE = __DIR__ . '/..';
const WORK = __DIR__ . '/tmp/flow';
const RECORD_DIR = WORK . '/record';
const LOG_DIR = WORK . '/logs';

/** @var array<string, resource> name => process */
$procs = [];
$failures = 0;

// ── 环境准备 ──
@mkdir(WORK, 0777, true);
@mkdir(LOG_DIR, 0777, true);
cleanupRecordDir();
foreach (glob(LOG_DIR . '/*.log') as $f) @unlink($f);

function cleanupRecordDir(): void
{
    if (!is_dir(RECORD_DIR)) {
        @mkdir(RECORD_DIR, 0777, true);
        return;
    }
    foreach (glob(RECORD_DIR . '/*') as $f) {
        if (is_dir($f)) {
            foreach (glob($f . '/*') as $sub) @unlink($sub);
            @rmdir($f);
        } else {
            @unlink($f);
        }
    }
}

/**
 * 启动一个 worker 进程。
 *
 * @param string $name   进程标识（同时用于日志文件名）
 * @param array $args    worker.php 参数（第一个是角色）
 */
function startProc(string $name, array $args, array $env = []): void
{
    global $procs;
    $cmd = array_merge([PHP_BINARY, BASE . '/worker.php', 'start'], $args);
    $log = LOG_DIR . '/' . $name . '.log';
    $desc = [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']];
    $vars = array_merge($_ENV, $env, ['MP_WORKER_PID_FILE' => LOG_DIR . '/' . $name . '.pid']);
    $proc = proc_open(implode(' ', array_map('escapeshellarg', $cmd)), $desc, $pipes, null, $vars);
    if (!is_resource($proc)) fail("start $name failed");
    $procs[$name] = $proc;
}

function stopProc(string $name): void
{
    global $procs;
    if (!isset($procs[$name])) return;
    proc_terminate($procs[$name]);
    unset($procs[$name]);
}

function logText(string $name): string
{
    $file = LOG_DIR . '/' . $name . '.log';
    return is_file($file) ? (string)file_get_contents($file) : '';
}

function waitPort(int $port, float $timeout = 15.0): void
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.3);
        if ($s !== false) { fclose($s); return; }
        usleep(200000);
    }
    fail("port $port not ready");
}

function waitUntil(callable $cond, float $timeout, string $msg): void
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        if ($cond()) return;
        usleep(200000);
    }
    fail($msg);
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    if ($ok) { echo "  PASS  $name\n"; return; }
    $failures++;
    echo "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n";
}

function fail(string $msg): void { throw new RuntimeException($msg); }

/** control registry socket 单次请求 */
function regRequest(array $msg): ?array
{
    $s = @fsockopen('127.0.0.1', REGISTRY_PORT, $e, $es, 2);
    if ($s === false) return null;
    stream_set_timeout($s, 3);
    fwrite($s, json_encode(['mid' => 0, 'op' => 'hello', 'role' => 'admin']) . "\n");
    // 读到 mid=0 的 hello 回复（跳过可能的 notify 推送）
    $deadline = microtime(true) + 3;
    while (microtime(true) < $deadline) {
        $line = fgets($s);
        if (!is_string($line)) break;
        $r = json_decode(trim($line), true);
        if (is_array($r) && !isset($r['op']) && (int)($r['mid'] ?? -1) === 0) break;
    }
    fwrite($s, json_encode(array_merge(['mid' => 1], $msg)) . "\n");
    // 读到 mid=1 的回复
    $deadline = microtime(true) + 3;
    while (microtime(true) < $deadline) {
        $line = fgets($s);
        if (!is_string($line)) break;
        $r = json_decode(trim($line), true);
        if (is_array($r) && !isset($r['op']) && (int)($r['mid'] ?? -1) === 1) {
            fclose($s);
            return $r;
        }
    }
    fclose($s);
    return null;
}

function setSwitch(string $path, bool $enabled): void
{
    $r = regRequest(['op' => 'admin.record.set', 'path' => $path, 'enabled' => $enabled]);
    if ($r === null || !($r['ok'] ?? false)) fail("admin.record.set failed for $path");
}

/** 推流（阻塞等待结束） */
function push(string $path, int $seconds, bool $audio = true): void
{
    $cmd = 'ffmpeg -y -loglevel error -re -f lavfi -i "testsrc2=size=320x240:rate=25" '
        . ($audio ? '-re -f lavfi -i "sine=frequency=440:sample_rate=44100" ' : '')
        . '-t ' . $seconds . ' -c:v libx264 -preset ultrafast -tune zerolatency -g 25 -pix_fmt yuv420p '
        . ($audio ? '-c:a aac -b:a 64k -ar 44100 ' : '-an ')
        . '-f flv ' . escapeshellarg('rtmp://127.0.0.1:' . RTMP_PORT . $path);
    $desc = [1 => ['file', LOG_DIR . '/ffmpeg.log', 'a'], 2 => ['file', LOG_DIR . '/ffmpeg.log', 'a']];
    $p = proc_open($cmd, $desc, $pipes);
    if (!is_resource($p)) fail('ffmpeg start failed');
    $st = proc_get_status($p);
    $deadline = microtime(true) + $seconds + 20;
    while ($st['running'] && microtime(true) < $deadline) {
        usleep(200000);
        $st = proc_get_status($p);
    }
    if ($st['running']) proc_terminate($p);
}

/** 某 path 的分段文件列表 */
function segments(string $path): array
{
    $dir = RECORD_DIR . '/' . str_replace('/', '_', ltrim($path, '/'));
    return is_dir($dir) ? (glob($dir . '/*.mp4') ?: []) : [];
}

function waitSegments(string $path, int $count, float $timeout = 20.0): array
{
    $got = [];
    waitUntil(function () use ($path, $count, &$got) {
        $got = segments($path);
        return count($got) >= $count;
    }, $timeout, "segments for $path not ready (got " . count($got) . ")");
    // 等文件稳定（录像进程 finalize 完成）
    usleep(500000);
    return segments($path);
}

function dbRows(string $sql): array
{
    $db = RECORD_DIR . '/recordings.db';
    if (!is_file($db)) return [];
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** HTTP 下载回放，返回 [status, size] */
function playback(string $path, int $start, int $end, string $out): array
{
    $url = 'http://127.0.0.1:' . PLAYBACK_PORT . '/playback/' . ltrim($path, '/') . "?start=$start&end=$end";
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]);
    $data = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    if ($data !== false) file_put_contents($out, $data);
    return [$status, strlen((string)$data)];
}

function probe(string $file): array
{
    $cmd = 'ffprobe -v error -show_entries stream=codec_name -of csv=p=0 ' . escapeshellarg($file);
    $out = shell_exec($cmd) ?: '';
    return array_values(array_filter(array_map('trim', explode("\n", $out))));
}

function decodeErrors(string $file): string
{
    $cmd = 'ffmpeg -v error -i ' . escapeshellarg($file) . ' -f null - 2>&1';
    return trim((string)shell_exec($cmd));
}

/** 清理并把自身从进程表移除的 finally */
function shutdown(): void
{
    global $procs;
    foreach (array_keys($procs) as $name) stopProc($name);
}
register_shutdown_function('shutdown');

try {
    echo "== 启动服务 ==\n";
    startProc('control', ['control', (string)REGISTRY_PORT, '127.0.0.1'], ['MP_REGISTRY_DB' => RECORD_DIR . '/registry.db']);
    startProc('ingest', ['ingest', (string)RTMP_PORT, (string)INGEST_HTTP_PORT, '127.0.0.1:' . REGISTRY_PORT, '127.0.0.1', '127.0.0.1']);
    startProc('record1', ['record', RECORD_DIR, '127.0.0.1:' . REGISTRY_PORT, '1']);
    startProc('record2', ['record', RECORD_DIR, '127.0.0.1:' . REGISTRY_PORT, '2']);
    startProc('playback', ['playback', (string)PLAYBACK_PORT, '127.0.0.1', RECORD_DIR]);
    waitPort(REGISTRY_PORT);
    waitPort(RTMP_PORT);
    waitPort(PLAYBACK_PORT);
    // 等两个录像 worker 启动并完成注册（日志出现 [ok] 后再留 2s 给 register）
    waitUntil(function () {
        return str_contains(logText('record1'), 'Start success') && str_contains(logText('record2'), 'Start success');
    }, 15, 'record workers not started');
    sleep(2);
    echo "  services ready\n";

    // ── 用例 1：开关关闭 → 不录像 ──
    echo "== 用例 1: 关闭录像后推流 ==\n";
    $p1 = '/live/flow_off';
    setSwitch($p1, false);
    push($p1, 4, false);
    sleep(2);
    check('关闭后无分段文件', segments($p1) === [], json_encode(segments($p1)));
    $rows = dbRows("select * from segments where stream_path='" . $p1 . "'");
    check('关闭后索引无记录', count($rows) === 0, 'rows=' . count($rows));

    // ── 用例 2：开关开启 → 录像 ──
    echo "== 用例 2: 开启录像后推流 ==\n";
    $p2 = '/live/flow_on';
    setSwitch($p2, true);
    push($p2, 6, true);
    $segs = waitSegments($p2, 1);
    check('开启后生成分段', count($segs) >= 1, 'segments=' . count($segs));
    $tracks = probe($segs[0]);
    check('分段含 H.264', in_array('h264', $tracks, true), json_encode($tracks));
    check('分段含 AAC', in_array('aac', $tracks, true), json_encode($tracks));
    $rows = dbRows("select * from segments where stream_path='" . $p2 . "'");
    check('索引写入成功', count($rows) >= 1, 'rows=' . count($rows));

    // ── 用例 3：多 worker 单 owner ──
    echo "== 用例 3: 多 worker 单 owner ==\n";
    $p3 = '/live/flow_owner';
    push($p3, 5, false);
    $segs = waitSegments($p3, 1);
    check('仅一份分段文件', count($segs) === 1, 'segments=' . count($segs));
    $t1 = logText('record1');
    $t2 = logText('record2');
    $owners = (str_contains($t1, "task accepted $p3@") ? 1 : 0) + (str_contains($t2, "task accepted $p3@") ? 1 : 0);
    check('只有一个 worker 接受任务', $owners === 1, 'owners=' . $owners);

    // ── 用例 4：故障重派 ──
    echo "== 用例 4: owner 故障重派 ==\n";
    $p4 = '/live/flow_failover';
    // 找当前 owner（下一个任务会分配给负载较低的 worker，先记录两个 worker 的接受历史）
    $p = proc_open('ffmpeg -y -loglevel error -re -f lavfi -i "testsrc2=size=320x240:rate=25" -t 55 -c:v libx264 -preset ultrafast -tune zerolatency -g 25 -pix_fmt yuv420p -f flv ' . escapeshellarg('rtmp://127.0.0.1:' . RTMP_PORT . $p4),
        [1 => ['file', LOG_DIR . '/ffmpeg4.log', 'a'], 2 => ['file', LOG_DIR . '/ffmpeg4.log', 'a']], $pipes);
    if (!is_resource($p)) fail('ffmpeg4 start failed');
    waitUntil(function () use ($p4) {
        return str_contains(logText('record1'), "task accepted $p4@") || str_contains(logText('record2'), "task accepted $p4@");
    }, 12, 'no worker accepted failover task');
    $owner = str_contains(logText('record1'), "task accepted $p4@") ? 'record1' : 'record2';
    echo "  owner=$owner\n";
    // 模拟 owner 上报任务失败（真实 worker 崩溃/写盘失败会走同一条重派路径），
    // 比杀进程更稳定：不依赖 TCP 断连时序，也不会误伤其它 worker。
    $taskId = null;
    if (preg_match('#task accepted (' . preg_quote($p4, '#') . '@\S+) epoch=1#', logText($owner), $m)) {
        $taskId = $m[1];
    }
    if ($taskId === null) fail('cannot find failover taskId');
    // record.task.failed 是 fire-and-forget（mid=0），不等回复
    $s = @fsockopen('127.0.0.1', REGISTRY_PORT, $e, $es, 2);
    if ($s === false) fail('cannot connect to control for task.failed');
    fwrite($s, json_encode(['mid' => 0, 'op' => 'hello', 'role' => 'admin']) . "\n");
    usleep(100000);
    fwrite($s, json_encode(['mid' => 0, 'op' => 'record.task.failed', 'taskId' => $taskId, 'epoch' => 1, 'reason' => 'TEST_SIMULATED']) . "\n");
    usleep(100000);
    fclose($s);
    waitUntil(function () use ($p4) {
        $t = logText('record1') . logText('record2');
        return str_contains($t, "task accepted $p4@") && str_contains($t, 'epoch=2');
    }, 20, 'task not reassigned with epoch=2');
    check('故障后重派 epoch=2', true);
    if (is_resource($p)) proc_terminate($p);

    // ── 用例 5：playback 进程池回放 ──
    echo "== 用例 5: playback 进程池回放 ==\n";
    $rows = dbRows("select * from segments where stream_path='" . $p2 . "' order by start asc");
    if (!$rows) fail('no segments for playback');
    $start = (int)$rows[0]['start'];
    $end = (int)$rows[0]['end'];
    $out = WORK . '/playback.mp4';
    [$status, $size] = playback($p2, $start, $end, $out);
    check('回放 HTTP 200', $status === 200, "status=$status");
    check('回放响应非空', $size > 0, "size=$size");
    if ($size > 0) {
        $tracks = probe($out);
        check('回放含 H.264', in_array('h264', $tracks, true), json_encode($tracks));
        check('回放含 AAC', in_array('aac', $tracks, true), json_encode($tracks));
        $err = decodeErrors($out);
        check('回放可全量解码', $err === '', $err);
    }
} catch (Throwable $e) {
    $failures++;
    echo "  ERROR: " . $e->getMessage() . "\n";
}

echo $failures === 0 ? "ALL CASES PASSED\n" : "$failures FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
