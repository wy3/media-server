<?php

declare(strict_types=1);

namespace MediaServer\Http;

use MediaServer\Flv\FlvPublisherStream;
use MediaServer\MediaServer;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;
use Workerman\Protocols\Websocket;

/**
 * ingest 进程的 HTTP 入口：
 *   - HTTP-FLV 推流（POST /live/x.flv，chunked body）
 *   - WS-FLV 推流（ws(s)://.../live/x.flv，二进制帧承载 FLV 字节流）
 * 拒绝播放类请求；管理 API 由 admin 进程提供，不在此处理。
 */
class IngestHttpServer extends HttpWMServer
{
    /** WS-FLV 推流连接：connection id => bodyStream */
    private array $wsBodyStreams = [];

    /**
     * WebSocket 升级成功：解析流路径并建立 WS-FLV 推流。
     */
    public function onWebsocketRequest(TcpConnection $connection, Request $request): void
    {
        $headerData = $request;
        $headerData->connection = $connection;
        $path = $headerData->path();

        if (!preg_match('#^(/live/.+)\.flv$#', $path, $matches)) {
            $connection->close();
            return;
        }
        $path = $matches[1];

        if (MediaServer::hasPublishStream($path)) {
            logger()->warning('Stream {path} exists (ws-flv)', ['path' => $path]);
            $connection->close();
            return;
        }

        // 二进制帧才承载 FLV 字节；文本帧单独处理（保留扩展空间）。
        $connection->onMessage = function (TcpConnection $conn, string $data): void {
            $bodyStream = $this->wsBodyStreams[spl_object_id($conn)] ?? null;
            if ($bodyStream !== null && !$bodyStream->isEnded()) {
                $bodyStream->push($data);
            }
        };
        $connection->onClose = function (TcpConnection $conn): void {
            $key = spl_object_id($conn);
            $bodyStream = $this->wsBodyStreams[$key] ?? null;
            if ($bodyStream !== null && !$bodyStream->isEnded()) {
                $bodyStream->end();
            }
            unset($this->wsBodyStreams[$key]);
        };

        $bodyStream = new PushInputStream();
        $this->wsBodyStreams[spl_object_id($connection)] = $bodyStream;
        $this->registerPublish($connection, $path, $bodyStream);
    }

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

        $this->registerPublish($request->connection, $path, $request->bodyStream);
    }

    /**
     * 向 control 注册 publisher 并把输入流接到 FlvPublisherStream。
     *
     * @param TcpConnection $connection 推流连接（HTTP 或 WS）
     * @param string $path 不含 .flv 的流路径
     * @param PushInputStream $bodyStream FLV 字节流（HTTP chunked 或 WS 二进制帧）
     */
    private function registerPublish(TcpConnection $connection, string $path, PushInputStream $bodyStream): void
    {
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
                $this->rejectPublish($connection, $path, $reply['reason'] ?? 'registry timeout');
                return;
            }
            $shm = is_array($reply['shm'] ?? null) ? $reply['shm'] : [];
            if ($shm === []) {
                $this->rejectPublish($connection, $path, 'missing shm layout');
                return;
            }
            MediaServer::setStreamShmLayout($path, $shm);

            $flvReadStream = new FlvPublisherStream($bodyStream, $path);
            if (!MediaServer::addPublish($flvReadStream)) {
                $this->rejectPublish($connection, $path, 'stream exists');
                return;
            }
            // addPublish 已挂载 on_frame，此时再接入输入流，
            // 避免缓存的序列头在监听挂载前 emit（见 attachInput 注释）。
            $flvReadStream->attachInput();
            logger()->info('stream {path} created', ['path' => $path]);

            // HTTP-FLV 用响应通知推流端就绪；WS 连接无需 HTTP 响应。
            $flvReadStream->on('on_publish_ready', function (...$args) use ($connection) {
                if ($connection->protocol !== Websocket::class) {
                    $connection->send(new Response(200));
                }
            });
        });
    }

    /**
     * 注册失败：HTTP 连接返回错误响应，WS 连接直接关闭。
     */
    private function rejectPublish(TcpConnection $connection, string $path, string $reason): void
    {
        logger()->warning('Stream {path} rejected: {reason}', ['path' => $path, 'reason' => $reason]);
        if ($connection->protocol === Websocket::class) {
            $connection->close();
        } else {
            $connection->send(new Response(400, ['Content-Type' => 'text/plain'], "Stream {$path} rejected: {$reason}"));
        }
    }
}
