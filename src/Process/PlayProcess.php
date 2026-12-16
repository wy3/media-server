<?php

declare(strict_types=1);

/**
 * play 进程：拉流池（RTMP playback + HTTP-FLV/WS-FLV playback，同一 Worker）。
 */

namespace MediaServer\Process;

use MediaServer\MediaServer;
use MediaServer\Recorder\RecorderManager;
use MediaServer\ServerConfig;
use MediaServer\Utils\SharedMemoryFrameBusConsumer;
use MediaServer\Utils\StreamRegistryClient;

final class PlayProcess
{
    public static function run(int $rtmpPort, string $rtmpHost, int $httpPort, string $httpHost, string $registryAddr): \Workerman\Worker
    {
        $worker = new \Workerman\Worker("tcp://$rtmpHost:$rtmpPort");
        $worker->name = 'play';
        $worker->onConnect = function ($connection) {
            new \MediaServer\Rtmp\RtmpStream(
                new \MediaServer\Utils\WMBufferStream($connection)
            );
        };
        $worker->onWorkerStart = function ($w) use ($registryAddr, $httpPort, $httpHost) {
            // 静态状态在 fork 后初始化，避免被其他 Worker 的 run() 覆盖
            \MediaServer\Recorder\RecorderManager::$enabled = false;
            // play worker 绑核：默认从物理核索引 2 开始（control=0, ingest=1）
            bind_worker_cpu($w->id ?? 0, 2);
            MediaServer::enableShmStreamDiscovery();
            $consumer = new SharedMemoryFrameBusConsumer(
                new StreamRegistryClient($registryAddr, 'subscribe'),
                ServerConfig::$shmFrameSlots,
                ServerConfig::$shmDataKb,
                SharedMemoryFrameBusConsumer::IDLE_INTERVAL,
                true    // 播放端驱动：首个播放端接入才启动刷帧，全部离开即停止
            );
            MediaServer::$frameBusConsumer = $consumer;
            MediaServer::setRegistryClient($consumer->getRegistry());

            $consumer->onAnyFrame(function (
                string $path, string $payload, int $seq, bool $isKey, int $frameType, int $timestamp, int $special
            ) {
                MediaServer::addShmPublishStream($path);
                // 序列头/meta（special>0）由 startPlay() 在 GOP 回填前统一发送；
                // consumer 的首帧补喂是给 record 进程初始化编码器用的，
                // play 进程再发一次会造成 FLV 序列头/onMetaData 重复。
                if ($special > 0) {
                    return;
                }
                $frame = match ($frameType) {
                    \MediaServer\MediaReader\MediaFrame::VIDEO_FRAME => new \MediaServer\MediaReader\VideoFrame($payload, $timestamp),
                    \MediaServer\MediaReader\MediaFrame::AUDIO_FRAME => new \MediaServer\MediaReader\AudioFrame($payload, $timestamp),
                    \MediaServer\MediaReader\MediaFrame::META_FRAME => new \MediaServer\MediaReader\MetaDataFrame($payload),
                    default => null,
                };
                if ($frame !== null) {
                    MediaServer::sendToPlayersByPath($frame, $path);
                }
            });

            $consumer->start();
            \MediaServer\Admin\AdminAuth::$startTime = timestamp();

            // HTTP-FLV / WS-FLV 播放入口（与 RTMP 同一个进程）
            $httpServer = new \MediaServer\Http\PlayHttpServer($httpPort, $httpHost);
            $httpServer->reusePort = true;
            $httpServer->listen();

            \Workerman\Timer::add(5, function () {
                $client = MediaServer::$registryClient;
                $stats = MediaServer::getServerStats();
                $client->send('stats.report', [
                    'role' => 'play',
                    'pid' => getmypid(),
                    'data' => [
                        'playCount' => $stats['playCount'],
                        'memory' => $stats['memory'],
                        'memoryPeak' => $stats['memoryPeak'],
                        'playBitrate' => $stats['playBitrate'],
                        'startTime' => $stats['time'] - $stats['uptime'],
                        'streams' => MediaServer::getPlayStreamCount(),
                    ],
                ]);
            });
        };
        return $worker;
    }
}
