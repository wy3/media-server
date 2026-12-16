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

    /** 段头「发布区」字节范围：writeSeq(272) .. gopBroken(360) 结束，共 92B */
    private const SEQ_REGION_OFF = self::OFF_WRITE_SEQ;
    private const SEQ_REGION_LEN = self::OFF_GOP_BROKEN - self::OFF_WRITE_SEQ + 4;

    /** 段头「标识区」字节范围：magic(0) .. path 结束(263)，共 264B */
    private const IDENT_REGION_LEN = self::OFF_FRAME_SLOTS;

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
     * 生产者本地计数器（仅生产者使用，消费者为 null）。
     *
     * writeSeq/dataWrite/lastKeySeq/gopBroken 由唯一写者本地维护，
     * 不每帧回读 shm。用独立标量而非关联数组，避免 PHP 数组写时
     * 复制（每帧复制 12 元素数组约 250ns，会抵消优化收益）。
     */
    private ?int $localWriteSeq = null;
    private int $localDataWrite = 0;
    private int $localLastKeySeq = 0;
    private bool $localGopBroken = false;

    /**
     * @param string $path 推流路径
     * @param int $frameSlots 帧索引槽数（0=默认 200，约 3s GOP @30fps+交错音频）
     * @param int $dataKb GOP 环容量 KB（0=默认 2048KB ≈ 4Mbps 2s GOP 的 2 倍余量）
     * @param bool $create 不存在时是否创建（生产者=true，消费者=false）
     * @param int $arenaIndex arena 段序号（必须 >=0）
     * @param int $slotIndex arena 内槽位序号（必须 >=0）
     * @param int $slotsPerArena 每段槽数（创建 arena 段时的段容量）
     * @param int $slotSize 单槽字节数（control 下发的权威值；0=本地按 frameSlots/dataKb 推导）
     */
    public function __construct(
        private readonly string $path,
        int $frameSlots = 0,
        int $dataKb = 0,
        bool $create = false,
        int $arenaIndex,
        int $slotIndex,
        int $slotsPerArena = 0,
        int $slotSize = 0
    ) {
        if (!extension_loaded('shmop')) {
            throw new \RuntimeException('SharedMemoryFrameBus requires ext-shmop');
        }

        // 内存预算 = 一个 GOP 的数据量：
        // 默认 2MB GOP 环 + 200×40B 索引 ≈ 2.1MB/流（最初布局 42MB/流）
        $this->frameSlots = $frameSlots > 0 ? $frameSlots : 200;
        $this->gopBlocks = $dataKb > 0 ? (int)ceil($dataKb * 1024 / self::GOP_BLOCK) : 512;

        // 单 slot 布局：段头(4KB) + 4×64KB 序列头 + 帧索引(frameSlots×40) + GOP 环(gopBlocks×4KB)
        // slotSize 优先用 control 下发的权威值；传入 0 时才本地推导（兼容旧调用方）。
        if ($slotSize <= 0) {
            $slotSize = self::HEADER_SIZE
                + 4 * self::SEQ_SLOT_SIZE
                + $this->frameSlots * self::FRAME_HEAD
                + $this->gopBlocks * self::GOP_BLOCK;
        }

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
                // 生产者每次打开 slot 都代表一次新的推流会话：无论 path 是否与上次相同，
                // 都必须整槽重置。同 path 重推常见于换编码/分辨率（H264→H265），
                // 若只看 path 是否变化就跳过清理，旧序列头/GOP 帧会残留并污染新流。
                $this->initHeader();
            }
        }

        if ($this->shm === false) {
            $this->shm = @shmop_open($key, 'w', 0, 0);
        }

        if ($this->shm === false) {
            throw new \RuntimeException("Failed to open shm segment for arena $arenaIndex slot $slotIndex (path: {$path})");
        }

        // 消费者以 slot 段头记录的实际布局为准（可能与构造参数不同）。
        //
        // 段头可能尚未写完（生产者刚创建段、还没写 initHeader）：此时读到
        // frameSlots/gopBlocks 为 0，采用会导致 read() 里 seq % frameSlots 除零。
        // 段头未就绪时保留构造参数推导的默认值（两侧配置一致），
        // 等段头写完后再按实际值对齐（下一次构造/重开时生效）。
        if (!$this->createdByMe) {
            $h = $this->header();
            if ($h['frameSlots'] > 0 && $h['gopBlocks'] > 0) {
                $this->frameSlots = $h['frameSlots'];
                $this->gopBlocks = $h['gopBlocks'];
            }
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

        // 段头 0..363 用单个 pack 一次写完（共 364B）：
        //   a4 magic | N version | a256 path | N frameSlots | N gopBlocks
        //   J×9 writeSeq/lastKeySeq/minRecSeq/refCount/producerPid/metaSeq/avcSeq/aacSeq/hevcSeq
        //   N flags(344) | N 保留间隙(348) | J dataWrite(352) | N gopBroken(360)
        shmop_write($this->shm, pack(
            'a4Na256NNJ9NNJN',
            self::MAGIC,
            self::VERSION,
            $this->path,
            $this->frameSlots,
            $this->gopBlocks,
            0,              // writeSeq
            0,              // lastKeySeq
            0,              // minRecSeq
            0,              // refCount
            getmypid(),     // producerPid
            0,              // metaSeq
            0,              // avcSeq
            0,              // aacSeq
            0,              // hevcSeq
            0,              // flags
            0,              // 保留间隙
            0,              // dataWrite
            0               // gopBroken
        ), $b);

        // 序列头区 4×64KB 连续，一次清零：arena 槽位会被不同流复用，
        // 残留的 avcC/hvcC 会被新流误读成自己的序列头，导致不同编码的流串轨。
        shmop_write($this->shm, str_repeat("\0", 4 * self::SEQ_SLOT_SIZE), $b + self::HEADER_SIZE);

        // 帧索引与 GOP 环也必须清零：旧帧的 seq/CRC 可能恰好与新流重合。
        $frameZoneSize = $this->frameSlots * self::FRAME_HEAD + $this->gopBlocks * self::GOP_BLOCK;
        shmop_write($this->shm, str_repeat("\0", $frameZoneSize), $this->frameBase());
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
     * 读「发布进度 + 序列头类型」相关的字段快照（段头 272..363，共 92B）。
     *
     * 热路径只需要 writeSeq / lastKeySeq / gopBroken，但封面等场景还要
     * 判断编码类型（avcSeq / hevcSeq）。这些字段集中在这 92 字节连续区，
     * 比解析整个 364B 段头（含 path[256]）快约 70%。
     *
     * @return array{writeSeq:int,lastKeySeq:int,minRecSeq:int,refCount:int,producerPid:int,metaSeq:int,avcSeq:int,aacSeq:int,hevcSeq:int,flags:int,dataWrite:int,gopBroken:int}
     */
    public function seqState(): array
    {
        return $this->readSeqRegion();
    }

    /**
     * 一次读完整段头（0..363），返回同一时刻的快照。
     *
     * 段头由生产者整体改写，逐字段读会拿到不同时刻的混合视图；
     * 一次读 364 字节既保证同一时刻视图，也把 N 次 shmop_read 降为 1 次。
     * 每次调用都重新读取，不做跨调用缓存（消费者每轮轮询都要最新 writeSeq）。
     *
     * 只关心发布进度（writeSeq/lastKeySeq/gopBroken）时用 seqState() 更快；
     * 本方法用于需要 path/magic/version 的校验与回写场景。
     *
     * @return array{magic:string,version:int,path:string,frameSlots:int,gopBlocks:int,writeSeq:int,lastKeySeq:int,minRecSeq:int,refCount:int,producerPid:int,metaSeq:int,avcSeq:int,aacSeq:int,hevcSeq:int,flags:int,dataWrite:int,gopBroken:int}
     */
    public function header(): array
    {
        $raw = shmop_read($this->shm, $this->slotOffset, 364);
        if ($raw === false || strlen($raw) < 364) {
            return [
                'magic' => '', 'version' => 0, 'path' => '', 'frameSlots' => 0, 'gopBlocks' => 0,
                'writeSeq' => 0, 'lastKeySeq' => 0, 'minRecSeq' => 0, 'refCount' => 0, 'producerPid' => 0,
                'metaSeq' => 0, 'avcSeq' => 0, 'aacSeq' => 0, 'hevcSeq' => 0,
                'flags' => 0, 'dataWrite' => 0, 'gopBroken' => 0,
            ];
        }
        $h = unpack(
            'a4magic/Nversion/a256path/NframeSlots/NgopBlocks'
            . '/JwriteSeq/JlastKeySeq/JminRecSeq/JrefCount/JproducerPid'
            . '/JmetaSeq/JavcSeq/JaacSeq/JhevcSeq/Nflags/Npad/JdataWrite/NgopBroken',
            $raw
        );
        $h['path'] = rtrim($h['path'], "\0");
        return $h;
    }

    /**
     * 校验段是否属于本路径（防止 crc32 冲突 / arena 槽位错乱）。
     *
     * 只需要 magic(0..3) + version(4..7) + path(8..263)，三者连续共 264B，
     * 不必读整个 364B 段头（后面 100B 是 seq 计数等无关字段）。
     */
    public function validate(): bool
    {
        $raw = shmop_read($this->shm, $this->slotOffset, self::IDENT_REGION_LEN);
        if ($raw === false || strlen($raw) < self::IDENT_REGION_LEN) return false;

        // magic(0..3) + version(4..7) + path(8..263) 一次读出后分段校验
        if (substr($raw, 0, 4) !== self::MAGIC) return false;
        if (unpack('N', substr($raw, 4, 4))[1] !== self::VERSION) return false;
        return rtrim(substr($raw, 8, 256), "\0") === $this->path;
    }

    /**
     * 读序列头（专用槽常驻，不会被环形覆盖）。
     */
    public function readMeta(): ?array { return $this->readSeqSlot(self::SEQ_META); }
    public function readAvcSequence(): ?array { return $this->readSeqSlot(self::SEQ_AVC); }
    public function readHevcSequence(): ?array { return $this->readSeqSlot(self::SEQ_HEVC); }
    public function readAacSequence(): ?array { return $this->readSeqSlot(self::SEQ_AAC); }

    /**
     * 读一个序列头槽。
     *
     * 分两次读：先读 28B 槽头拿到实际长度，再只读需要的载荷。
     * 之前一次性读满 64KB 槽，而实际序列头通常只有几十字节
     * （avcC 约 40B、hvcC 约 100B），浪费 99% 以上。
     *
     * @param int $which SEQ_META / SEQ_AVC / SEQ_AAC / SEQ_HEVC
     * @return array{seq:int,len:int,crc:int,flags:int,frameType:int,special:int,isKey:bool,timestamp:int,payload:string}|null
     */
    public function readSeqSlot(int $which): ?array
    {
        $offset = $this->slotOffset + self::HEADER_SIZE + $which * self::SEQ_SLOT_SIZE;
        $head = @shmop_read($this->shm, $offset, 28);
        if ($head === false || strlen($head) < 28) return null;

        $h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp', $head);
        if ($h['len'] <= 0) return null;
        if ($h['len'] > self::SEQ_SLOT_SIZE - 28) return null;

        $payload = @shmop_read($this->shm, $offset + 28, $h['len']);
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

        // 生产者首帧：从段头读一次发布区，初始化本地计数器。
        // 之后全部本地维护，不再回读（生产者是该 slot 的唯一写者）。
        if ($this->localWriteSeq === null) {
            $h = $this->readSeqRegion();
            $this->localWriteSeq = $h['writeSeq'];
            $this->localDataWrite = $h['dataWrite'];
            $this->localLastKeySeq = $h['lastKeySeq'];
            $this->localGopBroken = $h['gopBroken'] === 1;
        }

        // 序列头写专用槽（常驻不覆盖），不占用环形 seq
        if ($special >= 1 && $special <= 4) {
            if ($len > self::SEQ_SLOT_SIZE - 28) {
                throw new \RuntimeException("Sequence frame too large: $len");
            }
            $flags = ($isKey ? 1 : 0) | (($frameType & 3) << 8) | (($special & 7) << 16);
            // 槽头 28B（len/seq/crc/flags/ts）与载荷一起写入
            $record = pack('NJNNJ', $len, 0, crc32($payload), $flags, $timestamp) . $payload;
            shmop_write($this->shm, $record, $this->slotOffset + self::HEADER_SIZE + ($special - 1) * self::SEQ_SLOT_SIZE);

            // 同步 *Seq 字段供消费者判断编码类型（此前从未写入，导致恒为 0）。
            // 4 个字段在 312..343 连续 32B，一次写回；未变更的沿用 shm 现值。
            $seqVal = $this->localWriteSeq + 1;
            $off = match ($special) {
                1 => self::OFF_META_SEQ,
                2 => self::OFF_AVC_SEQ,
                3 => self::OFF_AAC_SEQ,
                4 => self::OFF_HEVC_SEQ,
            };
            shmop_write($this->shm, pack('J', $seqVal), $this->slotOffset + $off);
            return 0;
        }

        $gopSize = $this->gopSize();
        if ($len > $gopSize) {
            // 单帧超过 GOP 数据区容量：无法安全写入，整帧丢弃并标记当前 GOP 失效。
            shmop_write($this->shm, pack('N', 1), $this->slotOffset + self::OFF_GOP_BROKEN);
            $this->localGopBroken = true;
            return 0;
        }

        // 当前 GOP 已因环满丢帧失效：普通视频帧和音频帧都不再写入，
        // 只保留 I 帧作为下个 GOP 的恢复点，避免广播解码上下文不完整的 GOP。
        if ($this->localGopBroken && !($isKey && $frameType === 1)) {
            return 0;
        }

        $seq = $this->localWriteSeq + 1;

        // I 帧：写指针归零（新 GOP 覆盖旧 GOP）
        $dataWrite = $isKey ? 0 : $this->localDataWrite;

        if ($dataWrite + $len > $gopSize) {
            // 环满时整帧丢弃，保护当前 GOP 的 I 帧不被覆盖，并标记本 GOP 后续不可播
            shmop_write($this->shm, pack('N', 1), $this->slotOffset + self::OFF_GOP_BROKEN);
            $this->localGopBroken = true;
            return 0;
        }

        $dataOff = $dataWrite;

        // 帧索引槽：seq % frameSlots 定位，dataOff 为 GOP 环内偏移。
        // 40B 索引头一次 pack 写完（len/seq/crc/flags/ts/dataOff）。
        $flags = ($isKey ? 1 : 0) | (($frameType & 3) << 8);
        $head = pack('NJNNJJ', $len, $seq, crc32($payload), $flags, $timestamp, $dataOff);
        shmop_write($this->shm, $head, $this->frameBase() + ($seq % $this->frameSlots) * self::FRAME_HEAD);
        shmop_write($this->shm, $payload, $this->gopBase() + $dataOff);

        // 更新本地计数器（下一步写 shm 用）
        $this->localWriteSeq = $seq;
        if ($isKey) {
            $this->localLastKeySeq = $seq;
            $this->localGopBroken = false;
        }
        $this->localDataWrite = $dataWrite + $len;

        // 发布：writeSeq/lastKeySeq(272..287) 与 dataWrite/gopBroken(352..363)
        // 两段共 20B，分两次写（中间 288..351 的字段本次不改）。
        // writeSeq 最后写，作为提交点：读者看到新 writeSeq 时帧数据必然已就绪。
        shmop_write(
            $this->shm,
            pack('JJ', $this->localWriteSeq, $this->localLastKeySeq),
            $this->slotOffset + self::OFF_WRITE_SEQ
        );
        shmop_write(
            $this->shm,
            pack('JN', $this->localDataWrite, $this->localGopBroken ? 1 : 0),
            $this->slotOffset + self::OFF_DATA_WRITE
        );

        return $seq;
    }

    /**
     * 读段头发布区（272..363，92B）到本地关联数组。
     *
     * @return array{writeSeq:int,lastKeySeq:int,minRecSeq:int,refCount:int,producerPid:int,metaSeq:int,avcSeq:int,aacSeq:int,hevcSeq:int,flags:int,dataWrite:int,gopBroken:int}
     */
    private function readSeqRegion(): array
    {
        $raw = shmop_read($this->shm, $this->slotOffset + self::SEQ_REGION_OFF, self::SEQ_REGION_LEN);
        if ($raw === false || strlen($raw) < self::SEQ_REGION_LEN) {
            return [
                'writeSeq' => 0, 'lastKeySeq' => 0, 'minRecSeq' => 0, 'refCount' => 0, 'producerPid' => 0,
                'metaSeq' => 0, 'avcSeq' => 0, 'aacSeq' => 0, 'hevcSeq' => 0,
                'flags' => 0, 'dataWrite' => 0, 'gopBroken' => 0,
            ];
        }
        return unpack(
            'JwriteSeq/JlastKeySeq/JminRecSeq/JrefCount/JproducerPid'
            . '/JmetaSeq/JavcSeq/JaacSeq/JhevcSeq/Nflags/Npad/JdataWrite/NgopBroken',
            $raw
        );
    }

    /**
     * 读指定 seq 的帧。
     *
     * @return array{seq:int,len:int,crc:int,flags:int,payload:string}|null
     */
    public function read(int $seq): ?array
    {
        if ($seq <= 0) return null;

        // 索引槽 seq 校验本身就足以拦截「未发布」与「已被覆盖」两种情况：
        //  - 未发布：槽内还是旧值，seq 不匹配 → null
        //  - 已覆盖：槽内是更新的 seq，不匹配 → null
        // 因此不再额外读一次段头判断 writeSeq 上界，省掉一次跨 FFI 读。
        $foff = $this->frameBase() + ($seq % $this->frameSlots) * self::FRAME_HEAD;
        $raw = @shmop_read($this->shm, $foff, self::FRAME_HEAD);
        if ($raw === false || strlen($raw) < self::FRAME_HEAD) return null;

        $h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp/JdataOff', $raw);
        if ($h['seq'] !== $seq || $h['len'] <= 0) return null;
        if ($h['len'] > $this->gopSize()) return null;

        // 越界判定用本地槽范围（段大小在打开时已确定，不必每次 shmop_size）
        $poff = $this->gopBase() + $h['dataOff'];
        if ($h['dataOff'] + $h['len'] > $this->gopSize()) return null;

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
