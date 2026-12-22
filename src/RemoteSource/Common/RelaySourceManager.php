<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

/**
 * control 侧拉流配置管理器：配置、状态、调度、重连判定。
 *
 * 通过回调与 StreamRegistryControl 交互，避免直接依赖其私有状态。
 */
final class RelaySourceManager
{
    private const MAX_RETRY = 8;

    /** @var array<string, array<string, mixed>> id => source */
    private array $sources = [];

    /** @var array<string, array<string, mixed>> id => runtime */
    private array $runtime = [];

    /** @var array<int, array{pid:int, active:int, ts:float}> pid => worker */
    private array $workers = [];

    /** @var callable(int, array<string, mixed>): void */
    private $sendToWorker;

    /** @var callable(string): bool */
    private $isPathBusy;

    public function __construct(string $dbFile, callable $sendToWorker, callable $isPathBusy)
    {
        $this->sendToWorker = $sendToWorker;
        $this->isPathBusy = $isPathBusy;
        RelaySourceStore::open($dbFile);

        foreach (RelaySourceStore::listSources() as $row) {
            $id = (string)$row['id'];
            $this->sources[$id] = $this->rowToSource($row);
        }
        $default = [
            'status' => 'STOPPED', 'reason' => '', 'retryCount' => 0, 'ownerPid' => 0,
            'epoch' => 0, 'desiredRunning' => false, 'lastStartAt' => 0, 'lastConnectedAt' => 0, 'lastErrorAt' => 0,
            'bytesReadRate' => 0, 'videoCodecName' => '', 'audioCodecName' => '',
            'videoWidth' => 0, 'videoHeight' => 0, 'videoFps' => 0,
        ];
        foreach (RelaySourceStore::listRuntime() as $id => $row) {
            $id = (string)$id;
            $this->runtime[$id] = array_merge($default, [
                'status' => (string)$row['status'],
                'reason' => (string)$row['reason'],
                'retryCount' => (int)$row['retry_count'],
                'ownerPid' => (int)$row['owner_pid'],
                'epoch' => (int)$row['epoch'],
                'desiredRunning' => (int)($row['desired_running'] ?? 0) === 1,
                'lastStartAt' => (int)$row['last_start_at'],
                'lastConnectedAt' => (int)$row['last_connected_at'],
                'lastErrorAt' => (int)$row['last_error_at'],
                'bytesReadRate' => (float)$row['bytes_read_rate'],
                'videoCodecName' => (string)$row['video_codec_name'],
                'audioCodecName' => (string)$row['audio_codec_name'],
                'videoWidth' => (int)$row['video_width'],
                'videoHeight' => (int)$row['video_height'],
                'videoFps' => (float)$row['video_fps'],
            ]);
        }
        foreach ($this->sources as $id => $source) {
            $id = (string)$id;
            if (!isset($this->runtime[$id])) {
                $this->runtime[$id] = $default;
            }
            $state = $this->runtime[$id]['status'];
            if (in_array($state, ['CONNECTING', 'RUNNING', 'RETRYING'], true)) {
                $owner = $this->runtime[$id]['ownerPid'];
                $desired = (bool)($this->runtime[$id]['desiredRunning'] ?? false);
                if (!$desired || $owner === 0 || !isset($this->workers[$owner])) {
                    $this->runtime[$id]['status'] = 'STOPPED';
                    $this->runtime[$id]['reason'] = $desired ? 'owner lost' : '';
                    $this->persist($id);
                }
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->sources as $id => $source) {
            $id = (string)$id;
            $runtime = $this->runtime[$id] ?? [];
            $out[] = [
                'id' => $id,
                'name' => $source['name'],
                'type' => $source['type'],
                'url' => $this->maskUrl($source['url']),
                'localPath' => $source['localPath'],
                'autoStart' => (bool)$source['autoStart'],
                'autoRecord' => (bool)($source['autoRecord'] ?? false),
                'audioPolicy' => $source['audioPolicy'],
                'useProxy' => (bool)($source['useProxy'] ?? false),
                'headers' => $this->maskHeaders($source['headers']),
                'status' => $runtime['status'] ?? 'STOPPED',
                'reason' => $runtime['reason'] ?? '',
                'retryCount' => $runtime['retryCount'] ?? 0,
                'ownerPid' => $runtime['ownerPid'] ?? 0,
                'epoch' => $runtime['epoch'] ?? 0,
                'lastConnectedAt' => $runtime['lastConnectedAt'] ?? 0,
                'lastErrorAt' => $runtime['lastErrorAt'] ?? 0,
                'bytesReadRate' => $runtime['bytesReadRate'] ?? 0,
                'videoCodecName' => $runtime['videoCodecName'] ?? '',
                'audioCodecName' => $runtime['audioCodecName'] ?? '',
                'videoWidth' => $runtime['videoWidth'] ?? 0,
                'videoHeight' => $runtime['videoHeight'] ?? 0,
                'videoFps' => $runtime['videoFps'] ?? 0,
                'videoCount' => $runtime['videoCount'] ?? 0,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool, reason:string}
     */
    public function save(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        $name = trim((string)($payload['name'] ?? ''));
        $type = (string)($payload['type'] ?? '');
        $url = trim((string)($payload['url'] ?? ''));
        if (str_contains($url, ':***@')) {
            $old = $this->sources[$id] ?? null;
            if ($old !== null) {
                $url = preg_replace('~^(.*://[^:/]+:)\*\*\*@~', '${1}' . '', $old['url']) ?: $url;
                $oldParts = parse_url($old['url']);
                $newParts = parse_url($url);
                if (is_array($oldParts) && isset($oldParts['pass'], $newParts['scheme'], $newParts['host'])) {
                    $pass = $oldParts['pass'];
                    $url = $newParts['scheme'] . '://' . ($newParts['user'] ?? '') . ':' . $pass . '@' . $newParts['host']
                        . (isset($newParts['port']) ? ':' . $newParts['port'] : '')
                        . ($newParts['path'] ?? '') . (isset($newParts['query']) ? '?' . $newParts['query'] : '');
                }
            }
        }
        $localPath = trim((string)($payload['localPath'] ?? ''));
        if ($id === '' || $name === '' || $url === '' || $localPath === '') {
            return ['ok' => false, 'reason' => 'missing required fields'];
        }
        if (!in_array($type, ['http-flv', 'ws-flv', 'hls', 'rtsp'], true)) {
            return ['ok' => false, 'reason' => 'unsupported type'];
        }
        if (!str_starts_with($localPath, '/')) {
            return ['ok' => false, 'reason' => 'localPath must start with /'];
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https', 'ws', 'wss', 'rtsp'], true)) {
            return ['ok' => false, 'reason' => 'url must be http/https/ws/wss/rtsp'];
        }
        $audioPolicy = (string)($payload['audioPolicy'] ?? 'use');
        if (!in_array($audioPolicy, ['use', 'ignore'], true)) {
            return ['ok' => false, 'reason' => 'invalid audioPolicy'];
        }
        foreach ($this->sources as $otherId => $source) {
            $otherId = (string)$otherId;
            if ($otherId !== $id && $source['localPath'] === $localPath) {
                return ['ok' => false, 'reason' => 'localPath already used by ' . $otherId];
            }
        }
        $headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
        $old = $this->sources[$id] ?? null;
        if ($old !== null) {
            foreach ($headers as $name => $value) {
                if ($value === '***' && isset($old['headers'][$name])) {
                    $headers[$name] = $old['headers'][$name];
                }
            }
        }
        $createdAt = isset($this->sources[$id]['createdAt']) ? (int)$this->sources[$id]['createdAt'] : timestamp();
        $source = [
            'id' => $id, 'name' => $name, 'type' => $type, 'url' => $url,
            'localPath' => $localPath, 'autoStart' => !empty($payload['autoStart']),
            'autoRecord' => !empty($payload['autoRecord']),
            'audioPolicy' => $audioPolicy, 'useProxy' => !empty($payload['useProxy']),
            'headers' => $headers, 'createdAt' => $createdAt,
        ];
        RelaySourceStore::saveSource($source);
        $this->sources[$id] = $source;
        if (!isset($this->runtime[$id])) {
            $this->runtime[$id] = $this->defaultRuntime();
            $this->runtime[$id]['desiredRunning'] = (bool)($source['autoStart'] ?? false);
            $this->persist($id);
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * 返回脱敏后的代理地址（密码用 *** 替代）。
     */
    public function localPathFor(string $id): string
    {
        return (string)($this->sources[$id]['localPath'] ?? '');
    }

    public function proxyUrl(): string
    {
        return self::maskProxyUrl(RelaySourceStore::getProxyUrl());
    }

    /**
     * 保存代理地址；若密码部分是 ***，保留旧密码。
     */
    public function setProxyUrl(string $url): array
    {
        $old = RelaySourceStore::getProxyUrl();
        if (str_contains($url, ':***@')) {
            $oldParts = parse_url($old);
            $newParts = parse_url($url);
            if (is_array($oldParts) && isset($oldParts['pass']) && is_array($newParts)) {
                $url = ($newParts['scheme'] ?? 'http') . '://'
                    . ($newParts['user'] ?? '') . ':' . $oldParts['pass'] . '@'
                    . ($newParts['host'] ?? '')
                    . (isset($newParts['port']) ? ':' . $newParts['port'] : '')
                    . ($newParts['path'] ?? '');
            }
        }
        RelaySourceStore::setProxyUrl($url);
        return ['ok' => true, 'reason' => ''];
    }

    private static function maskProxyUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }
        $out = ($parts['scheme'] ?? 'http') . '://';
        if (isset($parts['user'])) {
            $out .= $parts['user'] . ':***@';
        }
        $out .= (string)($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $out .= ':' . $parts['port'];
        }
        return $out;
    }

    public function remove(string $id): array
    {
        if (!isset($this->sources[$id])) {
            return ['ok' => false, 'reason' => 'not found'];
        }
        $runtime = $this->runtime[$id];
        if (in_array($runtime['status'], ['CONNECTING', 'RUNNING', 'RETRYING'], true)) {
            $this->revoke($id, 'REMOVED');
        }
        RelaySourceStore::removeSource($id);
        unset($this->sources[$id], $this->runtime[$id]);
        return ['ok' => true, 'reason' => ''];
    }

    public function start(string $id): array
    {
        $source = $this->sources[$id] ?? null;
        if ($source === null) {
            return ['ok' => false, 'reason' => 'not found'];
        }
        $runtime = $this->runtime[$id];
        if (in_array($runtime['status'], ['CONNECTING', 'RUNNING'], true)) {
            return ['ok' => true, 'reason' => 'already running'];
        }
        if (($this->isPathBusy)($source['localPath'])) {
            return ['ok' => false, 'reason' => 'local path busy'];
        }
        return $this->assign($id);
    }

    public function stop(string $id): array
    {
        if (!isset($this->sources[$id])) {
            return ['ok' => false, 'reason' => 'not found'];
        }
        $this->revoke($id, 'ADMIN_STOP');
        $runtime = $this->runtime[$id];
        $runtime['status'] = 'STOPPED';
        $runtime['reason'] = '';
        $runtime['retryCount'] = 0;
        $runtime['ownerPid'] = 0;
        $runtime['desiredRunning'] = false;
        $this->runtime[$id] = $runtime;
        $this->persist($id);
        return ['ok' => true, 'reason' => ''];
    }

    /** @var int|null 延迟批量分配定时器（等所有 relay worker 注册完再分片） */
    private ?int $dispatchTimer = null;

    public function registerWorker(int $pid): void
    {
        $this->workers[$pid] = ['pid' => $pid, 'active' => 0, 'ts' => microtime(true)];
        // 合并多个 worker 的注册：等 1 秒让所有 relay worker 上线后再统一分片，
        // 否则第一个注册的 worker 会把所有源都认领走。
        if ($this->dispatchTimer === null) {
            $this->dispatchTimer = \Workerman\Timer::add(1.0, function (): void {
                $this->dispatchTimer = null;
                $this->dispatchPending();
            }, [], false);
        }
    }

    /**
     * 遍历所有待运行源，按稳定分片重新指派到当前 owner。
     */
    private function dispatchPending(): void
    {
        foreach ($this->sources as $id => $source) {
            $id = (string)$id;
            $runtime = $this->runtime[$id];
            if (!$source['autoStart'] || !($runtime['desiredRunning'] ?? false)) {
                continue;
            }
            if (!in_array($runtime['status'], ['STOPPED', 'RETRYING'], true)) {
                continue;
            }
            $result = $this->assign($id);
            if (!$result['ok']) {
                $runtime = $this->runtime[$id];
                $runtime['status'] = 'RETRYING';
                $runtime['reason'] = $result['reason'];
                $this->runtime[$id] = $runtime;
                $this->persist($id);
            }
        }
    }

    public function unregisterWorker(int $pid): void
    {
        unset($this->workers[$pid]);
        foreach ($this->runtime as $id => $runtime) {
            $id = (string)$id;
            if ($runtime['ownerPid'] === $pid && in_array($runtime['status'], ['CONNECTING', 'RUNNING', 'RETRYING'], true)) {
                $runtime['status'] = 'RETRYING';
                $runtime['reason'] = 'worker lost';
                $runtime['ownerPid'] = 0;
                $this->runtime[$id] = $runtime;
                $this->persist($id);
                if ($runtime['desiredRunning']) {
                    $this->assign($id);
                }
            }
        }
    }

    public function updateWorkerLoad(int $pid, int $active): void
    {
        // 只更新已注册的 worker；已断连的 worker 不允许被 load 上报重新加回
        if (!isset($this->workers[$pid])) {
            return;
        }
        $this->workers[$pid]['active'] = $active;
        $this->workers[$pid]['ts'] = microtime(true);
    }

    public function handleAssignAck(int $pid, string $id, int $epoch, bool $ok, string $reason): void
    {
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null || $runtime['epoch'] !== $epoch || $runtime['ownerPid'] !== $pid) {
            return;
        }
        if ($ok) {
            $runtime['status'] = 'CONNECTING';
            $runtime['reason'] = '';
            $runtime['lastStartAt'] = timestamp();
        } else {
            $runtime['status'] = 'ERROR';
            $runtime['reason'] = $reason !== '' ? $reason : 'assign rejected';
            $runtime['lastErrorAt'] = timestamp();
            $runtime['ownerPid'] = 0;
        }
        $this->runtime[$id] = $runtime;
        $this->persist($id);
    }

    /**
     * @param array<string, mixed> $status
     */
    public function handleStatus(int $pid, string $id, int $epoch, array $status): void
    {
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null || $runtime['epoch'] !== $epoch || $runtime['ownerPid'] !== $pid) {
            return;
        }
        $state = (string)($status['status'] ?? 'CONNECTING');
        if (!in_array($state, ['CONNECTING', 'RUNNING', 'RETRYING', 'ERROR'], true)) {
            return;
        }
        $runtime['status'] = $state;
        $runtime['reason'] = (string)($status['reason'] ?? '');
        $runtime['retryCount'] = max(0, (int)($status['retryCount'] ?? $runtime['retryCount']));
        $runtime['bytesReadRate'] = (float)($status['bytesReadRate'] ?? 0);
        $runtime['videoCodecName'] = (string)($status['videoCodecName'] ?? '');
        $runtime['audioCodecName'] = (string)($status['audioCodecName'] ?? '');
        $runtime['videoWidth'] = (int)($status['videoWidth'] ?? 0);
        $runtime['videoHeight'] = (int)($status['videoHeight'] ?? 0);
        $runtime['videoFps'] = (float)($status['videoFps'] ?? 0);
        $runtime['videoCount'] = (int)($status['videoCount'] ?? 0);
        if ($state === 'RUNNING') {
            $runtime['lastConnectedAt'] = timestamp();
            $runtime['retryCount'] = 0;
        }
        if ($state === 'ERROR') {
            $runtime['lastErrorAt'] = timestamp();
        }
        $this->runtime[$id] = $runtime;
        $this->persist($id);
    }

    public function handleRevokeAck(int $pid, string $id, int $epoch): void
    {
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null || $runtime['epoch'] !== $epoch) {
            return;
        }
        $runtime['ownerPid'] = 0;
        $this->runtime[$id] = $runtime;
        $this->persist($id);
    }

