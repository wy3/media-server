<?php
/**
 * 封面截图端到端验证（WSL/Linux）：
 *   1. control 进程启动（注册表 + 封面索引）
 *   2. cover 进程启动（FFI 解码 worker）
 *   3. 模拟 ingest：向 shm 段写入序列头 + 关键帧（真实推流路径）
 *   4. control 下发 notify.cover.refresh → cover worker 解码 → 写 public/covers/
 *   5. admin.cover.set 回报 → admin.cover.list 返回封面索引
 *
 * 前置：必须在 WSL/Linux 下运行（FFI + .so）。
 * 用法（WSL）：php tests/cover_e2e.php
 */

declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use MediaServer\Utils\SharedMemoryFrameBus;
use MediaServer\Utils\StreamRegistryClient;
use MediaServer\ServerConfig;
use Workerman\Worker;

const REGISTRY_PORT = 18090;
const WORK = __DIR__ . '/tmp/cover_e2e';
const COVER_DIR = __DIR__ . '/../public/covers';

/** @var array<string, resource> name => process */
$procs = [];

function cleanup(): void
{
    global $procs;
    foreach ($procs as $name => $proc) {
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc, 15);
        }
        proc_close($proc);
    }
    $procs = [];
}

function startProc(string $name, string $cmd, array $env = []): void
{
    global $procs;
    $desc = [STDIN, STDOUT, STDERR];
    $vars = null;
    if ($env) {
        $vars = $env;
        $cmd = 'env ' . implode(' ', array_map(
            static fn($k, $v) => sprintf('%s=%s', $k, escapeshellarg($v)),
            array_keys($env),
            $env
        )) . ' ' . $cmd;
    }
    $proc = proc_open($cmd, $desc, $pipes, null, $vars, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        fwrite(STDERR, "start fail: $name\n");
        exit(1);
    }
    $procs[$name] = $proc;
}

/**
 * 同步查询 control（admin 角色），返回 JSON 回复。跳过空行/通知行。
 */
function syncQuery(string $op, array $args = []): ?array
{
    $sock = @fsockopen('127.0.0.1', REGISTRY_PORT, $errno, $errstr, 3);
    if ($sock === false) return null;
    stream_set_timeout($sock, 3);
    fwrite($sock, json_encode(['mid' => 0, 'op' => 'hello', 'role' => 'admin']) . "\n");
    // 跳过 hello 回复前的空行/通知行
    while (($line = fgets($sock)) !== false && trim($line) === '') {}
    fwrite($sock, json_encode(['mid' => 1, 'op' => $op] + $args) . "\n");
    while (($line = fgets($sock)) !== false) {
        $line = trim($line);
        if ($line === '') continue;
        $msg = json_decode($line, true);
        return is_array($msg) ? $msg : null;
    }
    return null;
}

// ── 1. control ──
@mkdir(WORK, 0777, true);
$dbFile = WORK . '/registry.db';
@unlink($dbFile);
@unlink($dbFile . '-wal');
@unlink($dbFile . '-shm');
// 清理上次运行残留的 Workerman pid 文件（否则 "already running" 拒绝启动）
@unlink(__DIR__ . '/../workerman.worker.php.pid');
startProc('control', sprintf(
    'php worker.php start control %d 127.0.0.1 %s',
    REGISTRY_PORT,
    escapeshellarg($dbFile)
), ['MP_WORKER_PID_FILE' => WORK . '/control.pid']);

// ── 2. cover worker ──
startProc('cover', sprintf(
    'php worker.php start cover 127.0.0.1:%d %s',
    REGISTRY_PORT,
    escapeshellarg(COVER_DIR)
), ['MP_WORKER_PID_FILE' => WORK . '/cover.pid']);

// 等 control 就绪
usleep(500000);

