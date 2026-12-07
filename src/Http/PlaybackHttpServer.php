<?php

declare(strict_types=1);

namespace MediaServer\Http;

use MediaServer\Recorder\PlaybackServer;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

/**
 * playback 进程的 HTTP 入口：只处理录像回放（GET /playback/）。
 *
 * 不处理直播、管理 API、WebSocket 或静态文件，职责单一。
 */
class PlaybackHttpServer extends HttpWMServer
{
    public function getHandler(Request $request): void
    {
        $path = $request->path();
        if (strpos($path, '/playback/') === 0) {
            PlaybackServer::handlePlaybackRequest($request, substr($path, strlen('/playback/')));
            return;
        }
        $request->connection->send(new Response(404, [], '404 Not Found'));
    }

    public function postHandler(Request $request): void
    {
        $request->connection->send(new Response(405, [], '405 Method Not Allowed'));
    }
}
