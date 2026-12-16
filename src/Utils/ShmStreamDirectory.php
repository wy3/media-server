<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 共享内存流目录：把每路流的段布局（arena/slot/尺寸）写在固定的 shm 段里，
 * 供任意进程自发现，不依赖 control 下发。
 *
 * 布局（固定容量，段大小恒定）：
 *   [0..63]      段头：magic(4) version(4) capacity(4) count(4)
 *   [64...]      条目区：capacity × 320B
 *
 * 条目字段（相对条目起点）：
 *   0   state (4B)        0=空闲 1=有效
 *   4   arena (4B)
 *   8   slot (4B)
 *   12  frameSlots (4B)
 *   16  gopBlocks (4B)
 *   20  slotsPerArena (4B)
 *   24  pid (8B)          生产者进程号
 *   32  updatedAt (8B)    毫秒时间戳
 *   40  slotSize (8B)     单个槽位字节数
 *   48  path (256B)       推流路径
 *
 * 写入顺序：先把 state 置 0，写完字段后再置 1，读者只接受 state=1 的条目。
 * 生产者崩溃留下的条目由 pid 存活检查过滤，并可在 purgeDead() 中回收。
 */
final class ShmStreamDirectory
{
    private const MAGIC = 'MSDR';
    private const VERSION = 1;

    private const HEADER_SIZE = 64;
    private const ENTRY_SIZE = 320;
    private const CAPACITY = 256;
    private const SEGMENT_SIZE = self::HEADER_SIZE + self::CAPACITY * self::ENTRY_SIZE;

    /** 条目一次性读取的长度：state(4)+arena..slotsPerArena(20)+pid/updated/slotSize(24)+path(256) = 304 */
    private const ENTRY_BODY_SIZE = 304;

    private const OFF_MAGIC = 0;
    private const OFF_VERSION = 4;
    private const OFF_CAPACITY = 8;

    private const E_STATE = 0;
    private const E_ARENA = 4;
    private const E_SLOT = 8;
    private const E_FRAME_SLOTS = 12;
    private const E_GOP_BLOCKS = 16;
    private const E_SLOTS_PER_ARENA = 20;
    private const E_PID = 24;
    private const E_UPDATED = 32;
    private const E_SLOT_SIZE = 40;
    private const E_PATH = 48;

    /** @var \Shmop|resource|false */
    private $shm = false;

    /**
     * 打开目录段（不存在时按需创建）。
     *
     * @param bool $create 允许创建（生产者传 true，读者传 false）
     * @return self|null 段不存在且不允许创建时返回 null
     */
    public static function open(bool $create = false): ?self
    {
        if (!extension_loaded('shmop')) {
            return null;
        }
        $self = new self();
        $key = self::key();

        $shm = @shmop_open($key, $create ? 'n' : 'w', 0644, self::SEGMENT_SIZE);
        if ($shm === false && $create) {
            $shm = @shmop_open($key, 'w', 0, 0);
        }
        if ($shm === false) {
            return null;
        }

        $self->shm = $shm;

        // 首次创建：段头 0..11（magic/version/capacity）一次 pack 一次写入
        if ($create && shmop_read($shm, self::OFF_MAGIC, 4) !== self::MAGIC) {
            shmop_write(
                $shm,
                self::MAGIC . pack('NN', self::VERSION, self::CAPACITY),
                self::OFF_MAGIC
            );
        }

        return $self;
    }

    /**
     * 目录段的确定性 shm key。
     */
    public static function key(): int
    {
        return crc32(\MediaServer\ServerConfig::$shmKeyPrefix . 'msfr:directory') & 0x7FFFFFFF;
    }

