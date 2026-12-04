<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 共享内存帧总线：一帧写一次，多进程读。
 *
 * 布局 v4（单 GOP 环，段大小 = 一个 GOP 的数据量）：
 *   [0..4095]        段头
 *   [4096...]        4 个序列头专用槽（各 64KB，常驻不覆盖）
 *   [frameBase...]   帧索引区：frameSlots × 40B（seq % frameSlots 定位）
 *   [gopBase...]     GOP 环：gopBlocks × 4KB
 *
 * 写入规则（按 GOP 组织）：I 帧把写指针归零，本 GOP 后续帧连续追加；
 * 下一个 I 帧覆盖上一个 GOP。读游标落后被覆盖时 read() 返回 null，
 * 消费者 fail-fast 打警告并重同步到下个 I 帧（设计内丢帧，不静默损坏）。
 * 新播放端从 lastKeySeq 读到 writeSeq 拿到完整 GOP。
 *
 * 段头关键字段：
 *   0   magic "MSFR"
 *   4   version (4)
 *   8   path[256]
 *   264 frameSlots     帧索引槽数
 *   268 gopBlocks      GOP 环块数（每块 4KB）
 *   272 writeSeq (8B)
 *   280 lastKeySeq (8B)
 *   288 minRecSeq (8B)
 *   296 refCount (8B)
 *   304 producerPid (8B)
 *   312 metaSeq (8B)    最近 metadata 帧 seq
 *   320 avcSeq (8B)     最近 AVC 序列头 seq
 *   328 aacSeq (8B)     最近 AAC 序列头 seq
 *   336 hevcSeq (8B)    最近 HEVC 序列头 seq
 *   344 flags (4B)      bit0=hasAudio bit1=hasVideo
 *   352 dataWrite (8B)  GOP 环写指针（字节，I 帧归零重新开始）
 *   360 gopBroken (4B)  当前 GOP 因环满丢帧被标记为不可播（下个 I 帧清除）
 */
class SharedMemoryFrameBus
{
    private const MAGIC = 'MSFR';
    private const VERSION = 5;

    private const OFF_MAGIC = 0;
    private const OFF_VERSION = 4;
    private const OFF_PATH = 8;
    private const OFF_FRAME_SLOTS = 264;
    private const OFF_GOP_BLOCKS = 268;
    private const OFF_WRITE_SEQ = 272;
    private const OFF_LAST_KEY_SEQ = 280;
    private const OFF_MIN_REC_SEQ = 288;
    private const OFF_REF_COUNT = 296;
    private const OFF_PRODUCER_PID = 304;
    private const OFF_META_SEQ = 312;
    private const OFF_AVC_SEQ = 320;
    private const OFF_AAC_SEQ = 328;
    private const OFF_HEVC_SEQ = 336;
    private const OFF_FLAGS = 344;
    private const OFF_DATA_WRITE = 352;
    private const OFF_GOP_BROKEN = 360;
    private const HEADER_SIZE = 4096;

    /** 序列头区：紧跟段头，4 个固定槽（meta/avc/aac/hevc），各 64KB */
    public const SEQ_META = 0;
    public const SEQ_AVC = 1;
    public const SEQ_AAC = 2;
    public const SEQ_HEVC = 3;

    private const SEQ_SLOT_SIZE = 65536;

    /** 帧索引槽长：len(4)+seq(8)+crc(4)+flags(4)+ts(8)+dataOff(8) = 40 */
    private const FRAME_HEAD = 40;
    private const GOP_BLOCK = 4096;

    /** @var \Shmop|resource|false */
    private $shm = false;

    private int $frameSlots;
    private int $gopBlocks;
    private int $createdByMe = 0;

    /** 本流在 arena 段内的槽位偏移 */
    private int $slotOffset = 0;

