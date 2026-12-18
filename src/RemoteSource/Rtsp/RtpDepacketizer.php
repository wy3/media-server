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

    /** FU-A 重组缓冲上限（单个 NALU 最大字节数），超限视为异常流 */
    private const MAX_FU_SIZE = 65536;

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
        // RTP 时间戳单位 90kHz，转毫秒（与 HLS 的 PTS 口径一致）
        $pts = intdiv($header['timestamp'], 90);

        if ($codec === 'h264') {
            $this->handleVideo($payload, $pts, $pts);
        } elseif ($codec === 'hevc') {
            $this->handleHevcVideo($payload, $pts, $pts);
        } elseif ($codec === 'aac') {
            $this->handleAudio($payload, $pts);
        }
        // 未映射的负载类型忽略（动态 PT 未配置时无从解包）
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
     * H.264 载荷处理：拆分为 NALU 列表后封装为 FLV 帧。
     *
     * SPS/PPS 只在 NALU 完整时登记（单 NALU / STAP-A / FU-A 重组完成），
     * 分片未收完不认，避免用半个 SPS 构造序列头。
     *
     * @param string $payload RTP 载荷
     * @param int $pts 毫秒时间戳
     * @param int $dts 毫秒时间戳
     */
    private function handleVideo(string $payload, int $pts, int $dts): void
    {
        if ($payload === '') {
            return;
        }
        $first = ord($payload[0]);
        $type = $first & 0x1f;

        $nalus = [];
        if ($type >= 1 && $type <= 23) {
            // 单个 NALU：整包即一个 NALU
            $nalus[] = $payload;
        } elseif ($type === 24) {
            // STAP-A：16 位长度前缀的 NALU 序列
            $nalus = $this->parseStapA($payload);
        } elseif ($type === 28) {
            // FU-A：分片，跨包重组
            $nalus = $this->feedFuA($payload);
        } else {
            // 类型 0（padding）及其它保留类型：忽略
            return;
        }
        if ($nalus === []) {
            return;
        }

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
        if ($this->sps === null && !$this->hasSequence) {
            return;
        }
        $frame = CodecConverter::buildAvcNaluFrame($nalus, $pts, $dts);
        if ($frame === null) {
            return;
        }
        $this->emitFrame($frame, $pts, $dts);
    }

    /**
     * HEVC 载荷处理（RFC 7798）：拆分为 NALU 列表后封装为 FLV 帧。
     *
     * 三种形态与 H.264 同构：单 NALU / STAP-A / FU-A。
     * NALU 类型在 2 字节头的高 6 位（(b0 >> 1) & 0x3F），与 H.264 的单字节低 5 位不同。
     *
     * @param string $payload RTP 载荷
     * @param int $pts 毫秒时间戳
     * @param int $dts 毫秒时间戳
     */
    private function handleHevcVideo(string $payload, int $pts, int $dts): void
    {
        if ($payload === '') {
            return;
        }
        $first = ord($payload[0]);
        $type = ($first >> 1) & 0x3f;

        $nalus = [];
        if ($type >= 0 && $type <= 40) {
            // 单个 NALU：整包即一个 NALU
            $nalus[] = $payload;
        } elseif ($type === 48) {
            // STAP-A：16 位长度前缀的 NALU 序列
            $nalus = $this->parseStapA($payload);
        } elseif ($type === 49) {
            // FU-A：分片，跨包重组（HEVC 2 字节头）
            $nalus = $this->feedFuAHevc($payload);
        } else {
            // 类型 50-63（padding/reserved/end of sequence）：忽略
            return;
        }
        if ($nalus === []) {
            return;
        }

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
        if (!$this->hasHevcSequence
            && $this->hevcSps === null && $this->hevcPps === null && $this->vps === null) {
            return;
        }
        $frame = CodecConverter::buildHevcNaluFrame($nalus, $pts, $dts);
        if ($frame === null) {
            return;
        }
        $this->emitFrame($frame, $pts, $dts);
    }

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
            $layerId = (($indicator0 & 0x03) << 5) | ($indicator1 >> 3);
            $temporalId = $indicator1 & 0x07;
            $this->fu = [
                'type' => $naluType,
                'data' => chr(($naluType << 1) | ($layerId >> 5)) . chr((($layerId & 0x1f) << 3) | $temporalId) . $data,
            ];
        } elseif ($this->fu !== null) {
            if (strlen($this->fu['data']) + strlen($data) > self::MAX_FU_SIZE) {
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
     * AAC 载荷处理（RFC 3640）。
     *
     * 载荷：2 字节 AU-headers-length（单位 16 位字）+ AU 头区 + AU 数据区。
     * AU 数据区按 16 位长度前缀切分；剥离后为 raw AAC 帧。
     *
     * @param string $payload RTP 载荷
     * @param int $pts 毫秒时间戳
     */
    private function handleAudio(string $payload, int $pts): void
    {
        if (strlen($payload) < 2) {
            return;
        }
        $auHeadersWords = (ord($payload[0]) << 8) | ord($payload[1]);
        $headerBytes = $auHeadersWords * 2;
        if (strlen($payload) < 2 + $headerBytes) {
            return;
        }
        $data = substr($payload, 2 + $headerBytes);
        if ($data === '') {
            return;
        }

        $frames = [];
        $i = 0;
        $len = strlen($data);
        while ($i + 2 <= $len) {
            $size = (ord($data[$i]) << 8) | ord($data[$i + 1]);
            $i += 2;
            if ($size === 0 || $i + $size > $len) {
                break;
            }
            $frames[] = substr($data, $i, $size);
            $i += $size;
        }
        if ($frames === []) {
            return;
        }

        $framePts = $pts;
        foreach ($frames as $raw) {
            if (!$this->aacConfigSent && $this->aacSequenceFrame !== null) {
                $this->emitSequence($this->aacSequenceFrame);
                $this->aacConfigSent = true;
            }
            $this->emitFrame(CodecConverter::buildAacRawFrame($raw, $framePts), $framePts, $framePts);
            $framePts += (int)max(1, round(1024 * 1000 / $this->aacSampleRate));
        }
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
