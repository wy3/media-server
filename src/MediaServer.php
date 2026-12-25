<?php

declare(strict_types=1);

namespace MediaServer;

use Evenement\EventEmitter;
use MediaServer\Admin\AdminAuth;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\PlayStreamInterface;
use MediaServer\PushServer\PublishStreamInterface;
use MediaServer\Utils\PlaySendState;
use MediaServer\Rtmp\RtmpStream;
use MediaServer\Recorder\RecorderManager;
use MediaServer\Utils\FrameBusInterface;
use MediaServer\Utils\ShmPublishStream;
use MediaServer\Utils\SharedMemoryFrameBus;
use MediaServer\Utils\SharedMemoryFrameBusPublisher;
use MediaServer\Utils\StreamRegistryClient;

/**
 * 流/播放端状态核心（各进程共享的状态机）。
 *
 * 进程角色：
 *   ingest —— FrameBus = SharedMemoryFrameBusPublisher（写 shm）；
 *             addPublish 前由入口向 control 注册（见 RtmpInvokeHandlerTrait）
 *   play   —— hasPublishStream 走 shm 段探测（ShmPublishStream）；
 *             帧消费由 SharedMemoryFrameBusConsumer 刷帧 → sendToPlayersByPath
 *   admin  —— 无流状态，API 代理见 AdminApiProxy
 */
class MediaServer
{
    /**
     * @var EventEmitter|null
     */
    static protected ?EventEmitter $eventEmitter = null;

    /**
     * 帧分发总线（ingest 进程写 shm；其余进程不持有）。
     *
     * @var FrameBusInterface|null
     */
    static protected ?FrameBusInterface $frameBus = null;

    /**
     * 进程角色标记（多进程模式）。
     * ingest=只收推流；play=只做播放；admin=只做管理后台。
     */
    static public ?string $processRole = null;

    // ── 角色与组件装配 ──

    static public function setFrameBus(FrameBusInterface $bus): void
    {
        self::$frameBus = $bus;
    }

    static public function getFrameBus(): FrameBusInterface
    {
        if (self::$frameBus === null) {
            // 只支持多进程：帧总线必须由 ingest 进程显式装配。
            throw new \RuntimeException('FrameBus is not configured; enableSharedMemoryFrameBus() must be called in ingest process');
        }
        return self::$frameBus;
    }

    /**
     * GOP 缓存是否由帧总线（shm GOP 环）负责。
     * 多进程 ingest 返回 true：RTMP 解析层跳过 PHP 数组 GOP 缓存，
     * 新播放端的 GOP 由 play 进程从 shm 读，ingest 里不再维护。
     */
    static public function frameBusOwnsGopCache(): bool
    {
        return self::getFrameBus() instanceof SharedMemoryFrameBusPublisher;
    }

    /**
     * play 进程：从 shm 段发现流（hasPublishStream 走 shm 探测）。
     */
    static public function enableShmStreamDiscovery(): void
    {
        self::$shmStreamDiscovery = true;
        self::$processRole = 'play';
    }

    /**
     * ingest 进程：只收推流，RTMP play / HTTP play 被拒绝。
     */
    static public function enableIngestRole(): void
    {
        self::$processRole = 'ingest';
    }

    /**
     * admin 进程：管理后台，/api 代理到 control（见 AdminApiProxy）。
     */
    static public function enableAdminProxy(string $registryAddr): void
    {
        AdminApiProxy::enable($registryAddr);
        self::$processRole = 'admin';
    }

    /**
     * 启用多进程帧总线（推流进程调用）：写 shm 段。
     *
     * @param int $frameSlots 帧索引槽数（0=默认 200）
     * @param int $dataKb GOP 环容量 KB（0=默认 2048KB）
     */
    static public function enableSharedMemoryFrameBus(
        int $frameSlots = 0,
        int $dataKb = 0
    ): void {
        self::setFrameBus(new SharedMemoryFrameBusPublisher($frameSlots, $dataKb));
    }