    /**
     * @param string $path 推流路径
     * @param int $frameSlots 帧索引槽数（0=默认 200，约 3s GOP @30fps+交错音频）
     * @param int $dataKb GOP 环容量 KB（0=默认 2048KB ≈ 4Mbps 2s GOP 的 2 倍余量）
     * @param bool $create 不存在时是否创建（生产者=true，消费者=false）
     * @param int $arenaIndex arena 段序号（必须 >=0）
     * @param int $slotIndex arena 内槽位序号（必须 >=0）
     * @param int $slotsPerArena 每段槽数（创建 arena 段时的段容量）
     */
    public function __construct(
        private readonly string $path,
        int $frameSlots = 0,
        int $dataKb = 0,
        bool $create = false,
        int $arenaIndex,
        int $slotIndex,
        int $slotsPerArena = 0
    ) {
        if (!extension_loaded('shmop')) {
            throw new \RuntimeException('SharedMemoryFrameBus requires ext-shmop');
        }

        // 内存预算 = 一个 GOP 的数据量：
        // 默认 2MB GOP 环 + 200×40B 索引 ≈ 2.1MB/流（最初布局 42MB/流）
        $this->frameSlots = $frameSlots > 0 ? $frameSlots : 200;
        $this->gopBlocks = $dataKb > 0 ? (int)ceil($dataKb * 1024 / self::GOP_BLOCK) : 512;

        // 单 slot 布局：段头(4KB) + 4×64KB 序列头 + 帧索引(frameSlots×40) + GOP 环(gopBlocks×4KB)
        $slotSize = self::HEADER_SIZE
            + 4 * self::SEQ_SLOT_SIZE
            + $this->frameSlots * self::FRAME_HEAD
            + $this->gopBlocks * self::GOP_BLOCK;

        // 一路流占 arena 段内一个 slot（key 共享、偏移平移）。
        // 缺少 arena 布局属配置/协议错误，直接抛错暴露，不做静默降级。
        if ($arenaIndex < 0 || $slotIndex < 0) {
            throw new \RuntimeException(
                "SharedMemoryFrameBus requires arena layout (arenaIndex/slotIndex), got "
                . "arena=$arenaIndex slot=$slotIndex for path: {$path}"
            );
        }
        $key = self::keyForArena($arenaIndex);
        $this->slotIndex = $slotIndex;
        $this->slotOffset = $slotIndex * $slotSize;
        $size = $slotSize * max($slotsPerArena, $slotIndex + 1);

        if ($create) {
            $this->shm = @shmop_open($key, 'n', 0644, $size);
            if ($this->shm === false) {
                // 段已被同段其它流创建：附加打开。容量不足属配置错误，抛错暴露
                $this->shm = @shmop_open($key, 'w', 0, 0);
                if ($this->shm !== false && shmop_size($this->shm) < $this->slotOffset + $slotSize) {
                    throw new \RuntimeException(
                        "Arena $arenaIndex segment too small for slot $slotIndex (size="
                        . shmop_size($this->shm) . " need=" . ($this->slotOffset + $slotSize) . ')'
                    );
                }
            }
            if ($this->shm !== false) {
                $this->createdByMe = 1;
                // 该 slot 之前被别的流用过（arena 槽位复用）：必须整槽重置，
                // 否则残留的序列头/帧索引会让新流读到旧流的编码数据。
                $magic = @shmop_read($this->shm, $this->slotOffset + self::OFF_MAGIC, 4);
                $storedPath = '';
                if ($magic === self::MAGIC) {
                    $storedPath = rtrim((string)@shmop_read($this->shm, $this->slotOffset + self::OFF_PATH, 256), "\0");
                }
                if ($magic !== self::MAGIC || $storedPath !== $path) {
                    $this->initHeader();
                }
            }
        }

        if ($this->shm === false) {
            $this->shm = @shmop_open($key, 'w', 0, 0);
        }

        if ($this->shm === false) {
            throw new \RuntimeException("Failed to open shm segment for arena $arenaIndex slot $slotIndex (path: {$path})");
        }

        // 消费者以 slot 段头记录的实际布局为准（可能与构造参数不同）
        if (!$this->createdByMe) {
            $h = unpack('NframeSlots/NgopBlocks', shmop_read($this->shm, $this->slotOffset + self::OFF_FRAME_SLOTS, 8));
            $this->frameSlots = $h['frameSlots'];
            $this->gopBlocks = $h['gopBlocks'];
        }
    }