    public function sourceByLocalPath(string $path): ?array
    {
        foreach ($this->sources as $source) {
            if ($source['localPath'] === $path) {
                return $source;
            }
        }
        return null;
    }

    /**
     * 按 id 查询拉流配置。
     *
     * @param string $id 配置标识
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        return $this->sources[$id] ?? null;
    }

    public function markRunning(string $id): void
    {
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null) {
            return;
        }
        $runtime['status'] = 'RUNNING';
        $runtime['lastConnectedAt'] = timestamp();
        $runtime['retryCount'] = 0;
        $this->runtime[$id] = $runtime;
        $this->persist($id);
    }

    public function markStopped(string $path, string $reason, int $fromPid = 0): void
    {
        $source = $this->sourceByLocalPath($path);
        if ($source === null) {
            return;
        }
        $id = (string)$source['id'];
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null || $runtime['status'] === 'STOPPED') {
            return;
        }
        // 旧会话/其它 worker 的 publish.end 不能打断当前会话
        if ($fromPid > 0 && $runtime['ownerPid'] !== $fromPid) {
            return;
        }
        $runtime['status'] = $source['autoStart'] ? 'RETRYING' : 'STOPPED';
        $runtime['reason'] = $reason;
        $runtime['ownerPid'] = 0;
        $this->runtime[$id] = $runtime;
        $this->persist($id);
        if ($source['autoStart'] && $runtime['desiredRunning'] && $runtime['retryCount'] < self::MAX_RETRY) {
            $runtime['retryCount']++;
            $this->runtime[$id] = $runtime;
            $delay = min(10.0, 2.0 * $runtime['retryCount']);
            \Workerman\Timer::add($delay, function () use ($id): void {
                // 旧流可能还没从 control 注销：等路径空闲再重试，避免 path busy 循环
                $source = $this->sources[$id] ?? null;
                if ($source === null || !($this->runtime[$id]['desiredRunning'] ?? false)) {
                    return;
                }
                if (($this->isPathBusy)($source['localPath'])) {
                    $runtime = $this->runtime[$id];
                    $runtime['status'] = 'RETRYING';
                    $runtime['reason'] = 'waiting path free';
                    $this->runtime[$id] = $runtime;
                    $this->persist($id);
                    \Workerman\Timer::add(1.0, function () use ($id): void {
                        if (($this->runtime[$id]['status'] ?? '') === 'RETRYING') {
                            $this->assign($id);
                        }
                    }, [], false);
                    return;
                }
                $this->assign($id);
            }, [], false);
        }
    }

    private function assign(string $id): array
    {
        $source = $this->sources[$id] ?? null;
        if ($source === null) {
            return ['ok' => false, 'reason' => 'not found'];
        }
        $worker = $this->pickWorker($id);
        if ($worker === null) {
            return ['ok' => false, 'reason' => 'no relay worker'];
        }
        $runtime = $this->runtime[$id] ?? $this->defaultRuntime();
        $runtime['epoch'] = $runtime['epoch'] + 1;
        $runtime['ownerPid'] = $worker;
        $runtime['status'] = 'CONNECTING';
        $runtime['reason'] = '';
        $runtime['desiredRunning'] = true;
        $runtime['lastStartAt'] = timestamp();
        $this->runtime[$id] = $runtime;
        $this->persist($id);

        ($this->sendToWorker)($worker, [
            'op' => 'notify.relay.assign',
            'id' => $id,
            'type' => $source['type'],
            'url' => $source['url'],
            'localPath' => $source['localPath'],
            'audioPolicy' => $source['audioPolicy'],
            'useProxy' => (bool)($source['useProxy'] ?? false),
            'proxyUrl' => RelaySourceStore::getProxyUrl(),
            'headers' => $source['headers'],
            'epoch' => $runtime['epoch'],
        ]);
        return ['ok' => true, 'reason' => ''];
    }

    private function revoke(string $id, string $reason): void
    {
        $runtime = $this->runtime[$id] ?? null;
        if ($runtime === null) {
            return;
        }
        $pid = (int)$runtime['ownerPid'];
        if ($pid > 0) {
            ($this->sendToWorker)($pid, [
                'op' => 'notify.relay.revoke',
                'id' => $id,
                'epoch' => $runtime['epoch'],
                'reason' => $reason,
            ]);
        }
    }

    /**
     * 按 sourceId 稳定分片到某个 relay worker。
     *
     * 用 PID 排序后取模：同一组 worker 下同一源固定落同一个 worker；
     * worker 数量变化时才会重新分布（重启 PID 变化但数量不变时，排序位次不变）。
     */
    private function pickWorker(string $sourceId): ?int
    {
        $now = microtime(true);
        $pids = [];
        foreach ($this->workers as $pid => $worker) {
            if (($now - $worker['ts']) > 15.0) {
                unset($this->workers[$pid]);
                continue;
            }
            $pids[] = (int)$pid;
        }
        if ($pids === []) {
            return null;
        }
        sort($pids, SORT_NUMERIC);
        $index = crc32($sourceId) % count($pids);
        return $pids[$index];
    }

