<?php

declare(strict_types=1);

namespace MediaServer\Http;

use MediaServer\Admin\AdminAuth;
use MediaServer\MediaServer;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

/**
 * admin 进程的 HTTP 入口：管理后台 + /api。
 *
 * /api 在本进程处理：login/logout 本地（AdminAuth 进程内会话）；
 * 注册表/统计类异步代理到 control（AdminApiProxy）。
 * 无直播流状态：拒绝推流与直播播放请求。
 * 录像回放已移到独立 playback 进程池。
 */
class AdminHttpServer extends HttpWMServer
{
    /** @var array<int, TcpConnection> 已鉴权的后台监控 WebSocket 连接 */
    private static array $monitorClients = [];

    /**
     * 同端口 WebSocket 升级入口：后台监控推送通道。
     *
     * 连接后首条消息必须发送 {"token":"..."} 完成鉴权。
     */
    public function onWebsocketRequest(TcpConnection $connection, Request $request): void
    {
        if ($request->path() !== '/ws/admin') {
            $connection->close();
            return;
        }
        $connection->onMessage = function (TcpConnection $conn, string $data): void {
            $msg = json_decode($data, true);
            if (!is_array($msg) || !isset($msg['token']) || !AdminAuth::check((string)$msg['token'])) {
                $conn->close();
                return;
            }
            self::$monitorClients[$conn->id] = $conn;
            $conn->onClose = static function (TcpConnection $c): void {
                unset(self::$monitorClients[$c->id]);
            };
            $conn->send(json_encode(['type' => 'ready'], JSON_UNESCAPED_UNICODE));
        };
    }

    /**
     * 向已鉴权的监控连接推送一次完整快照。
     */
    public static function pushMonitorSnapshot(): void
    {
        if (self::$monitorClients === []) {
            return;
        }
        // admin 进程没有本地流状态，统计必须从 control 聚合获取。
        $stats = [];
        $streams = [];
        $playCounts = [];
        MediaServer::adminApiProxyAsync('getServerStats', [], static function ($data) use (&$stats): void {
            $stats = is_array($data) ? $data : [];
        });
        MediaServer::adminApiProxyAsync('listPushStream', [], static function ($data) use (&$streams): void {
            $streams = is_array($data) ? $data : [];
        });
        MediaServer::adminApiProxyAsync('getPlayStreamCount', [], static function ($data) use (&$playCounts): void {
            $playCounts = is_array($data) ? $data : [];
        });
        // 网卡、CPU 都是整机指标，由 admin 进程统一采集，覆盖 control 聚合结果
        $stats = self::enrichWithSystemStats($stats);
        $snapshot = [
            'type' => 'snapshot',
            'stats' => $stats,
            'streams' => $streams,
            'playCounts' => $playCounts,
            'time' => time(),
        ];
        $payload = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (self::$monitorClients as $conn) {
            $conn->send($payload);
        }
    }

    /**
     * 合并整机指标（网卡、CPU）到 control 聚合的 stats：
     * 这些是整机口径，由 admin 统一采集，覆盖各进程上报的对应字段。
     *
     * @param array<string, mixed> $stats
     * @return array<string, mixed>
     */
    protected static function enrichWithSystemStats(array $stats): array
    {
        return array_merge(
            $stats,
            MediaServer::collectNetworkStats(),
            ['cpuPercent' => MediaServer::collectSystemCpuStats()],
        );
    }

    public function getHandler(Request $request): void
    {
        $path = $request->path();

        if ($path === '/api') {
            $this->handleApi($request);
            return;
        }
        if ($path === '/covers' || strpos($path, '/covers/') === 0) {
            $this->serveCover($request, $path);
            return;
        }
        if ($path === '/admin' || $path === '/admin/' || strpos($path, '/admin/') === 0) {
            if (strpos($path, '/admin/assets/') === 0) {
                $asset = self::$publicPath . '/admin' . substr($path, strlen('/admin'));
                if (is_file($asset)) {
                    $request->connection->send((new Response())->withFile($asset));
                    return;
                }
                $request->connection->send(new Response(404, [], '404 Not Found'));
                return;
            }
            // Vue Router history 模式：其余 /admin/* 路由统一回退到入口页
            $this->sendAdminIndex($request);
            return;
        }
        // 录像回放已移到独立 playback 进程池（端口 MP_PLAYBACK_HTTP_PORT）
        if ($this->findStaticFile($request, $path)) {
            return;
        }
        $request->connection->send(new Response(404, [], '404 Not Found'));
    }

    public function postHandler(Request $request): void
    {
        if ($request->path() === '/api') {
            $this->handleApiPost($request);
            return;
        }
        $request->connection->send(new Response(404, [], '404 Not Found'));
    }

    // ── API 处理（admin 进程专属） ──

    /**
     * GET /api（query 参数形态）。
     */
    protected function handleApi(Request $request): void
    {
        $name = (string)$request->get('name', '');
        $args = $request->get('args', []);
        if (is_string($args)) {
            $decoded = json_decode($args, true);
            $args = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($args)) {
            $args = [];
        }
        //除 login 外均需鉴权
        if ($name !== 'login' && !self::isAuthorized($request)) {
            $request->connection->send(new Response(401, ['Content-Type' => 'application/json'], json_encode(['code' => 401, 'msg' => 'Unauthorized'])));
            return;
        }
        // 注册表/统计类异步代理到 control；登录/设置/录像列表本地处理
        if (!self::isLocalApi($name)) {
            MediaServer::adminApiProxyAsync($name, $args, function ($data) use ($request, $name) {
                if ($data === false) {
                    $request->connection->send(new Response(404, [], '404 Not Found'));
                } else {
                    if ($name === 'getServerStats' && is_array($data)) {
                        $data = self::enrichWithSystemStats($data);
                    }
                    $request->connection->send(new Response(200, ['Content-Type' => 'application/json'], json_encode($data)));
                }
            });
            return;
        }
        $data = MediaServer::callApi($name, $args);
        if ($data === false) {
            $request->connection->send(new Response(404, [], '404 Not Found'));
        } elseif ($name === 'login' && $data === null) {
            $request->connection->send(new Response(401, ['Content-Type' => 'application/json'], json_encode(['code' => 401, 'msg' => '用户名或密码错误'])));
        } else {
            $request->connection->send(new Response(200, ['Content-Type' => 'application/json'], json_encode($data)));
        }
    }

