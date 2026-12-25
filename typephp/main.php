<?php

declare(strict_types=1);

function main(int $argc, array $argv): void
{
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../src/functions.php';

    if (extension_loaded('event')) {
        \Workerman\Worker::$eventLoopClass = '\Workerman\Events\Event';
    }
    \Workerman\Worker::$logFile = '/tmp/aot-workerman.log';

    \MediaServer\ServerConfig::loadFromEnv();
    \MediaServer\ServerConfig::$recordingEnabled = getenv('MP_RECORDING_ENABLED') === '1';

    $recordPath = getenv('MP_RECORD_PATH') ?: (__DIR__ . '/../record');
    $coverPath = getenv('MP_COVER_PATH') ?: (__DIR__ . '/../public/covers');
    $pidFile = getenv('MP_PID_FILE') ?: '';
    if ($pidFile !== '') {
        \Workerman\Worker::$pidFile = $pidFile;
    }
    $stdoutFile = getenv('MP_STDOUT_FILE') ?: '';
    if ($stdoutFile !== '') {
        \Workerman\Worker::$stdoutFile = $stdoutFile;
    }
    if (PHP_SAPI === 'embed') {
        ini_set('memory_limit', '4G');
    }
    if (PHP_OS_FAMILY === 'Linux' && is_dir('/tmp') && str_starts_with(__DIR__, '/mnt/')) {
        \Workerman\Worker::$statusFile = '/tmp/workerman.' . basename(__FILE__, '.php') . '.status';
    }

    \MediaServer\Recorder\RecorderManager::$enabled = true;
    \MediaServer\Recorder\RecorderManager::$recordPath = $recordPath;
    \MediaServer\Recorder\RecorderManager::$fragmentDurationMs = 2000;
    \MediaServer\Recorder\RecorderManager::$segmentDurationMs = 60000;
    \MediaServer\Admin\AdminAuth::$username = 'admin';
    \MediaServer\Admin\AdminAuth::$password = 'admin123';
    \MediaServer\Http\HttpWMServer::$publicPath = __DIR__ . '/../public';

    $dbFile = getenv('MP_REGISTRY_DB') ?: ($recordPath . '/registry.db');

    \MediaServer\Process\ControlProcess::run(\MediaServer\ServerConfig::$registryPort, \MediaServer\ServerConfig::$registryHost, $dbFile);

    $ingestWorker = \MediaServer\Process\IngestProcess::run(
        \MediaServer\ServerConfig::$ingestRtmpPort, \MediaServer\ServerConfig::$ingestRtmpHost,
        \MediaServer\ServerConfig::$ingestHttpPort, \MediaServer\ServerConfig::$ingestHttpHost,
        \MediaServer\ServerConfig::$registryClientAddr
    );
    $ingestWorker->count = max(1, \MediaServer\ServerConfig::$ingestCount);
    $ingestWorker->reusePort = true;

    if (\MediaServer\ServerConfig::$playCount > 0) {
        $playWorker = \MediaServer\Process\PlayProcess::run(
            \MediaServer\ServerConfig::$playRtmpPort, \MediaServer\ServerConfig::$playRtmpHost,
            \MediaServer\ServerConfig::$playHttpPort, \MediaServer\ServerConfig::$playHttpHost,
            \MediaServer\ServerConfig::$registryClientAddr
        );
        $playWorker->count = \MediaServer\ServerConfig::$playCount;
        $playWorker->reusePort = true;
    }

    if (\MediaServer\ServerConfig::$relayCount > 0) {
        $relayWorker = \MediaServer\Process\RelayProcess::run(\MediaServer\ServerConfig::$registryClientAddr);
        $relayWorker->count = \MediaServer\ServerConfig::$relayCount;
    }

    if (\MediaServer\ServerConfig::$recordCount > 0) {
        $recordWorker = \MediaServer\Process\RecordProcess::run($recordPath, \MediaServer\ServerConfig::$registryClientAddr);
        $recordWorker->count = \MediaServer\ServerConfig::$recordCount;
    }

    if (\MediaServer\ServerConfig::$coverCount > 0) {
        $coverWorker = \MediaServer\Process\CoverProcess::run(\MediaServer\ServerConfig::$registryClientAddr, $coverPath);
        $coverWorker->count = \MediaServer\ServerConfig::$coverCount;
    }

    \MediaServer\Process\AdminProcess::run(
        \MediaServer\ServerConfig::$adminHttpPort,
        \MediaServer\ServerConfig::$adminHttpHost,
        $recordPath,
        \MediaServer\ServerConfig::$registryClientAddr
    );

    if (\MediaServer\ServerConfig::$playbackCount > 0) {
        $playbackWorker = \MediaServer\Process\PlaybackProcess::run(
            \MediaServer\ServerConfig::$playbackHttpPort,
            \MediaServer\ServerConfig::$playbackHttpHost,
            $recordPath
        );
        $playbackWorker->count = \MediaServer\ServerConfig::$playbackCount;
        $playbackWorker->reusePort = true;
    }

    \Workerman\Worker::runAll();
}