    /**
     * arena 段的确定性 shm key。arena 模式用：同段多流共享一个 key。
     */
    public static function keyForArena(int $arenaIndex): int
    {
        return crc32("arena:{$arenaIndex}") & 0x7FFFFFFF;
    }

    private function initHeader(): void
    {
        $b = $this->slotOffset;
        shmop_write($this->shm, self::MAGIC, $b + self::OFF_MAGIC);
        shmop_write($this->shm, pack('N', self::VERSION), $b + self::OFF_VERSION);
        shmop_write($this->shm, substr($this->path, 0, 255), $b + self::OFF_PATH);
        shmop_write($this->shm, pack('N', $this->frameSlots), $b + self::OFF_FRAME_SLOTS);
        shmop_write($this->shm, pack('N', $this->gopBlocks), $b + self::OFF_GOP_BLOCKS);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_WRITE_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_LAST_KEY_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_MIN_REC_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_REF_COUNT);
        shmop_write($this->shm, pack('J', getmypid()), $b + self::OFF_PRODUCER_PID);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_META_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_AVC_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_AAC_SEQ);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_HEVC_SEQ);
        shmop_write($this->shm, pack('N', 0), $b + self::OFF_FLAGS);
        shmop_write($this->shm, pack('J', 0), $b + self::OFF_DATA_WRITE);
        shmop_write($this->shm, pack('N', 0), $b + self::OFF_GOP_BROKEN);

        // 清空序列头槽：arena 槽位会被不同流复用，残留的 avcC/hvcC 会被
        // 新流误读成自己的序列头，导致不同编码的流串轨。
        $blank = str_repeat("\0", self::SEQ_SLOT_SIZE);
        for ($i = 0; $i < 4; $i++) {
            shmop_write($this->shm, $blank, $b + self::HEADER_SIZE + $i * self::SEQ_SLOT_SIZE);
        }
        // 帧索引与 GOP 环也必须清零：旧帧的 seq/CRC 可能恰好与新流重合。
        $frameZoneSize = $this->frameSlots * self::FRAME_HEAD + $this->gopBlocks * self::GOP_BLOCK;
        $frameZone = str_repeat("\0", $frameZoneSize);
        shmop_write($this->shm, $frameZone, $this->frameBase());
    }

    private function frameBase(): int
    {
        return $this->slotOffset + self::HEADER_SIZE + 4 * self::SEQ_SLOT_SIZE;
    }

    private function gopBase(): int
    {
        return $this->frameBase() + $this->frameSlots * self::FRAME_HEAD;
    }

    private function gopSize(): int
    {
        return $this->gopBlocks * self::GOP_BLOCK;
    }

    /**
     * 校验段是否属于本路径（防止 crc32 冲突 / arena 槽位错乱）。
     */
    public function validate(): bool
    {
        $b = $this->slotOffset;
        $magic = shmop_read($this->shm, $b + self::OFF_MAGIC, 4);
        if ($magic !== self::MAGIC) return false;
        $version = unpack('N', shmop_read($this->shm, $b + self::OFF_VERSION, 4))[1];
        if ($version !== self::VERSION) return false;
        $storedPath = rtrim(shmop_read($this->shm, $b + self::OFF_PATH, 256), "\0");
        return $storedPath === $this->path;
    }

    public function gopBroken(): bool
    {
        return unpack('N', shmop_read($this->shm, $this->slotOffset + self::OFF_GOP_BROKEN, 4))[1] === 1;
    }

    public function writeSeq(): int
    {
        return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_WRITE_SEQ, 8))[1];
    }

    public function lastKeySeq(): int
    {
        return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_LAST_KEY_SEQ, 8))[1];
    }

    public function metaSeq(): int { return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_META_SEQ, 8))[1]; }
    public function avcSeq(): int  { return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_AVC_SEQ, 8))[1]; }
    public function aacSeq(): int  { return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_AAC_SEQ, 8))[1]; }
    public function hevcSeq(): int { return (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_HEVC_SEQ, 8))[1]; }

    /**
     * 读序列头（专用槽常驻，不会被环形覆盖）。
     */
    public function readMeta(): ?array { return $this->readSeqSlot(self::SEQ_META); }
    public function readAvcSequence(): ?array { return $this->readSeqSlot(self::SEQ_AVC); }
    public function readHevcSequence(): ?array { return $this->readSeqSlot(self::SEQ_HEVC); }
    public function readAacSequence(): ?array { return $this->readSeqSlot(self::SEQ_AAC); }

    private function readSeqSlot(int $which): ?array
    {
        $offset = $this->slotOffset + self::HEADER_SIZE + $which * self::SEQ_SLOT_SIZE;
        $raw = @shmop_read($this->shm, $offset, self::SEQ_SLOT_SIZE);
        if ($raw === false || strlen($raw) < 28) return null;

        $h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp', substr($raw, 0, 28));
        if ($h['len'] <= 0) return null;
        if ($h['len'] > self::SEQ_SLOT_SIZE - 28) return null;

        $payload = substr($raw, 28, $h['len']);
        if (crc32($payload) !== $h['crc']) return null;

        return [
            'seq' => $h['seq'],
            'len' => $h['len'],
            'crc' => $h['crc'],
            'flags' => $h['flags'],
            'frameType' => ($h['flags'] >> 8) & 3,
            'special' => ($h['flags'] >> 16) & 7,
            'isKey' => ($h['flags'] & 1) !== 0,
            'timestamp' => $h['timestamp'],
            'payload' => $payload,
        ];
    }

    /**
     * 写帧。返回写入的 seq；0 表示 GOP 环容量不足、整帧丢弃。
     *
     * GOP 段式写入：I 帧（isKey=true）把数据写指针归零重头写，
     * 后续帧连续追加；下一个 I 帧到来时整体覆盖上一个 GOP。
     *
     * @param string $payload 帧数据
     * @param bool $isKey 是否关键帧
     * @param int $frameType 帧类型（0=meta 1=video 2=audio）
     * @param int $timestamp 时间戳
     * @param int $special 特殊帧：0=普通 1=meta 2=avcseq 3=aacseq 4=hevcseq
     * @return int seq（普通帧 >0，序列头返回 0，环满丢帧返回 0）
     */
    public function write(string $payload, bool $isKey = false, int $frameType = 1, int $timestamp = 0, int $special = 0): int
    {
        $len = strlen($payload);

        // 序列头写专用槽（常驻不覆盖），不占用环形 seq
        if ($special >= 1 && $special <= 4) {
            if ($len > self::SEQ_SLOT_SIZE - 28) {
                throw new \RuntimeException("Sequence frame too large: $len");
            }
            $flags = ($isKey ? 1 : 0) | (($frameType & 3) << 8) | (($special & 7) << 16);
            $head = pack('NJNNJ', $len, 0, crc32($payload), $flags, $timestamp);
            shmop_write($this->shm, $head . $payload, $this->slotOffset + self::HEADER_SIZE + ($special - 1) * self::SEQ_SLOT_SIZE);
            return 0;
        }

        $gopSize = $this->gopSize();
        if ($len > $gopSize) {
            // 单帧超过 GOP 数据区容量：无法安全写入，整帧丢弃并标记当前 GOP 失效。
            shmop_write($this->shm, pack('N', 1), $this->slotOffset + self::OFF_GOP_BROKEN);
            return 0;
        }

        // 当前 GOP 已因环满丢帧失效：普通视频帧和音频帧都不再写入，
        // 只保留 I 帧作为下个 GOP 的恢复点，避免广播解码上下文不完整的 GOP。
        if ($this->gopBroken() && !($isKey && $frameType === 1)) {
            return 0;
        }

        $seq = $this->writeSeq() + 1;

        // I 帧：写指针归零（新 GOP 覆盖旧 GOP）
        $dataWrite = $isKey
            ? 0
            : (int)unpack('J', shmop_read($this->shm, $this->slotOffset + self::OFF_DATA_WRITE, 8))[1];

        if ($dataWrite + $len > $gopSize) {
            // 环满时整帧丢弃，保护当前 GOP 的 I 帧不被覆盖，并标记本 GOP 后续不可播
            shmop_write($this->shm, pack('N', 1), $this->slotOffset + self::OFF_GOP_BROKEN);
            return 0;
        }

        $dataOff = $dataWrite;

        // 帧索引槽：seq % frameSlots 定位，dataOff 为 GOP 环内偏移
        $flags = ($isKey ? 1 : 0) | (($frameType & 3) << 8);
        $head = pack('NJNNJ', $len, $seq, crc32($payload), $flags, $timestamp)
            . pack('J', $dataOff);
        shmop_write($this->shm, $head, $this->frameBase() + ($seq % $this->frameSlots) * self::FRAME_HEAD);
        shmop_write($this->shm, $payload, $this->gopBase() + $dataOff);

        // 发布顺序：先推进数据指针，再推进 writeSeq（消费者以 writeSeq 为准）
        $b = $this->slotOffset;
        shmop_write($this->shm, pack('J', $dataWrite + $len), $b + self::OFF_DATA_WRITE);
        if ($isKey) {
            shmop_write($this->shm, pack('J', $seq), $b + self::OFF_LAST_KEY_SEQ);
            shmop_write($this->shm, pack('N', 0), $b + self::OFF_GOP_BROKEN);
        }
        shmop_write($this->shm, pack('J', $seq), $b + self::OFF_WRITE_SEQ);

        return $seq;
    }

    /**
     * 读指定 seq 的帧。
     *
     * @return array{seq:int,len:int,crc:int,flags:int,payload:string}|null
     */
    public function read(int $seq): ?array
    {
        if ($seq <= 0 || $seq > $this->writeSeq()) return null;

        // 索引槽尚未写入该 seq（槽位被更新的 seq 覆盖）时槽内 seq 不匹配 → null
        $foff = $this->frameBase() + ($seq % $this->frameSlots) * self::FRAME_HEAD;
        $raw = @shmop_read($this->shm, $foff, self::FRAME_HEAD);
        if ($raw === false || strlen($raw) < self::FRAME_HEAD) return null;

        $h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp/JdataOff', $raw);
        if ($h['seq'] !== $seq || $h['len'] <= 0) return null;
        if ($h['len'] > $this->gopSize()) return null;

        $segSize = @shmop_size($this->shm);
        $poff = $this->gopBase() + $h['dataOff'];
        if ($segSize === false || $poff + $h['len'] > $segSize) return null;

        $payload = @shmop_read($this->shm, $poff, $h['len']);
        if ($payload === false || strlen($payload) < $h['len']) return null;
        if (crc32($payload) !== $h['crc']) return null;

        return [
            'seq' => $h['seq'],
            'len' => $h['len'],
            'crc' => $h['crc'],
            'flags' => $h['flags'],
            'frameType' => ($h['flags'] >> 8) & 3,
            'special' => ($h['flags'] >> 16) & 7,
            'isKey' => ($h['flags'] & 1) !== 0,
            'timestamp' => $h['timestamp'],
            'payload' => $payload,
        ];
    }

    /**
     * 读取最新帧（播放端允许丢帧时用）。
     */
    public function frameSlots(): int { return $this->frameSlots; }
    public function gopBlocks(): int { return $this->gopBlocks; }
    public function createdByMe(): bool { return (bool)$this->createdByMe; }

    /**
     * 非破坏性关闭（探测场景）：只关句柄，不删段/不清 slot。
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->shm !== false) {
            shmop_close($this->shm);
            $this->shm = false;
        }
    }

    /**
     * 销毁本流的 slot 标记。
     *
     * 段是多流共享的，**不能** shmop_delete 整段（会连带毁掉同段其它流），
     * 只清 slot 头部的 path，槽位由 control 回收再分配；新流写入时
     * initHeader 会覆写全部段头字段。
     */
    public function destroy(): void
    {
        if ($this->shm !== false) {
            // 只清本 slot 的 path 标记；绝不能 shmop_delete 整段（会毁掉同段其它流）。
            shmop_write($this->shm, str_repeat("\0", 256), $this->slotOffset + self::OFF_PATH);
            shmop_close($this->shm);
            $this->shm = false;
        }
    }
}