    // ── registry 客户端（ingest 注册/心跳；play/record 订阅） ──

    static public ?StreamRegistryClient $registryClient = null;

    static public function setRegistryClient(StreamRegistryClient $client): void
    {
        self::$registryClient = $client;
    }

    /**
     * 当前进程的帧总线消费者（play/record 进程用；ingest 无）。
     */
    static public ?\MediaServer\Utils\SharedMemoryFrameBusConsumer $frameBusConsumer = null;

    static public function getFrameBusConsumer(): ?\MediaServer\Utils\SharedMemoryFrameBusConsumer
    {
        return self::$frameBusConsumer;
    }

    // ── 事件透传（on_publish_ready 等全局事件） ──

    static function __callStatic(string $name, array $arguments): mixed
    {
        if (!self::$eventEmitter) {
            self::$eventEmitter = new EventEmitter();
        }
        return call_user_func_array([self::$eventEmitter, $name], $arguments);
    }

    /**
     * admin 进程的 /api 异步实现：转发到 control 的 registry 协议。
     * 委托给 AdminApiProxy（被 HttpWMServer 的 /api 分支调用）。
     *
     * @param string $name
     * @param array<string, mixed> $args
     * @param callable(mixed) $onData
     */
    static public function adminApiProxyAsync(string $name, array $args, callable $onData): void
    {
        AdminApiProxy::proxyAsync($name, $args, $onData);
    }

    // ── 管理API（本地状态部分；admin 进程的远程部分见 AdminApiProxy） ──

    static public function callApi(?string $name, array $args = []): array|false|null
    {
        switch ((string)$name) {
            case 'listPushStream':
                return self::listPushStream(...$args);
            case 'listRecordFiles':
                return RecorderManager::listRecordFiles(...$args);
            case 'listRecordStreams':
                return RecorderManager::listRecordStreams();
            case 'clearRecordings':
                $clearPath = (string)($args['path'] ?? '');
                return RecorderManager::clearRecordings($clearPath !== '' ? $clearPath : null);
            case 'getPlayStreamCount':
                return self::getPlayStreamCount(...$args);
            case 'getServerStats':
                return self::getServerStats();
            case 'getSettings':
                return self::getSettings();
            case 'login':
                return AdminAuth::login(...$args);
            case 'logout':
                return ['ok' => AdminAuth::logout(...$args)];
            default:
                return false;
        }
    }

    static public function listPushStream(?string $path = null): array
    {
        if ($path) {
            return isset(self::$publishStream[$path]) ? [
                self::$publishStream[$path]->getPublishStreamInfo()
            ] : [];
        }
        return array_map(fn($s) => $s->getPublishStreamInfo(), array_values(self::$publishStream));
    }

    static public function getPlayStreamCount(?string $path = null): array
    {
        if ($path) {
            return ['path' => $path, 'count' => count(self::getPlayStreams($path))];
        }
        $result = [];
        foreach (array_keys(self::$playerStream) as $p) {
            $result[] = ['path' => $p, 'count' => count(self::getPlayStreams($p))];
        }
        return $result;
    }

    /**
     * 整机 CPU 使用率，由 admin 进程直接采集 /proc/stat。
     *
     * /proc/stat 第一行为累计-jiffies：user nice system idle iowait irq softirq ...
     * 使用率 = 1 - (idle+iowait 增量) / (全部字段增量)，单位单核百分比（0-100）。
     * 静态状态保存上次采样；调用间隔决定窗口（admin 每 2s WS 快照）。
     */
    static public function collectSystemCpuStats(): int
    {
        static $prev = null;
        $line = @fopen('/proc/stat', 'r');
        if ($line === false) return 0;
        $row = fgets($line);
        fclose($line);
        if ($row === false || !preg_match('/^cpu\s+(.+)$/', trim($row), $m)) return 0;
        $fields = array_map('intval', preg_split('/\s+/', trim($m[1])));
        $idle = ($fields[3] ?? 0) + ($fields[4] ?? 0);   // idle + iowait
        $total = array_sum($fields);
        $percent = 0;
        if ($prev !== null) {
            $totalDelta = $total - $prev['total'];
            $idleDelta = $idle - $prev['idle'];
            if ($totalDelta > 0) {
                $percent = (int)round((1 - $idleDelta / $totalDelta) * 100);
                $percent = max(0, min(100, $percent));
            }
        }
        $prev = ['total' => $total, 'idle' => $idle];
        return $percent;
    }