    /**
     * POST /api（JSON body 形态）。
     */
    protected function handleApiPost(Request $request): void
    {
        $raw = $request->rawBody();
        $body = json_decode($raw === '' ? '{}' : $raw, true);
        if (!is_array($body)) {
            $request->connection->send(new Response(400, ['Content-Type' => 'application/json'], json_encode(['code' => 400, 'msg' => 'Invalid JSON'])));
            return ;
        }
        $name = (string)($body['name'] ?? '');
        $args = $body['args'] ?? [];
        if ($name === 'login' && is_array($args) && isset($args[0]) && is_array($args[0])) {
            // 兼容旧前端把参数包成数组的调用方式：login({username, password})
            $args = $args[0];
        }
        if (!is_array($args)) {
            $args = [];
        }
        if ($name !== 'login' && !self::isAuthorized($request)) {
            $request->connection->send(new Response(401, ['Content-Type' => 'application/json'], json_encode(['code' => 401, 'msg' => 'Unauthorized'])));
            return ;
        }
        // 注册表/统计类异步代理到 control；登录/设置/录像列表本地处理
        if (!self::isLocalApi($name)) {
            MediaServer::adminApiProxyAsync($name, $args, function ($data) use ($request, $name) {
                if ($data === false) {
                    $request->connection->send(new Response(404, [], '404 Not Found'));
                } else {
                    if ($name === 'getServerStats' && is_array($data)) {
                        $data = self::enrichWithSystemStats($data);
                    }
                    $request->connection->send(new Response(200, ['Content-Type' => 'application/json'], json_encode($data)));
                }
            });
            return ;
        }
        $data = MediaServer::callApi($name, $args);
        if ($data === false) {
            $request->connection->send(new Response(404, [], '404 Not Found'));
        } elseif ($name === 'login' && $data === null) {
            $request->connection->send(new Response(401, ['Content-Type' => 'application/json'], json_encode(['code' => 401, 'msg' => '用户名或密码错误'])));
        } else {
            $request->connection->send(new Response(200, ['Content-Type' => 'application/json'], json_encode($data)));
        }
        return ;
    }

    /**
     * 封面静态文件：/covers/<文件名>，仅允许字母数字与 _ - .，防路径穿越。
     */
    protected function serveCover(Request $request, string $path): void
    {
        $name = substr($path, strlen('/covers/'));
        if ($name === '' || !preg_match('/^[A-Za-z0-9_\-\.]+$/', $name)) {
            $request->connection->send(new Response(404, [], '404 Not Found'));
            return;
        }
        $file = self::$publicPath . '/covers/' . $name;
        if (!is_file($file)) {
            $request->connection->send(new Response(404, [], '404 Not Found'));
            return;
        }
        $request->connection->send((new Response())->withFile($file));
    }

    /**
     * 判断 API 是否由 admin 进程本地处理。
     *
     * getSettings / listRecordFiles 依赖 admin 进程本地配置与录像索引，
     * control 没有这些数据；其余流/统计/封面类 API 才代理到 control。
     *
     * @param string $name API 名称
     * @return bool
     */
    protected static function isLocalApi(string $name): bool
    {
        return in_array($name, ['login', 'logout', 'getSettings', 'listRecordFiles', 'listRecordStreams', 'clearRecordings'], true);
    }

    /**
     * 校验请求是否携带有效管理 token。
     * 支持 X-Auth-Token / Authorization: Bearer 头或 query 参数 token。
     */
    protected static function isAuthorized(Request $request): bool
    {
        $token = (string)$request->get('token', '');
        if ($token === '') {
            $token = (string)$request->header('x-auth-token', '');
        }
        if ($token === '') {
            $auth = (string)$request->header('authorization', '');
            if (stripos($auth, 'bearer ') === 0) {
                $token = trim(substr($auth, 7));
            }
        }
        return AdminAuth::check($token);
    }

    /**
     * 管理后台首页。
     */
    protected function sendAdminIndex(Request $request): void
    {
        $file = self::$publicPath . '/admin/index.html';
        if (is_file($file)) {
            $request->connection->send((new Response())->withFile($file));
            return;
        }
        $request->connection->send(new Response(404, [], '404 Not Found'));
    }

    // ── admin 专属工具 ──

    public function unsafeUri(Request $request, string $path): bool
    {
        if (
            !$path ||
            strpos($path, '..') !== false ||
            strpos($path, '\\') !== false ||
            strpos($path, "\0") !== false
        ) {
            $request->connection->send(new Response(404, [], '404 Not Found.'));
            return true;
        }
        return false;
    }

    public function findStaticFile(Request $request, string $path): bool
    {
        if (preg_match('/%[0-9a-f]{2}/i', $path)) {
            $path = urldecode($path);
            if ($this->unsafeUri($request, $path)) {
                return true;
            }
        }

        $file = self::$publicPath . "/$path";
        if (!is_file($file)) {
            return false;
        }

        $request->connection->send((new Response())->withFile($file));
        return true;
    }
}
