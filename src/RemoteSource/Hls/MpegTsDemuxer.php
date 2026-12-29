<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Hls;

use MediaServer\RemoteSource\Common\CodecConverter;
use MediaServer\Utils\BinaryInputStream;

/**
 * MPEG-TS 解复用器：首版支持 H.264 + AAC PES 转 MediaFrame。
 */
final class MpegTsDemuxer
{
    private const SYNC = 0x47;

    private string $buffer = '';
    /** @var array<int, string> */
    private array $pes = [];
    private int $videoPid = 0;
    private int $audioPid = 0;
    private int $pmtPid = 0;
    private ?array $sps = null;
    private ?array $pps = null;
    private string $audioConfig = '';
    private int $videoSeq = 0;
    private bool $hasSequence = false;

    /** @var string|null HEVC VPS NALU */
    private ?string $vps = null;

    /** @var string|null HEVC SPS NALU */
    private ?string $hevcSps = null;

    /** @var string|null HEVC PPS NALU */
    private ?string $hevcPps = null;

    /** @var bool 是否已下发过 HEVC 序列头 */
    private bool $hasHevcSequence = false;

    /** @var int HEVC 视频 PID */
    private int $hevcPid = 0;

    /** @var string|null HEVC 序列头 hvcC（来自 PMT descriptor 或 NALU 组装） */
    private ?string $hevcSeq = null;

    /** @var callable(MediaFrame, int): void|null 首版 HLS pacing 用；null 时直接喂 publisher */
    private $frameHandler = null;
    /** @var callable(MediaFrame): void|null 序列头帧（SPS/PPS/AAC config）单独回调，由调用方去重后立即发送 */
    private $sequenceHandler = null;

    public function __construct(private readonly \MediaServer\RemoteSource\Common\RemoteRelayPublisher $publisher)
    {
    }

    /**
     * @param callable(MediaFrame, int, int): void|null $handler (frame, pts, dts)
     */
    public function setFrameHandler(?callable $handler): void
    {
        $this->frameHandler = $handler;
    }

    /**
     * @param callable(MediaFrame): void|null $handler 序列头回调
     */
    public function setSequenceHandler(?callable $handler): void
    {
        $this->sequenceHandler = $handler;
    }

    private function emitSequence(\MediaServer\MediaReader\MediaFrame $frame): void
    {
        if ($this->sequenceHandler !== null) {
            ($this->sequenceHandler)($frame);
        } else {
            $this->publisher->feedFrame($frame);
        }
    }

    private function emitFrame(\MediaServer\MediaReader\MediaFrame $frame, int $pts, int $dts): void
    {
        if ($this->frameHandler !== null) {
            ($this->frameHandler)($frame, $pts, $dts);
        } else {
            $this->publisher->feedFrame($frame);
        }
    }

    public function feed(string $data): void
    {
        $this->buffer .= $data;
        while (strlen($this->buffer) >= 188) {
            $sync = ord($this->buffer[0]);
            if ($sync !== self::SYNC) {
                $pos = strpos($this->buffer, chr(self::SYNC));
                if ($pos === false) {
                    $this->buffer = '';
                    return;
                }
                $this->buffer = substr($this->buffer, $pos);
                continue;
            }
            if (strlen($this->buffer) < 188) {
                return;
            }
            $packet = substr($this->buffer, 0, 188);
            $this->buffer = substr($this->buffer, 188);
            $this->handleTsPacket($packet);
        }
    }

    /**
     * 分片结束时 flush 残留 PES：TS 的 PES 只在遇到下一个 payloadStart 时 emit，
     * 分片最后一帧没有下一个 payloadStart，不 flush 会每片丢最后一帧。
     */
    public function finish(): void
    {
        foreach ($this->pes as $pid => $pes) {
            if ($pes !== '') {
                $this->handlePes($pid, $pes);
            }
        }
        $this->pes = [];
        $this->buffer = '';
    }