    /**
     * 整机网卡速率（逐网卡），由 admin 进程直接采集：
     * 网卡是整机口径，不该由 ingest/play 各自读一遍再聚合。
     * 静态 $netPrev 保存上次采样，速率窗口取决于调用间隔（admin 每 2s WS 快照）。
     *
     * @return array{nics: list<array{name:string,inBps:int,outBps:int}>, nicName:string, nicInBps:int, nicOutBps:int}
     */
    static public function collectNetworkStats(): array
    {
        static $netPrev = [];   // 网卡名 => ['time'=>, 'in'=>, 'out'=>]
        $now = microtime(true);

        $nicTotals = [];
        $netFile = @fopen('/proc/net/dev', 'r');
        if ($netFile !== false) {
            while (($line = fgets($netFile)) !== false) {
                if (!str_contains($line, ':')) continue;
                [$name, $vals] = explode(':', $line, 2);
                $cols = preg_split('/\s+/', trim($vals));
                $nicTotals[trim($name)] = [(int)($cols[0] ?? 0), (int)($cols[8] ?? 0)];
            }
            fclose($netFile);
        }
        $nics = [];
        foreach ($nicTotals as $name => [$in, $out]) {
            $inBps = 0;
            $outBps = 0;
            if (isset($netPrev[$name]) && $now > $netPrev[$name]['time']) {
                $dt = $now - $netPrev[$name]['time'];
                $inBps = (int)max(0, ($in - $netPrev[$name]['in']) / $dt);
                $outBps = (int)max(0, ($out - $netPrev[$name]['out']) / $dt);
            }
            $netPrev[$name] = ['time' => $now, 'in' => $in, 'out' => $out];
            $nics[] = ['name' => $name, 'inBps' => $inBps, 'outBps' => $outBps];
        }
        foreach (array_keys($netPrev) as $name) {
            if (!isset($nicTotals[$name])) unset($netPrev[$name]);
        }
        $defaultNic = null;
        foreach ($nics as $nic) {
            if ($nic['name'] !== 'lo') { $defaultNic = $nic; break; }
        }
        $defaultNic ??= $nics[0] ?? ['name' => '', 'inBps' => 0, 'outBps' => 0];
        return [
            'nics' => $nics,
            'nicName' => $defaultNic['name'],
            'nicInBps' => $defaultNic['inBps'],
            'nicOutBps' => $defaultNic['outBps'],
        ];
    }