    private function persist(string $id): void
    {
        if (!isset($this->runtime[$id])) {
            return;
        }
        $this->runtime[$id]['updatedAt'] = timestamp();
        RelaySourceStore::saveRuntime($id, $this->runtime[$id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowToSource(array $row): array
    {
        $headers = json_decode((string)$row['headers_json'], true);
        return [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'type' => (string)$row['type'],
            'url' => (string)$row['url'],
            'localPath' => (string)$row['local_path'],
            'autoStart' => (int)$row['auto_start'] === 1,
            'autoRecord' => (int)($row['auto_record'] ?? 0) === 1,
            'audioPolicy' => (string)$row['audio_policy'],
            'useProxy' => (int)($row['use_proxy'] ?? 0) === 1,
            'headers' => is_array($headers) ? $headers : [],
            'createdAt' => (int)$row['created_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultRuntime(): array
    {
        return [
            'status' => 'STOPPED', 'reason' => '', 'retryCount' => 0, 'ownerPid' => 0,
            'epoch' => 0, 'desiredRunning' => false, 'lastStartAt' => 0, 'lastConnectedAt' => 0, 'lastErrorAt' => 0,
            'bytesReadRate' => 0, 'videoCodecName' => '', 'audioCodecName' => '',
            'videoWidth' => 0, 'videoHeight' => 0, 'videoFps' => 0,
        ];
    }

    private function maskUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['user'])) {
            return $url;
        }
        $parts['pass'] = '***';
        $scheme = $parts['scheme'] ?? 'http';
        $out = $scheme . '://' . $parts['user'] . ':***@' . ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $out .= ':' . $parts['port'];
        }
        $out .= $parts['path'] ?? '';
        if (isset($parts['query'])) {
            $out .= '?' . $parts['query'];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, string>
     */
    private function maskHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower((string)$key);
            $out[(string)$key] = in_array($lower, ['authorization', 'cookie', 'x-auth-token'], true)
                ? '***'
                : (string)$value;
        }
        return $out;
    }
}