    private function handleTsPacket(string $packet): void
    {
        $pid = ((ord($packet[1]) & 0x1f) << 8) | ord($packet[2]);
        $payloadStart = (ord($packet[1]) & 0x40) !== 0;
        $adaptation = (ord($packet[3]) >> 4) & 0x03;
        $offset = 4;
        if ($adaptation === 2) {
            $offset += 1 + ord($packet[4]);
        } elseif ($adaptation === 3) {
            $offset += 1 + ord($packet[4]);
        }
        if ($offset >= 188) {
            return;
        }
        $payload = substr($packet, $offset);
        if ($pid === 0) {
            $this->parsePat($payload);
            return;
        }
        if ($this->videoPid === 0 && $this->audioPid === 0 && $this->hevcPid === 0) {
            if ($pid === $this->pmtPid) {
                $this->parsePmt($payload);
            }
            return;
        }
        if ($pid !== $this->videoPid && $pid !== $this->hevcPid && $pid !== $this->audioPid) {
            return;
        }
        if ($payloadStart) {
            if (isset($this->pes[$pid])) {
                $this->handlePes($pid, $this->pes[$pid]);
            }
            $this->pes[$pid] = $payload;
        } elseif (isset($this->pes[$pid])) {
            $this->pes[$pid] .= $payload;
        }
    }

    private function parsePat(string $payload): void
    {
        if ($payload === '') {
            return;
        }
        $pointer = ord($payload[0]);
        $offset = 1 + $pointer;
        $tableId = ord($payload[$offset] ?? 0);
        if ($tableId !== 0x00) {
            return;
        }
        $offset += 8;
        while ($offset + 4 <= strlen($payload)) {
            $program = (ord($payload[$offset]) << 8) | ord($payload[$offset + 1]);
            $pid = ((ord($payload[$offset + 2]) & 0x1f) << 8) | ord($payload[$offset + 3]);
            if ($program > 0) {
                $this->pmtPid = $pid;
                break;
            }
            $offset += 4;
        }
    }

    private function parsePmt(string $payload): void
    {
        if (strlen($payload) < 13) {
            return;
        }
        $pointer = ord($payload[0]);
        $offset = 1 + $pointer;
        $tableId = ord($payload[$offset] ?? 0);
        if ($tableId !== 0x02 || $offset + 12 > strlen($payload)) {
            return;
        }
        // PMT 固定头之后还有 program_info_length 描述区，必须先跳过才是 ES 列表。
        $programInfoLength = ((ord($payload[$offset + 10]) & 0x0f) << 8) | ord($payload[$offset + 11]);
        $offset += 12 + $programInfoLength;
        if ($offset + 5 > strlen($payload)) {
            return;
        }
        while ($offset + 5 <= strlen($payload)) {
            $type = ord($payload[$offset]);
            $esPid = ((ord($payload[$offset + 1]) & 0x1f) << 8) | ord($payload[$offset + 2]);
            $esLen = ((ord($payload[$offset + 3]) & 0x0f) << 8) | ord($payload[$offset + 4]);
            if ($offset + 5 + $esLen > strlen($payload)) {
                return;
            }
            if ($type === 0x1b && $this->videoPid === 0) {
                $this->videoPid = $esPid;
            } elseif ($type === 0x24 && $this->hevcPid === 0) {
                $this->hevcPid = $esPid;
            } elseif (($type === 0x0f || $type === 0x11) && $this->audioPid === 0) {
                $this->audioPid = $esPid;
            }
            $esInfo = substr($payload, $offset + 5, $esLen);
            if ($type === 0x1b && $this->sps === null) {
                $this->parseAvcDescriptor($esInfo);
            } elseif ($type === 0x24 && $this->hevcSeq === null) {
                $this->parseHevcDescriptor($esInfo);
            }
            $offset += 5 + $esLen;
            // 循环可能把尾部 CRC 当成一条 ES；PID 0x1fff 是空包，直接结束。
            if ($esPid === 0x1fff) {
                return;
            }
        }
    }

    /**
     * 从 PMT 的 AVC_video_descriptor (0x29) 里提取 avcC，直接构造序列头帧。
     */
    private function parseAvcDescriptor(string $esInfo): void
    {
        $p = 0;
        while ($p + 2 <= strlen($esInfo)) {
            $tag = ord($esInfo[$p]);
            $len = ord($esInfo[$p + 1]);
            $p += 2;
            if ($p + $len > strlen($esInfo)) {
                return;
            }
            $body = substr($esInfo, $p, $len);
            $p += $len;
            if ($tag !== 0x29 || $len < 2) {
                continue;
            }
            // AVC descriptor: [configurationVersion=1][profile][compat][level][lengthSize...][numSPS][SPS...][numPPS][PPS...]
            if (ord($body[0]) !== 1) {
                continue;
            }
            $this->emitSequenceFromAvcc($body);
            return;
        }
    }