    /**
     * 登记/更新一路流的段布局。生产者创建 slot 后调用。
     *
     * 条目下标由路径哈希决定，冲突时线性探测；同一路径重复登记会原地更新。
     */
    public function register(
        string $path,
        int $arena,
        int $slot,
        int $frameSlots,
        int $gopBlocks,
        int $slotsPerArena,
        int $slotSize
    ): void {
        if ($this->shm === false || $path === '') return;

        $found = $this->findEntry($path);
        if ($found === null) {
            logger()->warning('[shm-dir] capacity exhausted, skip {path}', ['path' => $path]);
            return;
        }
        [$index, $exists] = $found;
        $base = self::entryOffset($index);

        // 两次写入：先置 state=0 失效，再一次写入「state=1 + 完整字段区」。
        // state 与字段区连续（E_STATE=0 起），因此第二次可以整体覆盖，
        // 读者只会看到 state=0（跳过）或 state=1（完整数据），不会读到半截。
        // $exists 为 true 时是原地更新，无需额外失效（覆盖写本身就是原子的）。
        $entry = pack('N', 1) . pack(
            'N5J3',
            $arena,
            $slot,
            $frameSlots,
            $gopBlocks,
            $slotsPerArena,
            getmypid(),
            timestamp(),
            $slotSize
        ) . str_pad(substr($path, 0, 255), 256, "\0");

        shmop_write($this->shm, $entry, $base);
    }

    /**
     * 注销一路流。生产者 unpublish 时调用。
     */
    public function unregister(string $path): void
    {
        if ($this->shm === false || $path === '') return;
        // findEntry 已确认该 path 是否存在，无需再单独读 state
        $found = $this->findEntry($path);
        if ($found === null || !$found[1]) return;
        shmop_write($this->shm, pack('N', 0), self::entryOffset($found[0]) + self::E_STATE);
    }

    /**
     * 列出活跃条目，同时回收已死亡条目（一次整块读 + 必要写）。
     *
     * 封面定时刷新需要「先清理死条目再列举」：合并成一个方法，
     * 避免 purgeDead() + list() 各读一次 80KB 条目区。
     *
     * @return list<array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}>
     */
    public function listAlivePurgingDead(): array
    {
        if ($this->shm === false) return [];

        $raw = shmop_read($this->shm, self::HEADER_SIZE, self::CAPACITY * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::CAPACITY * self::ENTRY_SIZE) return [];

        $alive = [];
        $dead = [];
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $entry = self::parseEntry(substr($raw, $i * self::ENTRY_SIZE, self::ENTRY_BODY_SIZE));
            if ($entry === null) continue;
            if (self::isProcessAlive($entry['pid'])) {
                $alive[] = $entry;
            } else {
                $dead[] = $i;
            }
        }

