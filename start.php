<?php

declare(strict_types=1);

/**
 * Workerman 原生多进程启动入口。
 *
 * 用法：php start.php start [-d] / stop / restart / status
 *
 * 所有 Worker（control / ingest / play / admin）在此声明，
 * 由 Workerman 统一管理进程；横向扩展通过 ServerConfig 的 count 实现。
 */

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/functions.php';

use MediaServer\Process\AdminProcess;
use MediaServer\Process\ControlProcess;
use MediaServer\Process\CoverProcess;
use MediaServer\Process\IngestProcess;
use MediaServer\Process\PlayProcess;
use MediaServer\Process\RelayProcess;
use MediaServer\ServerConfig;
use Workerman\Worker;

if (extension_loaded('event')) {
    Worker::$eventLoopClass = '\Workerman\Events\Event';
}

// 环境变量覆盖（压测 / 容器）
ServerConfig::loadFromEnv();

// ── 基础配置 ──
\MediaServer\Recorder\RecorderManager::$enabled = true;
\MediaServer\Recorder\RecorderManager::$recordPath = __DIR__ . '/record';
\MediaServer\Recorder\RecorderManager::$fragmentDurationMs = 2000;
\MediaServer\Recorder\RecorderManager::$segmentDurationMs = 60000;
\MediaServer\Admin\AdminAuth::$username = 'admin';
\MediaServer\Admin\AdminAuth::$password = 'admin123';
\MediaServer\Http\HttpWMServer::$publicPath = __DIR__ . '/public';

$dbFile = getenv('MP_REGISTRY_DB') ?: (__DIR__ . '/record/registry.db');

// 声明所有 Worker（各 Process::run 只负责 new Worker + 绑定回调，不再 runAll）
ControlProcess::run(ServerConfig::$registryPort, ServerConfig::$registryHost, $dbFile);

// ingest：RTMP + HTTP 在同一 Worker，多 worker 复用同一端口
$ingestWorker = IngestProcess::run(
    ServerConfig::$ingestRtmpPort, ServerConfig::$ingestRtmpHost,
    ServerConfig::$ingestHttpPort, ServerConfig::$ingestHttpHost,
    ServerConfig::$registryClientAddr
);
$ingestWorker->count = max(1, ServerConfig::$ingestCount);
$ingestWorker->reusePort = true;

// play：RTMP + HTTP 在同一 Worker；count=0 时不声明（纯推流压测可关闭播放）
if (ServerConfig::$playCount > 0) {
    $playWorker = PlayProcess::run(
        ServerConfig::$playRtmpPort, ServerConfig::$playRtmpHost,
        ServerConfig::$playHttpPort, ServerConfig::$playHttpHost,
        ServerConfig::$registryClientAddr
    );
    $playWorker->count = ServerConfig::$playCount;
    $playWorker->reusePort = true;
}

// relay：远端源拉流池（无监听端口）；稳定分片到各 worker
if (ServerConfig::$relayCount > 0) {
    $relayWorker = RelayProcess::run(ServerConfig::$registryClientAddr);
    $relayWorker->count = ServerConfig::$relayCount;
}

// record：录像池（无监听端口）；由 control 指派任务
if (ServerConfig::$recordCount > 0) {
    $recordWorker = \MediaServer\Process\RecordProcess::run(
        __DIR__ . '/record',
        ServerConfig::$registryClientAddr
    );
    $recordWorker->count = ServerConfig::$recordCount;
}

// cover：封面截图 worker（无监听端口；由 control 定时器/手动触发）
if (ServerConfig::$coverCount > 0) {
    $coverWorker = CoverProcess::run(
        ServerConfig::$registryClientAddr,
        __DIR__ . '/public/covers'
    );
    $coverWorker->count = ServerConfig::$coverCount;
}

AdminProcess::run(ServerConfig::$adminHttpPort, ServerConfig::$adminHttpHost, __DIR__ . '/record', ServerConfig::$registryClientAddr);

// playback：录像回放池（独立端口，只读索引与分段文件）
if (ServerConfig::$playbackCount > 0) {
    $playbackWorker = \MediaServer\Process\PlaybackProcess::run(
        ServerConfig::$playbackHttpPort,
        ServerConfig::$playbackHttpHost,
        __DIR__ . '/record'
    );
    $playbackWorker->count = ServerConfig::$playbackCount;
    $playbackWorker->reusePort = true;
}

// 唯一的 runAll
Worker::runAll();