    /**
     * 从 PMT 的 HEVC_video_descriptor (0x38) 里提取 hvcC，直接构造序列头帧。
     *
     * HEVC descriptor 布局与 AVC descriptor 同构：
     * [configurationVersion=1][profile][compat][level][lengthSize...][numArrays][数组...]
     */
    private function parseHevcDescriptor(string $esInfo): void
    {
        $p = 0;
        while ($p + 2 <= strlen($esInfo)) {
            $tag = ord($esInfo[$p]);
            $len = ord($esInfo[$p + 1]);
            $p += 2;
            if ($p + $len > strlen($esInfo)) {
                return;
            }
            $body = substr($esInfo, $p, $len);
            $p += $len;
            if ($tag !== 0x38 || $len < 23) {
                continue;
            }
            if (ord($body[0]) !== 1) {
                continue;
            }
            $this->hasHevcSequence = true;
            $this->emitSequence(CodecConverter::buildHevcSequenceFrame($body));
            return;
        }
    }

    /**
     * 直接把 avcC 包装成 FLV AVC sequence header 帧。
     */
    private function emitSequenceFromAvcc(string $avcc): void
    {
        $this->hasSequence = true;
        $this->emitSequence(CodecConverter::sequenceFrameFromAvcC($avcc));
    }

    private function handlePes(int $pid, string $pes): void
    {
        if (substr($pes, 0, 3) !== "\x00\x00\x01") {
            return;
        }
        $streamId = ord($pes[3]);
        $headerLen = ord($pes[8] ?? "\x00");
        $payload = substr($pes, 9 + $headerLen);
        $pts = $this->readPts($pes, 0);
        $dts = $this->readDts($pes, 0, $pts);
        if ($pid === $this->videoPid) {
            $this->handleVideo($payload, $pts, $dts);
        } elseif ($pid === $this->hevcPid) {
            $this->handleHevcVideo(
                CodecConverter::splitAnnexB($payload),
                $pts,
                $dts
            );
        } elseif ($pid === $this->audioPid) {
            $this->handleAudio($payload, $pts);
        }
    }

    private function readPts(string $pes, int $offset): int
    {
        $flags = ord($pes[$offset + 7] ?? "\x00");
        if (($flags & 0x80) === 0 || strlen($pes) < $offset + 13) {
            return 0;
        }
        return (int)(($this->readTimestamp($pes, $offset + 9) * 1000) / 90000);
    }

    /**
     * 读取 DTS（PES optional header 的 DTS 字段，flags bit2）。
     * 无 DTS 字段时回退用 PTS（部分流只带 PTS）。
     */
    private function readDts(string $pes, int $offset, int $pts): int
    {
        $flags = ord($pes[$offset + 7] ?? "\x00");
        if (($flags & 0x40) === 0 || strlen($pes) < $offset + 18) {
            return $pts;
        }
        $dts90k = $this->readTimestamp($pes, $offset + 14);
        $dts = (int)(($dts90k * 1000) / 90000);
        // DTS 回绕保护：PES 头 33bit 时间戳回绕时 DTS 会远小于 PTS
        if ($dts > $pts + 5000) {
            return $pts;
        }
        return $dts;
    }

    private function readTimestamp(string $data, int $offset): int
    {
        // PTS 33bit 布局：byte0 高 3 位 + byte1 全 8 位 + byte2 高 7 位
        // + byte3 全 8 位 + byte4 高 7 位。marker bit 在 byte0/2/4 的最低位，
        // byte3 没有 marker，不能右移——右移会把 40ms 帧间隔算成 20ms，
        // pacer 时间轴随之错乱，HLS 只剩约 1fps。
        return ((ord($data[$offset]) >> 1 & 0x07) << 30)
            | (ord($data[$offset + 1]) << 22)
            | ((ord($data[$offset + 2]) >> 1) << 15)
            | (ord($data[$offset + 3]) << 7)
            | (ord($data[$offset + 4]) >> 1);
    }

