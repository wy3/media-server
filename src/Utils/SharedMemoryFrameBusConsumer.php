<?php

declare(strict_types=1);

namespace MediaServer\Utils;

use MediaServer\ServerConfig;
use Workerman\Timer;

/**
 * 多进程帧消费者（shm 刷帧 + control 事件驱动流生命周期）。
 *
 * 分工：
 *   - 流发现：订阅 control 的 notify.publish/unpublish/kick 推送；
 *     冷启动（或重连）时由 notify.hello 快照对齐
 *   - 播放接入：subscribe.req 异步等回复——publishing 立即消费；
 *     awaiting 挂起等 notify.publish（10s 超时关闭并 subscribe.cancel）；
 *     拒绝则关闭该路播放
 *   - 帧数据：自适应 Timer 直接刷各流 shm 段 writeSeq，连续读取未推送帧
 *     并扇出。帧路径零消息传递：有帧可发时下一轮立即重排（0 间隔，帧延迟
 *     上界≈0），无帧时退避到 IDLE_INTERVAL，避免空转打满 CPU
 */
class SharedMemoryFrameBusConsumer
{
    /** 等待推流开始的超时秒数（subscribe.req 返回 awaiting 后） */
    public const AWAIT_TIMEOUT = 10.0;

    /** 慢连接进入 PAUSED / WAIT_KEYFRAME 后的剔除超时秒数。 */
    public const STALL_TIMEOUT = 15.0;

    /**
     * 无帧可发时的退避间隔（秒）。
     *
     * 有帧时刷帧定时器 0 间隔自续（立即进入下一轮），一旦某轮没有发出任何
     * 帧就退避到这里。10ms 是「不空转烧 CPU」与「新帧到达后尽快恢复」的
     * 折中：即使某轮恰好空转，最坏也只增加 10ms 起播/追帧延迟。
     */
    public const IDLE_INTERVAL = 0.01;

    /** @var array<int, string> key => path */
    private array $paths = [];

    /** @var array<int, SharedMemoryFrameBus> key => segment */
    private array $segments = [];

    /** @var array<int, list<callable>> key => callbacks */
    private array $callbacks = [];

    private bool $registered = false;

    /** @var list<callable> 全局回调（所有流） */
    private array $anyCallbacks = [];

    /** @var array<int, int> key => 已读到的 seq */
    private array $lastReadSeq = [];

    /** @var array<int, bool> key => 序列头是否已喂过 */
    private array $seqFed = [];

    /** @var list<callable> 流结束回调 */
    private array $endCallbacks = [];

    /** @var array<int, bool> key => 流是否已结束（等 publisher 重建） */
    private array $streamEnded = [];

    /** @var array<int, int> key => 上次告警的 seq（覆盖丢失告警去重） */
    private array $gapWarned = [];

    /** 轮转所有流的起始游标 */
    private int $pollCursor = 0;

    private StreamRegistryClient $registry;

    /** @var array<string, float> path => awaiting 起始时刻（等待推流开始） */
    private array $awaiting = [];

    /** @var array<string, array> path => 流的 shm 布局（control 下发，含 arena 槽位） */
    private array $streamShm = [];

    /** @var array<string, int> path => segmentKey 缓存（unpublish 时 layout 可能已清） */
    private array $pathKeys = [];

    /**
     * 流的段定位键（crc32("a{arena}:{slot}")）。
     *
     * 只支持 arena 模式；缺少布局说明注册协议异常，直接抛错暴露。
     */
    private function segmentKey(string $path): int
    {
        $layout = $this->streamShm[$path] ?? \MediaServer\MediaServer::getStreamShmLayout($path);
        if (!isset($layout['arena'], $layout['slot'])) {
            throw new \RuntimeException("Missing arena layout for path: {$path}");
        }
        return crc32('a' . $layout['arena'] . ':' . $layout['slot']);
    }

