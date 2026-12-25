<?php

declare(strict_types=1);

namespace MediaServer\Utils;

use PDO;
use MediaServer\RemoteSource\Common\RelaySourceManager;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 流注册表 + 事件中心（control 进程内运行，协议见 docs/multiprocess/06-registry-protocol.md）。
 *
 * control 是全局唯一权威（单线程事件循环，串行处理）：
 *   - 监听：Worker 实例（Text 协议，行分隔 JSON），由 worker.php 声明后 bind()
 *   - 内存表为权威状态；SQLite 批量落盘（1s Timer），崩溃后恢复
 *   - 连接分类：每条连接握手（hello）时声明角色 ingest / subscribe / admin
 *   - ingest 连接断开 = 进程崩溃：注销其全部流并广播 unpublish（自愈）
 *
 * 全局依赖：control 挂即服务不可用（设计取舍：快速失败，不降级）。
 */
class StreamRegistryControl
{
    /**
     * 心跳过期阈值（秒）。只兜 ingest 进程假死（TCP 未断但完全停摆），
     * 正常崩溃由 handleClose（连接断开）即时自愈。CPU 饱和时 ingest 的
     * 5s 心跳定时器会被挤压延迟，阈值必须远大于可预期的过载延迟。
     */
    public const STALE_AFTER = 60.0;

    private static ?PDO $pdo = null;

    /**
     * 权威注册表：path => ['pid'=>int, 'ts'=>float, 'shm'=>array]
     *
     * @var array<string, array{pid:int, ts:float, shm:array}>
     */
    private static array $streams = [];

    /**
     * arena 槽位分配表：arenaIndex => ['slots' => slotIndex => path, 'size' => 槽数]。
     * 槽位生命周期 = 流注册（分配）到注销/崩溃自愈（回收）。
     *
     * @var array<int, array{slots: array<int, string>, size: int}>
     */
    private static array $arenas = [];

    /** 共享内存流目录：control 在发布/注销时登记/删除，消费进程据此读取布局。 */
    private static ?ShmStreamDirectory $shmDirectory = null;

    private static function shmDirectory(): ?ShmStreamDirectory
    {
        return self::$shmDirectory ??= ShmStreamDirectory::open(true);
    }

    private static function slotsPerArena(): int
    {
        // arena 是唯一支持的共享内存布局，不提供关闭开关；
        // 槽数只能通过 MP_SHM_SLOTS_PER_ARENA 调容量。
        return max(1, \MediaServer\ServerConfig::$shmSlotsPerArena);
    }

    /**
     * 单槽完整布局（control 下发给生产者）。返回 frameSlots/gopKb/slotSize，
     * 保证各进程用同一组值建段，不再从本地配置推导。
     */
    private static function shmLayout(): array
    {
        $frameSlots = \MediaServer\ServerConfig::$shmFrameSlots > 0
            ? \MediaServer\ServerConfig::$shmFrameSlots : 200;
        $gopKb = \MediaServer\ServerConfig::$shmDataKb > 0
            ? \MediaServer\ServerConfig::$shmDataKb : 2048;
        $gopBlocks = (int)ceil($gopKb * 1024 / 4096);
        return [
            'frameSlots' => $frameSlots,
            'gopKb' => $gopKb,
            'slotSize' => 4096 + 4 * 65536 + $frameSlots * 40 + $gopBlocks * 4096,
        ];
    }

    /**
     * 从 arena 池分配一个槽位。
     *
     * 分配策略：优先复用同段内已释放的槽（减少段数），否则在末段追加，
     * 末段满了才开新段。
     *
     * @return array{arena:int, slot:int}
     */
    private static function allocSlot(): array
    {
        $per = self::slotsPerArena();

        foreach (self::$arenas as $arena => &$info) {
            for ($i = 0; $i < $info['size']; $i++) {
                if (!isset($info['slots'][$i])) {
                    return ['arena' => $arena, 'slot' => $i];
                }
            }
            if ($info['size'] < $per) {
                $slot = $info['size'];
                $info['size'] = $slot + 1;
                return ['arena' => $arena, 'slot' => $slot];
            }
        }
        unset($info);

        $arena = count(self::$arenas) > 0 ? max(array_keys(self::$arenas)) + 1 : 0;
        self::$arenas[$arena] = ['slots' => [], 'size' => 1];
        return ['arena' => $arena, 'slot' => 0];
    }

    /**
     * 回收槽位（流注销时）。
     *
     * @param array<string, mixed> $shm 流注册时下发的 shm 布局
     */
    private static function freeSlot(array $shm): void
    {
        if (!isset($shm['arena'], $shm['slot'])) return;
        $arena = (int)$shm['arena'];
        $slot = (int)$shm['slot'];
        if (isset(self::$arenas[$arena]['slots'][$slot])) {
            unset(self::$arenas[$arena]['slots'][$slot]);
        }
    }

    /** @var array<string, array{role:string, pid:int, ts:float, data:array}> 各进程统计 */
    private static array $stats = [];

    /**
     * 按路径聚合的直播流详情（来自 ingest 的 stats.report）。
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $streamInfo = [];

    /** @var array<string, int> path => 0=关闭录像 1=开启录像（默认开启） */
    private static array $recordSwitches = [];

    /**
     * 封面索引：path => ['file'=>文件名, 'generatedAt'=>毫秒时间戳, 'source'=>'shm'|'canvas']。
     * 由 cover worker 写入（admin.cover.set），control 只读并转发给后台。
     *
     * @var array<string, array{file:string,generatedAt:int,source:string}>
     */
    private static array $covers = [];

    /** @var array<string, float> path => 封面刷新请求下发时刻（秒） */
    private static array $coverRefreshSent = [];

    /** @var array<string, array{taskId:string,path:string,sessionId:string,owner:string,epoch:int,state:string,shm:array,startSeq:int,lastSeq:int,createdAt:int,updatedAt:int,stoppedAt:int}> */
    private static array $recordTasks = [];

    /**
     * 录像 worker 状态（内存权威；SQLite 批量落盘）。
     *
     * @var array<string, array{workerId:string,pid:int,state:string,activeTasks:int,backlogFrames:int,writeLatency:int,loopLagMs:int,lastReportAt:float,connId:int}>
     */
    private static array $recordWorkers = [];

    /** 录像任务 epoch 计时器是否已启动 */
    private static bool $recordTimerStarted = false;

    /** 封面刷新定时器是否已启动 */
    private static bool $coverTimerStarted = false;

    /** 拉流配置管理器 */
    private static ?RelaySourceManager $relayManager = null;

    /** 录像 worker 心跳/上报超时（秒） */
    private const RECORD_WORKER_STALE_AFTER = 6.0;

    /** 同一任务最多连续 reject 次数 */
    private const MAX_ASSIGN_REJECT = 3;

    /** @var array<string, int> taskId => 连续 reject 次数 */
    private static array $assignRejects = [];

    /** @var array<int, TcpConnection> 全部已握手连接 */
    private static array $conns = [];

    /** @var array<int, TcpConnection> 订阅端连接（notify 推送对象，含 ingest 的 kick 接收） */
    private static array $notifyTargets = [];

