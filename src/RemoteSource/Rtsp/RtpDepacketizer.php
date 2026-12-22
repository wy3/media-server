<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Rtsp;

use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\RemoteSource\Common\CodecConverter;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;

    /**
 * RTP 解包器：RTP 载荷 → NALU / AAC 帧，再经 CodecConverter 封装为 FLV 帧。
 *
 * 覆盖 RFC 6184（H.264）与 RFC 3640（AAC）：
 *  - H.264：单 NALU / STAP-A 聚合 / FU-A 分片三种形态
 *  - AAC：每个 RTP 包为一个访问单元，载荷为 AU 长度前缀序列
 *
 * FU-A 分片跨 RTP 包到达，本类持有重组缓冲；丢包（序号不连续）导致
 * 分片不完整时丢弃缓冲，等待下一个 IDR 重新开始。
 *
 * 输出与 MpegTsDemuxer 一致：序列头帧（SPS/PPS 就绪时）与普通帧分别回调，
 * 由调用方负责序列头只发一次。
 */
final class RtpDepacketizer
{
    /** H.264 动态负载类型（RTSP 协商后常见 96） */
    public const PT_H264 = 96;

    /** HEVC 动态负载类型（RTSP 协商后常见 98） */
    public const PT_HEVC = 98;

    /** AAC 动态负载类型（RTSP 协商后常见 97） */
    public const PT_AAC = 97;

    /**
     * RTP 负载类型 → 编码映射。
     *
     * 动态 PT（96-127）由各服务端自行分配，同一编号在不同流可代表不同编码
     * （如 MediaMTX 的 H264/H265 都用 96），必须由 SDP 的 rtpmap 覆盖。
     * 默认值覆盖常见静态约定，兼容未显式配置的调用方。
     *
     * @var array<int, string>
     */
    private array $payloadTypeCodec = [
        self::PT_H264 => 'h264',
        self::PT_HEVC => 'hevc',
        self::PT_AAC => 'aac',
    ];

    /**
     * 按 SDP 的 rtpmap 设置负载类型对应的编码。
     *
     * @param int $pt 负载类型
     * @param string $codec 编码名：h264 / hevc / aac
     */
    public function setPayloadType(int $pt, string $codec): void
    {
        $this->payloadTypeCodec[$pt] = $codec;
    }

    /**
     * FU-A 重组缓冲上限（单个 NALU 最大字节数）。
     *
     * 必须足够容纳高码率 IDR 帧：海康 960x576@25fps 摄像头单个 IDR 经 FU-A
     * 重组后约 76–106 KB，旧的 64 KB 上限会把所有关键帧丢弃，导致共享内存
     * 永远没有 lastKeySeq、播放端拿不到完整 GOP。上限对齐默认 GOP 环容量（8 MiB）。
     */
    private const MAX_FU_SIZE = 8 * 1024 * 1024;

    /** @var array{data:string}|null FU-A 重组缓冲：已收分片（含重建的 NALU 头） */
    private ?array $fu = null;

    /** @var callable(MediaFrame, int, int): void|null 普通帧回调 (frame, pts, dts) */
    private $frameHandler = null;

    /** @var callable(MediaFrame): void|null 序列头回调 */
    private $sequenceHandler = null;

    /** @var bool 本会话是否已下发过 AVC 序列头 */
    private bool $hasSequence = false;

    /** @var string|null SPS NALU（含 NALU 头字节） */
    private ?string $sps = null;

    /** @var string|null PPS NALU（含 NALU 头字节） */
    private ?string $pps = null;

    /** @var string|null HEVC VPS NALU（含 2 字节 NALU 头） */
    private ?string $vps = null;

    /** @var string|null HEVC SPS NALU（含 2 字节 NALU 头） */
    private ?string $hevcSps = null;

    /** @var string|null HEVC PPS NALU（含 2 字节 NALU 头） */
    private ?string $hevcPps = null;

    /** @var bool 本会话是否已下发过 HEVC 序列头 */
    private bool $hasHevcSequence = false;

    /** @var AudioFrame|null AAC 序列头帧（由 SDP 的 AudioSpecificConfig 构造） */
    private ?AudioFrame $aacSequenceFrame = null;

    /** @var bool AAC 序列头是否已下发 */
    private bool $aacConfigSent = false;

    /** @var int AAC 采样率（Hz），用于推进帧时间戳 */
    private int $aacSampleRate = 48000;

    /** @var array{sizeLength:int,indexLength:int,indexDeltaLength:int} AAC AU 头字段宽度（来自 SDP fmtp，缺省为 RFC 3640 常用值） */
    private array $aacAuHeader = ['sizeLength' => 13, 'indexLength' => 3, 'indexDeltaLength' => 3];

    /** @var int|null 音频上一个原始 RTP 时间戳（采样数单位），用于 32 位回绕展开 */
    private ?int $audioLastRawTs = null;

    /** @var int 音频展开后的累计 RTP 时间戳（采样数单位） */
    private int $audioUnwrappedTs = 0;

    /** @var bool 音频时间轴是否已锚定（首包时间戳作为 0 点） */
    private bool $audioAnchored = false;

    /** @var int 音频时间轴基准（采样数单位） */
    private int $audioBaseTs = 0;

    /** 视频时间线：尚未见到 PTS 回跳（DTS=PTS，帧到达即输出） */
    private const VIDEO_MODE_MONOTONIC = 0;

    /** 视频时间线：刚发现 PTS 回跳，等待观察窗口攒够以估算帧间隔与解码延迟 */
    private const VIDEO_MODE_REORDERED_PENDING = 1;

