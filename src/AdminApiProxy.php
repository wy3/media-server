<?php

declare(strict_types=1);

namespace MediaServer;

use MediaServer\Utils\StreamRegistryClient;

/**
 * 管理后台 API 代理（admin 进程用）。
 *
 * admin 进程无本地流状态：注册表/统计类 /api 请求转发到 control
 * （admin.list / admin.stats），login/logout 本地处理（AdminAuth 进程内会话）。
 */
final class AdminApiProxy
{
    /** control 注册表地址 */
    public static string $registryAddr = '';

    /** @var string 探活/连接用 host */
    public static string $host = '127.0.0.1';

    /** @var int 探活/连接用 port */
    public static int $port = 18090;

    public static function enable(string $registryAddr): void
    {
        self::$registryAddr = $registryAddr;
        // 解析 host:port（同步 socket 用）
        $bare = str_replace(['tcp://', 'unix://'], '', $registryAddr);
        if (preg_match('/^(.*):(\d+)$/', $bare, $m)) {
            self::$host = $m[1];
            self::$port = (int)$m[2];
        }
    }

    /**
     * 异步转发 API 请求到 control。回调返回数据（false = 404）。
     *
     * 同步短连接实现：admin 查询低频（人工刷新），
     * 单次 8ms 阻塞可接受；AsyncTcpConnection 版存在连接建立时序问题
     * （send 缓冲不冲刷），故用同步 socket。
     *
     * @param string $name
     * @param array<string, mixed> $args
     * @param callable(mixed) $onData
     */
    public static function proxyAsync(string $name, array $args, callable $onData): void
    {
        $reply = self::syncQuery($name, $args);
        $onData($reply);
    }