    static public function getServerStats(): array
    {
        static $cpuPrev = null;
        $now = microtime(true);
        $ru = getrusage();
        $cpuTime = (float)$ru['ru_utime.tv_sec'] + (float)$ru['ru_utime.tv_usec'] / 1e6
            + (float)$ru['ru_stime.tv_sec'] + (float)$ru['ru_stime.tv_usec'] / 1e6;
        $cpuPercent = 0;
        if ($cpuPrev !== null && $now > $cpuPrev['time']) {
            $cpuPercent = (int)round(($cpuTime - $cpuPrev['cpu']) / ($now - $cpuPrev['time']) * 100);
        }
        $cpuPrev = ['time' => $now, 'cpu' => $cpuTime];

        // 网卡带宽由 admin 进程统一采集（整机口径），见 collectNetworkStats()。
        // 播放输出带宽：本进程所有 TCP 连接累计写出字节的差值
        $written = 0;
        foreach (\Workerman\Connection\TcpConnection::$connections as $conn) {
            $written += (int)($conn->bytesWritten ?? 0);
        }
        static $writePrev = null;
        $playBitrate = 0;
        if ($writePrev !== null && $now > $writePrev['time']) {
            $playBitrate = (int)max(0, ($written - $writePrev['bytes']) * 8 / ($now - $writePrev['time']));
        }
        $writePrev = ['time' => $now, 'bytes' => $written];

        return [
            'publishCount' => count(self::$publishStream),
            'playCount' => array_sum(array_map('count', self::$playerStream)),
            'uptime' => AdminAuth::$startTime > 0 ? max(0, intdiv(timestamp() - AdminAuth::$startTime, 1000)) : 0,
            'memory' => memory_get_usage(),
            'memoryPeak' => memory_get_peak_usage(),
            'cpuPercent' => $cpuPercent,
            'playBitrate' => $playBitrate,
            'time' => time(),
        ];
    }

    /**
     * 代理地址脱敏：只隐藏 user:pass，保留协议/主机/端口。
     */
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

    static public function getSettings(): array
    {
        return [
            'server' => [
                'ingestRtmpPort' => ServerConfig::$ingestRtmpPort,
                'ingestHttpPort' => ServerConfig::$ingestHttpPort,
                'playRtmpPort' => ServerConfig::$playRtmpPort,
                'playHttpPort' => ServerConfig::$playHttpPort,
                'playbackHttpPort' => ServerConfig::$playbackHttpPort,
                'adminHttpPort' => ServerConfig::$adminHttpPort,
                'registryPort' => ServerConfig::$registryPort,
                'proxyUrl' => self::maskProxyUrl(ServerConfig::$proxyUrl),
            ],
            'recorder' => [
                'enabled' => RecorderManager::$enabled,
                'recordPath' => RecorderManager::$recordPath,
                'fragmentDurationMs' => RecorderManager::$fragmentDurationMs,
                'segmentDurationMs' => RecorderManager::$segmentDurationMs,
            ],
            'admin' => [
                'username' => AdminAuth::$username,
            ],
        ];
    }

    // ── 推流状态（ingest 真实 publisher；play 进程为 ShmPublishStream） ──

    /**
     * @var array<string, PublishStreamInterface>
     */
    static public array $publishStream = [];

    /**
     * 各流的 shm 布局（control 在 publish.req 回复里下发的 arena 槽位等）。
     * ingest 写帧、play 建 ShmPublishStream 时用于定位 slot；无条目表示尚未收到 control 下发。
     *
     * @var array<string, array<string, mixed>>
     */
    static protected array $streamShmLayouts = [];

    /**
     * 缓存 control 下发的流 shm 布局（publish.req 回复 / notify.publish 时调用）。
     *
     * @param array<string, mixed> $shm
     */
    static public function setStreamShmLayout(string $path, array $shm): void
    {
        self::$streamShmLayouts[$path] = $shm;
    }

    /**
     * 取流的 shm 布局（无则 []）。
     *
     * @return array<string, mixed>
     */
    static public function getStreamShmLayout(string $path): array
    {
        return self::$streamShmLayouts[$path] ?? [];
    }

    /**
     * 清除流的 shm 布局缓存（流结束时调用，防同 path 重推拿到旧槽位）。
     */
    static public function clearStreamShmLayout(string $path): void
    {
        unset(self::$streamShmLayouts[$path]);
    }

    // ── 连接级 Timer 合并（每连接 0 个 Timer，全局仅 2 个） ──

    /**
     * 已注册的全局 Timer id。重复调用本方法直接返回。
     */
    static protected ?array $connectionTimers = null;

    /** 统计周期计数器：fps 探测隔一个周期结算一次 */
    static protected int $fpsProbeTick = 0;

