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
        return crc32('msfr:directory') & 0x7FFFFFFF;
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

        $index = $this->findEntry($path);
        if ($index === null) {
            logger()->warning('[shm-dir] capacity exhausted, skip {path}', ['path' => $path]);
            return;
        }
        $base = self::entryOffset($index);

        // 两次写入：先置 state=0 失效，再一次写入「state=1 + 完整字段区」。
        // state 与字段区连续（E_STATE=0 起），因此第二次可以整体覆盖，
        // 读者只会看到 state=0（跳过）或 state=1（完整数据），不会读到半截。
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

        shmop_write($this->shm, pack('N', 0), $base + self::E_STATE);
        shmop_write($this->shm, $entry, $base);
    }

    /**
     * 注销一路流。生产者 unpublish 时调用。
     */
    public function unregister(string $path): void
    {
        if ($this->shm === false || $path === '') return;
        // findEntry 返回 null 表示容量满（不可能是本 path）；返回下标时
        // 若该位置是别的 path，说明本 path 不在这里，也无需处理。
        $index = $this->findEntry($path);
        if ($index === null) return;
        $base = self::entryOffset($index);
        // 直接读 4B state 判断是否为有效条目（path 匹配已由 findEntry 保证，
        // 但 findEntry 可能返回空位，此时 state=0，写 0 是无害的幂等操作）。
        $state = unpack('N', shmop_read($this->shm, $base + self::E_STATE, 4))[1];
        if ($state !== 1) return;
        shmop_write($this->shm, pack('N', 0), $base + self::E_STATE);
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
        $n = 0;
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $entry = $this->readEntryAt($i);
            if ($entry === null) continue;
            if (self::isProcessAlive($entry['pid'])) continue;
            shmop_write($this->shm, pack('N', 0), self::entryOffset($i) + self::E_STATE);
            $n++;
        }
        return $n;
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
     * 读单个条目（按需，不整块读）。
     *
     * @return array{path:string,arena:int,slot:int,frameSlots:int,gopBlocks:int,slotsPerArena:int,slotSize:int,pid:int,updatedAt:int}|null
     */
    private function readEntryAt(int $index): ?array
    {
        $raw = shmop_read($this->shm, self::entryOffset($index), self::ENTRY_BODY_SIZE);
        if ($raw === false || strlen($raw) < self::ENTRY_BODY_SIZE) return null;
        return self::parseEntry($raw);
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
     * 定位条目下标：同路径优先，其次第一个空位。
     *
     * 每条只读一次（state 与 path 一起取），避免两步读之间被并发改写。
     */
    private function findEntry(string $path): ?int
    {
        $start = crc32($path) % self::CAPACITY;
        $free = null;
        for ($i = 0; $i < self::CAPACITY; $i++) {
            $index = ($start + $i) % self::CAPACITY;
            $raw = shmop_read($this->shm, self::entryOffset($index), self::ENTRY_BODY_SIZE);
            if ($raw === false || strlen($raw) < self::ENTRY_BODY_SIZE) continue;

            $state = unpack('N', $raw)[1];
            if ($state !== 1) {
                $free ??= $index;
                continue;
            }
            if (rtrim(substr($raw, self::E_PATH, 256), "\0") === $path) {
                return $index;
            }
        }
        return $free;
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
