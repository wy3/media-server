<?php

declare(strict_types=1);

/**
 * Multi-process worker entry (router).
 *
 * php worker.php <process> [args...]
 * process: ingest | play | record | control | admin
 */

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/functions.php';

use MediaServer\Process\AdminProcess;
use MediaServer\Process\ControlProcess;
use MediaServer\Process\CoverProcess;
use MediaServer\Process\IngestProcess;
use MediaServer\Process\PlaybackProcess;
use MediaServer\Process\PlayProcess;
use MediaServer\Process\RecordProcess;
use MediaServer\Process\RelayProcess;
use MediaServer\ServerConfig;

ServerConfig::loadFromEnv();

if (extension_loaded('event')) {
    \Workerman\Worker::$eventLoopClass = '\Workerman\Events\Event';
}

// 多角色独立运行时，每个进程必须用独立 pid 文件，否则互相判为 already running。
$pidFile = getenv('MP_WORKER_PID_FILE');
if ($pidFile !== false && $pidFile !== '') {
    \Workerman\Worker::$pidFile = $pidFile;
}

$process = (string)($argv[1] ?? '');
// Workerman 把 argv[1] 当命令（start/stop/...），角色从 argv[2] 读。
// 用法：php worker.php start <process> [args...]
if (in_array($process, ['start', 'stop', 'restart', 'reload', 'status', 'connections'], true) && isset($argv[2])) {
    array_shift($argv);
    $process = (string)$argv[1];
}

switch ($process) {
    case 'ingest':
        IngestProcess::run(
            (int)($argv[2] ?? ServerConfig::$ingestRtmpPort),
            $argv[5] ?? ServerConfig::$ingestRtmpHost,
            (int)($argv[3] ?? ServerConfig::$ingestHttpPort),
            $argv[6] ?? ServerConfig::$ingestHttpHost,
            $argv[4] ?? ServerConfig::$registryClientAddr
        );
        break;

    case 'play':
        PlayProcess::run(
            (int)($argv[2] ?? ServerConfig::$playRtmpPort),
            $argv[5] ?? ServerConfig::$playRtmpHost,
            (int)($argv[3] ?? ServerConfig::$playHttpPort),
            $argv[6] ?? ServerConfig::$playHttpHost,
            $argv[4] ?? ServerConfig::$registryClientAddr
        );
        break;

    case 'record':
        RecordProcess::run(
            $argv[2] ?? (__DIR__ . '/record'),
            $argv[3] ?? ServerConfig::$registryClientAddr,
            (int)($argv[4] ?? 0)
        );
        break;

    case 'relay':
        RelayProcess::run($argv[2] ?? ServerConfig::$registryClientAddr);
        break;

    case 'control':
        ControlProcess::run(
            (int)($argv[2] ?? ServerConfig::$registryPort),
            $argv[3] ?? ServerConfig::$registryHost,
            getenv('MP_REGISTRY_DB') ?: (__DIR__ . '/record/registry.db')
        );
        break;

    case 'admin':
        AdminProcess::run(
            (int)($argv[2] ?? ServerConfig::$adminHttpPort),
            $argv[5] ?? ServerConfig::$adminHttpHost,
            $argv[3] ?? (__DIR__ . '/record'),
            $argv[4] ?? ServerConfig::$registryClientAddr
        );
        break;

    case 'playback':
        PlaybackProcess::run(
            (int)($argv[2] ?? ServerConfig::$playbackHttpPort),
            $argv[3] ?? ServerConfig::$playbackHttpHost,
            $argv[4] ?? (__DIR__ . '/record')
        );
        break;

    case 'cover':
        CoverProcess::run(
            $argv[2] ?? ServerConfig::$registryClientAddr,
            $argv[3] ?? (__DIR__ . '/public/covers')
        );
        break;

    default:
        fwrite(STDERR, "Unknown process: $process (use ingest|play|record|control|admin)\n");
        exit(1);
}

\Workerman\Worker::runAll();