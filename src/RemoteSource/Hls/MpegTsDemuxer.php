<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Hls;

use MediaServer\MediaReader\AACPacket;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\AVCPacket;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;
use MediaServer\Utils\BinaryStream;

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

    /** @var callable(MediaFrame, int): void|null 首版 HLS pacing 用；null 时直接喂 publisher */
    private $frameHandler = null;
    /** @var callable(MediaFrame): void|null 序列头帧（SPS/PPS/AAC config）单独回调，由调用方去重后立即发送 */
    private $sequenceHandler = null;

    public function __construct(private readonly RemoteRelayPublisher $publisher)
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

    private function emitSequence(MediaFrame $frame): void
    {
        if ($this->sequenceHandler !== null) {
            ($this->sequenceHandler)($frame);
        } else {
            $this->publisher->feedFrame($frame);
        }
    }

    private function emitFrame(MediaFrame $frame, int $pts, int $dts): void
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
        if ($this->videoPid === 0 && $this->audioPid === 0) {
            if ($pid === $this->pmtPid) {
                $this->parsePmt($payload);
            }
            return;
        }
        if ($pid !== $this->videoPid && $pid !== $this->audioPid) {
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
            } elseif (($type === 0x0f || $type === 0x11) && $this->audioPid === 0) {
                $this->audioPid = $esPid;
            }
            $esInfo = substr($payload, $offset + 5, $esLen);
            if ($type === 0x1b && $this->sps === null) {
                $this->parseAvcDescriptor($esInfo);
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
     * 直接把 avcC 包装成 FLV AVC sequence header 帧。
     */
    private function emitSequenceFromAvcc(string $avcc): void
    {
        $data = chr(0x17) . chr(AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) . "\x00\x00\x00" . $avcc;
        $this->hasSequence = true;
        $this->emitSequence(new VideoFrame($data, 0));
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
        return ((ord($data[$offset]) >> 1 & 0x07) << 30)
            | (ord($data[$offset + 1]) << 22)
            | ((ord($data[$offset + 2]) >> 1) << 15)
            | (ord($data[$offset + 3]) << 7)
            | (ord($data[$offset + 4]) >> 1);
    }

    private function handleVideo(string $payload, int $pts, int $dts): void
    {
        $nalus = $this->splitAnnexB($payload);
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
        $body = '';
        foreach ($nalus as $nalu) {
            $type = ord($nalu[0]) & 0x1f;
            if ($type === 7 || $type === 8 || $type === 9) {
                continue;
            }
            $body .= pack('N', strlen($nalu)) . $nalu;
        }
        if ($body === '') {
            return;
        }
        // FLV video tag 首字节：frameType=1(IDR)/2, codec=7(AVC)
        $keyFrame = false;
        foreach ($nalus as $nalu) {
            if ((ord($nalu[0]) & 0x1f) === 5) { // IDR
                $keyFrame = true;
                break;
            }
        }
        $compositionTime = max(0, $pts - $dts);
        $frameData = chr(($keyFrame ? 0x10 : 0x20) | 0x07)
            . chr(AVCPacket::AVC_PACKET_TYPE_NALU)
            . chr(($compositionTime >> 16) & 0xff)
            . chr(($compositionTime >> 8) & 0xff)
            . chr($compositionTime & 0xff)
            . $body;
        $frame = new VideoFrame($frameData, $dts);
        $this->emitFrame($frame, $pts, $dts);
    }

    private function emitAvcSequence(): void
    {
        if ($this->sps === null || $this->pps === null) {
            return;
        }
        $sps = $this->sps['data'];
        $pps = $this->pps['data'];
        $avcc = chr(1) . chr(ord($sps[1])) . chr(ord($sps[2])) . chr(ord($sps[3])) . "\xff"
            . chr(0xe1) . pack('n', strlen($sps)) . $sps
            . chr(1) . pack('n', strlen($pps)) . $pps;
        $data = chr(0x17) . chr(AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) . "\x00\x00\x00" . $avcc;
        // 序列头不参与 pacing，立即下发
        $this->emitSequence(new VideoFrame($data, 0));
    }

    private function handleAudio(string $payload, int $timestamp): void
    {
        $sampleRates = [96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350];
        $framePts = $timestamp;
        while ($payload !== '') {
            $sync = ord($payload[0]);
            if ($sync !== 0xff || (ord($payload[1]) & 0xf0) !== 0xf0) {
                return;
            }
            $protection = ord($payload[1]) & 0x01;
            $layer = (ord($payload[1]) >> 1) & 0x03;
            $profile = ((ord($payload[2]) >> 6) & 0x03) + 1;
            $sampleIndex = (ord($payload[2]) >> 2) & 0x0f;
            $channel = ((ord($payload[2]) & 0x01) << 2) | ((ord($payload[3]) >> 6) & 0x03);
            $headerLen = $protection === 1 ? 7 : 9;
            $frameLen = (((ord($payload[3]) & 0x03) << 11) | (ord($payload[4]) << 3) | (ord($payload[5]) >> 5));
            if ($frameLen <= $headerLen || strlen($payload) < $frameLen) {
                return;
            }
            $raw = substr($payload, $headerLen, $frameLen - $headerLen);
            if ($this->audioConfig === '') {
                $this->audioConfig = chr(($profile << 3) | ($sampleIndex >> 1))
                    . chr((($sampleIndex & 1) << 7) | ($channel << 3));
                $seqPayload = chr(0xaf) . chr(AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) . $this->audioConfig;
                $this->emitSequence(new AudioFrame($seqPayload, 0)); // 序列头交给调用方去重后立即下发
            }
            $framePayload = chr(0xaf) . chr(AACPacket::AAC_PACKET_TYPE_RAW) . $raw;
            $this->emitFrame(new AudioFrame($framePayload, $framePts), $framePts, $framePts);
            $sampleRate = $sampleRates[$sampleIndex] ?? 48000;
            $framePts += (int)max(1, round(1024 * 1000 / $sampleRate));
            $payload = substr($payload, $frameLen);
        }
    }

    /**
     * @return list<string>
     */
    private function splitAnnexB(string $data): array
    {
        $out = [];
        $len = strlen($data);

        // 先收集所有起始码位置，相邻起始码之间即为一个 NALU。
        // 不能用「跳过起始码后从 NALU 数据里再找下一个起始码」的写法：
        // 那会把紧跟在 AUD 后面的 SPS/PPS 当成普通数据跳过。
        $starts = [];
        $i = 0;
        while ($i + 3 <= $len) {
            if (substr($data, $i, 4) === "\x00\x00\x00\x01") {
                $starts[] = ['code' => $i, 'nalu' => $i + 4];
                $i += 4;
            } elseif (substr($data, $i, 3) === "\x00\x00\x01") {
                $starts[] = ['code' => $i, 'nalu' => $i + 3];
                $i += 3;
            } else {
                $i++;
            }
        }
        foreach ($starts as $k => $info) {
            $start = $info['nalu'];
            $end = isset($starts[$k + 1]) ? $starts[$k + 1]['code'] : $len;
            $nalu = rtrim(substr($data, $start, $end - $start), "\x00");
            if ($nalu !== '') {
                $out[] = $nalu;
            }
        }
        return $out;
    }
}