    /** 视频时间线：固定帧间隔网格（B 帧重排，DTS 按输出序号递增） */
    private const VIDEO_MODE_GRID = 2;

    /** 判定重排所需的最小观察窗口（访问单元数）：要覆盖一个完整重排深度才能算出帧间隔 */
    private const VIDEO_LOOKAHEAD = 8;

    /** 观察窗口的最长等待时间（秒）：低帧率流不无限等待 */
    private const VIDEO_LOOKAHEAD_WAIT = 0.25;

    /** 帧间隔无法从样本估算时的兜底帧率（fps） */
    private const VIDEO_NOMINAL_FPS = 25;

    /** @var list<array{codec:string,nalus:list<string>,ptsTicks:int}> 待输出的视频访问单元（解码顺序） */
    private array $videoPending = [];

    /** @var int 视频时间线模式（VIDEO_MODE_*） */
    private int $videoMode = self::VIDEO_MODE_MONOTONIC;

    /** @var int 时间轴基准：首个访问单元的展开后 PTS（90kHz ticks） */
    private int $videoDtsBase = 0;

    /** @var int 网格模式帧间隔（90kHz ticks） */
    private int $videoDurTicks = 0;

    /** @var int 网格模式 DTS 的起点偏移（ticks）：正常为 0，流中途切换时间线时用于接续上一帧 */
    private int $videoGridOffset = 0;

    /** @var int 网格模式 PTS 相对 DTS 的整体前置量（ticks）：等于解码延迟，保证 CTS = PTS - DTS ≥ 0 */
    private int $videoGridShift = 0;

    /** @var int 已输出的视频帧数（解码顺序） */
    private int $videoFrameIndex = 0;

    /** @var int 上一输出视频帧的 DTS（ticks） */
    private int $videoLastDtsTicks = -1;

    /** @var int 上一输出视频帧的展开后 PTS（ticks） */
    private int $videoLastPtsTicks = 0;

    /** @var float 首个待定访问单元进入缓冲的时间（秒） */
    private float $videoPendingSince = 0.0;

    /** @var int|null 视频上一个原始 RTP 时间戳（90kHz），用于 32 位回绕展开 */
    private ?int $videoLastRawTs = null;

    /** @var int 视频展开后的累计 RTP 时间戳（90kHz） */
    private int $videoUnwrappedTs = 0;

    /** @var list<string> 当前访问单元已累积的 NALU */
    private array $auNalus = [];

    /** @var int|null 当前访问单元的原始 RTP 时间戳 */
    private ?int $auRawTs = null;

    /** @var string 当前访问单元的编码（h264 / hevc） */
    private string $auCodec = '';

    public function __construct(
        private readonly ?RemoteRelayPublisher $publisher = null
    ) {
    }

    /**
     * 设置普通帧回调。
     *
     * @param callable(MediaFrame, int, int): void|null $handler (frame, pts, dts)
     */
    public function setFrameHandler(?callable $handler): void
    {
        $this->frameHandler = $handler;
    }

    /**
     * 设置序列头回调。
     *
     * @param callable(MediaFrame): void|null $handler
     */
    public function setSequenceHandler(?callable $handler): void
    {
        $this->sequenceHandler = $handler;
    }

    /**
     * 由 SDP 的 sprop-parameter-sets 注入 SPS/PPS（兜底）。
     *
     * 摄像头可能只在 SDP 里给一次 SPS/PPS、RTP 里不再重复发；此时必须靠
     * SDP 注入才能构造序列头。RTP 里收到 SPS/PPS 时优先用 RTP 的（更完整）。
     *
     * @param string $sps SPS NALU（含 NALU 头字节）
     * @param string $pps PPS NALU（含 NALU 头字节）
     */
    public function setAvcSequence(string $sps, string $pps): void
    {
        $this->sps = $sps;
        $this->pps = $pps;
        if (!$this->hasSequence) {
            $this->emitAvcSequence();
        }
    }

    /**
     * 由 SDP 的 sprop-vps/sprop-sps/sprop-pps 注入 HEVC 三件套（兜底）。
     *
     * @param string $vps VPS NALU（含 2 字节 NALU 头）
     * @param string $sps SPS NALU（含 2 字节 NALU 头）
     * @param string $pps PPS NALU（含 2 字节 NALU 头）
     */
    public function setHevcSequence(string $vps, string $sps, string $pps): void
    {
        $this->vps = $vps;
        $this->hevcSps = $sps;
        $this->hevcPps = $pps;
        if (!$this->hasHevcSequence) {
            $this->emitHevcSequence();
        }
    }

    /**
     * 由 SDP 的 AudioSpecificConfig 构造并缓存 AAC 序列头帧。
     *
     * RTP 载荷里没有 ADTS 头，无法从载荷反推 profile/声道；
     * RTSP 场景下 SDP 的 fmtp config 是权威来源。
     *
     * @param string $config AudioSpecificConfig 原始字节
     */
    public function setAacSequenceFrame(string $config): void
    {
        $this->aacSequenceFrame = new AudioFrame(chr(0xaf) . "\x00" . $config, 0);
    }

    /**
     * 设置 AAC 采样率（来自 SDP 的 rtpmap）。
     *
     * @param int $sampleRate 采样率（Hz）
     */
    public function setAacSampleRate(int $sampleRate): void
    {
        $this->aacSampleRate = $sampleRate > 0 ? $sampleRate : 48000;
    }

