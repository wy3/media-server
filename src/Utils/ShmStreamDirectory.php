<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 共享内存流目录：把每路流的段布局（arena/slot/尺寸）写在固定的 shm 段里，
 * 供任意进程自发现，不依赖 control 下发。
 *
 * 布局（容量可配置，段大小由容量决定）：
 *   [0..63]      段头：magic(4) version(4) capacity(4) count(4)
 *   [64...]      条目区：capacity × 320B
 *
 * 条目字段（相对条目起点）：
 *   0   state (4B)        0=空闲（从未使用） 1=有效 2=已删除（墓碑）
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
 * 写入顺序：一次写入「state=1 + 完整字段区」（state 与字段区连续，覆盖写是原子的），
 * 读者只接受 state=1 的条目。
 * 删除写墓碑 state=2，不写回空闲 state=0：线性探测链遇到 state=0 才能终止，
 * 否则删除留下的空洞会让后续插入落在空洞之后，查询提前终止就会漏掉条目。
 * 生产者崩溃留下的条目由 pid 存活检查过滤，并可在 purgeDead() 中回收。
 */
final class ShmStreamDirectory
{
    private const MAGIC = 'MSDR';
    private const VERSION = 2;

    private const HEADER_SIZE = 64;
    private const ENTRY_SIZE = 320;

    /** 条目状态：空闲（从未使用）/ 有效 / 已删除墓碑 */
    private const STATE_EMPTY = 0;
    private const STATE_ACTIVE = 1;
    private const STATE_TOMBSTONE = 2;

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

    /** 本实例所附加段的实际容量（条目数），open() 时从段头读取 */
    private int $capacity = 0;

    /**
     * 目录容量（条目数）。由 ServerConfig::$shmDirectoryCapacity 决定，默认 8192。
     *
     * 容量在段创建时写入段头，同一实例的所有进程必须用同一配置；
     * 已有段容量不足时 open() 会重建（详见 open() 注释）。
     */
    private static function capacity(): int
    {
        return max(64, \MediaServer\ServerConfig::$shmDirectoryCapacity);
    }

    /**
     * 段大小（字节）= 64B 段头 + capacity × 320B 条目区。
     */
    private static function segmentSize(): int
    {
        return self::HEADER_SIZE + self::capacity() * self::ENTRY_SIZE;
    }

