<?php

declare(strict_types=1);

/**
 * E2E 测试公共引导：端口常量、进程管理、断言辅助。
 *
 * 每个测试组（push/pull/admin/record/cover）自包含所需进程，
 * 使用独立端口集，避免与开发实例或测试组之间互相干扰。
 */

// ── 端口集（测试专用，与生产默认端口隔离） ──
const E2E_RTMP_PUSH_PORT = 21935;   // ingest RTMP 推流
const E2E_HTTP_PUSH_PORT = 28181;   // ingest HTTP-FLV 推流
const E2E_RTMP_PULL_PORT = 21936;   // play RTMP 拉流
const E2E_HTTP_PULL_PORT = 28080;   // play HTTP-FLV / WS-FLV 拉流
const E2E_CONTROL_PORT = 29090;     // control 注册表
const E2E_ADMIN_PORT = 28099;       // admin 管理后台
const E2E_PLAYBACK_PORT = 28082;    // playback 回放池

const E2E_BASE = __DIR__ . "/..";
const E2E_ROOT = E2E_BASE . "/../..";
const E2E_WORK = E2E_BASE . "/tmp/e2e";
const E2E_SAMPLE_DIR = E2E_WORK . "/samples";
const E2E_RECORD_DIR = E2E_WORK . "/record";
const E2E_LOG_DIR = E2E_WORK . "/logs";

/** @var array<string, resource> 进程名 => 句柄 */
$GLOBALS["e2e_procs"] = [];
$GLOBALS["e2e_failures"] = 0;

/**
 * 断言辅助：条件为真计入通过，否则记录失败。
 *
 * @param string $name 断言名称
 * @param bool $condition 断言结果
 * @param string $detail 失败时的补充信息
 */
function e2e_check(string $name, bool $condition, string $detail = ""): void
{
    if ($condition) {
        echo "  PASS  {$name}\n";
        return;
    }
    echo "  FAIL  {$name}" . ($detail !== "" ? "  ({$detail})" : "") . "\n";
    $GLOBALS["e2e_failures"]++;
}

/**
 * 用例异常：打印 ERROR 并计入失败。
 *
 * @param string $msg 错误信息
 */
function e2e_error(string $msg): void
{
    echo "  ERROR: {$msg}\n";
    $GLOBALS["e2e_failures"]++;
}

/**
 * 失败即中止当前用例（抛异常，由用例捕获后继续下一个）。
 */
function e2e_fail(string $msg): void
{
    throw new RuntimeException($msg);
}

/**
 * 启动一个 worker 进程（php worker.php start <role> ...）。
 *
 * @param string $name 进程标识（同时用于日志与 pid 文件）
 * @param array $args worker.php 参数（第一个是角色）
 * @param array $env 额外环境变量
 */
function e2e_start_proc(string $name, array $args, array $env = []): void
{
    $cmd = array_merge([PHP_BINARY, E2E_ROOT . "/worker.php", "start"], $args);
    $log = E2E_LOG_DIR . "/" . $name . ".log";
    $desc = [1 => ["file", $log, "w"], 2 => ["file", $log, "a"]];
    // 继承当前完整环境（getenv() 含 putenv 设置），再叠加测试变量
    $vars = array_merge(getenv(), $env, ["MP_WORKER_PID_FILE" => E2E_LOG_DIR . "/" . $name . ".pid"]);
    $proc = proc_open(implode(" ", array_map("escapeshellarg", $cmd)), $desc, $pipes, null, $vars);
    if (!is_resource($proc)) {
        e2e_fail("start $name failed");
    }
    $GLOBALS["e2e_procs"][$name] = $proc;
}

/**
 * 停止一个 worker 进程（等待退出并回收，避免端口/pid 残留）。
 *
 * @param string $name 进程标识
 */
function e2e_stop_proc(string $name): void
{
    if (!isset($GLOBALS["e2e_procs"][$name])) {
        return;
    }
    $proc = $GLOBALS["e2e_procs"][$name];
    unset($GLOBALS["e2e_procs"][$name]);
    $st = proc_get_status($proc);
    if ($st["running"]) {
        proc_terminate($proc);
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st["running"]) {
                break;
            }
            usleep(100000);
        }
        if ($st["running"]) {
            proc_terminate($proc, 9);
        }
    }
    proc_close($proc);
    @unlink(E2E_LOG_DIR . "/" . $name . ".pid");
}

/**
 * 一次性启动全套服务（php start.php start -d）。
 *
 * 所有 Worker 由同一个 Workerman master 管理，日志汇总到 server.log；
 * 停止时用 start.php stop，由 Workerman 原生清理所有子进程，避免逐个
 * worker.php start 造成的孤儿进程 / 端口残留 / shm 命名空间污染。
 *
 * @param array $env 额外环境变量（端口/路径/录制开关等）
 */