    /**
     * 设置 AAC AU 头字段宽度（来自 SDP fmtp 的 sizelength/indexlength/indexdeltalength）。
     *
     * RFC 3640 AAC-hbr 的 AU 头是紧凑位域而非 16 位长度前缀；不同摄像头声明的字段宽度不同，
     * 必须按 SDP 解析，不能写死。
     *
     * @param int $sizeLength AU-size 字段位数（缺省 13）
     * @param int $indexLength AU-Index 字段位数（缺省 3）
     * @param int $indexDeltaLength AU-Index-Delta 字段位数（缺省 3）
     */
    public function setAacAuHeaderParams(int $sizeLength, int $indexLength, int $indexDeltaLength): void
    {
        $this->aacAuHeader = [
            'sizeLength' => $sizeLength > 0 ? $sizeLength : 13,
            'indexLength' => $indexLength >= 0 ? $indexLength : 3,
            'indexDeltaLength' => $indexDeltaLength >= 0 ? $indexDeltaLength : 3,
        ];
    }

    /**
     * 处理一个 RTP 包（完整包，含 12 字节固定头）。
     *
     * @param string $packet RTP 包字节
     */
    public function feedRtp(string $packet): void
    {
        $header = $this->parseHeader($packet);
        if ($header === null) {
            return;
        }
        $pt = $header['payloadType'];
        $codec = $this->payloadTypeCodec[$pt] ?? '';
        if ($codec === '') {
            // 未映射的负载类型（含 RTCP 包）必须先于序号检查过滤：
            // RTCP 没有 RTP 序号字段，参与 checkSequenceGap 会被误判丢包，
            // 清空正在重组的 FU-A 缓冲，产出缺少起始码的残帧。
            return;
        }
        $this->checkSequenceGap($header['seq'], $pt);
        $payload = substr($packet, $header['headerLen']);

        if ($codec === 'h264' || $codec === 'hevc') {
            $this->handleVideoPacket($codec, $payload, $header['timestamp'], $header['marker']);
        } elseif ($codec === 'aac') {
            $this->handleAudio($payload, $header['timestamp']);
        }
        // 未映射的负载类型忽略（动态 PT 未配置时无从解包）
    }

    /**
     * 视频 RTP 包入口：按访问单元（AU）聚合，再按解码顺序推导 DTS 输出 FLV 帧。
     *
     * 一个 RTP 时间戳对应一个访问单元（可能由多个 NALU 组成，如 SPS+PPS+IDR 同属一帧）。
     * 必须先聚合到同一时间戳的最后一个包（marker=1 或时间戳变化）再产帧：
     * 逐包产帧会把一帧拆成多个同时间戳的 FLV 帧，播放端表现为重复时间戳/解码错误。
     *
     * @param string $codec h264 / hevc
     * @param string $payload RTP 载荷
     * @param int $rawTs RTP 时间戳（90kHz，32 位回绕）
     * @param int $marker marker 位
     */
    private function handleVideoPacket(string $codec, string $payload, int $rawTs, int $marker): void
    {
        if ($payload === '') {
            return;
        }
        // 时间戳变化即上一 AU 结束（有些源站不置 marker）
        if ($this->auRawTs !== null && $rawTs !== $this->auRawTs) {
            $this->flushAccessUnit();
        }
        if ($this->auRawTs === null) {
            $this->auRawTs = $rawTs;
            $this->auCodec = $codec;
        }
        $nalus = $codec === 'hevc'
            ? $this->parseHevcPayload($payload)
            : $this->parseAvcPayload($payload);
        foreach ($nalus as $nalu) {
            $this->auNalus[] = $nalu;
        }
        if ($marker === 1) {
            $this->flushAccessUnit();
        }
    }

    /**
     * 结束当前访问单元：先登记参数集（SPS/PPS/VPS），再把含图像数据的 AU 转入待定队列。
     *
     * 参数集与 IDR 常在同一访问单元（同一 RTP 时间戳）：marker 到达时先登记参数集，
     * 序列头随即下发，随后待定队列输出该 AU 时就能正常封装为关键帧。
     * 纯参数集 AU（无 VCL NALU）不产生帧，但仍需登记以便尽快下发序列头。
     *
     * @param bool $force 流结束/停止时强制输出剩余帧
     */
    private function flushAccessUnit(bool $force = false): void
    {
        if ($this->auRawTs !== null && $this->auNalus !== []) {
            if ($this->auCodec === 'hevc') {
                $this->registerHevcParameterSets($this->auNalus);
            } else {
                $this->registerAvcParameterSets($this->auNalus);
            }
            if ($this->auHasVcl($this->auCodec, $this->auNalus)) {
                $ts = $this->unwrapVideoTs($this->auRawTs);
                $this->videoPending[] = ['codec' => $this->auCodec, 'nalus' => $this->auNalus, 'ptsTicks' => $ts];
                if ($this->videoPendingSince === 0.0) {
                    $this->videoPendingSince = microtime(true);
                }
            }
        }
        $this->auRawTs = null;
        $this->auNalus = [];
        $this->auCodec = '';
        $this->pumpVideoPending($force);
    }