    /**
     * 注册全局连接 Timer，取代旧实现「每连接 2~3 个 Timer」：
     *
     *  - 统计 Timer（5s）：遍历推流连接结算 bytes/pps/fps 窗口（原每连接 dataCountTimer）
     *  - ping Timer（1s）：对超过 pingTime 未保活的 RTMP 连接发 User Control ping
     *    （原每连接 pingTimer，4000 路 = 4000 个 60s Timer）
     *
     * 4000 路时从 ~866 次/秒独立 Timer 回调降到 2 次/周期 + 数组遍历。
     * 只遍历 ingest 进程真实收流的 RtmpStream 连接。
     *
     * @return void
     */
    static public function enableConnectionTimers(): void
    {
        if (self::$connectionTimers !== null) {
            return;
        }

        // 5s 统计窗口：bytes 码率 / 帧计数 / fps 探测，同一遍历里完成
        self::$connectionTimers['dataStats'] = \Workerman\Timer::add(5, function (...$args) {
            self::$fpsProbeTick = ((self::$fpsProbeTick ?? 0) + 1) % 2;
            $fpsTick = self::$fpsProbeTick === 0;
            foreach (self::$publishStream as $pub) {
                if ($pub instanceof RtmpStream) {
                    $pub->updateDataStats();
                } elseif ($pub instanceof \MediaServer\Flv\FlvPublisherStream) {
                    $pub->updateDataStats();
                } elseif (method_exists($pub, 'updateDataStats')) {
                    $pub->updateDataStats();
                }
                // fps 探测：连接入池后隔一个统计周期结算（约首帧后 5~10s），与旧一次性 Timer 口径一致
                if ($fpsTick && $pub->videoFpsCountPending) {
                    $pub->videoFps = (int)ceil($pub->videoCount / 5);
                    $pub->videoFpsCountPending = false;
                }
            }
        });

        // 1s ping 扫描：只给「到期的」连接发 ping，触发次数 = 连接数/60 每秒，与旧实现总量一致
        self::$connectionTimers['ping'] = \Workerman\Timer::add(1, function (...$args) {
            foreach (self::$publishStream as $pub) {
                if (!$pub instanceof RtmpStream) {
                    continue;
                }
                $now = timestamp();
                if ($now - $pub->lastPingAt >= $pub->pingTime) {
                    $pub->lastPingAt = $now;
                    $pub->sendPingRequest();
                }
            }
        });
    }

    /**
     * 多进程 play/record 进程：注册 shm 版 publisher。
     * 有完整 GOP 才立即触发 startPlay；不完整时等刷帧轮询补触发。
     */
    static public function addShmPublishStream(string $path): ShmPublishStream
    {
        if (!isset(self::$publishStream[$path])) {
            $pub = new ShmPublishStream($path, self::getStreamShmLayout($path));
            self::$publishStream[$path] = $pub;
            self::$frameBusConsumer?->registerPath($path);
            if ($pub->hasCompleteGop()) {
                $pub->isPublishReadyEmitted = true;
                $pub->emit('on_publish_ready');
            }
        }
        return self::$publishStream[$path];
    }

    /**
     * 检查等待中的流是否已凑出完整 GOP（play 进程刷帧轮询调用）。
     *
     * 已就绪的流由 isPublishReadyEmitted 标记永久跳过，不再读段头；
     * 全部就绪后本轮直接返回（纯内存判断，不产生 shm 读）。
     */
    static public function pollShmPublishReady(): void
    {
        foreach (self::$publishStream as $pub) {
            if ($pub instanceof ShmPublishStream
                && !$pub->isPublishReadyEmitted
                && $pub->hasCompleteGop()) {
                $pub->isPublishReadyEmitted = true;
                $pub->emit('on_publish_ready');
            }
        }
    }

    /**
     * 多进程 play 进程：shm 段存在即认为流存在（探测 + 注册）。
     */
    static public bool $shmStreamDiscovery = false;