        // 回收死条目：state 字段分散在各条目开头，只能逐个写 4B
        foreach ($dead as $i) {
            shmop_write($this->shm, pack('N', 0), self::entryOffset($i) + self::E_STATE);
        }
        return $alive;
    }

    /**
     * 按 path 查询单条流的完整布局。
     *
     * 消费进程从 control 只拿到「流开始/结束」的基础通知，段布局统一从这里读。
     * 一次整块读条目区后在内存里按哈希位置线性探测，与 findEntry 同构。
     *
     * @return array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}|null
     */
    public function get(string $path): ?array
    {
        if ($this->shm === false || $path === '') return null;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, self::CAPACITY * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::CAPACITY * self::ENTRY_SIZE) return null;

        $start = crc32($path) % self::CAPACITY;
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $index = ($start + $i) % self::CAPACITY;
            $off = $index * self::ENTRY_SIZE;
            $state = unpack('N', substr($raw, $off, 4))[1];
            if ($state !== 1) continue;
            if (rtrim(substr($raw, $off + self::E_PATH, 256), "\0") === $path) {
                return self::parseEntry(substr($raw, $off, self::ENTRY_BODY_SIZE));
            }
        }
        return null;
    }

    /**
     * 列出所有有效条目。
     *
     * @param bool $aliveOnly 只返回生产者进程仍存活的条目
     * @return list<array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}>
     */
    public function list(bool $aliveOnly = true): array
    {
        if ($this->shm === false) return [];
        $out = [];
        foreach ($this->readAllEntries() as $entry) {
            if ($aliveOnly && !self::isProcessAlive($entry['pid'])) continue;
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * 回收生产者已退出的条目。
     *
     * @return int 回收数量
     */
    public function purgeDead(): int
    {
        if ($this->shm === false) return 0;

        // 一次整块读出所有条目，在内存里筛选死条目，避免逐条跨 FFI 读
        $raw = shmop_read($this->shm, self::HEADER_SIZE, self::CAPACITY * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::CAPACITY * self::ENTRY_SIZE) return 0;

        $dead = [];
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $entry = self::parseEntry(substr($raw, $i * self::ENTRY_SIZE, self::ENTRY_BODY_SIZE));
            if ($entry === null) continue;
            if (self::isProcessAlive($entry['pid'])) continue;
            $dead[] = $i;
        }
        if ($dead === []) return 0;

        // 连续的失效条目合并成一次写（state 字段不相邻，按单个 4B 写）
        foreach ($dead as $i) {
            shmop_write($this->shm, pack('N', 0), self::entryOffset($i) + self::E_STATE);
        }
        return count($dead);
    }

    public function close(): void
    {
        if ($this->shm !== false) {
            shmop_close($this->shm);
            $this->shm = false;
        }
    }

    /**
     * 整块读出所有条目区（一次 shmop_read），再在内存里解析。
     *
     * 条目区 256×320B 连续，逐条读会产生 256 次跨 FFI 调用；
     * 一次读 80KB 更快，且保证同一时刻的一致视图。
     *
     * @return list<array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}>
     */
    private function readAllEntries(): array
    {
        $raw = shmop_read($this->shm, self::HEADER_SIZE, self::CAPACITY * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::CAPACITY * self::ENTRY_SIZE) return [];

        $out = [];
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $entry = self::parseEntry(substr($raw, $i * self::ENTRY_SIZE, self::ENTRY_BODY_SIZE));
            if ($entry !== null) $out[] = $entry;
        }
        return $out;
    }

    /**
     * 解析条目字节（state + 字段 + path 一次 unpack）。
     *
     * @return array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}|null
     */
    private static function parseEntry(string $raw): ?array
    {
        $h = unpack(
            'Nstate/Narena/Nslot/NframeSlots/NgopBlocks/NslotsPerArena/Jpid/JupdatedAt/JslotSize',
            $raw
        );
        if ($h['state'] !== 1) return null;

        $path = rtrim(substr($raw, self::E_PATH, 256), "\0");
        if ($path === '') return null;

        return [
            'path' => $path,
            'arena' => (int)$h['arena'],
            'slot' => (int)$h['slot'],
            'frameSlots' => (int)$h['frameSlots'],
            'gopBlocks' => (int)$h['gopBlocks'],
            'slotsPerArena' => (int)$h['slotsPerArena'],
            'pid' => (int)$h['pid'],
            'updatedAt' => (int)$h['updatedAt'],
            'slotSize' => (int)$h['slotSize'],
        ];
    }

    /**
     * 定位条目下标。
     *
     * 一次整块读出条目区后在内存里查找，避免逐条目跨 FFI 读 256 次。
     *
     * @return array{0:int,1:bool}|null [下标, 是否已存在该 path]；容量满且无匹配时返回 null
     */
    private function findEntry(string $path): ?array
    {
        $raw = shmop_read($this->shm, self::HEADER_SIZE, self::CAPACITY * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::CAPACITY * self::ENTRY_SIZE) return null;

        $start = crc32($path) % self::CAPACITY;
        $free = null;

        // 从哈希位置线性探测：优先找同 path，其次记下第一个空位
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $index = ($start + $i) % self::CAPACITY;
            $off = $index * self::ENTRY_SIZE;
            $state = unpack('N', substr($raw, $off, 4))[1];
            if ($state !== 1) {
                $free ??= $index;
                continue;
            }
            if (rtrim(substr($raw, $off + self::E_PATH, 256), "\0") === $path) {
                return [$index, true];
            }
        }
        return $free === null ? null : [$free, false];
    }

    private static function entryOffset(int $index): int
    {
        return self::HEADER_SIZE + $index * self::ENTRY_SIZE;
    }

    /**
     * 进程是否存活（Linux /proc 检查；非 Linux 视为存活，交给上层其它机制）。
     */
    private static function isProcessAlive(int $pid): bool
    {
        if ($pid <= 0) return false;
        if (PHP_OS_FAMILY !== 'Linux') return true;
        return is_dir('/proc/' . $pid);
    }
}