    /** @var bool SQLite 有未落盘变更 */
    private static bool $dirty = false;

    /** @var bool 落盘定时器已启动 */
    private static bool $flushTimerStarted = false;

    private static ?string $dbFile = null;

    public static function setDbFile(string $file): void
    {
        self::$dbFile = $file;
    }

    /**
     * 在 control 子进程启动时初始化拉流配置管理器。
     *
     * 必须在 fork 之后调用：fork 前打开 SQLite 会让 WAL/SHM 文件描述符
     * 被多个子进程共享，某个子进程退出时会把 WAL 文件删掉，导致写入丢失。
     */
    public static function initRelayManager(): void
    {
        $file = self::dbFile();
        $relayDb = dirname($file) . DIRECTORY_SEPARATOR . 'relay_sources.db';
        self::$relayManager = new RelaySourceManager(
            $relayDb,
            static function (int $pid, array $event): void {
                self::pushToRole('relay', $pid, $event);
            },
            static function (string $path): bool {
                return isset(self::$streams[$path]);
            }
        );
    }

    public static function dbFile(): string
    {
        return self::$dbFile ?? (sys_get_temp_dir() . '/media-server-registry.db');
    }

    /**
     * 绑定 Worker 实例（worker.php 声明 Worker 后调用，挂 onMessage/onClose）。
     */
    public static function bind(Worker $worker): void
    {
        self::restore();
        $worker->onMessage = function (TcpConnection $conn, string $line) {
            $line = trim($line);
            if ($line !== '') {
                self::handleLine($conn, $line);
            }
        };
        $worker->onClose = function (TcpConnection $conn) {
            self::handleClose($conn);
        };
    }