    static public function hasPublishStream(string $path): bool
    {
        if (isset(self::$publishStream[$path])) return true;

        if (self::$shmStreamDiscovery) {
            // 布局权威源是 ShmStreamDirectory：control 只通知流开始/结束，
            // 消费进程从这里读取 arena 槽位并探测 shm 段是否已建立。
            $dir = \MediaServer\Utils\ShmStreamDirectory::open(false);
            $entry = $dir?->get($path);
            if (is_array($entry) && isset($entry['arena'], $entry['slot'])) {
                $key = SharedMemoryFrameBus::keyForArena((int)$entry['arena']);
                $shm = @shmop_open($key, 'w', 0, 0);
                if ($shm !== false) {
                    // PHP 8.0+ Shmop 对象析构自动释放，shmop_close() 已弃用
                    unset($shm);
                    // ShmPublishStream 构造需要 control 下发的布局；这里用目录条目补齐。
                    self::setStreamShmLayout($path, $entry);
                    self::addShmPublishStream($path);
                    return true;
                }
            }
        }
        return false;
    }

    static public function getPublishStream(string $path): PublishStreamInterface
    {
        return self::$publishStream[$path];
    }

    /**
     * 消费进程（play/record）在流结束时清理缓存的 shm publisher。
     * ShmPublishStream 缓存了序列头（avc/hevc/aac/meta），同 path 重推若不清理，
     * 旧的序列头会污染新流（如 H264→H265 重推仍发旧 HEVC 头）。
     */
    static public function clearShmPublishStream(string $path): void
    {
        unset(self::$publishStream[$path]);
    }

    static protected function addPublishStream(PublishStreamInterface $stream): void
    {
        self::$publishStream[$stream->getPublishPath()] = $stream;
    }

    static protected function delPublishStream(string $path): void
    {
        unset(self::$publishStream[$path]);
        self::clearStreamShmLayout($path);

        // 多进程 ingest：通知消费进程该流已结束（control 侧注销由 on_close 完成）
        $bus = self::getFrameBus();
        if ($bus instanceof SharedMemoryFrameBusPublisher) {
            $bus->notifyStreamEnd($path);
        }
    }

    // ── 播放端状态 ──

    /**
     * @var array<string, array<PlayStreamInterface>>
     */
    static public array $playerStream = [];

    static public function getPlayStreams(string $path): array
    {
        return self::$playerStream[$path] ?? [];
    }

    static protected function delPlayerStream(string $path, int $objId): void
    {
        unset(self::$playerStream[$path][$objId]);
        // play 进程：最后一个播放端离开 → 停止刷帧循环，进程回到完全空闲
        if (self::$processRole === 'play') {
            self::$frameBusConsumer?->playerDetached();
        }
    }

    static protected function addPlayerStream(PlayStreamInterface $playerStream): void
    {
        $path = $playerStream->getPlayPath();
        $objIndex = spl_object_id($playerStream);

        if (!isset(self::$playerStream[$path])) {
            self::$playerStream[$path] = [];
        }
        self::$playerStream[$path][$objIndex] = $playerStream;

        if (self::hasPublishStream($path)) {
            $p_stream = self::getPublishStream($path);
            if (!$p_stream->is_on_frame) {
                $p_stream->on('on_frame', self::class . '::publisherOnFrame');
                $p_stream->is_on_frame = true;
            }
        }
    }

    // ── 帧扇出 ──

    /**
     * on_frame 事件入口。委托给 FrameBus（写共享内存）。
     */
    static function publisherOnFrame(MediaFrame $frame, PublishStreamInterface $publisher): void
    {
        self::getFrameBus()->publish($frame, $publisher);
    }