// ── 3. 模拟 ingest：写 shm 段（序列头 + 关键帧）──
$path = '/live/cam1';
$bus = new SharedMemoryFrameBus($path, 0, 0, true, 0, 0, 1);
$tmp = tempnam(sys_get_temp_dir(), 'h264_');
shell_exec(sprintf(
    'ffmpeg -y -f lavfi -i testsrc=size=640x360:rate=1 -frames:v 1 '
    . '-c:v libx264 -preset ultrafast -x264-params keyint=1:min-keyint=1 '
    . "-f h264 $tmp 2>/dev/null"
));
$annexb = file_get_contents($tmp);
unlink($tmp);
if (strlen($annexb) < 100) {
    fwrite(STDERR, "ffmpeg failed\n");
    cleanup();
    exit(1);
}

$sps = $pps = '';
$keyframe = '';
$i = 0;
$len = strlen($annexb);
while ($i < $len) {
    $start = 0;
    if (substr($annexb, $i, 4) === "\x00\x00\x00\x01") $start = 4;
    elseif (substr($annexb, $i, 3) === "\x00\x00\x01") $start = 3;
    if ($start === 0) break;
    $i += $start;
    $next = strpos($annexb, "\x00\x00\x01", $i);
    if ($next === false) $next = $len;
    $nalu = substr($annexb, $i, $next - $i);
    $type = ord($nalu[0]) & 0x1F;
    if ($type === 7) $sps = $nalu;
    elseif ($type === 8) $pps = $nalu;
    else $keyframe .= pack('N', strlen($nalu)) . $nalu;
    $i = $next;
}
$avcc = "\x01" . $sps[1] . $sps[2] . $sps[3] . "\xff"
    . "\x01" . pack('n', strlen($sps)) . $sps
    . "\x01" . pack('n', strlen($pps)) . $pps;

// shm 存的是 FLV 视频标签体（frameType+codecId / packetType / CTS 前缀），
// 必须按真实推流路径写入封装后的载荷，否则测不出解码端的剥离逻辑。
$avccFlv = "\x17\x00" . "\x00\x00\x00" . $avcc;            // keyframe + AVC + sequenceHeader
$keyframeFlv = "\x17\x01" . "\x00\x00\x00" . $keyframe;      // keyframe + AVC + NALU

$bus->write($avccFlv, true, 1, 0, 2);   // avcseq
$bus->write($keyframeFlv, true, 1, 0);  // 关键帧
$bus->close();
fwrite(STDOUT, "shm written: avcC=" . strlen($avccFlv) . "B keyframe=" . strlen($keyframeFlv) . "B\n");

// ── 4. ingest 注册流 + 手动触发封面刷新 ──
$reply = syncQuery('publish.req', ['path' => $path, 'pid' => getmypid(), 'shm' => ['arena' => 0, 'slot' => 0, 'slotsPerArena' => 1]]);
if ($reply === null || ($reply['ok'] ?? false) !== true) {
    fwrite(STDERR, "publish.req failed\n");
    cleanup();
    exit(1);
}
fwrite(STDOUT, "publish.req ok\n");

$reply = syncQuery('admin.cover.refresh', ['path' => $path]);
if ($reply === null || ($reply['ok'] ?? false) !== true) {
    fwrite(STDERR, "admin.cover.refresh failed\n");
    cleanup();
    exit(1);
}
fwrite(STDOUT, "cover refresh dispatched: " . json_encode($reply['reason'] ?? '') . "\n");

// ── 5. 轮询封面索引（cover worker 回报后 admin.cover.list 可见）──
$deadline = microtime(true) + 15.0;
$got = false;
while (microtime(true) < $deadline) {
    usleep(500000);
    $reply = syncQuery('admin.cover.list');
    if ($reply === null || ($reply['ok'] ?? false) !== true) continue;
    $covers = $reply['covers'] ?? [];
    if (isset($covers[$path])) {
        fwrite(STDOUT, "cover index: " . json_encode($covers[$path]) . "\n");
        $got = true;
        break;
    }
}

// ── 6. 校验封面文件 ──
$file = COVER_DIR . '/live_cam1.jpg';
if ($got && is_file($file)) {
    fwrite(STDOUT, "cover file ok: {$file} (" . filesize($file) . " bytes)\n");
    cleanup();
    exit(0);
}
fwrite(STDERR, "cover file missing\n");
cleanup();
exit(1);