    /**
     * 处理一条协议消息。
     */
    protected static function handleLine(TcpConnection $conn, string $line): void
    {
        if (getenv('MP_DEBUG')) {
            logger()->debug("[registry-ctrl] recv: $line");
        }
        $msg = json_decode($line, true);
        if (!is_array($msg) || !isset($msg['op'])) {
            // 仅对带 mid 的请求回复，避免 mid=0 的非法报文产生无 op 的回复
            $mid = is_array($msg) ? (int)($msg['mid'] ?? 0) : 0;
            if ($mid > 0) {
                $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'bad request']) . "\n");
            }
            return;
        }
        $op = (string)$msg['op'];
        $mid = isset($msg['mid']) ? (int)$msg['mid'] : 0;
        $connId = spl_object_id($conn);

        // 握手：未注册连接发 hello 注册角色；发其他消息则按 op 推断角色
        // 自动注册（容忍 client 建连后未握手即发请求的时序）
        if (!isset(self::$conns[$connId])) {
            if ($op === 'hello') {
                $role = (string)($msg['role'] ?? '?');
                self::$conns[$connId] = ['role' => $role, 'pid' => (int)($msg['pid'] ?? 0)];
                // subscribe 收 notify.publish/unpublish；record 只收 notify.record.*
                // cover 收 notify.cover.refresh
                if (in_array($role, ['ingest', 'subscribe', 'record', 'cover', 'relay'], true)) {
                    self::$notifyTargets[$connId] = $conn;
                }
                if ($role === 'subscribe') {
                    // 订阅端冷启动对齐：先推全量快照
                    $conn->send(json_encode(['op' => 'notify.hello', 'paths' => array_keys(self::$streams)]) . "\n");
                }
                $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                if ($role === 'relay' && (int)($msg['pid'] ?? 0) > 0) {
                    self::$relayManager?->registerWorker((int)$msg['pid']);
                }
                return;
            }
            // 未握手先发业务消息：按 op 前缀推断角色自动注册
            $role = str_starts_with($op, 'admin.') ? 'admin'
                : (str_starts_with($op, 'record.') ? 'record'
                : (str_starts_with($op, 'relay.') ? 'relay'
                : (str_starts_with($op, 'subscribe.') ? 'subscribe'
                : ((str_starts_with($op, 'hello') && ($msg['role'] ?? '') === 'cover') ? 'cover' : 'ingest'))));
            self::$conns[$connId] = ['role' => $role, 'pid' => (int)($msg['pid'] ?? 0)];
            if (in_array($role, ['ingest', 'subscribe', 'record', 'cover', 'relay'], true)) {
                self::$notifyTargets[$connId] = $conn;
            }
            if ($role === 'subscribe') {
                self::$subscribers[$connId] = $conn;
            }
            // relay.register 会显式注册；这里不按 ingest 注册，避免普通推流 worker 认领拉流任务
            // 不 return——继续处理本条消息
        }

        switch ($op) {
            // ── ingest ──
            case 'publish.req':
                $path = (string)($msg['path'] ?? '');
                $pid = (int)($msg['pid'] ?? 0);
                $shm = is_array($msg['shm'] ?? null) ? $msg['shm'] : [];
                logger()->info("[registry] publish.req path={path} pid={pid}", ['path' => $path, 'pid' => $pid]);
                $existing = self::$streams[$path] ?? null;
                if ($existing !== null && $existing['pid'] !== $pid
                    && (microtime(true) - $existing['ts']) <= self::STALE_AFTER) {
                    // 重复推流：别处正在推
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'path busy']) . "\n");
                    break;
                }
                // arena 槽位分配（重推同 path 复用原槽，避免第二路覆盖同槽段头）
                if (isset($existing['shm']['arena'])) {
                    $shm['arena'] = $existing['shm']['arena'];
                    $shm['slot'] = $existing['shm']['slot'];
                    $shm['slotsPerArena'] = $existing['shm']['slotsPerArena'] ?? self::slotsPerArena();
                } else {
                    $loc = self::allocSlot();
                    $shm['arena'] = $loc['arena'];
                    $shm['slot'] = $loc['slot'];
                    $shm['slotsPerArena'] = self::slotsPerArena();
                    self::$arenas[$loc['arena']]['slots'][$loc['slot']] = $path;
                }
                // slotSize 由 control 统一计算下发，所有进程据此算 slotOffset，
                // 不再依赖各进程本地构造参数推导（消费端硬编码 0/0 会算错 slot>0 的偏移）。
                // 单槽布局由 control 统一计算下发：生产者据此建段，
                // 消费进程从 ShmStreamDirectory 读取同一份布局。
                $shmLayout = self::shmLayout();
                $shm['frameSlots'] = $shmLayout['frameSlots'];
                $shm['gopKb'] = $shmLayout['gopKb'];
                $shm['slotSize'] = $shmLayout['slotSize'];
                $role = (string)($msg['role'] ?? 'ingest');
                self::$streams[$path] = ['pid' => $pid, 'ts' => microtime(true), 'shm' => $shm, 'role' => $role];
                // 拉流配置默认不自动录像：仅当对应配置显式开启 autoRecord 才创建录像任务。
                // 已有显式录像开关记录（用户手动开/关或保存配置写入）优先，不覆盖。
                if ($role === 'relay') {
                    $relaySource = self::$relayManager?->sourceByLocalPath($path);
                    self::initRelayRecordSwitch($path, !empty($relaySource['autoRecord']));
                }
                // 登记到共享内存目录：消费进程从此处读取权威布局。
                self::shmDirectory()?->register(
                    $path,
                    (int)$shm['arena'],
                    (int)$shm['slot'],
                    (int)$shm['frameSlots'],
                    (int)ceil((int)$shm['gopKb'] * 1024 / 4096),
                    (int)($shm['slotsPerArena'] ?? self::slotsPerArena()),
                    (int)$shm['slotSize']
                );
                self::$conns[$connId]['pid'] = $pid;
                self::$conns[$connId]['paths'][$path] = $path;
                self::$dirty = true;
                self::ensureFlushTimer();
                self::ensureCoverTimer();
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'shm' => $shm]) . "\n");
                // 群发流开始通知（等待中的播放端开始消费）
                self::pushToSubscribers(['op' => 'notify.publish', 'path' => $path, 'shm' => $shm]);
                self::createRecordTask($path, $shm);
                break;

            case 'publish.end':
                $path = (string)($msg['path'] ?? '');
                // publish.end 只是流结束通知；源是否重启由 relay.status 决定，
                // 这里不能标记源停止，否则旧会话的结束事件会打断新会话。
                self::removeStream($path, 0, false);
                unset(self::$conns[$connId]['paths'][$path]);
                break;   // fire-and-forget，无回复

            case 'heartbeat':
                $now = microtime(true);
                $pid = (int)($msg['pid'] ?? 0);
                foreach ((array)($msg['paths'] ?? []) as $p) {
                    if (isset(self::$streams[$p]) && self::$streams[$p]['pid'] === $pid) {
                        self::$streams[$p]['ts'] = $now;
                    }
                }
                break;

            case 'stats.report':
                $role = (string)($msg['role'] ?? '?');
                $pid = (int)($msg['pid'] ?? 0);
                if (($role === 'ingest' || $role === 'relay') && $pid > 0) {
                    self::$relayManager?->updateWorkerLoad($pid, max(0, (int)($msg['activeRelayTasks'] ?? 0)));
                }
                foreach ((array)($msg['data']['streams'] ?? $msg['streams'] ?? []) as $info) {
                    if (is_array($info) && isset($info['publishStreamPath'])) {
                        self::$streamInfo[(string)$info['publishStreamPath']] = $info;
                    }
                }
                self::$stats[$role . ':' . $pid] = [
                    'role' => $role, 'pid' => $pid, 'ts' => microtime(true),
                    'data' => is_array($msg['data'] ?? null) ? $msg['data'] : [],
                ];
                break;

            // ── play/record ──
            case 'subscribe.req':
                $path = (string)($msg['path'] ?? '');
                if (isset(self::$streams[$path])) {
                    $s = self::$streams[$path];
                    // 流存在：立即消费（shm 布局由 control 下发）
                    $conn->send(json_encode([
                        'mid' => $mid, 'ok' => true, 'state' => 'publishing', 'shm' => $s['shm'],
                    ]) . "\n");
                } else {
                    // 流未推：等待 notify.publish（超时由客户端定时器兜底）
                    $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'state' => 'awaiting']) . "\n");
                }
                break;

            case 'subscribe.cancel':
                // 等待超时/关闭：control 侧无需操作（订阅关系按连接维护）
                break;

            // ── record worker ──
            case 'record.register':
                $workerId = (string)($msg['workerId'] ?? '');
                if ($workerId === '') {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'missing workerId']) . "\n");
                    break;
                }
                self::$recordWorkers[$workerId] = [
                    'workerId' => $workerId,
                    'pid' => (int)($msg['pid'] ?? 0),
                    'state' => 'HEALTHY',
                    'activeTasks' => 0,
                    'backlogFrames' => 0,
                    'writeLatency' => 0,
                    'loopLagMs' => 0,
                    'lastReportAt' => microtime(true),
                    'connId' => $connId,
                ];
                self::$dirty = true;
                $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                self::ensureRecordTimer();
                // 启动恢复的任务可能早于 worker 注册到达，此时被挂为 REASSIGNING；
                // worker 刚注册即重试派发，避免一直等到下一次巡检。
                foreach (array_keys(self::$recordTasks) as $pendingTaskId) {
                    if ((self::$recordTasks[$pendingTaskId]['state'] ?? '') === 'REASSIGNING') {
                        self::assignTask((string)$pendingTaskId);
                    }
                }
                break;

            case 'record.load':
                $workerId = (string)($msg['workerId'] ?? '');
                if (!isset(self::$recordWorkers[$workerId])) {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'not registered', 'op' => 'record.load']) . "\n");
                    break;
                }
                self::$recordWorkers[$workerId]['state'] = (string)($msg['state'] ?? 'HEALTHY');
                self::$recordWorkers[$workerId]['activeTasks'] = max(0, (int)($msg['activeTasks'] ?? 0));
                self::$recordWorkers[$workerId]['backlogFrames'] = max(0, (int)($msg['backlogFrames'] ?? 0));
                self::$recordWorkers[$workerId]['writeLatency'] = max(0, (int)($msg['writeLatencyMs'] ?? 0));
                self::$recordWorkers[$workerId]['loopLagMs'] = max(0, (int)($msg['loopLagMs'] ?? 0));
                self::$recordWorkers[$workerId]['lastReportAt'] = microtime(true);
                self::$recordWorkers[$workerId]['connId'] = $connId;
                if ($mid > 0) {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                }
                break;

            case 'record.assign.ack':
                self::handleAssignAck($msg);
                break;

            case 'record.revoke.ack':
                $taskId = (string)($msg['taskId'] ?? '');
                if (isset(self::$recordTasks[$taskId])) {
                    self::$recordTasks[$taskId]['state'] = 'STOPPED';
                    self::$recordTasks[$taskId]['stoppedAt'] = timestamp();
                    self::$recordTasks[$taskId]['updatedAt'] = timestamp();
                    self::$dirty = true;
                }
                break;

            case 'record.task.failed':
                $taskId = (string)($msg['taskId'] ?? '');
                if (isset(self::$recordTasks[$taskId])) {
                    logger()->error('[record] task failed {taskId} {reason}', ['taskId' => $taskId, 'reason' => $msg['reason'] ?? 'unknown']);
                    self::reassignTask($taskId);
                }
                break;

            // ── relay worker (execution may live in ingest) ──
            case 'relay.register':
                $pid = (int)($msg['pid'] ?? 0);
                if ($pid <= 0) {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'missing pid']) . "\n");
                    break;
                }
                self::$relayManager?->registerWorker($pid);
                $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                break;

            case 'relay.load':
                self::$relayManager?->updateWorkerLoad((int)($msg['pid'] ?? 0), max(0, (int)($msg['activeTasks'] ?? 0)));
                if ($mid > 0) {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                }
                break;

            case 'relay.assign.ack':
                self::$relayManager?->handleAssignAck(
                    (int)($msg['pid'] ?? 0),
                    (string)($msg['id'] ?? ''),
                    (int)($msg['epoch'] ?? 0),
                    (bool)($msg['ok'] ?? false),
                    (string)($msg['reason'] ?? '')
                );
                break;

            case 'relay.status':
                self::$relayManager?->handleStatus(
                    (int)($msg['pid'] ?? 0),
                    (string)($msg['id'] ?? ''),
                    (int)($msg['epoch'] ?? 0),
                    is_array($msg['status'] ?? null) ? $msg['status'] : []
                );
                break;

            case 'relay.revoke.ack':
                self::$relayManager?->handleRevokeAck(
                    (int)($msg['pid'] ?? 0),
                    (string)($msg['id'] ?? ''),
                    (int)($msg['epoch'] ?? 0)
                );
                break;

            // ── admin ──
            case 'admin.list':
                logger()->debug('[registry] admin.list streams={n}', ['n' => count(self::$streams)]);
                $paths = array_keys(self::$streams);
                $infos = [];
                foreach ($paths as $path) {
                    $info = self::$streamInfo[$path] ?? ['publishStreamPath' => $path];
                    $info['publishStreamPath'] = $path;
                    $infos[] = $info;
                }
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'paths' => $paths, 'streams' => $infos]) . "\n");
                break;

            case 'admin.stats':
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'stats' => self::$stats]) . "\n");
                break;

            case 'admin.kick':
                $path = (string)($msg['path'] ?? '');
                if (!isset(self::$streams[$path])) {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'not found']) . "\n");
                    break;
                }
                $ownerPid = self::$streams[$path]['pid'];
                $ownerRole = (string)(self::$streams[$path]['role'] ?? 'ingest');
                // 通知 owner（ingest 或 relay）断开该推流
                self::pushToRole($ownerRole, $ownerPid, ['op' => 'notify.kick', 'path' => $path]);
                // 通知订阅端流结束（播放端关播放、录像端 finalize）
                self::removeStream($path);
                $conn->send(json_encode(['mid' => $mid, 'ok' => true]) . "\n");
                break;

            case 'admin.record.set':
                $path = (string)($msg['path'] ?? '');
                if ($path === '') {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'missing path']) . "\n");
                    break;
                }
                $enabled = (bool)($msg['enabled'] ?? false);
                $result = self::setRecordSwitch($path, $enabled);
                $conn->send(json_encode(array_merge(['mid' => $mid, 'ok' => true], $result)) . "\n");
                break;

            case 'admin.record.list':
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'switches' => self::listRecordSwitches()]) . "\n");
                break;

            case 'admin.cover.list':
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'covers' => self::listCovers()]) . "\n");
                break;

            case 'admin.cover.refresh':
                $path = (string)($msg['path'] ?? '');
                if ($path === '') {
                    $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => 'missing path']) . "\n");
                    break;
                }
                $result = self::requestCoverRefresh($path);
                $conn->send(json_encode(array_merge(['mid' => $mid, 'ok' => true], $result)) . "\n");
                break;

            case 'admin.cover.set':
                self::handleCoverSet($msg);
                // 带 op 字段，避免与 hello 的 mid=0 ok 回复混淆
                $conn->send(json_encode(['mid' => $mid, 'ok' => true, 'op' => 'admin.cover.set']) . "\n");
                break;

            case 'admin.relay.list':
                $conn->send(json_encode([
                    'mid' => $mid, 'ok' => true, 'sources' => self::$relayManager?->list() ?? [],
                ]) . "\n");
                break;

            case 'admin.relay.save':
                $relayPayload = is_array($msg['source'] ?? null) ? $msg['source'] : [];
                $relayId = trim((string)($relayPayload['id'] ?? ''));
                $beforeRelay = $relayId !== '' ? (self::$relayManager?->findById($relayId)) : null;
                $oldAutoRecord = $beforeRelay !== null ? (bool)($beforeRelay['autoRecord'] ?? false) : false;
                $oldLocalPath = $beforeRelay !== null ? (string)$beforeRelay['localPath'] : '';
                $result = self::$relayManager?->save($relayPayload)
                    ?? ['ok' => false, 'reason' => 'relay manager unavailable'];
                if (($result['ok'] ?? false) === true) {
                    $afterRelay = $relayId !== '' ? (self::$relayManager?->findById($relayId)) : null;
                    $newAutoRecord = $afterRelay !== null ? (bool)($afterRelay['autoRecord'] ?? false) : false;
                    $newLocalPath = $afterRelay !== null ? (string)$afterRelay['localPath'] : '';
                    // 仅当 autoRecord 实际变化时同步录像开关；未变化则保留直播列表里用户手动开关的状态。
                    if ($newLocalPath !== '' && ($oldLocalPath !== $newLocalPath || $oldAutoRecord !== $newAutoRecord)) {
                        if ($oldLocalPath !== '' && $oldLocalPath !== $newLocalPath) {
                            self::setRecordSwitch($oldLocalPath, false);
                        }
                        self::setRecordSwitch($newLocalPath, $newAutoRecord);
                    }
                }
                $conn->send(json_encode(array_merge(['mid' => $mid], $result)) . "\n");
                break;

            case 'admin.relay.remove':
                $removeId = (string)($msg['id'] ?? '');
                $removePath = self::$relayManager?->localPathFor($removeId) ?? '';
                $result = self::$relayManager?->remove($removeId)
                    ?? ['ok' => false, 'reason' => 'relay manager unavailable'];
                if ($result['ok'] && $removePath !== '') {
                    // 主动清理本地流表：不依赖 relay worker 回传 publish.end，
                    // 避免删除配置后直播列表残留。
                    self::removeStream($removePath, 0, false);
                    unset(self::$recordSwitches[$removePath]);
                    self::$dirty = true;
                }
                $conn->send(json_encode(array_merge(['mid' => $mid], $result)) . "\n");
                break;

            case 'admin.relay.start':
                $result = self::$relayManager?->start((string)($msg['id'] ?? ''))
                    ?? ['ok' => false, 'reason' => 'relay manager unavailable'];
                $conn->send(json_encode(array_merge(['mid' => $mid], $result)) . "\n");
                break;

            case 'admin.relay.stop':
                $stopId = (string)($msg['id'] ?? '');
                $stopPath = self::$relayManager?->localPathFor($stopId) ?? '';
                $result = self::$relayManager?->stop($stopId)
                    ?? ['ok' => false, 'reason' => 'relay manager unavailable'];
                if ($result['ok'] && $stopPath !== '') {
                    self::removeStream($stopPath, 0, false);
                }
                $conn->send(json_encode(array_merge(['mid' => $mid], $result)) . "\n");
                break;

            case 'admin.relay.proxy.get':
                $conn->send(json_encode([
                    'mid' => $mid, 'ok' => true,
                    'proxyUrl' => self::$relayManager?->proxyUrl() ?? '',
                ]) . "\n");
                break;

            case 'admin.relay.proxy.set':
                $result = self::$relayManager?->setProxyUrl((string)($msg['proxyUrl'] ?? ''))
                    ?? ['ok' => false, 'reason' => 'relay manager unavailable'];
                $conn->send(json_encode(array_merge(['mid' => $mid], $result)) . "\n");
                break;

            default:
                $conn->send(json_encode(['mid' => $mid, 'ok' => false, 'reason' => "unknown op: $op", 'op' => $op]) . "\n");
                break;
        }
    }

    // ── 录像任务调度 ──

    /**
     * 推流建立后创建录像任务并指派 worker。
     */
    private static function createRecordTask(string $path, array $shm): void
    {
        if (!\MediaServer\ServerConfig::$recordingEnabled) {
            return;
        }
        if (self::isRecordDisabled($path)) {
            logger()->info('[record] switch off, skip task for {path}', ['path' => $path]);
            return;
        }
        // 同 path 已存在未结束任务（重推竞态）：先标记旧任务停止，再创建新任务
        foreach (self::$recordTasks as $taskId => $task) {
            if ($task['path'] === $path && in_array($task['state'], ['CREATED', 'ASSIGNING', 'RUNNING', 'REASSIGNING'], true)) {
                self::sendToRecordWorker($task['owner'], ['op' => 'notify.record.revoke', 'taskId' => $taskId, 'epoch' => $task['epoch'], 'reason' => 'REPUBLISH']);
                self::$recordTasks[$taskId]['state'] = 'STOPPED';
                self::$recordTasks[$taskId]['stoppedAt'] = timestamp();
            }
        }

        $sessionId = (string)(int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3));
        $taskId = $path . '@' . $sessionId;
        $now = timestamp();
        self::$recordTasks[$taskId] = [
            'taskId' => $taskId,
            'path' => $path,
            'sessionId' => $sessionId,
            'owner' => '',
            'epoch' => 1,
            'state' => 'CREATED',
            'shm' => $shm,
            'startSeq' => 1,
            'lastSeq' => 0,
            'createdAt' => $now,
            'updatedAt' => $now,
            'stoppedAt' => 0,
        ];
        self::$dirty = true;
        self::assignTask($taskId);
    }

    // ── 按流录像开关 ──

    private static function isRecordDisabled(string $path): bool
    {
        return (self::$recordSwitches[$path] ?? 1) === 0;
    }

    /**
     * 按拉流配置的 autoRecord 初始化某路本地流的录像开关（仅当尚未显式设置时）。
     *
     * @param string $path 本地流路径
     * @param bool $autoRecord 拉流配置的自动录像开关
     */
    private static function initRelayRecordSwitch(string $path, bool $autoRecord): void
    {
        if (isset(self::$recordSwitches[$path])) {
            return;
        }
        self::$recordSwitches[$path] = $autoRecord ? 1 : 0;
        self::$dirty = true;
    }

    /**
     * 设置某路流的录像开关。
     *
     * @return array{ok:bool,path:string,enabled:bool,taskState:string}
     */
    private static function setRecordSwitch(string $path, bool $enabled): array
    {
        self::$recordSwitches[$path] = $enabled ? 1 : 0;
        self::$dirty = true;
        self::ensureFlushTimer();

        if ($enabled) {
            // 已推流且无活跃任务：立即创建任务
            $stream = self::$streams[$path] ?? null;
            $hasActive = false;
            foreach (self::$recordTasks as $task) {
                if ($task['path'] === $path && in_array($task['state'], ['CREATED', 'ASSIGNING', 'RUNNING', 'REASSIGNING'], true)) {
                    $hasActive = true;
                    break;
                }
            }
            if ($stream !== null && !$hasActive) {
                self::createRecordTask($path, $stream['shm']);
            }
            return ['ok' => true, 'path' => $path, 'enabled' => true, 'taskState' => $hasActive ? 'RUNNING' : 'CREATED'];
        }

        // 关闭：撤销该 path 所有活跃任务
        $stopped = false;
        foreach (self::$recordTasks as $taskId => $task) {
            if ($task['path'] !== $path || !in_array($task['state'], ['CREATED', 'ASSIGNING', 'RUNNING', 'REASSIGNING'], true)) continue;
            if ($task['owner'] !== '') {
                self::sendToRecordWorker($task['owner'], [
                    'op' => 'notify.record.revoke',
                    'taskId' => $taskId,
                    'epoch' => $task['epoch'],
                    'reason' => 'ADMIN_DISABLE',
                ]);
            }
            self::$recordTasks[$taskId]['state'] = 'STOPPED';
            self::$recordTasks[$taskId]['stoppedAt'] = timestamp();
            $stopped = true;
            self::$dirty = true;
        }
        return ['ok' => true, 'path' => $path, 'enabled' => false, 'taskState' => $stopped ? 'STOPPED' : 'NONE'];
    }

    /**
     * 列出显式设置的录像开关。
     *
     * @return array<string, bool> path => enabled
     */
    private static function listRecordSwitches(): array
    {
        $out = [];
        foreach (self::$recordSwitches as $path => $enabled) {
            $out[$path] = $enabled === 1;
        }
        return $out;
    }

    /**
     * 列出封面索引（path => 封面元数据）。
     *
     * @return array<string, array{file:string,generatedAt:int,source:string}>
     */
    private static function listCovers(): array
    {
        return self::$covers;
    }

    /**
     * 封面 worker 上报封面结果（admin.cover.set）。
     *
     * @param array<string, mixed> $msg
     */
    private static function handleCoverSet(array $msg): void
    {
        $path = (string)($msg['path'] ?? '');
        if ($path === '') return;
        $file = (string)($msg['file'] ?? '');
        if ($file === '') return;
        self::$covers[$path] = [
            'file' => $file,
            'generatedAt' => (int)($msg['generatedAt'] ?? 0),
            'source' => (string)($msg['source'] ?? 'shm'),
        ];
        self::$dirty = true;
    }

    /**
     * 请求封面 worker 刷新某路流的封面。
     *
     * 手动触发：立即下发；定时刷新：control 定时器调用（同一 path 去重）。
     * 封面 worker 与推流进程无关，按角色广播给所有 cover 连接。
     *
     * @return array{ok:bool,path:string,reason:string}
     */
    private static function requestCoverRefresh(string $path): array
    {
        $stream = self::$streams[$path] ?? null;
        if ($stream === null) {
            return ['ok' => false, 'path' => $path, 'reason' => 'not found'];
        }
        if (isset(self::$coverRefreshSent[$path])) {
            return ['ok' => true, 'path' => $path, 'reason' => 'already requested'];
        }
        self::$coverRefreshSent[$path] = microtime(true);
        self::pushToRoleAll('cover', [
            'op' => 'notify.cover.refresh',
            'path' => $path,
            'shm' => $stream['shm'],
        ]);
        return ['ok' => true, 'path' => $path, 'reason' => 'dispatched'];
    }

    /**
     * 手动刷新去重标记的过期清理。
     *
     * 自动刷新已由 cover 进程自带的定时器承担（扫描共享内存流目录，
     * 不依赖 control），这里只负责让手动刷新可以重试：
     * 同一 path 在请求下发后 1.5 个周期内不重复派发。
     */
    private static function ensureCoverTimer(): void
    {
        if (self::$coverTimerStarted) return;
        self::$coverTimerStarted = true;
        $interval = max(5, \MediaServer\ServerConfig::$coverRefreshInterval);
        Timer::add($interval, function (...$args) use ($interval): void {
            $now = microtime(true);
            foreach (self::$coverRefreshSent as $path => $sentAt) {
                if (($now - $sentAt) > $interval * 1.5) {
                    unset(self::$coverRefreshSent[$path]);
                }
            }
        });
    }

    /**
     * 选择空闲 worker 并下发 assign。
     */
    private static function assignTask(string $taskId): void
    {
        $task = self::$recordTasks[$taskId] ?? null;
        if ($task === null || !in_array($task['state'], ['CREATED', 'REASSIGNING'], true)) {
            return;
        }
        $workerId = self::pickRecordWorker($taskId);
        if ($workerId === null) {
            // 启动时 restore() 会在 record worker 注册前恢复未完成任务并立即派发；
            // 此时没有可用 worker 属正常瞬态，保持 REASSIGNING 等待 worker 注册后重试。
            // 直接标记 FAILED 会让这些任务永久丢失，表现为启动必现 no available worker。
            if (($task['state'] ?? '') !== 'REASSIGNING') {
                logger()->warning('[record] no available worker for {taskId}', ['taskId' => $taskId]);
            }
            self::$recordTasks[$taskId]['state'] = 'REASSIGNING';
            self::$recordTasks[$taskId]['owner'] = '';
            self::$recordTasks[$taskId]['updatedAt'] = timestamp();
            self::$dirty = true;
            self::ensureRecordTimer();
            return;
        }
        self::$recordTasks[$taskId]['owner'] = $workerId;
        self::$recordTasks[$taskId]['state'] = 'ASSIGNING';
        self::$recordTasks[$taskId]['updatedAt'] = timestamp();
        $event = [
            'op' => 'notify.record.assign',
            'taskId' => $taskId,
            'path' => self::$recordTasks[$taskId]['path'],
            'sessionId' => self::$recordTasks[$taskId]['sessionId'],
            'epoch' => self::$recordTasks[$taskId]['epoch'],
            'startSeq' => self::$recordTasks[$taskId]['startSeq'],
            'shm' => self::$recordTasks[$taskId]['shm'],
        ];
        $epoch = self::$recordTasks[$taskId]['epoch'];
        self::$dirty = true;
        self::sendToRecordWorker($workerId, $event);
        logger()->info('[record] assign {taskId} to {worker} epoch={epoch}', ['taskId' => $taskId, 'worker' => $workerId, 'epoch' => $epoch]);
    }

    /**
     * 按简单负载评分选择 worker。
     */
    private static function pickRecordWorker(string $taskId): ?string
    {
        $now = microtime(true);
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach (self::$recordWorkers as $workerId => $w) {
            $workerId = (string)$workerId;
            if (($now - $w['lastReportAt']) > self::RECORD_WORKER_STALE_AFTER) continue;
            if ($w['state'] !== 'HEALTHY') continue;
            if (($w['activeTasks'] ?? 0) >= 20) continue;
            $score = $w['activeTasks'] * 20 + $w['writeLatency'] * 5 + $w['loopLagMs'] * 2;
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $workerId;
            }
        }
        return $best;
    }

    /**
     * 处理 worker 的任务接受/拒绝。
     */
    private static function handleAssignAck(array $msg): void
    {
        $taskId = (string)($msg['taskId'] ?? '');
        $task = self::$recordTasks[$taskId] ?? null;
        if ($task === null || $task['state'] !== 'ASSIGNING') return;
        if ((int)($msg['epoch'] ?? 0) !== $task['epoch']) return;

        if (($msg['ok'] ?? false) === true) {
            self::$recordTasks[$taskId]['state'] = 'RUNNING';
            self::$recordTasks[$taskId]['startSeq'] = max(1, (int)($msg['readySeq'] ?? self::$recordTasks[$taskId]['startSeq']));
            self::$recordTasks[$taskId]['updatedAt'] = timestamp();
            unset(self::$assignRejects[$taskId]);
            self::$dirty = true;
            return;
        }

        $rejects = (self::$assignRejects[$taskId] ?? 0) + 1;
        self::$assignRejects[$taskId] = $rejects;
        $reason = (string)($msg['reason'] ?? '');
        // 流不存在（残留任务/流已结束）属于确定性失败：重试不会成功，
        // 直接标记 FAILED，避免每 2 秒无限重派刷爆 worker 与日志。
        if ($reason === 'STREAM_NOT_FOUND' || $rejects >= self::MAX_ASSIGN_REJECT) {
            logger()->error('[record] task {taskId} assign rejected ({reason}), mark FAILED', [
                'taskId' => $taskId, 'reason' => $reason !== '' ? $reason : 'rejected',
            ]);
            self::$recordTasks[$taskId]['state'] = 'FAILED';
            self::$recordTasks[$taskId]['updatedAt'] = timestamp();
            unset(self::$assignRejects[$taskId]);
            self::$dirty = true;
            return;
        }
        self::$recordTasks[$taskId]['state'] = 'REASSIGNING';
        self::$recordTasks[$taskId]['updatedAt'] = timestamp();
        self::$dirty = true;
        self::assignTask($taskId);
    }

    /**
     * 任务重派：epoch + 1，选择新 worker。
     */
    private static function reassignTask(string $taskId): void
    {
        $task = self::$recordTasks[$taskId] ?? null;
        if ($task === null || $task['state'] === 'STOPPED') return;
        logger()->warning('[record] reassign {taskId} from {old} epoch={e}', [
            'taskId' => $taskId, 'old' => $task['owner'], 'e' => $task['epoch'],
        ]);
        $oldWorker = $task['owner'];
        if ($oldWorker !== '') {
            self::sendToRecordWorker($oldWorker, ['op' => 'notify.record.revoke', 'taskId' => $taskId, 'epoch' => $task['epoch'], 'reason' => 'REASSIGN']);
        }
        self::$recordTasks[$taskId]['epoch']++;
        self::$recordTasks[$taskId]['state'] = 'REASSIGNING';
        self::$recordTasks[$taskId]['updatedAt'] = timestamp();
        unset(self::$assignRejects[$taskId]);
        self::$dirty = true;
        self::assignTask($taskId);
    }

    /**
     * 给指定 worker 发消息。
     */
    private static function sendToRecordWorker(string $workerId, array $event): void
    {
        $w = self::$recordWorkers[$workerId] ?? null;
        if ($w === null) {
            logger()->warning('[record] worker {w} not found for notify', ['w' => $workerId]);
            return;
        }
        $connId = (int)($w['connId'] ?? -1);
        if (isset(self::$notifyTargets[$connId])) {
            self::$notifyTargets[$connId]->send(json_encode($event) . "\n");
        } else {
            logger()->warning('[record] notify target missing for worker {w} conn={c}', ['w' => $workerId, 'c' => $connId]);
        }
    }

    /**
     * 启动录像任务定时巡检：worker 失联重派 + record_tasks 落盘。
     */
    private static function ensureRecordTimer(): void
    {
        if (self::$recordTimerStarted) return;
        self::$recordTimerStarted = true;
        Timer::add(2.0, function (...$args): void {
            $now = microtime(true);
            foreach (self::$recordWorkers as $workerId => $w) {
                $workerId = (string)$workerId;
                if (($now - $w['lastReportAt']) <= self::RECORD_WORKER_STALE_AFTER) continue;
                if ($w['state'] === 'OFFLINE') continue;
                self::$recordWorkers[$workerId]['state'] = 'OFFLINE';
                foreach (self::$recordTasks as $taskId => $task) {
                    if ((string)$task['owner'] === $workerId && in_array($task['state'], ['ASSIGNING', 'RUNNING'], true)) {
                        self::reassignTask($taskId);
                    }
                }
            }
            foreach (self::$recordTasks as $taskId => $task) {
                $state = $task['state'];
                if ($state === 'ASSIGNING' && ($now * 1000 - $task['updatedAt']) > 10000) {
                    self::reassignTask($taskId);
                } elseif ($state === 'REASSIGNING' && ($now * 1000 - $task['updatedAt']) > 2000) {
                    // REASSIGNING 等待 worker；每 2 秒重试一次，直到有 worker 注册
                    self::assignTask($taskId);
                }
            }
        });
    }

    /**
     * 推送消息给订阅端（play/record）。
     *
     * @param array<string, mixed> $event
     */
    protected static function pushToSubscribers(array $event): void
    {
        $line = json_encode($event) . "\n";
        foreach (self::$notifyTargets as $connId => $conn) {
            if ((self::$conns[$connId]['role'] ?? '') === 'subscribe') {
                $conn->send($line);
            }
        }
    }

    /**
     * 推送消息给指定角色的所有连接（如 cover worker：多个封面进程都需收到刷新请求）。
     *
     * @param array<string, mixed> $event
     */
    protected static function pushToRoleAll(string $role, array $event): void
    {
        $line = json_encode($event) . "\n";
        foreach (self::$conns as $connId => $info) {
            if (($info['role'] ?? '') === $role) {
                self::$notifyTargets[$connId]?->send($line);
            }
        }
    }

    /**
     * 推送消息给指定角色的指定进程（按 pid 匹配，如 kick 的 owner ingest）。
     *
     * @param array<string, mixed> $event
     */
    protected static function pushToRole(string $role, int $pid, array $event): void
    {
        $line = json_encode($event) . "\n";
        foreach (self::$conns as $connId => $info) {
            if (($info['role'] ?? '') === $role && (int)($info['pid'] ?? 0) === $pid) {
                self::$notifyTargets[$connId]?->send($line);
            }
        }
    }

    /**
     * 移除流并广播 unpublish 给所有订阅端。
     */
    protected static function removeStream(string $path, int $fromPid = 0, bool $notifyRelay = true): void
    {
        if ($notifyRelay) {
            self::$relayManager?->markStopped($path, 'unpublish', $fromPid);
        }
        unset(self::$streamInfo[$path], self::$coverRefreshSent[$path]);
        if (!isset(self::$streams[$path])) return;
        $shm = self::$streams[$path]['shm'];
        unset(self::$streams[$path]);
        self::shmDirectory()?->unregister($path);
        self::freeSlot($shm);
        self::$dirty = true;
        self::pushToSubscribers(['op' => 'notify.unpublish', 'path' => $path]);
        foreach (self::$recordTasks as $taskId => $task) {
            if ($task['path'] !== $path || !in_array($task['state'], ['CREATED', 'ASSIGNING', 'RUNNING', 'REASSIGNING'], true)) continue;
            if ($task['owner'] !== '') {
                self::sendToRecordWorker($task['owner'], ['op' => 'notify.record.revoke', 'taskId' => $taskId, 'epoch' => $task['epoch'], 'reason' => 'UNPUBLISH']);
            }
            self::$recordTasks[$taskId]['state'] = 'STOPPED';
            self::$recordTasks[$taskId]['stoppedAt'] = timestamp();
            self::$dirty = true;
        }
    }

    /**
     * 连接断开：ingest 断开 = 进程崩溃，注销其全部流并广播（自愈）。
     */
    protected static function handleClose(TcpConnection $conn): void
    {
        $connId = spl_object_id($conn);
        if (!isset(self::$conns[$connId])) return;
        $info = self::$conns[$connId];
        unset(self::$conns[$connId], self::$notifyTargets[$connId]);

        if ((string)($info['role'] ?? '') === 'relay') {
            self::$relayManager?->unregisterWorker((int)($info['pid'] ?? 0));
        }
        if (($info['role'] ?? '') === 'relay') {
            // relay worker 断连：只清理流表，不标记源停止（随后会重新分配）
            foreach (array_keys($info['paths'] ?? []) as $path) {
                self::removeStream($path, 0, false);
            }
        }
        if (($info['role'] ?? '') === 'ingest') {
            foreach (array_keys($info['paths'] ?? []) as $path) {
                self::removeStream($path);
            }
        }
        if (($info['role'] ?? '') === 'record') {
            foreach (self::$recordWorkers as $workerId => $w) {
                $workerId = (string)$workerId;
                if ((int)$w['connId'] !== $connId) continue;
                self::$recordWorkers[$workerId]['state'] = 'OFFLINE';
                foreach (self::$recordTasks as $taskId => $task) {
                    if ((string)$task['owner'] === $workerId && in_array($task['state'], ['ASSIGNING', 'RUNNING'], true)) {
                        self::reassignTask($taskId);
                    }
                }
            }
        }
    }

    /**
     * 清理心跳超时的流（兜底，正常自愈走 handleClose：ingest 连接断开即注销全部流）。
     *
     * 心跳由 ingest 的 5s 定时器上报；CPU 饱和时事件循环过载，心跳会延迟
     * 甚至停发十几秒——但这不代表流死了（推流端还在写帧）。宽阈值只兜
     * 进程假死（TCP 未断但完全停摆）的场景。
     */
    protected static function sweepStale(): void
    {
        $now = microtime(true);
        $stale = [];
        foreach (self::$streams as $path => $info) {
            if (($now - $info['ts']) > self::STALE_AFTER) {
                $stale[] = $path;
            }
        }
        foreach ($stale as $p) {
            logger()->warning('[registry] stale sweep: {path}', ['path' => $p]);
            self::removeStream($p);
        }
    }

    // ── SQLite 持久化（崩溃恢复用，1s 批量落盘；可用 disablePersistence 关闭） ──

    private static bool $persistenceEnabled = true;

    /** 关闭持久化（压测场景：避免上千条流时 1s 全表重写卡住事件循环） */
    public static function disablePersistence(): void
    {
        self::$persistenceEnabled = false;
    }

    protected static function ensureFlushTimer(): void
    {
        if (!self::$persistenceEnabled) return;
        if (self::$flushTimerStarted) return;
        self::$flushTimerStarted = true;
        Timer::add(1.0, function (...$args) {
            if (!self::$dirty) return;
            self::$dirty = false;
            try {
                $pdo = self::pdo();
                $pdo->beginTransaction();
                $pdo->exec('DELETE FROM registry');
                $st = $pdo->prepare('INSERT INTO registry (path, pid, shm, ts) VALUES (?, ?, ?, ?)');
                foreach (self::$streams as $path => $info) {
                    $st->execute([$path, $info['pid'], json_encode($info['shm']), $info['ts']]);
                }
                $pdo->exec('DELETE FROM arenas');
                $st = $pdo->prepare('INSERT INTO arenas (arena, slot, path) VALUES (?, ?, ?)');
                foreach (self::$arenas as $arena => $info) {
                    foreach ($info['slots'] as $slot => $path) {
                        $st->execute([$arena, $slot, $path]);
                    }
                }
                $pdo->exec('DELETE FROM record_tasks');
                $st = $pdo->prepare('INSERT INTO record_tasks (task_id, path, session_id, owner_worker, epoch, state, shm_json, start_seq, last_seq, created_at, updated_at, stopped_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach (self::$recordTasks as $t) {
                    $st->execute([$t['taskId'], $t['path'], $t['sessionId'], $t['owner'], $t['epoch'], $t['state'], json_encode($t['shm']), $t['startSeq'], $t['lastSeq'], $t['createdAt'], $t['updatedAt'], $t['stoppedAt']]);
                }
                $pdo->exec('DELETE FROM record_workers');
                $st = $pdo->prepare('INSERT INTO record_workers (worker_id, pid, state, active_tasks, backlog_frames, write_latency, loop_lag_ms, last_report_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                foreach (self::$recordWorkers as $w) {
                    $st->execute([$w['workerId'], $w['pid'], $w['state'], $w['activeTasks'], $w['backlogFrames'], $w['writeLatency'], $w['loopLagMs'], $w['lastReportAt']]);
                }
                $pdo->exec('DELETE FROM record_switches');
                $st = $pdo->prepare('INSERT INTO record_switches (path, enabled, updated_at) VALUES (?, ?, ?)');
                foreach (self::$recordSwitches as $path => $enabled) {
                    $st->execute([$path, $enabled, timestamp()]);
                }
                $pdo->exec('DELETE FROM covers');
                $st = $pdo->prepare('INSERT INTO covers (path, file, generated_at, source) VALUES (?, ?, ?, ?)');
                foreach (self::$covers as $path => $c) {
                    $st->execute([$path, $c['file'], $c['generatedAt'], $c['source']]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                self::$dirty = true;
            }
        });
    }

    protected static function pdo(): PDO
    {
        if (self::$pdo !== null) return self::$pdo;
        $file = self::dbFile();
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("mkdir registry dir fail: {$dir}");
        }
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS registry (
            path TEXT PRIMARY KEY, pid INTEGER NOT NULL, shm TEXT, ts REAL NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS arenas (
            arena INTEGER NOT NULL, slot INTEGER NOT NULL, path TEXT NOT NULL,
            PRIMARY KEY (arena, slot))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS record_tasks (
            task_id TEXT PRIMARY KEY, path TEXT NOT NULL, session_id TEXT NOT NULL,
            owner_worker TEXT, epoch INTEGER NOT NULL, state TEXT NOT NULL,
            shm_json TEXT NOT NULL, start_seq INTEGER NOT NULL DEFAULT 0,
            last_seq INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL, stopped_at INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS record_workers (
            worker_id TEXT PRIMARY KEY, pid INTEGER NOT NULL, state TEXT NOT NULL,
            active_tasks INTEGER NOT NULL DEFAULT 0, backlog_frames INTEGER NOT NULL DEFAULT 0,
            write_latency INTEGER NOT NULL DEFAULT 0, loop_lag_ms INTEGER NOT NULL DEFAULT 0,
            last_report_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS record_switches (
            path TEXT PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, updated_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS covers (
            path TEXT PRIMARY KEY, file TEXT NOT NULL, generated_at INTEGER NOT NULL, source TEXT NOT NULL)');
        return self::$pdo = $pdo;
    }

    protected static function restore(): void
    {
        if (!self::$persistenceEnabled) return;
        try {
            $pdo = self::pdo();
            $now = microtime(true);
            $rows = $pdo->query('SELECT path, pid, shm, ts FROM registry')->fetchAll();
            foreach ($rows as $r) {
                if (($now - (float)$r['ts']) <= self::STALE_AFTER) {
                    self::$streams[$r['path']] = [
                        'pid' => (int)$r['pid'],
                        'ts' => (float)$r['ts'],
                        'shm' => json_decode((string)$r['shm'], true) ?: [],
                    ];
                } else {
                    $del = $pdo->prepare('DELETE FROM registry WHERE path = ?');
                    $del->execute([$r['path']]);
                }
            }
            // arena 槽位表随流表恢复（只保留仍有活跃流的槽）
            try {
                $rows = $pdo->query('SELECT arena, slot, path FROM arenas')->fetchAll();
                foreach ($rows as $r) {
                    $arena = (int)$r['arena'];
                    if (!isset(self::$arenas[$arena])) {
                        self::$arenas[$arena] = ['slots' => [], 'size' => 0];
                    }
                    if (isset(self::$streams[$r['path']])) {
                        $slot = (int)$r['slot'];
                        self::$arenas[$arena]['slots'][$slot] = $r['path'];
                        self::$arenas[$arena]['size'] = max(self::$arenas[$arena]['size'], $slot + 1);
                    }
                }
            } catch (\Throwable $e) {
                // arenas 表是 v5 新增，旧库无此表时忽略（重新分配）
            }

            try {
                $rows = $pdo->query('SELECT task_id, path, session_id, owner_worker, epoch, state, shm_json, start_seq, last_seq, created_at, updated_at, stopped_at FROM record_tasks')->fetchAll();
                foreach ($rows as $r) {
                    $state = (string)$r['state'];
                    if (in_array($state, ['CREATED', 'ASSIGNING', 'RUNNING', 'REASSIGNING'], true)) {
                        self::$recordTasks[(string)$r['task_id']] = [
                            'taskId' => (string)$r['task_id'],
                            'path' => (string)$r['path'],
                            'sessionId' => (string)$r['session_id'],
                            'owner' => (string)$r['owner_worker'],
                            'epoch' => (int)$r['epoch'],
                            'state' => 'REASSIGNING',
                            'shm' => json_decode((string)$r['shm_json'], true) ?: [],
                            'startSeq' => (int)$r['start_seq'],
                            'lastSeq' => (int)$r['last_seq'],
                            'createdAt' => (int)$r['created_at'],
                            'updatedAt' => (int)$r['updated_at'],
                            'stoppedAt' => (int)$r['stopped_at'],
                        ];
                    }
                }
                foreach (self::$recordTasks as $taskId => $task) {
                    if ($task['state'] === 'REASSIGNING') {
                        self::assignTask($taskId);
                    }
                }
            } catch (\Throwable $e) {
                // 旧库尚无 record_tasks 表
            }

            try {
                $rows = $pdo->query('SELECT path, enabled FROM record_switches')->fetchAll();
                foreach ($rows as $r) {
                    self::$recordSwitches[(string)$r['path']] = (int)$r['enabled'] === 1 ? 1 : 0;
                }
            } catch (\Throwable $e) {
                // 旧库尚无 record_switches 表
            }

            try {
                $rows = $pdo->query('SELECT path, file, generated_at, source FROM covers')->fetchAll();
                foreach ($rows as $r) {
                    self::$covers[(string)$r['path']] = [
                        'file' => (string)$r['file'],
                        'generatedAt' => (int)$r['generated_at'],
                        'source' => (string)$r['source'],
                    ];
                }
            } catch (\Throwable $e) {
                // 旧库尚无 covers 表
            }
        } catch (\Throwable $e) {
            // 恢复失败不阻塞启动（当作空注册表）
        }
    }
}