    /**
     * 按 path 扇出（多进程 play 进程用，无需 publisher 对象）。
     *
     * 慢连接按 sendState 分流：PAUSED 完全跳过，WAIT_KEYFRAME 等广播关键帧
     * 重发序列头后恢复；恢复帧不参与此前播放端建立的组包缓存链。
     */
    static public function sendToPlayersByPath(MediaFrame $frame, string $path): void
    {
        $isKey = $frame instanceof VideoFrame
            && $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME;
        $playPackCache = null;

        foreach (self::getPlayStreams($path) as $playStream) {
            if ($playStream->isPlayerIdling()) {
                continue;
            }

            switch ($playStream->sendState()) {
                case PlaySendState::PAUSED:
                    continue 2;

                case PlaySendState::WAIT_KEYFRAME:
                    if (!$isKey) {
                        continue 2;
                    }
                    $playStream->sendSequenceHeaders();
                    $playStream->setSendState(PlaySendState::RUNNING);
                    $playPackCache = $playStream->frameSend($frame, null);
                    continue 2;

                case PlaySendState::RUNNING:
                default:
                    break;
            }

            $playPackCache = $playStream->frameSend($frame, $playPackCache);
        }
    }

    // ── 推流接入 / 播放接入 ──

    /**
     * 注册推流（RTMP publish / HTTP-FLV publish 入口）。
     * 跨进程查重已由入口向 control 完成（publish.req）；这里做本进程注册。
     *
     * @return bool false = 本进程已存在同路径推流
     */
    static public function addPublish(PublishStreamInterface $stream): bool
    {
        $path = $stream->getPublishPath();

        if (isset(self::$publishStream[$path])) {
            logger()->warning('Stream {path} already publishing, reject duplicate publisher', ['path' => $path]);
            return false;
        }

        $stream->is_on_frame = false;

        $stream->on('on_publish_ready', function (...$args) use ($path) {
            foreach (self::getPlayStreams($path) as $playStream) {
                if ($playStream->isPlayerIdling()) {
                    $playStream->startPlay();
                }
            }
        });

        if (self::getFrameBus() instanceof SharedMemoryFrameBusPublisher) {
            $stream->on('on_frame', self::class . '::publisherOnFrame');
            $stream->is_on_frame = true;
        }

        $stream->on('on_close', function (...$args) use ($path) {
            foreach (self::getPlayStreams($path) as $playStream) {
                $playStream->playClose();
            }

            self::delPublishStream($path);

            // 推流结束通知（fire-and-forget，control 广播 notify.unpublish）
            self::$registryClient->send('publish.end', ['path' => $path, 'pid' => getmypid()]);

        });

        self::addPublishStream($stream);

        logger()->info(' add publisher {path}', ['path' => $path]);

        return true;
    }

    /**
     * 播放端接入。多进程 play 进程先向 control 订阅（协议 4.2）：
     * publishing 立即消费；awaiting 挂起等推流开始（10s 超时关闭）；
     * 拒绝则关闭该路播放。
     */
    static public function addPlayer(PlayStreamInterface $playerStream): void
    {
        $objIndex = spl_object_id($playerStream);
        $path = $playerStream->getPlayPath();

        $playerStream->on('on_close', function (...$args) use ($path, $objIndex) {
            self::delPlayerStream($path, $objIndex);
        });

        self::addPlayerStream($playerStream);

        // play 进程：首个播放端接入 → 启动刷帧循环（0 间隔自续，无帧退避）
        if (self::$processRole === 'play') {
            self::$frameBusConsumer?->playerAttached();
        }

        // 多进程 play 进程：向 control 订阅这路流
        // 同一进程对同一路流只订阅一次（consumer 侧另有幂等兜底）
        if (self::$processRole === 'play' && self::$frameBusConsumer !== null
            && !self::$frameBusConsumer->isSubscribed($path)) {
            self::$frameBusConsumer->subscribeStream($path);
            self::$frameBusConsumer->onPlayerClose(function (string $p) {
                foreach (self::getPlayStreams($p) as $ps) {
                    $ps->playClose();
                }
            });
        }

        // 本地已有推流（play 进程已激活该流）→ 立即开始
        if (self::hasPublishStream($path)) {
            $playerStream->startPlay();
        }

        logger()->info(' add player {path}', ['path' => $path]);
    }

}