    /**
     * 构造该流的段访问对象（使用 control 下发的 arena slot 布局）。
     */
    private function openSegment(string $path): SharedMemoryFrameBus
    {
        $layout = $this->streamShm[$path] ?? \MediaServer\MediaServer::getStreamShmLayout($path);
        if (!isset($layout['arena'], $layout['slot'])) {
            throw new \RuntimeException("Missing arena layout for path: {$path}");
        }
        return new SharedMemoryFrameBus(
            $path, $this->frameSlots, $this->dataKb, false,
            (int)$layout['arena'],
            (int)$layout['slot'],
            isset($layout['slotsPerArena']) ? max(1, (int)$layout['slotsPerArena']) : 0,
            isset($layout['slotSize']) ? (int)$layout['slotSize'] : 0
        );
    }

    /** registry 连接角色（play=subscribe，record=record） */
    private string $registryRole = 'subscribe';

    /**
     * 设置 registry 连接角色（必须在 start() 前调用）。
     */
    public function setRegistryRole(string $role): void
    {
        $this->registryRole = $role;
    }

    /** @var callable|null awaiting 超时/被拒时关闭该路播放（worker.php 注入） */
    private $playerCloseHandler = null;

    /**
     * @param int $frameSlots 帧索引槽数
     * @param int $dataKb 单个 GOP 环容量 KB
     * @param float $idleInterval 无帧可发时的退避间隔秒（有帧时固定 0 间隔自续）
     * @param bool $playerDriven 刷帧循环是否由播放端驱动：
     *   true  → 首个播放端接入时启动、最后一个播放端离开时停止（play 进程）；
     *   false → start() 即常驻（record 等没有播放端概念的消费者）
     */
    public function __construct(
        StreamRegistryClient $registry,
        private readonly int $frameSlots = 0,
        private readonly int $dataKb = 0,
        private readonly float $idleInterval = 0.05,
        private readonly bool $playerDriven = false
    ) {
        $this->registry = $registry;
    }

    /**
     * 内部 registry client（play 进程的统计上报等也走它）。
     */
    public function getRegistry(): StreamRegistryClient
    {
        return $this->registry;
    }

    /**
     * awaiting 超时/被拒时关闭该路所有播放端的回调。
     *
     * @param callable(string $path) $fn
     */
    public function onPlayerClose(callable $fn): void
    {
        $this->playerCloseHandler = $fn;
    }

    /**
     * 启动：control 订阅 + （非播放端驱动时）常驻刷帧循环。
     * 必须在 onWorkerStart 中调用。
     */
    public function start(): void
    {
        if ($this->registered) return;

        // record 等消费者没有播放端，start() 即常驻刷帧；
        // play 进程交给 playerAttached()/playerDetached() 控制启停。
        if (!$this->playerDriven) {
            $this->startPollLoop();
        }

        // control 订阅
        $this->registry->onNotify(function (array $ev) {
            $this->handleRegistryEvent($ev);
        }, $this->registryRole);
        $this->registry->onHello(function (array $paths) {
            // 快照只用于让订阅端对齐「control 侧存在哪些流」。
            // 不预注册段/不预打开段——arena 槽位布局只能由 subscribe.req
            // 回复下发；播放端接入时 addPlayer 会走 subscribeStream 拿布局并激活。
        });
        $this->registry->connect();
        $this->registered = true;
    }

    /**
     * 注册已发现的流路径（RTMP/HTTP 播放端接入等外部发现渠道）。
     */
    public function registerPath(string $path): void
    {
        $key = $this->segmentKey($path);
        $this->paths[$key] = $path;
    }

    /** 刷帧循环的一次性定时器 ID（null = 未运行）。 */
    private ?int $pollTimerId = null;

    /** 刷帧循环代次；停止时递增，阻止正在执行的回调再次续期。 */
    private int $pollGeneration = 0;