    /**
     * 判断 AU 内是否含图像数据（VCL）NALU。
     *
     * H.264：类型 1-5（非 IDR 片 / 数据分区 / IDR）；HEVC：类型 0-31。
     * 参数集（H.264 7/8、HEVC 32-34）与 SEI（6 / 39-40）不算。
     *
     * @param string $codec h264 / hevc
     * @param list<string> $nalus AU 内的 NALU 列表
     * @return bool
     */
    private function auHasVcl(string $codec, array $nalus): bool
    {
        foreach ($nalus as $nalu) {
            $type = $codec === 'hevc'
                ? ((ord($nalu[0]) >> 1) & 0x3f)
                : (ord($nalu[0]) & 0x1f);
            if ($codec === 'hevc' ? $type <= 31 : ($type >= 1 && $type <= 5)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 32 位 RTP 时间戳回绕展开（90kHz）。
     *
     * 摄像头长时间运行后时间戳会从 0xFFFFFFFF 回绕到 0，直接做差会得到巨大负值；
     * 按有符号 32 位差累加，得到单调递增的展开值。
     *
     * @param int $rawTs 原始 RTP 时间戳
     * @return int 展开后的时间戳
     */
    private function unwrapVideoTs(int $rawTs): int
    {
        if ($this->videoLastRawTs === null) {
            $this->videoUnwrappedTs = $rawTs;
        } else {
            $delta = ($rawTs - $this->videoLastRawTs) & 0xFFFFFFFF;
            if ($delta >= 0x80000000) {
                $delta -= 0x100000000;
            }
            $this->videoUnwrappedTs += $delta;
        }
        $this->videoLastRawTs = $rawTs;
        return $this->videoUnwrappedTs;
    }

    /**
     * 从待定 AU 队列推导 DTS 并输出帧。
     *
     * RTP 时间戳是 PTS；带 B 帧的流（如 H.265 Main）按解码顺序到达时 PTS 会回跳，
     * 直接当 FLV 时间戳会让解码器按 PTS 解码而报错（Could not find ref with POC /
     * Too many refs in a short term RPS）。时间线分三种状态：
     *
     *  - MONOTONIC：尚未见到 PTS 回跳，DTS = PTS，CTS = 0，帧到达即输出；
     *  - REORDERED_PENDING：刚发现回跳，先攒一个观察窗口（VIDEO_LOOKAHEAD 个访问单元
     *    或等待超时）以估算帧间隔与解码延迟，攒够前不输出；
     *  - GRID：DTS 取「输出序号 × 帧间隔」网格（解码顺序下严格递增），
     *    PTS 取展开后的 RTP 时间戳（相对首帧）+ 前置量，CTS = PTS - DTS 写入 FLV。
     *
     * 时间基准锚定到首个含图像数据的访问单元的 PTS（音视频各自从 0 开始），
     * 避免 RTP 时间戳的随机大基数直接进入 FLV 时间戳。
     *
     * 网格模式的 PTS 比 DTS 多一个前置量 videoGridShift（即解码延迟）：FLV 的 CTS 是
     * 无符号 24 位，必须保证 PTS ≥ DTS。窗口内 CTS = (PTS - 基准) - DTS，取最小值的
     * 相反数作为前置量，结果与源 FLV 的 DTS/PTS 关系一致（I 帧 PTS 晚于 DTS，
     * 最靠后的 B 帧 CTS=0）。
     *
     * @param bool $force 流结束/停止时强制输出剩余帧
     */
    private function pumpVideoPending(bool $force = false): void
    {
        while ($this->videoPending !== []) {
            if ($this->videoMode === self::VIDEO_MODE_REORDERED_PENDING) {
                $enough = count($this->videoPending) >= self::VIDEO_LOOKAHEAD
                    || (microtime(true) - $this->videoPendingSince) >= self::VIDEO_LOOKAHEAD_WAIT;
                if (!$force && !$enough) {
                    return;
                }
                $this->videoDurTicks = $this->estimateVideoDurTicks();
                // DTS 接续上一已输出帧继续递增
                $this->videoGridOffset = $this->videoLastDtsTicks + $this->videoDurTicks
                    - $this->videoFrameIndex * $this->videoDurTicks;
                $this->videoGridShift = $this->computeGridShift($this->videoFrameIndex);
                $this->videoMode = self::VIDEO_MODE_GRID;
            }
            $item = $this->videoPending[0];
            if ($this->videoMode === self::VIDEO_MODE_MONOTONIC) {
                if ($this->videoFrameIndex === 0) {
                    $this->videoDtsBase = $item['ptsTicks'];
                } elseif ($item['ptsTicks'] < $this->videoLastPtsTicks) {
                    // 首次发现 PTS 回跳：切到重排时间线，等观察窗口攒够再输出
                    $this->videoMode = self::VIDEO_MODE_REORDERED_PENDING;
                    continue;
                }
                array_shift($this->videoPending);
                if ($this->videoPending === []) {
                    $this->videoPendingSince = 0.0;
                }
                $relPts = $item['ptsTicks'] - $this->videoDtsBase;
                $this->videoFrameIndex++;
                $this->videoLastDtsTicks = $relPts;
                $this->videoLastPtsTicks = $item['ptsTicks'];
                $this->emitVideoAccessUnit($item['codec'], $item['nalus'], intdiv($relPts, 90), intdiv($relPts, 90));
                continue;
            }
            // GRID 模式
            array_shift($this->videoPending);
            if ($this->videoPending === []) {
                $this->videoPendingSince = 0.0;
            }
            $relPts = $item['ptsTicks'] - $this->videoDtsBase;
            $dtsTicks = $this->videoGridOffset + $this->videoFrameIndex * $this->videoDurTicks;
            $ptsTicks = $relPts + $this->videoGridShift;
            if ($ptsTicks < $dtsTicks) {
                // 时间戳漂移导致 PTS 落到 DTS 之前：追加前置量，保持 CTS ≥ 0
                $this->videoGridShift += $dtsTicks - $ptsTicks;
                $ptsTicks = $dtsTicks;
            }
            $this->videoFrameIndex++;
            $this->videoLastDtsTicks = $dtsTicks;
            $this->videoLastPtsTicks = $item['ptsTicks'];
            $this->emitVideoAccessUnit(
                $item['codec'],
                $item['nalus'],
                intdiv($ptsTicks, 90),
                intdiv($dtsTicks, 90)
            );
        }
    }

    /**
     * 强制输出所有待定视频访问单元（停止/断流时调用，避免残留帧丢失）。
     */
    public function flush(): void
    {
        $this->pumpVideoPending(true);
    }

    /**
     * 周期性驱动（由源实例的 tick 调用）：观察窗口等待超时后立即输出待定帧。
     *
     * 低帧率/断流时没有新的 RTP 包到达，pumpVideoPending 不会被再次触发；
     * 由定时 tick 推进，避免已攒够观察时间的帧滞留在待定队列里。
     */
    public function tick(): void
    {
        if ($this->videoMode === self::VIDEO_MODE_REORDERED_PENDING && $this->videoPending !== []) {
            $this->pumpVideoPending(false);
        }
    }

    /**
     * 计算网格模式下 PTS 相对 DTS 的前置量（ticks），保证窗口内所有 CTS ≥ 0。
     *
     * 从第 $startIndex 帧起，第 j 个待定访问单元的 CTS = (PTS_j - 基准) - DTS_j。
     * 取这些 CTS 最小值的相反数作为前置量（最小值为正时前置量为 0）。
     *
     * @param int $startIndex 待定队列首帧对应的输出序号
     * @return int 前置量（ticks，≥ 0）
     */
    private function computeGridShift(int $startIndex): int
    {
        $min = 0;
        foreach ($this->videoPending as $j => $item) {
            $dts = $this->videoGridOffset + ($startIndex + $j) * $this->videoDurTicks;
            $cts = ($item['ptsTicks'] - $this->videoDtsBase) - $dts;
            if ($cts < $min) {
                $min = $cts;
            }
        }
        return -$min;
    }

    /**
     * 估算视频帧间隔（90kHz ticks）。
     *
     * 带重排的流里，解码顺序的相邻 PTS 差是帧间隔的整数倍；把待定队列的 PTS 升序排序后，
     * 最小的正差值就是帧间隔。样本不足（全是同值）时按标称帧率兜底。
     *
     * @return int 帧间隔（90kHz ticks）
     */
    private function estimateVideoDurTicks(): int
    {
        $pts = array_column($this->videoPending, 'ptsTicks');
        sort($pts, SORT_NUMERIC);
        $min = 0;
        for ($i = 1; $i < count($pts); $i++) {
            $d = $pts[$i] - $pts[$i - 1];
            if ($d > 0 && ($min === 0 || $d < $min)) {
                $min = $d;
            }
        }
        return $min > 0 ? $min : intdiv(90000, self::VIDEO_NOMINAL_FPS);
    }

    /**
     * 把完整 AU 的 NALU 列表封装为 FLV 帧并回调。
     *
     * @param string $codec h264 / hevc
     * @param list<string> $nalus AU 内的 NALU 列表
     * @param int $ptsMs 显示时间戳（毫秒）
     * @param int $dtsMs 解码时间戳（毫秒）
     */
    private function emitVideoAccessUnit(string $codec, array $nalus, int $ptsMs, int $dtsMs): void
    {
        if ($codec === 'hevc') {
            $this->registerHevcParameterSets($nalus);
            if (!$this->hasHevcSequence) {
                return;
            }
            $frame = CodecConverter::buildHevcNaluFrame($nalus, $ptsMs, $dtsMs);
        } else {
            $this->registerAvcParameterSets($nalus);
            if ($this->sps === null && !$this->hasSequence) {
                return;
            }
            $frame = CodecConverter::buildAvcNaluFrame($nalus, $ptsMs, $dtsMs);
        }
        if ($frame === null) {
            return;
        }
        $this->emitFrame($frame, $ptsMs, $dtsMs);
    }

    /**
     * 登记 H.264 SPS/PPS（NALU 完整时）。
     *
     * @param list<string> $nalus NALU 列表
     */
    private function registerAvcParameterSets(array $nalus): void
    {
        foreach ($nalus as $nalu) {
            $nType = ord($nalu[0]) & 0x1f;
            if ($nType === 7 && $this->sps === null) {
                $this->sps = $nalu;
                if (!$this->hasSequence) {
                    $this->emitAvcSequence();
                }
            } elseif ($nType === 8 && $this->pps === null) {
                $this->pps = $nalu;
                if (!$this->hasSequence) {
                    $this->emitAvcSequence();
                }
            }
        }
    }

    /**
     * 登记 HEVC VPS/SPS/PPS（NALU 完整时）。
     *
     * @param list<string> $nalus NALU 列表
     */
    private function registerHevcParameterSets(array $nalus): void
    {
        foreach ($nalus as $nalu) {
            $nType = (ord($nalu[0]) >> 1) & 0x3f;
            if ($nType === 32 && $this->vps === null) {
                $this->vps = $nalu;
            } elseif ($nType === 33 && $this->hevcSps === null) {
                $this->hevcSps = $nalu;
            } elseif ($nType === 34 && $this->hevcPps === null) {
                $this->hevcPps = $nalu;
            }
        }
        if ($this->vps !== null && $this->hevcSps !== null && $this->hevcPps !== null && !$this->hasHevcSequence) {
            $this->hasHevcSequence = true;
            $this->emitSequence(CodecConverter::buildHevcSequenceFrame(
                CodecConverter::buildHvcC($this->vps, $this->hevcSps, $this->hevcPps)
            ));
        }
    }

    /**
     * 解析 H.264 RTP 载荷为 NALU 列表（单 NALU / STAP-A / FU-A）。
     *
     * @param string $payload RTP 载荷
     * @return list<string> NALU 列表
     */
    private function parseAvcPayload(string $payload): array
    {
        $first = ord($payload[0]);
        $type = $first & 0x1f;
        if ($type >= 1 && $type <= 23) {
            return [$payload];
        }
        if ($type === 24) {
            return $this->parseStapA($payload);
        }
        if ($type === 28) {
            return $this->feedFuA($payload);
        }
        return [];
    }

    /**
     * 解析 HEVC RTP 载荷为 NALU 列表（单 NALU / STAP-A / FU-A）。
     *
     * @param string $payload RTP 载荷
     * @return list<string> NALU 列表
     */
    private function parseHevcPayload(string $payload): array
    {
        $first = ord($payload[0]);
        $type = ($first >> 1) & 0x3f;
        if ($type >= 0 && $type <= 40) {
            return [$payload];
        }
        if ($type === 48) {
            return $this->parseStapA($payload);
        }
        if ($type === 49) {
            return $this->feedFuAHevc($payload);
        }
        return [];
    }

    /**
     * 解析 RTP 固定头（含扩展头与 CSRC）。
     *
     * @return array{payloadType:int, timestamp:int, seq:int, marker:int, headerLen:int}|null
     */
    private function parseHeader(string $packet): ?array
    {
        if (strlen($packet) < 12) {
            return null;
        }
        $b0 = ord($packet[0]);
        $version = ($b0 >> 6) & 0x03;
        if ($version !== 2) {
            return null;
        }
        // 第 1 字节：marker(bit7) + 负载类型(bit6-0)
        $b1 = ord($packet[1]);
        $payloadType = $b1 & 0x7f;
        $marker = ($b1 >> 7) & 0x01;
        $seq = (ord($packet[2]) << 8) | ord($packet[3]);
        $timestamp = (
            (ord($packet[4]) << 24) | (ord($packet[5]) << 16)
            | (ord($packet[6]) << 8) | ord($packet[7])
        );
        $cc = $b0 & 0x0f;      // CSRC 计数（第 0 字节低 4 位）
        $x = ($b0 >> 4) & 0x01; // 扩展位（第 0 字节 bit4）
        $headerLen = 12 + $cc * 4;
        if ($x === 1) {
            if (strlen($packet) < $headerLen + 4) {
                return null;
            }
            $extLen = (ord($packet[$headerLen + 2]) << 8) | ord($packet[$headerLen + 3]);
            $headerLen += 4 + $extLen * 4;
        }
        if (strlen($packet) < $headerLen) {
            return null;
        }
        return [
            'payloadType' => $payloadType,
            'timestamp' => $timestamp,
            'seq' => $seq,
            'marker' => $marker,
            'headerLen' => $headerLen,
        ];
    }

    /**
     * 丢包检测：序号不连续时清空 FU-A 缓冲。
     *
     * 音频与视频的 RTP 序号各自独立递增，必须按负载类型分别跟踪：
     * 共用一个 lastSeq 会让音频包打断视频序号连续性，误判丢包并清空
     * 正在重组的 FU-A 缓冲，产出缺起始码的残帧（播放器报 No start code）。
     *
     * @param int $seq 当前 RTP 序号
     * @param int $pt 负载类型
     */
    public function checkSequenceGap(int $seq, int $pt = 0): void
    {
        $last = $this->lastSeqByPt[$pt] ?? -1;
        if ($last >= 0 && $seq !== ($last + 1) % 65536) {
            $this->fu = null;
        }
        $this->lastSeqByPt[$pt] = $seq;
    }


    /** @var array<int, int> 各负载类型独立的最后 RTP 序号 */
    private array $lastSeqByPt = [];

    /**
     * STAP-A 拆分：跳过 1 字节聚合头后按 16 位长度前缀取 NALU。
     *
     * @param string $payload STAP-A 载荷
     * @return list<string> NALU 列表
     */
    private function parseStapA(string $payload): array
    {
        $out = [];
        $i = 1; // 跳过 STAP-A NALU 头
        $len = strlen($payload);
        while ($i + 2 <= $len) {
            $size = (ord($payload[$i]) << 8) | ord($payload[$i + 1]);
            $i += 2;
            if ($size === 0 || $i + $size > $len) {
                break;
            }
            $out[] = substr($payload, $i, $size);
            $i += $size;
        }
        return $out;
    }

    /**
     * FU-A 分片重组。
     *
     * 载荷布局：FU Indicator（含 NALU 类型高 6 位中的 type 与 NRI）+ FU Header（S/E/R/type）+ 分片数据。
     * S=1 开新 NALU，E=1 结束；中间包追加。
     * 丢包时 checkSequenceGap 已清空缓冲；无首分片的孤儿分片直接丢弃。
     *
     * @param string $payload FU-A 载荷
     * @return list<string> 完整重组时返回单元素列表；未结束返回空列表
     */
    /**
     * FU-A 分片重组（H.264，RFC 6184）。
     *
     * 载荷布局：FU Indicator(1B) + FU Header(1B) + 分片数据。
     * FU Indicator：F(1) + NRI(2) + type(5)=28；FU Header：S(1) + E(1) + type(5)。
     * S=1 开新 NALU，E=1 结束；中间包追加。
     * 丢包时 checkSequenceGap 已清空缓冲；无首分片的孤儿分片直接丢弃。
     *
     * @param string $payload FU-A 载荷
     * @return list<string> 完整重组时返回单元素列表；未结束返回空列表
     */
    private function feedFuA(string $payload): array
    {
        if (strlen($payload) < 2) {
            return [];
        }
        $fuHeader = ord($payload[1]);
        $start = ($fuHeader >> 7) & 0x01;
        $end = ($fuHeader >> 6) & 0x01;
        $naluType = $fuHeader & 0x1f;
        $data = substr($payload, 2);

        if ($start === 1) {
            // 首分片：重建 NALU 头（NRI 取自 FU Indicator，类型取 FU Header）
            $indicator = ord($payload[0]);
            $nri = ($indicator >> 5) & 0x03;
            $this->fu = [
                'type' => $naluType,
                'data' => chr(($nri << 5) | $naluType) . $data,
            ];
        } elseif ($this->fu !== null) {
            if (strlen($this->fu['data']) + strlen($data) > self::MAX_FU_SIZE) {
                logger()->warning('[rtsp] H.264 FU-A NALU exceeds {max} bytes, dropped', ['max' => self::MAX_FU_SIZE]);
                $this->fu = null;
                return [];
            }
            $this->fu['data'] .= $data;
        } else {
            // 无首分片的孤儿分片：丢弃
            return [];
        }

        if ($end === 1) {
            $nalu = $this->fu['data'];
            $this->fu = null;
            return [$nalu];
        }
        return [];
    }

    /**
     * FU-A 分片重组（H.265，RFC 7798）。
     *
     * 载荷布局：FU Indicator(2B) + FU Header(1B) + 分片数据。
     *   FU Indicator：F(1) + type(6)=FU-A(49) + layer_id(6) + temporal_id_plus1(3)
     *     byte0 = F<<7 | 49<<1 | layer_id>>5；byte1 = (layer_id&0x1f)<<3 | temporal_id_plus1
     *   FU Header：S(1) + E(1) + type(6)，type 是分片的实际 NALU 类型
     * 重组后 NALU 头的 type 取自 FU Header，layer/temporal 取自 FU Indicator。
     *
     * @param string $payload FU-A 载荷
     * @return list<string> 完整重组时返回单元素列表；未结束返回空列表
     */
    private function feedFuAHevc(string $payload): array
    {
        if (strlen($payload) < 3) {
            return [];
        }
        $fuHeader = ord($payload[2]);
        $start = ($fuHeader >> 7) & 0x01;
        $end = ($fuHeader >> 6) & 0x01;
        $naluType = $fuHeader & 0x3f;
        $data = substr($payload, 3);

        if ($start === 1) {
            $indicator0 = ord($payload[0]);
            $indicator1 = ord($payload[1]);
            // FU Indicator 首字节：F(1) + type(6) + layer_id 高位(1)，只有 bit0 属于 layer_id；
            // 若误用 & 0x03 会把 type 最低位当成 layer_id 高位，重组后 NALU 头 type 被置位
            // （如 IDR_W_RADL 20 变成 CRA_NUT 21），解码器报 Too many refs in a short term RPS。
            $layerId = (($indicator0 & 0x01) << 5) | ($indicator1 >> 3);
            $temporalId = $indicator1 & 0x07;
            $this->fu = [
                'type' => $naluType,
                'data' => chr(($naluType << 1) | ($layerId >> 5)) . chr((($layerId & 0x1f) << 3) | $temporalId) . $data,
            ];
        } elseif ($this->fu !== null) {
            if (strlen($this->fu['data']) + strlen($data) > self::MAX_FU_SIZE) {
                logger()->warning('[rtsp] H.265 FU-A NALU exceeds {max} bytes, dropped', ['max' => self::MAX_FU_SIZE]);
                $this->fu = null;
                return [];
            }
            $this->fu['data'] .= $data;
        } else {
            return [];
        }

        if ($end === 1) {
            $nalu = $this->fu['data'];
            $this->fu = null;
            return [$nalu];
        }
        return [];
    }

    /**
     * AAC 载荷处理（RFC 3640 AAC-hbr）。
     *
     * 载荷布局：2 字节 AU-headers-length（位，单位 bit）+ AU 头区 + AU 数据区。
     * AU 头是紧凑位域：每个 AU 的字段为 AU-size（sizelength 位）+ AU-Index（首个）或
     * AU-Index-Delta（后续），字段宽度由 SDP fmtp 的 sizelength/indexlength/indexdeltalength 决定，
     * 缺省 13/3/3。AU 数据区按头里声明的 size 依次切分，每段即一个 raw AAC 帧。
     *
     * 一个 RTP 包可携带多个 AU（MediaMTX 常见 7 个）；时间戳以包的 RTP 时间戳为基准，
     * 包内第 k 个 AU 的显示时间为 基准 + k × 1024 采样。部分源站包尾的 AU 数少于
     * 时间戳步进（如 6 个 AU 却前进 7 帧），因此下一个包的时间戳仍按 RTP 头重新取基准。
     *
     * @param string $payload RTP 载荷
     * @param int $rawTs RTP 时间戳（采样数单位，32 位回绕）
     */
    private function handleAudio(string $payload, int $rawTs): void
    {
        if (strlen($payload) < 2) {
            return;
        }
        $headerBits = (ord($payload[0]) << 8) | ord($payload[1]);
        $headerBytes = intdiv($headerBits + 7, 8);
        if ($headerBits === 0 || strlen($payload) < 2 + $headerBytes) {
            return;
        }
        $headerData = substr($payload, 2, $headerBytes);
        $data = substr($payload, 2 + $headerBytes);
        if ($data === '') {
            return;
        }

        $sizes = $this->parseAacAuSizes($headerData, $headerBits);
        if ($sizes === []) {
            return;
        }
        $frames = [];
        $offset = 0;
        $dataLen = strlen($data);
        foreach ($sizes as $size) {
            if ($size <= 0 || $offset + $size > $dataLen) {
                break;
            }
            $frames[] = substr($data, $offset, $size);
            $offset += $size;
        }
        if ($frames === []) {
            return;
        }

        $ts = $this->unwrapAudioTs($rawTs);
        if (!$this->audioAnchored) {
            $this->audioAnchored = true;
            $this->audioBaseTs = $ts;
        }
        $framePts = intdiv(($ts - $this->audioBaseTs) * 1000, $this->aacSampleRate);
        $frameStepMs = (int)max(1, round(1024 * 1000 / $this->aacSampleRate));
        foreach ($frames as $raw) {
            if (!$this->aacConfigSent && $this->aacSequenceFrame !== null) {
                $this->emitSequence($this->aacSequenceFrame);
                $this->aacConfigSent = true;
            }
            $this->emitFrame(CodecConverter::buildAacRawFrame($raw, $framePts), $framePts, $framePts);
            $framePts += $frameStepMs;
        }
    }

    /**
     * 解析 AAC-hbr 的 AU 头区，返回各 AU 的字节长度。
     *
     * AU 头区是一串紧邻的位域：第 i 个 AU 头 = AU-size(sizelength 位) +
     * (i == 0 ? AU-Index(indexlength 位) : AU-Index-Delta(indexdeltalength 位))。
     * 字段宽度来自 SDP fmtp；未声明时按 13/3/3 解析。
     *
     * @param string $headerData AU 头区字节
     * @param int $headerBits AU 头区总位数（来自 AU-headers-length）
     * @return list<int> 各 AU 的字节长度（按出现顺序）
     */
    private function parseAacAuSizes(string $headerData, int $headerBits): array
    {
        $sizes = [];
        $sizeLen = $this->aacAuHeader['sizeLength'];
        $firstLen = $sizeLen + $this->aacAuHeader['indexLength'];
        $restLen = $sizeLen + $this->aacAuHeader['indexDeltaLength'];
        $totalBits = min($headerBits, strlen($headerData) * 8);
        $bitPos = 0;
        $index = 0;
        while ($bitPos + $sizeLen <= $totalBits) {
            $size = $this->readBits($headerData, $bitPos, $sizeLen);
            $sizes[] = $size;
            $bitPos += $index === 0 ? $firstLen : $restLen;
            $index++;
        }
        return $sizes;
    }

    /**
     * 从字节串按位读取无符号整数（大端位序，MSB 在前）。
     *
     * @param string $data 字节串
     * @param int $bitPos 起始位偏移（0 = 首字节最高位）
     * @param int $bitLen 读取位数（1..32）
     * @return int 读取到的值
     */
    private function readBits(string $data, int $bitPos, int $bitLen): int
    {
        $value = 0;
        for ($i = 0; $i < $bitLen; $i++) {
            $pos = $bitPos + $i;
            $byte = ord($data[$pos >> 3]);
            $bit = ($byte >> (7 - ($pos & 7))) & 1;
            $value = ($value << 1) | $bit;
        }
        return $value;
    }

    /**
     * 32 位音频 RTP 时间戳回绕展开（采样数单位）。
     *
     * @param int $rawTs 原始 RTP 时间戳
     * @return int 展开后的累计时间戳
     */
    private function unwrapAudioTs(int $rawTs): int
    {
        if ($this->audioLastRawTs === null) {
            $this->audioUnwrappedTs = $rawTs;
        } else {
            $delta = ($rawTs - $this->audioLastRawTs) & 0xFFFFFFFF;
            if ($delta >= 0x80000000) {
                $delta -= 0x100000000;
            }
            $this->audioUnwrappedTs += $delta;
        }
        $this->audioLastRawTs = $rawTs;
        return $this->audioUnwrappedTs;
    }

    private function emitAvcSequence(): void
    {
        if ($this->sps === null || $this->pps === null) {
            return;
        }
        $this->hasSequence = true;
        $this->emitSequence(CodecConverter::buildAvcSequenceFrame($this->sps, $this->pps));
    }

    private function emitHevcSequence(): void
    {
        if ($this->vps === null || $this->hevcSps === null || $this->hevcPps === null) {
            return;
        }
        $this->hasHevcSequence = true;
        $this->emitSequence(CodecConverter::buildHevcSequenceFrame(
            CodecConverter::buildHvcC($this->vps, $this->hevcSps, $this->hevcPps)
        ));
    }

    private function emitFrame(MediaFrame $frame, int $pts, int $dts): void
    {
        if ($this->frameHandler !== null) {
            ($this->frameHandler)($frame, $pts, $dts);
        } elseif ($this->publisher !== null) {
            $this->publisher->feedFrame($frame);
        }
    }

    private function emitSequence(MediaFrame $frame): void
    {
        if ($this->sequenceHandler !== null) {
            ($this->sequenceHandler)($frame);
        } elseif ($this->publisher !== null) {
            $this->publisher->feedFrame($frame);
        }
    }
}
