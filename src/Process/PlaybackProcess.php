<?php

declare(strict_types=1);

/**
 * playback 进程：录像回放池。
 *
 * 无状态：只读 recordings.db 与 mp4 分段，不连接 control。
 */

namespace MediaServer\Process;

use MediaServer\Http\HttpWMServer;
use MediaServer\Http\PlaybackHttpServer;
use MediaServer\Recorder\RecorderManager;
use Workerman\Worker;

final class PlaybackProcess
{
    public static function run(int $httpPort, string $httpHost, string $recordPath): Worker
    {
        $http = new PlaybackHttpServer($httpPort, $httpHost);
        $http->name = 'playback';
        $http->onWorkerStart = function ($w) use ($recordPath) {
            bind_worker_cpu($w->id ?? 0, 4);
            RecorderManager::$enabled = false;
            RecorderManager::$recordPath = $recordPath;
            HttpWMServer::$publicPath = dirname(__DIR__, 2) . '/public';
            \MediaServer\Admin\AdminAuth::$startTime = timestamp();
        };
        return $http;
    }
}