    private function handleVideo(string $payload, int $pts, int $dts): void
    {
        // 本方法只在 PMT stream_type=0x1b（H.264）时被调用，编码已由 PMT 确定。
        // 不能再用 NALU 首字节猜 HEVC：H.264 的 type=1（首字节 0x41/0x61）
        // 右移 1 位恰好落在 HEVC 的 VPS/SPS/PPS 区间 32-34，会把整路 H.264
        // 误判成 HEVC 解包，只剩约 1fps 的残帧。
        $nalus = CodecConverter::splitAnnexB($payload);
        if ($nalus === []) {
            return;
        }
        foreach ($nalus as $nalu) {
            $type = ord($nalu[0]) & 0x1f;
            if ($type === 7) {
                $this->sps = ['data' => $nalu, 'profile' => ord($nalu[1]), 'level' => ord($nalu[3])];
                if (!$this->hasSequence) {
                    $this->emitAvcSequence();
                }
            } elseif ($type === 8) {
                $this->pps = ['data' => $nalu];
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
     * 判断 NALU 列表是否为 HEVC（首字节高 6 位 type 落在 HEVC 范围）。
     *
     * HEVC NALU 头 2 字节：forbidden_zero_bit(1) + nal_unit_type(6) + nuh_layer_id(6) + nuh_temporal_id_plus1(3)。
     * type 在前两字节的高 7 位，与 H.264（单字节低 5 位）完全不同。
     * 判定用 HEVC 特有的类型区间（32-34 为 VPS/SPS/PPS，19-21 为 IDR/CRA），
     * 不用 0-40 的宽区间——H.264 的 type 5(IDR)/7(SPS)/8(PPS) 会撞进 0-40。
     *
     * @param list<string> $nalus
     */
    private function isHevcNalus(array $nalus): bool
    {
        foreach ($nalus as $nalu) {
            $type = (ord($nalu[0]) >> 1) & 0x3F;
            if ($type >= 32 && $type <= 34) {
                return true;
            }
        }
        return false;
    }

    /**
     * HEVC 视频帧处理：VPS/SPS/PPS 缓存 + 序列头下发 + 帧封装。
     *
     * @param list<string> $nalus
     */
    private function handleHevcVideo(array $nalus, int $pts, int $dts): void
    {
        foreach ($nalus as $nalu) {
            $type = (ord($nalu[0]) >> 1) & 0x3F;
            if ($type === 32 && $this->vps === null) {
                $this->vps = $nalu;
            } elseif ($type === 33 && $this->hevcSps === null) {
                $this->hevcSps = $nalu;
            } elseif ($type === 34 && $this->hevcPps === null) {
                $this->hevcPps = $nalu;
            }
        }
        if ($this->vps !== null && $this->hevcSps !== null && $this->hevcPps !== null && !$this->hasHevcSequence) {
            $this->hasHevcSequence = true;
            $this->emitSequence(CodecConverter::buildHevcSequenceFrame(
                CodecConverter::buildHvcC($this->vps, $this->hevcSps, $this->hevcPps)
            ));
        }
        if (!$this->hasHevcSequence && $this->hevcSps === null && $this->hevcPps === null) {
            return;
        }
        $frame = CodecConverter::buildHevcNaluFrame($nalus, $pts, $dts);
        if ($frame === null) {
            return;
        }
        $this->emitFrame($frame, $pts, $dts);
    }

    private function emitAvcSequence(): void
    {
        if ($this->sps === null || $this->pps === null) {
            return;
        }
            $this->hasSequence = true;
        // 序列头不参与 pacing，立即下发
            $this->emitSequence(CodecConverter::buildAvcSequenceFrame($this->sps['data'], $this->pps['data']));
    }

    private function handleAudio(string $payload, int $timestamp): void
    {
            $frames = CodecConverter::stripAdts($payload);
            if ($frames === []) {
                return;
            }
        $framePts = $timestamp;
            foreach ($frames as $item) {
            if ($this->audioConfig === '') {
                    $this->audioConfig = (string)$item['raw'];
                    $this->emitSequence(CodecConverter::buildAacSequenceFrame($item['raw'], $item['header']));
            }
                $this->emitFrame(CodecConverter::buildAacRawFrame($item['raw'], $framePts), $framePts, $framePts);
                $sampleRate = $item['sampleRate'] > 0 ? $item['sampleRate'] : 48000;
            $framePts += (int)max(1, round(1024 * 1000 / $sampleRate));
        }
    }
}