    /**
     * 打开目录段（不存在时按需创建）。
     *
     * 段头写入 magic/version/capacity，读者从段头读取实际容量，不依赖本进程配置。
     * 兼容旧段：段头 magic 存在但 version/capacity 与当前不符时（升级后首次启动），
     * 由 create=true 的进程删除旧段并按当前配置重建；重建前所有旧条目失效，
     * 但旧段里的流本来就随进程重启消失，无需迁移。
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
        $size = self::segmentSize();

        $shm = @shmop_open($key, $create ? 'n' : 'w', 0644, $size);
        if ($shm === false && $create) {
            $shm = @shmop_open($key, 'w', 0, 0);
        }
        if ($shm === false) {
            return null;
        }

        if ($create) {
            $header = @shmop_read($shm, self::OFF_MAGIC, 12);
            $hasMagic = $header !== false && substr($header, 0, 4) === self::MAGIC;
            $needRebuild = $hasMagic && (
                unpack('N', substr($header, 4, 4))[1] !== self::VERSION
                || unpack('N', substr($header, 8, 4))[1] !== self::capacity()
            );
            if ($needRebuild) {
                // 旧版本/旧容量的段：删除后按当前配置重建，保证段大小与段头一致
                @shmop_delete($shm);
                unset($shm);
                $shm = @shmop_open($key, 'n', 0644, $size);
                if ($shm === false) {
                    $shm = @shmop_open($key, 'w', 0, 0);
                }
                if ($shm === false) {
                    return null;
                }
            }
            if ($needRebuild || !$hasMagic) {
                shmop_write(
                    $shm,
                    self::MAGIC . pack('NN', self::VERSION, self::capacity()),
                    self::OFF_MAGIC
                );
            }
        }

        $self->shm = $shm;
        $self->capacity = $self->readCapacity();
        return $self;
    }

    /**
     * 从段头读取本实例的实际容量（条目数）。
     *
     * 读者（play/record/cover）与生产者（control）可能配置不同，
     * 统一以段头为准，保证下标与段大小一致。
     */
    private function readCapacity(): int
    {
        $raw = @shmop_read($this->shm, self::OFF_MAGIC, 12);
        if ($raw === false || strlen($raw) < 12 || substr($raw, 0, 4) !== self::MAGIC) {
            return self::capacity();
        }
        return max(1, unpack('N', substr($raw, 8, 4))[1]);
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

        // 一次写入「state=1 + 完整字段区」：state 与字段区连续（E_STATE=0 起），
        // 覆盖写本身是原子的；读者要么看到旧的完整条目，要么看到新的完整条目，
        // 不会读到半截。$exists 为 true 时原地更新，为 false 时占用空闲位或墓碑位。
        $entry = pack('N', self::STATE_ACTIVE) . pack(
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
     *
     * 写墓碑 state=2 而非空闲 state=0：线性探测遇到 state=0 即可终止，
     * 若把中间条目清成 0，会把后面的探测链截断，导致后续条目查不到。
     */
    public function unregister(string $path): void
    {
        if ($this->shm === false || $path === '') return;
        // findEntry 已确认该 path 是否存在，无需再单独读 state
        $found = $this->findEntry($path);
        if ($found === null || !$found[1]) return;
        shmop_write($this->shm, pack('N', self::STATE_TOMBSTONE), self::entryOffset($found[0]) + self::E_STATE);
    }

    /**
     * 列出活跃条目，同时回收已死亡条目（一次整块读 + 必要写）。
     *
     * 封面定时刷新需要「先清理死条目再列举」：合并成一个方法，
     * 避免 purgeDead() + list() 各读一次整块条目区。
     *
     * @return list<array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}>
     */
    public function listAlivePurgingDead(): array
    {
        if ($this->shm === false) return [];

        $capacity = $this->capacity;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, $capacity * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < $capacity * self::ENTRY_SIZE) return [];

        $alive = [];
        $dead = [];
        for ($i = 0; $i < $capacity; $i++) {
            $entry = self::parseEntry(substr($raw, $i * self::ENTRY_SIZE, self::ENTRY_BODY_SIZE));
            if ($entry === null) continue;
            if (self::isProcessAlive($entry['pid'])) {
                $alive[] = $entry;
            } else {
                $dead[] = $i;
            }
        }

        // 回收死条目：state 字段分散在各条目开头，只能逐个写 4B；写墓碑保留探测链
        foreach ($dead as $i) {
            shmop_write($this->shm, pack('N', self::STATE_TOMBSTONE), self::entryOffset($i) + self::E_STATE);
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
        $capacity = $this->capacity;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, $capacity * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < $capacity * self::ENTRY_SIZE) return null;

        $start = crc32($path) % $capacity;
        for ($i = 0; $i < $capacity; $i++) {
            $index = ($start + $i) % $capacity;
            $off = $index * self::ENTRY_SIZE;
            $state = unpack('N', substr($raw, $off, 4))[1];
            if ($state === self::STATE_EMPTY) return null;
            if ($state !== self::STATE_ACTIVE) continue;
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
        $capacity = $this->capacity;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, $capacity * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < $capacity * self::ENTRY_SIZE) return 0;

        $dead = [];
        for ($i = 0; $i < $capacity; $i++) {
            $entry = self::parseEntry(substr($raw, $i * self::ENTRY_SIZE, self::ENTRY_BODY_SIZE));
            if ($entry === null) continue;
            if (self::isProcessAlive($entry['pid'])) continue;
            $dead[] = $i;
        }
        if ($dead === []) return 0;

        // state 字段不相邻，按单个 4B 写墓碑，保留探测链
        foreach ($dead as $i) {
            shmop_write($this->shm, pack('N', self::STATE_TOMBSTONE), self::entryOffset($i) + self::E_STATE);
        }
        return count($dead);
    }

    public function close(): void
    {
        // PHP 8.0+ Shmop 对象析构自动释放，shmop_close() 已弃用
        $this->shm = false;
        $this->capacity = 0;
    }

    /**
     * 整块读出所有条目区（一次 shmop_read），再在内存里解析。
     *
     * 条目区连续存放，逐条读会产生 capacity 次跨 FFI 调用；
     * 一次整块读更快，且保证同一时刻的一致视图。
     *
     * @return list<array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}>
     */
    private function readAllEntries(): array
    {
        $capacity = $this->capacity;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, $capacity * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < $capacity * self::ENTRY_SIZE) return [];

        $out = [];
        for ($i = 0; $i < $capacity; $i++) {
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
     * 一次整块读出条目区后在内存里查找，避免逐条目跨 FFI 读。
     * 线性探测遇到 state=0（空闲）即可终止：墓碑（state=2）保留探测链，
     * 空位则说明该 key 不可能落在后面。空闲位与墓碑位都可作为插入位置。
     *
     * @return array{0:int,1:bool}|null [下标, 是否已存在该 path]；容量满且无匹配时返回 null
     */
    private function findEntry(string $path): ?array
    {
        $capacity = $this->capacity;
        $raw = shmop_read($this->shm, self::HEADER_SIZE, $capacity * self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < $capacity * self::ENTRY_SIZE) return null;

        $start = crc32($path) % $capacity;
        $firstTombstone = null;

        // 从哈希位置线性探测：先找同 path；遇到墓碑先记下作为插入候选，
        // 遇到空闲位说明探测链结束，可终止并返回候选（墓碑优先于空闲）。
        for ($i = 0; $i < $capacity; $i++) {
            $index = ($start + $i) % $capacity;
            $off = $index * self::ENTRY_SIZE;
            $state = unpack('N', substr($raw, $off, 4))[1];
            if ($state === self::STATE_EMPTY) {
                return $firstTombstone === null ? [$index, false] : [$firstTombstone, false];
            }
            if ($state === self::STATE_TOMBSTONE) {
                $firstTombstone ??= $index;
                continue;
            }
            if (rtrim(substr($raw, $off + self::E_PATH, 256), "\0") === $path) {
                return [$index, true];
            }
        }
        return $firstTombstone === null ? null : [$firstTombstone, false];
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
