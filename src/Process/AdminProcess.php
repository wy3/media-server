<?php

declare(strict_types=1);

/**
 * admin 进程：管理后台 + 录像回放 HTTP。
 */

namespace MediaServer\Process;

use MediaServer\Recorder\RecorderManager;

final class AdminProcess
{
    public static function run(int $httpPort, string $httpHost, string $recordPath, string $registryAddr): \Workerman\Worker
    {
        $http = new \MediaServer\Http\AdminHttpServer($httpPort, $httpHost);
        $http->name = 'admin';
        $http->onWorkerStart = function ($w) use ($recordPath, $registryAddr) {
            \MediaServer\Recorder\RecorderManager::$enabled = false;
            \MediaServer\Http\HttpWMServer::$publicPath = dirname(__DIR__, 2) . '/public';
            \MediaServer\Recorder\RecorderManager::$recordPath = $recordPath;
            \MediaServer\MediaServer::enableAdminProxy($registryAddr);
            \MediaServer\Admin\AdminAuth::$startTime = timestamp();
            \Workerman\Timer::add(2, static function (...$args): void {
                \MediaServer\Http\AdminHttpServer::pushMonitorSnapshot();
            });
        };
        return $http;
    }
}
