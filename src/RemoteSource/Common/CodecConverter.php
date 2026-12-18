<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use MediaServer\MediaReader\AACPacket;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\AVCPacket;
use MediaServer\MediaReader\VideoFrame;
/**
 * 编码载荷转换公共逻辑：Annex-B → AVCC、ADTS → AAC 帧。
 *
 * 从 MpegTsDemuxer 提取，供 HLS（MPEG-TS 解复用）与 RTSP（RTP 解包）共用。
 * 两类源最终都要把裸编码数据封装成 FLV tag 体（VideoFrame / AudioFrame 的载荷），
 * 转换规则与来源容器无关，因此只保留一份实现。
 *
 * 本类全部为纯函数：不持有状态、不产生 I/O，调用方负责帧的去重与下发时机。
 */
final class CodecConverter
{
    /** ADTS 采样率索引 → 实际采样率（Hz），与 AACPacket::AAC_SAMPLE_RATE 前 13 项一致 */
    private const ADTS_SAMPLE_RATES = [
        96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050,
        16000, 12000, 11025, 8000, 7350,
    ];

    /**
     * Annex-B 起始码切分为 NALU 列表。
     *
     * 先收集所有起始码位置，相邻起始码之间即为一个 NALU。
     * 不能用「跳过起始码后从 NALU 数据里再找下一个起始码」的写法：
     * 那会把紧跟在 AUD 后面的 SPS/PPS 当成普通数据跳过。
     *
     * @param string $data Annex-B 字节流（起始码 00 00 01 或 00 00 00 01）
     * @return list<string> NALU 原始字节（不含起始码，尾随零填充已去除）
     */
    public static function splitAnnexB(string $data): array
    {
        $out = [];
        $len = strlen($data);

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

    /**
     * 由 avcC 配置记录构造 FLV AVC 序列头帧（AVC_PACKET_TYPE_SEQUENCE_HEADER）。
     *
     * 用于 PMT 里直接携带 avcC 的场景（TS 流的 AVC_video_descriptor），
     * 无需从 SPS/PPS 重新组装。
     *
     * @param string $avcC avcC 配置记录字节
     * @return VideoFrame 序列头帧
     */
    public static function sequenceFrameFromAvcC(string $avcC): VideoFrame
    {
        $data = chr(0x17) . chr(AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) . "\x00\x00\x00" . $avcC;
        return new VideoFrame($data, 0);
    }

    /**
     * 由 VPS + SPS + PPS 构造 hvcC 配置记录（ISO/IEC 14496-15 标准布局）。
     *
     * hvcC 布局（与 HEVCSequenceParameterSet::readData 的偏移一致）：
     *   [0] configurationVersion=1
     *   [1] general_profile_space/tier/profile_idc（取自 SPS RBSP 字节 1）
     *   [2..11] general_profile_compatibility + general_constraint_indicator（取自 SPS RBSP 字节 2..11）
     *   [12] general_level_idc（取自 SPS RBSP 字节 12）
     *   [13..14] min_spatial_segmentation_idc（0）
     *   [15] parallelismType（0）
     *   [16] chromaFormat（1 = 4:2:0）
     *   [17] bitDepthLumaMinus8（0）
     *   [18] bitDepthChromaMinus8（0）
     *   [19..20] avgFrameRate（0）
     *   [21] constantFrameRate(2bit) + numTemporalLayers(3bit) + temporalIdNested(1bit) + lengthSizeMinusOne(2bit)
     *        → 0x0F 表示 lengthSizeMinusOne=3（4 字节 NALU 长度前缀）
     *   [22] numOfArrays
     *   [23..] 数组：nalType(6bit) + count(2B) + [len(2B) + data] × count
     *
     * @param string $vps VPS NALU（含 2 字节 NALU 头）
     * @param string $sps SPS NALU（含 2 字节 NALU 头）
     * @param string $pps PPS NALU（含 2 字节 NALU 头）
     * @return string hvcC 字节
     */
    public static function buildHvcC(string $vps, string $sps, string $pps): string
    {
        // SPS RBSP 跳过 2 字节 NALU 头后，profile_tier_level 从字节 1 开始
        $spsRbsp = substr($sps, 2);
        $header = chr(1)                              // [0] configurationVersion
            . chr(ord($spsRbsp[1] ?? "\0"))          // [1] profile_space/tier/profile_idc
            . substr($spsRbsp, 2, 10)                 // [2..11] profile_compatibility + constraint_indicator
            . chr(ord($spsRbsp[12] ?? "\0"))          // [12] level_idc
            . "\x00\x00"                              // [13..14] min_spatial_segmentation_idc
            . "\x00"                                  // [15] parallelismType
            . "\x01"                                  // [16] chromaFormat (4:2:0)
            . "\x00"                                  // [17] bitDepthLumaMinus8
            . "\x00"                                  // [18] bitDepthChromaMinus8
            . "\x00\x00"                              // [19..20] avgFrameRate
            . chr(0x0F)                               // [21] lengthSizeMinusOne=3
            . chr(3)                                  // [22] numOfArrays
            ;
        $arrays = '';
        foreach ([[32, $vps], [33, $sps], [34, $pps]] as [$type, $nalu]) {
            $arrays .= chr($type) . pack('n', 1) . pack('n', strlen($nalu)) . $nalu;
        }
        return $header . $arrays;
    }

    /**
     * 由 hvcC 构造 FLV HEVC 序列头帧（Enhanced RTMP，HEVC_PACKET_TYPE_SEQUENCE_START）。
     *
     * Enhanced RTMP 首字节：0x80 + frameType(3bit) + packetType(4bit)，
     * 随后 4 字节 FourCC "hvc1"，再接 hvcC 配置记录。
     *
     * @param string $hvcC hvcC 配置记录字节
     * @return VideoFrame 序列头帧
     */
    public static function buildHevcSequenceFrame(string $hvcC): VideoFrame
    {
        // Enhanced RTMP 首字节：1(bit7) + frameType(3bit) + packetType(4bit)
        // 序列头：frameType=1(关键帧) + packetType=0(SequenceStart) → 0x90
        $data = chr(0x90) . 'hvc1' . $hvcC;
        return new VideoFrame($data, 0);
    }

    /**
     * 由 NALU 列表构造 FLV HEVC 帧（Enhanced RTMP，HEVC_PACKET_TYPE_CODED_FRAMES）。
     *
     * 规则：
     *  - 跳过 VPS(32) / SPS(33) / PPS(34)：序列头单独下发，不进帧体
     *  - 帧体按 4 字节长度前缀拼接
     *  - 含 IDR(19/20) 或 CRA(21) 即关键帧（首字节高半字节 1）
     *  - CTS = pts - dts（毫秒），3 字节有符号
     *
     * @param list<string> $nalus NALU 列表（含 2 字节 NALU 头）
     * @param int $pts 显示时间戳（毫秒）
     * @param int $dts 解码时间戳（毫秒）
     * @return VideoFrame|null 帧体为空时返回 null
     */
    public static function buildHevcNaluFrame(array $nalus, int $pts, int $dts): ?VideoFrame
    {
        $body = '';
        foreach ($nalus as $nalu) {
            $type = (ord($nalu[0]) >> 1) & 0x3F; // HEVC NALU 头：forbidden(1) + type(6) 在前两字节
            if ($type === 32 || $type === 33 || $type === 34) {
                continue;
            }
            $body .= pack('N', strlen($nalu)) . $nalu;
        }
        if ($body === '') {
            return null;
        }

        $keyFrame = false;
        foreach ($nalus as $nalu) {
            $type = (ord($nalu[0]) >> 1) & 0x3F;
            if ($type === 19 || $type === 20 || $type === 21) {
                $keyFrame = true;
                break;
            }
        }
        $compositionTime = max(0, $pts - $dts);
        $cts = $compositionTime & 0xFFFFFF;
        // Enhanced RTMP 首字节：1(bit7) + frameType(3bit) + packetType(4bit)
        // CodedFrames：packetType=1；关键帧 frameType=1 → 0x91，普通帧 frameType=2 → 0xA1
        $first = 0x80 | (($keyFrame ? 1 : 2) << 4) | 1;
        $frameData = chr($first)
            . 'hvc1'
            . chr(($cts >> 16) & 0xff)
            . chr(($cts >> 8) & 0xff)
            . chr($cts & 0xff)
            . $body;
        return new VideoFrame($frameData, $dts);
    }

    /**
     * 由 SPS + PPS 构造 avcC 配置记录（AVCC 长度前缀格式）。
     *
     * avcC 结构：configurationVersion(1) profile(1) compat(1) level(1)
     * lengthSizeMinusOne(0xff) numOfSPS(0xe1) SPS(2B长度+数据) numOfPPS(1) PPS(2B长度+数据)。
     * profile/compat/level 直接取自 SPS 字节（SPS 自身前 3 字节即 profile_idc/constraint_set/level_idc）。
     *
     * @param string $sps SPS NALU（含 NALU 头字节）
     * @param string $pps PPS NALU（含 NALU 头字节）
     * @return string avcC 字节
     */
    public static function buildAvcC(string $sps, string $pps): string
    {
        return chr(1)
            . chr(ord($sps[1]))
            . chr(ord($sps[2]))
            . chr(ord($sps[3]))
            . "\xff"
            . chr(0xe1)
            . pack('n', strlen($sps))
            . $sps
            . chr(1)
            . pack('n', strlen($pps))
            . $pps;
    }

    /**
     * 构造 FLV AVC 序列头帧（AVC_PACKET_TYPE_SEQUENCE_HEADER）。
     *
     * FLV video tag 首字节：frameType=1（关键帧）+ codecId=7（AVC）；
     * 序列头帧时间戳固定 0，不参与 pacing，由调用方去重后立即下发。
     *
     * @return VideoFrame 可直接喂给 RemoteRelayPublisher::feedFrame()
     */
    public static function buildAvcSequenceFrame(string $sps, string $pps): VideoFrame
    {
        $avcc = self::buildAvcC($sps, $pps);
        $data = chr(0x17) . chr(AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) . "\x00\x00\x00" . $avcc;
        return new VideoFrame($data, 0);
    }

    /**
     * 由 NALU 列表构造 FLV AVC 帧（AVC_PACKET_TYPE_NALU）。
     *
     * 规则：
     *  - 跳过 SPS(7) / PPS(8) / AUD(9)：序列头单独下发，不进帧体
     *  - 帧体按 AVCC 长度前缀拼接
     *  - 含 IDR(5) 即关键帧（首字节高半字节 1），否则普通帧（2）
     *  - CTS = pts - dts（毫秒），FLV 里按 3 字节大端存放，负数钳到 0
     *
     * @param list<string> $nalus NALU 列表（Annex-B 切分结果）
     * @param int $pts 显示时间戳（毫秒）
     * @param int $dts 解码时间戳（毫秒）
     * @return VideoFrame|null 帧体为空（全是 SPS/PPS/AUD）时返回 null
     */
    public static function buildAvcNaluFrame(array $nalus, int $pts, int $dts): ?VideoFrame
    {
        $body = '';
        foreach ($nalus as $nalu) {
            $type = ord($nalu[0]) & 0x1f;
            if ($type === 7 || $type === 8 || $type === 9) {
                continue;
            }
            $body .= pack('N', strlen($nalu)) . $nalu;
        }
        if ($body === '') {
            return null;
        }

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
        return new VideoFrame($frameData, $dts);
    }

    /**
     * 解析 ADTS 头（校验同步字），返回头字段。
     *
     * @param string $payload 载荷起始字节
     * @return array{profile:int, sampleIndex:int, channel:int, headerLen:int, frameLen:int}|null 同步字非法时返回 null
     */
    public static function parseAdtsHeader(string $payload): ?array
    {
        if (strlen($payload) < 7) {
            return null;
        }
        $sync = ord($payload[0]);
        if ($sync !== 0xff || (ord($payload[1]) & 0xf0) !== 0xf0) {
            return null;
        }
        $protection = ord($payload[1]) & 0x01;
        // ADTS fixed header：profile(2bit, 值+1) + samplingFreqIndex(4bit) + private(1bit)
        // + channelConfig(3bit) + 后续 original_copy/.../frameLen
        $profile = ((ord($payload[2]) >> 6) & 0x03) + 1;
        $sampleIndex = (ord($payload[2]) >> 2) & 0x0f;
        $channel = ((ord($payload[2]) & 0x01) << 2) | ((ord($payload[3]) >> 6) & 0x03);
        $headerLen = $protection === 1 ? 7 : 9;
        $frameLen = (((ord($payload[3]) & 0x03) << 11) | (ord($payload[4]) << 3) | (ord($payload[5]) >> 5));
        if ($frameLen <= $headerLen) {
            return null;
        }
        return [
            'profile' => $profile,
            'sampleIndex' => $sampleIndex,
            'channel' => $channel,
            'headerLen' => $headerLen,
            'frameLen' => $frameLen,
        ];
    }

    /**
     * 解析 ADTS 帧序列，返回 raw AAC 载荷列表。
     *
     * 遇到非法同步字即停止解析并返回已解析部分：
     * 后续字节可能是流中残留的对齐填充，继续解析只会产出垃圾帧。
     *
     * @param string $payload 音频 PES 载荷（ADTS 帧序列）
     * @return list<array{raw:string, sampleRate:int, header:array}> raw AAC 帧、采样率（Hz）与头字段
     */
    public static function stripAdts(string $payload): array
    {
        $out = [];
        while ($payload !== '') {
            $header = self::parseAdtsHeader($payload);
            if ($header === null) {
                return $out;
            }
            if (strlen($payload) < $header['frameLen']) {
                return $out;
            }
            $raw = substr($payload, $header['headerLen'], $header['frameLen'] - $header['headerLen']);
            $sampleRate = self::ADTS_SAMPLE_RATES[$header['sampleIndex']] ?? 48000;
            $out[] = ['raw' => $raw, 'sampleRate' => $sampleRate, 'header' => $header];
            $payload = substr($payload, $header['frameLen']);
        }
        return $out;
    }

    /**
     * 由首个 raw AAC 帧构造 AudioSpecificConfig 与 AAC 序列头帧。
     *
     * AudioSpecificConfig（2 字节）：audioObjectType(5bit) + samplingFreqIndex(4bit)
     * + channelConfig(4bit)。ADTS 头里 audioObjectType 是 2bit（值+1），
     * 采样率索引与声道配置直接搬移。
     *
     * FLV audio tag 首字节 0xAF：soundFormat=10(AAC) soundRate=3 soundSize=1 soundType=1。
     * 序列头帧时间戳固定 0，由调用方去重后立即下发。
     *
     * @param string $raw 首个 raw AAC 帧（用于推导配置）
     * @param array{profile:int, sampleIndex:int, channel:int} $header parseAdtsHeader 的头字段
     * @return AudioFrame AAC 序列头帧
     */
    public static function buildAacSequenceFrame(string $raw, array $header): AudioFrame
    {
        $config = chr(($header['profile'] << 3) | ($header['sampleIndex'] >> 1))
            . chr((($header['sampleIndex'] & 1) << 7) | ($header['channel'] << 3));
        $seqPayload = chr(0xaf) . chr(AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) . $config;
        return new AudioFrame($seqPayload, 0);
    }

    /**
     * 由 raw AAC 帧构造 FLV AAC raw 帧。
     *
     * @param string $raw raw AAC 帧（不含 ADTS 头）
     * @param int $timestamp 毫秒时间戳
     * @return AudioFrame AAC raw 帧
     */
    public static function buildAacRawFrame(string $raw, int $timestamp): AudioFrame
    {
        $framePayload = chr(0xaf) . chr(AACPacket::AAC_PACKET_TYPE_RAW) . $raw;
        return new AudioFrame($framePayload, $timestamp);
    }
}
