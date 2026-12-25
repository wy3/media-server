<?php

declare(strict_types=1);

/**
 * ingest 进程：推流池（RTMP publish + HTTP-FLV publish，同一 Worker）。
 */

namespace MediaServer\Process;

use MediaServer\MediaServer;
use MediaServer\Recorder\RecorderManager;
use MediaServer\Utils\StreamRegistryClient;

final class IngestProcess
{
    public static function run(int $rtmpPort, string $rtmpHost, int $httpPort, string $httpHost, string $registryAddr): \Workerman\Worker
    {
        $worker = new \Workerman\Worker("tcp://$rtmpHost:$rtmpPort");
        $worker->name = 'ingest';
        $worker->onConnect = function ($connection) {
            new \MediaServer\Rtmp\RtmpStream(
                new \MediaServer\Utils\WMBufferStream($connection)
            );
        };
        $worker->onWorkerStart = function ($w) use ($httpPort, $httpHost, $registryAddr) {
            bind_worker_cpu($w->id ?? 0, 1);  // ingest 从物理核心 1 开始（core 0 留给 control）
            // 静态状态必须在 fork 后的子进程里初始化，否则被其他 Worker 的 run() 覆盖
            MediaServer::enableSharedMemoryFrameBus(
                \MediaServer\ServerConfig::$shmFrameSlots,
                \MediaServer\ServerConfig::$shmDataKb
            );
            MediaServer::enableIngestRole();
            MediaServer::setRegistryClient(new StreamRegistryClient($registryAddr, 'ingest'));
            // 连接级 Timer 合并：统计 / ping / fps 探测全部走全局 Timer（每连接 0 个）
            MediaServer::enableConnectionTimers();
            \MediaServer\Recorder\RecorderManager::$enabled = false;

            \MediaServer\Admin\AdminAuth::$startTime = timestamp();
            $httpServer = new \MediaServer\Http\IngestHttpServer($httpPort, $httpHost);
            $httpServer->reusePort = true;
            $httpServer->listen();

            // 统计上报 + 流租约心跳：每 5s
            \Workerman\Timer::add(5, function (...$args) {
                $client = MediaServer::$registryClient;
                $stats = MediaServer::getServerStats();
                $paths = array_map(
                    fn($s) => $s['publishStreamPath'],
                    MediaServer::listPushStream()
                );
                $client->send('stats.report', [
                    'role' => 'ingest',
                    'pid' => getmypid(),
                    'data' => [
                        'publishCount' => $stats['publishCount'],
                        'memory' => $stats['memory'],
                        'memoryPeak' => $stats['memoryPeak'],
                        'playBitrate' => $stats['playBitrate'],
                        'startTime' => $stats['time'] - $stats['uptime'],
                        'streams' => MediaServer::listPushStream(),
                    ],
                ]);
                $client->send('heartbeat', ['pid' => getmypid(), 'paths' => $paths]);
            });

            MediaServer::$registryClient->onNotify(function (array $ev) {
                if (($ev['op'] ?? '') === 'notify.kick') {
                    $path = (string)($ev['path'] ?? '');
                    $pub = MediaServer::getPublishStream($path);
                    if ($pub !== null && method_exists($pub, 'close')) {
                        $pub->close();
                    }
                }
            }, 'ingest');
        };
        return $worker;
    }
}