    /**
     * 启动刷帧循环。
     *
     * 有帧可发时立即重排（0 间隔），无帧时退避到 $idleInterval。
     * 重复调用无副作用。
     */
    private function startPollLoop(): void
    {
        if ($this->pollTimerId !== null) {
            return;
        }

        $generation = $this->pollGeneration;
        $this->armPoll($generation, 0.0);
    }

    /**
     * 排下一轮刷帧。
     *
     * Workerman\Timer::delay() 是一次性定时器；只有回调确实有帧输出时才继续用
     * 0 延迟排下一轮，否则退避到 $idleInterval，避免占满事件循环。
     *
     * @param int   $generation 启动代次，防止已停止的循环继续续期
     * @param float $delay      本轮延迟秒数
     */
    private function armPoll(int $generation, float $delay): void
    {
        if ($generation !== $this->pollGeneration) {
            return;
        }

        $this->pollTimerId = Timer::delay(max(0.0, $delay), function () use ($generation): void {
            if ($generation !== $this->pollGeneration) {
                return;
            }

            $this->pollTimerId = null;
            $frames = $this->pollFrames();
            $this->checkAwaitTimeout();

            $this->armPoll($generation, $frames > 0 ? 0.0 : $this->idleInterval);
        }, [], false);
    }

    /**
     * 停止刷帧循环。
     */
    private function stopPollLoop(): void
    {
        $this->pollGeneration++;

        if ($this->pollTimerId !== null) {
            Timer::del($this->pollTimerId);
            $this->pollTimerId = null;
        }
    }

    /**
     * 播放端接入（play 进程由 MediaServer::addPlayer 调用）。
     *
     * 首个播放端接入时启动刷帧循环；没有播放端时循环不运行，
     * 进程保持完全空闲（0% CPU）。
     */
    public function playerAttached(): void
    {
        if ($this->playerDriven) {
            $this->startPollLoop();
        }
    }

    /**
     * 播放端离开（play 进程由 MediaServer::delPlayerStream 调用）。
     *
     * 最后一个播放端离开后停止刷帧循环。仍有 awaiting 的订阅时继续运行，
     * 否则 10s 等待超时永远不会被检查。
     */
    public function playerDetached(): void
    {
        if (!$this->playerDriven) {
            return;
        }

        if ($this->hasActivePlayers() || $this->awaiting !== []) {
            return;
        }

        // 播放端全部离开：清掉读进度。
        // 否则下一个播放端接入时会沿用上一个播放端的 seq 起点，
        // 与它自己的 GOP 回填重叠，表现为 PTS 重复 / 时间戳停滞。
        $this->lastReadSeq = [];
        $this->seqFed = [];
        $this->gapWarned = [];
        ShmPublishStream::$gopBackfilledSeq = [];

        $this->stopPollLoop();
    }

