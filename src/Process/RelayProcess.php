<?php

declare(strict_types=1);

/**
 * relay 进程：拉流配置拉流池。
 *
 * 每个 worker 独立连接 control，接收 notify.relay.assign/revoke，
 * 把 HTTP-FLV / HLS 拉流解析为 MediaFrame，通过共享内存帧总线发布为本地流。
 */

namespace MediaServer\Process;

use MediaServer\MediaServer;
use MediaServer\Recorder\RecorderManager;
use MediaServer\RemoteSource\Common\RemoteSourceRegistry;
use MediaServer\ServerConfig;
use MediaServer\Utils\StreamRegistryClient;
use Workerman\Timer;
use Workerman\Worker;

final class RelayProcess
{
    public static function run(string $registryAddr): Worker
    {
        $worker = new Worker('tcp://127.0.0.1:0');   // 无监听端口
        $worker->name = 'relay';
        $worker->onWorkerStart = function ($w) use ($registryAddr): void {
            bind_worker_cpu($w->id ?? 0, 2);

            MediaServer::enableSharedMemoryFrameBus(
                ServerConfig::$shmFrameSlots,
                ServerConfig::$shmDataKb
            );
            MediaServer::enableConnectionTimers();
            MediaServer::setRegistryClient(new StreamRegistryClient($registryAddr, 'relay'));
            MediaServer::enableConnectionTimers();
            RecorderManager::$enabled = false;

            $client = MediaServer::$registryClient;
            $registry = new RemoteSourceRegistry(getmypid());
            $registry->on('ack', function (string $id, int $epoch, bool $ok, string $reason) use ($client): void {
                $client->send('relay.assign.ack', [
                    'pid' => getmypid(), 'id' => $id, 'epoch' => $epoch,
                    'ok' => $ok, 'reason' => $reason,
                ]);
            });
            $registry->on('revokeAck', function (string $id, int $epoch) use ($client): void {
                $client->send('relay.revoke.ack', [
                    'pid' => getmypid(), 'id' => $id, 'epoch' => $epoch,
                ]);
            });
            $registry->on('status', function (array $status) use ($client): void {
                $client->send('relay.status', [
                    'pid' => getmypid(), 'id' => (string)$status['id'],
                    'epoch' => (int)$status['epoch'], 'status' => $status,
                ]);
            });
            $client->onNotify(function (array $ev) use ($registry): void {
                if (($ev['op'] ?? '') === 'notify.relay.assign') {
                    $registry->assign($ev);
                } elseif (($ev['op'] ?? '') === 'notify.relay.revoke') {
                    $registry->revoke(
                        (string)($ev['id'] ?? ''),
                        (int)($ev['epoch'] ?? 0),
                        (string)($ev['reason'] ?? 'REVOKE')
                    );
                }
            }, 'relay');

            $client->onNotify(function (array $ev) use ($registry): void {
                if (($ev['op'] ?? '') === 'notify.kick') {
                    $registry->kickByPath((string)($ev['path'] ?? ''));
                }
            }, 'relay');

            $client->request('relay.register', ['pid' => getmypid()], function (?array $reply = null): void {});

            Timer::add(5.0, function (...$args) use ($client, $registry): void {
                $registry->updateStats();
                $stats = MediaServer::getServerStats();
                $streams = MediaServer::listPushStream();
                $client->send('stats.report', [
                    'role' => 'relay',
                    'pid' => getmypid(),
                    'data' => [
                        'publishCount' => $stats['publishCount'],
                        'memory' => $stats['memory'],
                        'memoryPeak' => $stats['memoryPeak'],
                        'playBitrate' => $stats['playBitrate'],
                        'startTime' => $stats['time'] - $stats['uptime'],
                        'streams' => $streams,
                    ],
                ]);
                $client->send('heartbeat', [
                    'pid' => getmypid(),
                    'paths' => array_map(fn($s) => $s['publishStreamPath'], $streams),
                ]);
                $client->send('relay.load', [
                    'pid' => getmypid(),
                    'activeTasks' => $registry->activeCount(),
                ]);
            });
        };
        return $worker;
    }
}

