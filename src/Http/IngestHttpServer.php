<?php

declare(strict_types=1);

namespace MediaServer\Http;

use MediaServer\Flv\FlvPublisherStream;
use MediaServer\MediaServer;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;


/**
 * ingest 进程的 HTTP 入口：HTTP-FLV 推流（POST /live/x）。
 * 拒绝播放类请求；管理 API 由 admin 进程提供，不在此处理。
 */
class IngestHttpServer extends HttpWMServer
{

    public function postHandler(Request $request): void
    {
        $path = $request->path();

        if (!preg_match('#^(/live/.+)\.flv$#', $path, $matches)) {
            $request->connection->send(new Response(404, [], '404 Not Found'));
            return;
        }
        // 播放侧按不含 .flv 的路径查找流，推流注册时必须用同一路径。
        $path = $matches[1];

        if (MediaServer::hasPublishStream($path)) {
            logger()->warning('Stream {path} exists', ['path' => $path]);
            $request->connection->send(new Response(400, ['Content-Type' => 'text/plain'], "Stream {$path} exists."));
            return;
        }

        $connection = $request->connection;
        $bodyStream = $request->bodyStream;

        // 向 control 注册并获取 arena shm 布局后才能接帧（与 RTMP publish 一致）
        MediaServer::$registryClient->request('publish.req', [
            'path' => $path,
            'pid' => getmypid(),
            'shm' => [
                'frameSlots' => \MediaServer\ServerConfig::$shmFrameSlots ?: 200,
                'gopKb' => \MediaServer\ServerConfig::$shmDataKb ?: 2048,
            ],
        ], function (?array $reply) use ($connection, $path, $bodyStream): void {
            if ($reply === null || ($reply['ok'] ?? false) !== true) {
                $connection->send(new Response(400, ['Content-Type' => 'text/plain'], "Stream {$path} rejected: " . ($reply['reason'] ?? 'registry timeout')));
                return;
            }
            $shm = is_array($reply['shm'] ?? null) ? $reply['shm'] : [];
            if ($shm === []) {
                $connection->send(new Response(400, ['Content-Type' => 'text/plain'], "Stream {$path} rejected: missing shm layout"));
                return;
            }
            MediaServer::setStreamShmLayout($path, $shm);

            $flvReadStream = new FlvPublisherStream($bodyStream, $path);
            if (!MediaServer::addPublish($flvReadStream)) {
                $connection->send(new Response(400, ['Content-Type' => 'text/plain'], "Stream {$path} exists."));
                return;
            }
            logger()->info('stream {path} created', ['path' => $path]);

            $flvReadStream->on('on_publish_ready', function () use ($connection) {
                $connection->send(new Response(200));
            });
        });
    }
}