    /**
     * 本进程是否还有播放端。
     */
    private function hasActivePlayers(): bool
    {
        foreach ($this->paths as $path) {
            if (\MediaServer\MediaServer::getPlayStreams($path) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @var array<string, bool> path => 已成功订阅（publishing 或 notify.publish） */
    private array $subscribed = [];

    /** @var array<string, bool> path => subscribe.req 进行中 */
    private array $subscribing = [];

    /**
     * 该流是否已发起过订阅（含进行中）。
     * 供 addPlayer() 判断：同一进程对同一路流只订阅一次。
     */
    public function isSubscribed(string $path): bool
    {
        return isset($this->subscribed[$path])
            || isset($this->subscribing[$path])
            || isset($this->awaiting[$path]);
    }

    /**
     * 播放端请求接入一路流（协议 4.2）。
     *
     * 订阅是 path 级的：同一路流的多个播放端只发一次 subscribe.req，
     * 避免并发订阅时某个请求超时把整条流的所有播放端一起关掉。
     */
    public function subscribeStream(string $path): void
    {
        if (isset($this->subscribed[$path]) || isset($this->subscribing[$path])) {
            return;
        }
        $this->subscribing[$path] = true;
        $this->registry->request('subscribe.req', ['path' => $path], function (?array $reply) use ($path) {
            unset($this->subscribing[$path]);
            if ($reply === null) {
                // control 不可用/超时：仅在无活跃播放端时关闭（fail-fast）
                $this->failSubscribe($path);
                return;
            }
            if (!$reply['ok']) {
                // 被拒绝（被踢/非法）
                $this->failSubscribe($path);
                return;
            }
            if ($reply['state'] === 'publishing') {
                $this->subscribed[$path] = true;
                unset($this->awaiting[$path]);
                $this->streamShm[$path] = $reply['shm'];
                $this->activateStream($path, $this->streamShm[$path]);
                return;
            }
            // awaiting：流还没推，挂起等 notify.publish，10s 超时关闭
            $this->awaiting[$path] = microtime(true);
        });
    }

    /**
     * 订阅失败：仅当该 path 没有任何活跃播放端时才关闭。
     * 避免后续接入的播放端被前面失败的订阅请求连坐。
     */
    private function failSubscribe(string $path): void
    {
        if (\MediaServer\MediaServer::getPlayStreams($path) !== []) {
            return;
        }
        unset($this->awaiting[$path]);
        $this->closePlayer($path);
    }

    /**
     * 关闭一路流的所有播放端（awaiting 超时/被拒）。
     */
    private function closePlayer(string $path): void
    {
        if ($this->playerCloseHandler !== null) {
            try {
                ($this->playerCloseHandler)($path);
            } catch (\Throwable $e) {
                logger()->warning('[consumer] player close error: {msg}', ['msg' => $e->getMessage()]);
            }
        }
        // 同步状态给 control
        $this->registry->send('subscribe.cancel', ['path' => $path]);
        unset($this->awaiting[$path]);
    }

    /**
     * awaiting 超时检查。
     */
    private function checkAwaitTimeout(): void
    {
        $now = microtime(true);
        foreach ($this->awaiting as $path => $since) {
            if (($now - $since) >= self::AWAIT_TIMEOUT) {
                unset($this->awaiting[$path]);
                logger()->warning('[consumer] {path} await timeout (no publish in {t}s), closing players', ['path' => $path, 't' => self::AWAIT_TIMEOUT]);
                $this->failSubscribe($path);
            }
        }
    }

    /**
     * 订阅某路流的帧。
     *
     * @param callable(string $path, string $payload, int $seq, bool $isKey, int $frameType, int $timestamp, int $special) $callback
     */
    public function onFrame(string $path, callable $callback): void
    {
        $key = $this->segmentKey($path);
        $this->paths[$key] = $path;
        $this->callbacks[$key][] = $callback;
    }

    /**
     * 订阅所有流的帧（发现的流自动进入）。
     *
     * @param callable(string $path, string $payload, int $seq, bool $isKey, int $frameType, int $timestamp, int $special) $callback
     */
    public function onAnyFrame(callable $callback): void
    {
        $this->anyCallbacks[] = $callback;
    }

    /**
     * 注册流结束回调。
     *
     * @param callable(string $path) $callback
     */
    public function onStreamEnd(callable $callback): void
    {
        $this->endCallbacks[] = $callback;
    }

    /**
     * 激活一路流（publish 事件/hello 快照/subscribe.req publishing 回复）。
     *
     * @param array<string, mixed> $shm control 下发的 shm 布局
     */
    private function activateStream(string $path, array $shm = []): void
    {
        if ($shm !== []) {
            $this->streamShm[$path] = $shm;
            // 同步给 MediaServer：hasPublishStream 探测 arena 段、以及
            // addShmPublishStream 构造 ShmPublishStream 时从这里取 arena 槽位
            \MediaServer\MediaServer::setStreamShmLayout($path, $shm);
            try {
                \MediaServer\MediaServer::addShmPublishStream($path);
            } catch (\RuntimeException $e) {
                // shm 段可能尚未由生产者建立（如拉流配置首帧到达前），pollFrames 会重试
            }
        }
        $this->registerPath($path);
        try {
            $key = $this->segmentKey($path);
            $this->pathKeys[$path] = $key;
        } catch (\RuntimeException $e) {
            // 尚未拿到布局（如首次 publish），pollFrames 拿到后再重试
            return;
        }
        if (!isset($this->segments[$key])) {
            try {
                $this->segments[$key] = $this->openSegment($path);
            } catch (\RuntimeException $e) {
                // 段还没建（publish 事件先于首帧）——pollFrames 里重试
            }
        }
    }

    /** @var bool 是否忽略 control 的流发现事件（record 任务模式下由 assign 显式注册 path） */
    private bool $ignoreDiscovery = false;

    /**
     * 设置为“任务驱动”模式：忽略 notify.publish/notify.unpublish 的自动流发现，
     * 只消费通过 onFrame()/registerPath() 显式注册的 path。
     */
    public function setIgnoreDiscovery(bool $ignore): void
    {
        $this->ignoreDiscovery = $ignore;
    }

    /**
     * 处理 control 推送事件。
     *
     * @param array<string, mixed> $ev
     */
    private function handleRegistryEvent(array $ev): void
    {
        if ($this->ignoreDiscovery && in_array((string)($ev['op'] ?? ''), ['notify.publish', 'notify.unpublish'], true)) {
            return;
        }
        switch ($ev['op'] ?? '') {
            case 'notify.publish':
                $path = (string)($ev['path'] ?? '');
                if ($path === '') break;
                $this->subscribed[$path] = true;
                unset($this->awaiting[$path]);   // 等到了（如果在等）
                $shm = is_array($ev['shm'] ?? null) ? $ev['shm'] : [];
                $this->activateStream($path, $shm);
                break;

            case 'notify.unpublish':
                $path = (string)($ev['path'] ?? '');
                if ($path === '') break;
                unset($this->subscribed[$path], $this->awaiting[$path]);
                $key = $this->pathKeys[$path] ?? null;
                if ($key === null) {
                    try {
                        $key = $this->segmentKey($path);
                    } catch (\RuntimeException $e) {
                        // 从未拿到布局（流还没真正开始），无需清理段状态
                        unset($this->streamShm[$path]);
                        \MediaServer\MediaServer::clearStreamShmLayout($path);
                        \MediaServer\MediaServer::clearShmPublishStream($path);
                        break;
                    }
                }
                if (isset($this->segments[$key]) || isset($this->lastReadSeq[$key])) {
                    $this->streamEnded[$key] = true;
                    foreach ($this->endCallbacks as $cb) {
                        try {
                            $cb($path);
                        } catch (\Throwable $e) {
                            logger()->warning('[consumer] stream end error: {msg}', ['msg' => $e->getMessage()]);
                        }
                    }
                    unset($this->lastReadSeq[$key], $this->seqFed[$key], $this->gapWarned[$key], $this->segments[$key]);
                }
                unset($this->streamShm[$path], $this->pathKeys[$path]);
                \MediaServer\MediaServer::clearStreamShmLayout($path);
                \MediaServer\MediaServer::clearShmPublishStream($path);
                break;

            case 'notify.kick':
                // 该路播放被管理端踢出：关闭本地播放端
                $path = (string)($ev['path'] ?? '');
                if ($path !== '') {
                    $this->closePlayer($path);
                }
                break;
        }
    }

    /**
     * 刷帧主循环：时间预算内按顺序轮转所有流，每路每轮最多 dispatch 1 帧。
     *
     * 无播放端且无 per-path 回调的流跳过刷帧（并释放 shm 段），
     * 避免 play 进程在无人观看时空转烧 CPU。
     *
     * @return int 本次实际扇出的帧数（含序列头），0 表示本轮无数据可发
     */
    private function pollFrames(): int
    {
        $frames = 0;
        $keys = array_keys($this->paths);
        $total = count($keys);
        if ($total === 0) {
            return 0;
        }

        $deadline = microtime(true) + ServerConfig::$pollBudgetMs / 1000;
        \MediaServer\MediaServer::pollShmPublishReady();
        $start = $this->pollCursor % $total;
        $processed = 0;

        for ($i = 0; $i < $total; $i++) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $key = $keys[($start + $i) % $total];
            $path = $this->paths[$key];
            $processed++;
            $hasPlayers = \MediaServer\MediaServer::getPlayStreams($path) !== [];
            if ($hasPlayers) {
                foreach (\MediaServer\MediaServer::getPlayStreams($path) as $ps) {
                    if ($ps->isStalled(self::STALL_TIMEOUT)) {
                        logger()->warning(
                            '[consumer] closing stalled player path={path} pid={pid} state={state} stalled={s}s peakBuffer={n}',
                            [
                                'path' => $path,
                                'pid' => getmypid(),
                                'state' => method_exists($ps, 'sendStateLabel') ? $ps->sendStateLabel() : $ps->sendState(),
                                's' => method_exists($ps, 'stalledFor') ? round($ps->stalledFor(), 3) : self::STALL_TIMEOUT,
                                'n' => method_exists($ps, 'peakSendBufferSize') ? $ps->peakSendBufferSize() : 0,
                            ]
                        );
                        $ps->playClose();
                    }
                }
            }
            if (!$hasPlayers && !isset($this->callbacks[$key])) {
                // 释放段缓存，等订阅回来再重建
                if (isset($this->segments[$key])) {
                    unset($this->segments[$key], $this->lastReadSeq[$key]);
                }
                continue;
            }
            $seg = $this->segments[$key] ?? null;
            if ($seg === null) {
                try {
                    $this->segments[$key] = $this->openSegment($path);
                    // 段刚建好时补注册 publisher，供 GOP 回填和 startPlay 判定使用
                    try {
                        \MediaServer\MediaServer::addShmPublishStream($path);
                    } catch (\RuntimeException $e) {
                        // 段头未就绪，下一轮再试
                    }
                } catch (\RuntimeException $e) {
                    continue;
                }
            }
            $frames += $this->dispatch($key, $path, $deadline);
        }

        $this->pollCursor = $processed > 0 ? ($start + $processed - 1) % $total : $start;
        return $frames;
    }

    /**
     * 追指定流的新帧（连续读语义）。
     *
     * 每轮最多发送 $maxFrames 帧，并在 $deadline 到达时立即停止。
     *
     * @return int 本次扇出的帧数
     */
    public function dispatch(int $key, string $path, float $deadline, int $maxFrames = 1): int
    {
        if ($path === '') return 0;

        $sent = 0;

        // 流已结束（同 path 再次推流）：publisher 重建段，重置状态
        if ($this->streamEnded[$key] ?? false) {
            $this->streamEnded[$key] = false;
            unset($this->lastReadSeq[$key], $this->seqFed[$key]);
        }

        $seg = $this->segments[$key] ?? null;
        if ($seg === null) return 0;

        // 一次取发布进度快照：writeSeq 作为本轮读取上界，gopBroken/lastKeySeq 供循环内使用。
        // 循环内不再重复读段头（每帧 2 次 → 每轮 1 次）。
        $h = $seg->seqState();
        $writeSeq = $h['writeSeq'];
        $gopBroken = $h['gopBroken'] === 1;
        $lastKeySeq = $h['lastKeySeq'];

        // 序列头（专用槽）作为流的首批帧喂给回调；缺的后续刷帧补喂。
        // 先看 seqFed 标记，只有还没喂过的槽才去读——避免每轮读 4×64KB
        // （实际只用到槽头 28 字节，载荷只在首次需要）。
        $seqSlots = [
            1 => SharedMemoryFrameBus::SEQ_META,
            2 => SharedMemoryFrameBus::SEQ_AVC,
            4 => SharedMemoryFrameBus::SEQ_HEVC,
            3 => SharedMemoryFrameBus::SEQ_AAC,
        ];
        foreach ($seqSlots as $specialId => $slot) {
            if (microtime(true) >= $deadline || $sent >= $maxFrames) break;
            if ($this->seqFed[$key][$specialId] ?? false) continue;
            $sf = $seg->readSeqSlot($slot);
            if ($sf === null) { unset($this->seqFed[$key][$specialId]); continue; }
            $this->seqFed[$key][$specialId] = true;
            foreach ($this->anyCallbacks as $cb) {
                $cb($path, $sf['payload'], $sf['seq'], $sf['isKey'], $sf['frameType'], $sf['timestamp'], $sf['special']);
            }
            if (isset($this->callbacks[$key])) {
                foreach ($this->callbacks[$key] as $cb) {
                    $cb($path, $sf['payload'], $sf['seq'], $sf['isKey'], $sf['frameType'], $sf['timestamp'], $sf['special']);
                }
            }
            $sent++;
        }

        // 首次接入：若播放端已通过 startPlay 做 GOP 回填，从回填结束处继续；
        // 否则从当前实时位置开始（record 进程无播放端，直接实时）
        if (!isset($this->lastReadSeq[$key])) {
            $startFrom = $writeSeq;
            if (\MediaServer\MediaServer::hasPublishStream($path)) {
                $pub = \MediaServer\MediaServer::getPublishStream($path);
                if ($pub instanceof ShmPublishStream) {
                    // 起点对齐到本进程最远的 GOP 回填位置，避免与回填重叠。
                    $backfilled = ShmPublishStream::$gopBackfilledSeq[$path] ?? 0;
                    if ($backfilled > 0) {
                        $startFrom = $backfilled;
                    }
                }
            }
            $this->lastReadSeq[$key] = $startFrom;
        }

        // 连续读取
        while ($this->lastReadSeq[$key] < $writeSeq) {
            if (microtime(true) >= $deadline || $sent >= $maxFrames) break;
            $seq = $this->lastReadSeq[$key] + 1;
            if ($gopBroken) {
                $this->lastReadSeq[$key] = max($this->lastReadSeq[$key], $lastKeySeq);
                continue;
            }
            $frame = $seg->read($seq);
            $this->lastReadSeq[$key] = $seq;
            if ($frame === null) {
                if (($this->gapWarned[$key] ?? 0) < $seq - 1) {
                    logger()->warning('[consumer] {path} seq={seq} unreadable (overwritten?), resync to next keyframe', ['path' => $path, 'seq' => $seq]);
                    $this->gapWarned[$key] = $seq;
                }
                $this->lastReadSeq[$key] = max($this->lastReadSeq[$key], $lastKeySeq);
                continue;
            }

            try {
                foreach ($this->anyCallbacks as $cb) {
                    $cb($path, $frame['payload'], $frame['seq'], $frame['isKey'], $frame['frameType'], $frame['timestamp'], $frame['special']);
                }
                if (isset($this->callbacks[$key])) {
                    foreach ($this->callbacks[$key] as $cb) {
                        $cb($path, $frame['payload'], $frame['seq'], $frame['isKey'], $frame['frameType'], $frame['timestamp'], $frame['special']);
                    }
                }
                $sent++;
            } catch (\Throwable $e) {
                logger()->warning('[consumer] frame dispatch error seq={seq}: {msg} @ {file}:{line}', [
                    'seq' => $seq, 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * 设置指定流首次接入的起始 seq（录像任务从 assign 携带的 startSeq 开始读）。
     */
    public function setStartSeq(string $path, int $seq): void
    {
        if ($seq <= 0) return;
        $key = $this->segmentKey($path);
        $this->lastReadSeq[$key] = $seq - 1;
    }

    /**
     * 取消订阅。
     */
    public function offFrame(string $path): void
    {
        $key = $this->segmentKey($path);
        unset($this->callbacks[$key], $this->segments[$key], $this->paths[$key], $this->lastReadSeq[$key], $this->seqFed[$key]);
    }
}