    /**
     * 从 registry socket 读取一行协议消息，可跳过 notify 推送。
     *
     * admin 角色不注册 notifyHandlers，但 control 仍可能在握手阶段推送
     * notify.hello；只按 mid 过滤回复，避免把通知误当响应。
     *
     * @param resource $sock socket
     * @param int|null $mid  期望的 mid，null 表示只等 hello 回复
     * @return string|null 读取到的行，超时/断线返回 null
     */
    private static function readLine($sock, ?int $mid = null): ?string
    {
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            $line = fgets($sock);
            if ($line === false || $line === '') {
                return null;
            }
            $msg = json_decode(trim($line), true);
            if (!is_array($msg)) {
                continue;
            }
            if (isset($msg['op'])) {
                continue;
            }
            if ($mid === null && (int)($msg['mid'] ?? -1) === 0) {
                return $line;
            }
            if ($mid !== null && (int)($msg['mid'] ?? -1) === $mid) {
                return $line;
            }
        }
        return null;
    }
    /**
     * 同步查询 control。
     *
     * @return mixed false = 未知 API / control 不可用
     */
    private static function syncQuery(string $name, array $args = []): mixed
    {
        $op = match ($name) {
            'listPushStream' => 'admin.list',
            'getServerStats', 'getPlayStreamCount' => 'admin.stats',
            'admin.kick' => 'admin.kick',
            'adminRecordSet' => 'admin.record.set',
            'adminRecordList' => 'admin.record.list',
            'listCovers' => 'admin.cover.list',
            'refreshCover' => 'admin.cover.refresh',
            'listRelaySources' => 'admin.relay.list',
            'saveRelaySource' => 'admin.relay.save',
            'removeRelaySource' => 'admin.relay.remove',
            'startRelaySource' => 'admin.relay.start',
            'stopRelaySource' => 'admin.relay.stop',
            'getProxyUrl' => 'admin.relay.proxy.get',
            'setProxyUrl' => 'admin.relay.proxy.set',
            default => null,
        };
        if ($op === null) {
            return false;
        }
        $sock = @fsockopen(self::$host, self::$port, $errno, $errstr, 2);
        if ($sock === false) {
            // control 不可用：空数据（admin 只读，不影响业务）
            if ($name === 'listPushStream' || $name === 'getPlayStreamCount') {
                return [];
            }
            return [
                'publishCount' => 0, 'playCount' => 0, 'uptime' => 0,
                'memory' => 0, 'memoryPeak' => 0, 'workerCount' => 0,
                'publishBitrate' => 0, 'cpuPercent' => 0, 'playBitrate' => 0, 'nicInBps' => 0, 'nicOutBps' => 0, 'nicName' => '', 'nics' => [], 'time' => time(),
            ];
        }
        stream_set_timeout($sock, 8);
        fwrite($sock, json_encode(['mid' => 0, 'op' => 'hello', 'role' => 'admin']) . "\n");
        self::readLine($sock);   // hello ok（registry 可能先推送 notify.hello，直到读到 mid=0 回复）
        fwrite($sock, json_encode(['mid' => 1, 'op' => $op] + $args) . "\n");
        $line = self::readLine($sock, 1);
        fclose($sock);
        $reply = $line !== null ? json_decode(trim($line), true) : null;
        if (!is_array($reply)) {
            $reply = null;
        }
        if ($reply === null) {
            if ($name === 'listPushStream' || $name === 'getPlayStreamCount') {
                return [];
            }
            if ($name === 'admin.kick') {
                return ['ok' => false, 'reason' => 'control unavailable'];
            }
            if ($name === 'adminRecordSet') {
                return ['ok' => false, 'reason' => 'control unavailable'];
            }
            if ($name === 'adminRecordList') {
                return [];
            }
            if (in_array($name, ['listRelaySources', 'saveRelaySource', 'removeRelaySource', 'startRelaySource', 'stopRelaySource', 'getProxyUrl', 'setProxyUrl'], true)) {
                return ['ok' => false, 'reason' => 'control unavailable'];
            }
            return [
                'publishCount' => 0, 'playCount' => 0, 'uptime' => 0,
                'memory' => 0, 'memoryPeak' => 0, 'workerCount' => 0,
                'publishBitrate' => 0, 'cpuPercent' => 0, 'playBitrate' => 0, 'nicInBps' => 0, 'nicOutBps' => 0, 'nicName' => '', 'nics' => [], 'time' => time(),
            ];
        }
        if ($name === 'admin.kick') {
            return ['ok' => (bool)($reply['ok'] ?? false), 'reason' => (string)($reply['reason'] ?? '')];
        }
        if ($name === 'adminRecordSet') {
            return [
                'ok' => (bool)($reply['ok'] ?? false),
                'path' => (string)($reply['path'] ?? ''),
                'enabled' => (bool)($reply['enabled'] ?? false),
                'taskState' => (string)($reply['taskState'] ?? ''),
            ];
        }
        if ($name === 'adminRecordList') {
            return (array)($reply['switches'] ?? []);
        }
        if ($name === 'listRelaySources') {
            return (array)($reply['sources'] ?? []);
        }
        if (in_array($name, ['saveRelaySource', 'removeRelaySource', 'startRelaySource', 'stopRelaySource', 'setProxyUrl'], true)) {
            return [
                'ok' => (bool)($reply['ok'] ?? false),
                'reason' => (string)($reply['reason'] ?? ''),
            ];
        }
        if ($name === 'getProxyUrl') {
            return (string)($reply['proxyUrl'] ?? '');
        }
        if ($name === 'listCovers') {
            return (array)($reply['covers'] ?? []);
        }
        if ($name === 'listPushStream') {
            if (!empty($reply['streams'])) {
                return $reply['streams'];
            }
            return array_map(
                fn($p) => ['publishStreamPath' => $p],
                (array)($reply['paths'] ?? [])
            );
        }
        // 聚合各进程上报的统计
        $total = ['publishCount' => 0, 'playCount' => 0, 'memory' => 0, 'memoryPeak' => 0, 'time' => time(), 'startTime' => 0];
        $playCounts = [];
        $workerCount = 0;
        $publishBitrate = 0;
        $playBitrate = 0;
        foreach ((array)($reply['stats'] ?? []) as $entry) {
            $workerCount++;
            $d = is_array($entry['data'] ?? null) ? $entry['data'] : [];
            $playBitrate += (int)($d['playBitrate'] ?? 0);
            $start = (int)($d['startTime'] ?? 0);
            if ($start > 0 && ($total['startTime'] === 0 || $start < $total['startTime'])) {
                $total['startTime'] = $start;
            }
            if (($entry['role'] ?? '') === 'ingest') {
                $total['publishCount'] += (int)($d['publishCount'] ?? 0);
                foreach ((array)($d['streams'] ?? []) as $item) {
                    $publishBitrate += (int)($item['bytesReadRate'] ?? 0);
                }
            }
            if (($entry['role'] ?? '') === 'play') {
                $total['playCount'] += (int)($d['playCount'] ?? 0);
                foreach ((array)($d['streams'] ?? []) as $item) {
                    $p2 = (string)($item['path'] ?? '');
                    if ($p2 !== '') {
                        $playCounts[$p2] = ($playCounts[$p2] ?? 0) + (int)($item['count'] ?? 0);
                    }
                }
            }
            $total['memory'] += (int)($d['memory'] ?? 0);
            $total['memoryPeak'] += (int)($d['memoryPeak'] ?? 0);
        }
        $total['workerCount'] = $workerCount;
        $total['publishBitrate'] = $publishBitrate;
        $total['playBitrate'] = $playBitrate;
        if ($name === 'getPlayStreamCount') {
            $result = [];
            foreach ($playCounts as $path => $count) {
                $result[] = ['path' => $path, 'count' => $count];
            }
            return $result;
        }
        $total['uptime'] = $total['startTime'] > 0
            ? max(0, time() - $total['startTime'])
            : 0;
        return $total;
    }
}