function e2e_start_all(array $env = []): void
{
    // e2e 全套服务共用的环境：测试端口 + 独立 shm 命名空间 + 独立数据目录
    $vars = array_merge(getenv(), [
        'MP_REGISTRY_HOST' => '127.0.0.1',
        'MP_REGISTRY_PORT' => (string)E2E_CONTROL_PORT,
        'MP_REGISTRY_CLIENT_ADDR' => '127.0.0.1:' . E2E_CONTROL_PORT,
        'MP_REGISTRY_DB' => E2E_RECORD_DIR . '/registry.db',
        'MP_INGEST_RTMP_HOST' => '127.0.0.1',
        'MP_INGEST_RTMP_PORT' => (string)E2E_RTMP_PUSH_PORT,
        'MP_INGEST_HTTP_HOST' => '127.0.0.1',
        'MP_INGEST_HTTP_PORT' => (string)E2E_HTTP_PUSH_PORT,
        'MP_PLAY_HOST' => '127.0.0.1',
        'MP_PLAY_RTMP_HOST' => '127.0.0.1',
        'MP_PLAY_RTMP_PORT' => (string)E2E_RTMP_PULL_PORT,
        'MP_PLAY_HTTP_HOST' => '127.0.0.1',
        'MP_PLAY_HTTP_PORT' => (string)E2E_HTTP_PULL_PORT,
        'MP_ADMIN_HOST' => '127.0.0.1',
        'MP_ADMIN_HTTP_HOST' => '127.0.0.1',
        'MP_ADMIN_HTTP_PORT' => (string)E2E_ADMIN_PORT,
        'MP_PLAYBACK_HTTP_HOST' => '127.0.0.1',
        'MP_PLAYBACK_HTTP_PORT' => (string)E2E_PLAYBACK_PORT,
        'MP_PID_FILE' => E2E_LOG_DIR . '/server.pid',
        'MP_STDOUT_FILE' => E2E_LOG_DIR . '/server.log',
        'MP_RECORD_PATH' => E2E_RECORD_DIR,
        'MP_COVER_PATH' => E2E_ROOT . '/public/covers',
        'MP_SHM_KEY_PREFIX' => 'e2e_',
    ], $env);
    $log = E2E_LOG_DIR . '/server.start.log';
    $cmd = PHP_BINARY . ' ' . escapeshellarg(E2E_ROOT . '/start.php') . ' start -d';
    $desc = [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']];
    $proc = proc_open($cmd, $desc, $pipes, null, $vars);
    if (!is_resource($proc)) {
        e2e_fail('start all failed');
    }
    proc_close($proc);
    $GLOBALS['e2e_start_all'] = true;
}

/**
 * 停止全套服务（php start.php stop）。
 */
function e2e_stop_all(): void
{
    if (!empty($GLOBALS['e2e_start_all'])) {
        $vars = array_merge(getenv(), [
            'MP_PID_FILE' => E2E_LOG_DIR . '/server.pid',
            'MP_SHM_KEY_PREFIX' => 'e2e_',
        ]);
        $cmd = PHP_BINARY . ' ' . escapeshellarg(E2E_ROOT . '/start.php') . ' stop';
        $log = E2E_LOG_DIR . '/server.start.log';
        $desc = [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $proc = proc_open($cmd, $desc, $pipes, null, $vars);
        if (is_resource($proc)) proc_close($proc);
        $GLOBALS['e2e_start_all'] = false;
    }
    foreach (array_keys($GLOBALS["e2e_procs"]) as $name) {
        e2e_stop_proc($name);
    }
}

/**
 * 读取进程日志。统一启动模式下所有角色从同一份 server.log 读取。
 *
 * @param string $name 进程标识（统一模式下忽略）
 */
function e2e_log(string $name): string
{
    if (!empty($GLOBALS['e2e_start_all'])) {
        $file = E2E_LOG_DIR . '/server.log';
        return is_file($file) ? (string)file_get_contents($file) : '';
    }
    $file = E2E_LOG_DIR . "/" . $name . ".log";
    return is_file($file) ? (string)file_get_contents($file) : "";
}

/**
 * 轮询等待端口就绪。
 *
 * @param int $port 端口号
 * @param float $timeout 超时秒数
 */
function e2e_wait_port(int $port, float $timeout = 15.0): void
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $s = @fsockopen("127.0.0.1", $port, $e, $es, 0.3);
        if ($s !== false) {
            fclose($s);
            return;
        }
        usleep(200000);
    }
    e2e_fail("port $port not ready");
}

/**
 * 轮询等待条件成立。
 *
 * @param callable $cond 条件
 * @param float $timeout 超时秒数
 * @param string $msg 失败信息
 */
function e2e_wait_until(callable $cond, float $timeout, string $msg): void
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        if ($cond()) {
            return;
        }
        usleep(200000);
    }
    e2e_fail($msg);
}

/**
 * 清理全部测试进程（register_shutdown_function 兜底）。
 */
function e2e_shutdown(): void
{
    e2e_stop_all();
}

register_shutdown_function("e2e_shutdown");

/**
 * 初始化工作目录（日志、录像目录、干净注册表）。
 */
function e2e_init_work(): void
{
    // 隔离 shm 命名空间：e2e 与开发实例共用硬编码 key 会互相污染 seq/槽位布局，
    // 用独立前缀让测试进程使用专属 shm 段（生产环境不设置，行为不变）。
    putenv('MP_SHM_KEY_PREFIX=e2e_');
    @mkdir(E2E_WORK, 0777, true);
    @mkdir(E2E_LOG_DIR, 0777, true);
    @mkdir(E2E_RECORD_DIR, 0777, true);
    @mkdir(E2E_SAMPLE_DIR, 0777, true);
    foreach (glob(E2E_LOG_DIR . "/*.log") as $f) {
        @unlink($f);
    }
    foreach (glob(E2E_LOG_DIR . "/*.pid") as $f) {
        @unlink($f);
    }
    // 注册表库持久化流/开关状态：每次运行从干净库开始，避免上次残留影响
    foreach (["registry.db", "registry.db-wal", "registry.db-shm", "relay_sources.db"] as $db) {
        @unlink(E2E_RECORD_DIR . "/" . $db);
    }
}
