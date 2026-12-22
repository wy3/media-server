<?php

declare(strict_types=1);

namespace MediaServer\Recorder;

use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\VideoFrame;

/**
 * 纯 PHP fMP4 (Fragmented MP4) box 生成器。
 *
 * 生成结构与思路：
 *  - ftyp + moov(空 stbl + mvex/trex) 位于文件头部
 *  - 之后按片段交替写入 moof+mdat（视频轨、音频轨各一对）
 *  - 每个 moof 只包含一个 traf，trun 的 data_offset 指向紧随的 mdat 数据，
 *    避免多轨交错带来的解析歧义，也便于回放时切片重打包。
 *
 * 音视频样本数据均直接复用推流端 MediaFrame 中的 AVCC(H264)/raw AAC，
 * 不进行转码。avcC / esds(AudioSpecificConfig) 亦直接复用 FLV 序列头原始字节。
 */
class Mp4Muxer
{
    public const VIDEO_TRACK_ID = 1;
    public const AUDIO_TRACK_ID = 2;

    /** 音视频时间基统一使用 1000（毫秒），与 FLV 时间戳一致，避免换算误差 */
    public const VIDEO_TIMESCALE = 1000;
    public const AUDIO_TIMESCALE = 1000;

    //--------------------------------
    //		顶层组合
    //--------------------------------

    public static function ftyp(): string
    {
        return self::box('ftyp', 'isom' . pack('N', 0x00000200) . 'isomiso2avc1mp41');
    }

    /**
     * HEVC 版本的 ftyp：compatible brands 追加 hvc1/hev1，便于播放器识别编码。
     *
     * @return string
     */
    public static function ftypHEVC(): string
    {
        return self::box('ftyp', 'iso5' . pack('N', 0x00000200) . 'iso5iso6hvc1hev1mp41');
    }

    /**
     * @param array{avcC?:string,hvcC?:string,codec?:string,width?:int,height?:int} $video
     * @param array{esds?:string,channels?:int,samplerate?:int} $audio
     */
    public static function moov(array $video = [], array $audio = []): string
    {
        $trackCount = 0;
        $tracks = '';
        if ($video) {
            $tracks .= self::videoTrack($video);
            $trackCount++;
        }
        if ($audio) {
            $tracks .= self::audioTrack($audio);
            $trackCount++;
        }
        $mvex = self::mvex($video ? self::VIDEO_TRACK_ID : 0, $audio ? self::AUDIO_TRACK_ID : 0);
        return self::box('moov', self::mvhd($trackCount) . $tracks . $mvex);
    }

    /**
     * 生成标准 MP4 的 ftyp+moov 头部（不含 mdat 数据）。
     *
     * 与 buildStandardMp4 配套：先发头部让播放器初始化，再流式发 mdat。
     *
     * @return array{header:string, mdatDataStart:int, videoSizes:list<int>, audioSizes:list<int>}
     */
    public static function buildMp4Header(
        array $video,
        array $audio,
        array $videoSamples,
        array $audioSamples
    ): array {
        $isHEVC = ($video['codec'] ?? 'h264') === 'h265';
        $ftyp = $isHEVC ? self::ftypHEVC() : self::ftyp();

        $videoTrackId = isset($video['codec']) ? self::VIDEO_TRACK_ID : 0;
        $audioTrackId = isset($audio['esds']) ? self::AUDIO_TRACK_ID : 0;
        $trackCount = ($videoTrackId ? 1 : 0) + ($audioTrackId ? 1 : 0);

        $totalDuration = 0;
        foreach ($videoSamples as $s) {
            $totalDuration = max($totalDuration, (int)$s['dts']);
        }
        if ($totalDuration > 0) $totalDuration += 40;
        foreach ($audioSamples as $s) {
            $totalDuration = max($totalDuration, (int)$s['dts']);
        }

        $moov = self::mvhd($trackCount, $totalDuration);
        if ($videoTrackId) {
            $moov .= self::standardVideoTrak($video, $videoSamples);
        }
        if ($audioTrackId) {
            $moov .= self::standardAudioTrak($audio, $audioSamples);
        }

        $videoSizes = array_map(fn($s) => (int)$s['size'], $videoSamples);
        $audioSizes = array_map(fn($s) => (int)$s['size'], $audioSamples);
        $videoOffset = array_sum($videoSizes);
        $audioBase = $videoOffset;
        $moov = self::box('moov', $moov);
        $mdatDataStart = strlen($ftyp) + strlen($moov) + 8;
        $moov = self::patchStco($moov, $mdatDataStart, $videoSamples, $audioSamples, $audioBase);

        return [
            'header' => $ftyp . $moov . pack('N', 0) . 'mdat', // 占位 mdat 头，长度稍后回填
            'mdatDataStart' => $mdatDataStart,
            'videoSizes' => $videoSizes,
            'audioSizes' => $audioSizes,
        ];
    }

    /**
     * 生成标准 MP4（ftyp + moov[完整样本表] + mdat），供浏览器原生 <video src> 边下边播。
     *
     * 与 fMP4 的区别：moov 里 stbl 携带完整 stts/stsc/stsz/stco 样本表，
     * 播放器无需 MSE 即可定位全部样本；mdat 紧随其后。
     *
     * @param array{codec?:string,avcC?:string,hvcC?:string,width?:int,height?:int} $video
     * @param array{esds?:string,channels?:int,samplerate?:int} $audio
     * @param array<int, array{dts:int,dur:int,cts:int,size:int,key?:bool,offset:int,file:string}> $videoSamples
     * @param array<int, array{dts:int,dur:int,size:int,offset:int,file:string}> $audioSamples
     * @return string ftyp + moov + mdat
     */
    public static function buildStandardMp4(
        array $video,
        array $audio,
        array $videoSamples,
        array $audioSamples
    ): string {
        $isHEVC = ($video['codec'] ?? 'h264') === 'h265';
        $ftyp = $isHEVC ? self::ftypHEVC() : self::ftyp();

        $videoTrackId = isset($video['codec']) ? self::VIDEO_TRACK_ID : 0;
        $audioTrackId = isset($audio['esds']) ? self::AUDIO_TRACK_ID : 0;
        $trackCount = ($videoTrackId ? 1 : 0) + ($audioTrackId ? 1 : 0);

        // 先构建 moov（不含 stco 偏移），再构建 mdat，最后回填 stco 绝对偏移。
        // stco 偏移 = ftyp + moov + mdat 头 + 样本在 mdat 内的累计偏移。
        $totalDuration = 0;
        foreach ($videoSamples as $s) {
            $totalDuration = max($totalDuration, (int)$s['dts']);
        }
        if ($totalDuration > 0) $totalDuration += 40;
        foreach ($audioSamples as $s) {
            $totalDuration = max($totalDuration, (int)$s['dts']);
        }

        $moov = self::mvhd($trackCount, $totalDuration);
        if ($videoTrackId) {
            $moov .= self::standardVideoTrak($video, $videoSamples);
        }
        if ($audioTrackId) {
            $moov .= self::standardAudioTrak($audio, $audioSamples);
        }

        $moov = self::box('moov', $moov);

        // mdat：视频样本全部写入，音频样本全部写入
        $mdatData = '';
        foreach ($videoSamples as $s) {
            $mdatData .= self::readSample($s['file'], $s['offset'], $s['size']);
        }
        foreach ($audioSamples as $s) {
            $mdatData .= self::readSample($s['file'], $s['offset'], $s['size']);
        }
        $mdat = self::box('mdat', $mdatData);

        // mdat 数据区在文件中的绝对偏移 = ftyp 长度 + moov 长度 + 8（mdat box 头）
        $mdatDataStart = strlen($ftyp) + strlen($moov) + 8;
        // 回填 stco：视频样本 offset 相对 mdat 数据区起点
        $videoOffset = 0;
        foreach ($videoSamples as $s) {
            $videoOffset += (int)$s['size'];
        }
        // 视频样本在 mdat 内连续，音频样本紧随其后
        $audioBase = $videoOffset;
        $moov = self::patchStco($moov, $mdatDataStart, $videoSamples, $audioSamples, $audioBase);

        return $ftyp . $moov . $mdat;
    }

    /**
     * 回填 stco 绝对偏移：视频样本从 0 起，音频样本从视频样本总大小起。
     */
    private static function patchStco(string $moov, int $mdatDataStart, array $videoSamples, array $audioSamples, int $audioBase): string
    {
        // 视频 stco
        $videoOffsets = [];
        $off = 0;
        foreach ($videoSamples as $s) {
            $videoOffsets[] = $off;
            $off += (int)$s['size'];
        }
        $moov = self::replaceStco($moov, $videoOffsets, $mdatDataStart, 0);

        // 音频 stco
        $audioOffsets = [];
        $off = $audioBase;
        foreach ($audioSamples as $s) {
            $audioOffsets[] = $off;
            $off += (int)$s['size'];
        }
        $moov = self::replaceStco($moov, $audioOffsets, $mdatDataStart, 1);
        return $moov;
    }

    /**
     * 替换 moov 中第 $which 个 stco 的偏移数组（0=视频，1=音频）。
     */
    private static function replaceStco(string $moov, array $offsets, int $base, int $which = 0): string
    {
        $searchFrom = 0;
        for ($w = 0; $w <= $which; $w++) {
            $pos = strpos($moov, 'stco', $searchFrom);
            if ($pos === false) return $moov;
            if ($w === $which) {
                // stco box: size(4)+type(4)+version/flags(4)+entry_count(4)+entries(4*n)
                // $pos 指向 type 字段，entry_count 在 $pos+8，entries 从 $pos+12 起
                $count = (int)unpack('N', substr($moov, $pos + 8, 4))[1];
                $count = min($count, count($offsets));
                $data = substr($moov, 0, $pos + 12);
                for ($i = 0; $i < $count; $i++) {
                    $data .= pack('N', $base + (int)$offsets[$i]);
                }
                $data .= substr($moov, $pos + 12 + 4 * $count);
                return $data;
            }
            $searchFrom = $pos + 4;
        }
        return $moov;
    }

    /**
     * 从源分段文件读取一段样本数据。
     */
    private static function readSample(string $file, int $offset, int $size): string
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return str_repeat("\x00", $size);
        }
        fseek($handle, $offset);
        $data = (string)fread($handle, $size);
        $len = strlen($data);
        fclose($handle);
        if ($len < $size) {
            $data .= str_repeat("\x00", $size - $len);
        }
        return $data;
    }

    /**
     * 生成标准 MP4 视频 trak。
     *
     * @param array{codec?:string,avcC?:string,hvcC?:string,width?:int,height?:int} $video 视频描述
     * @param array<int, array{dts:int,dur:int,cts:int,size:int,key?:bool,offset:int,file:string}> $samples 视频样本
     * @return string trak box
     */
    private static function standardVideoTrak(array $video, array $samples): string
    {
        $duration = 0;
        foreach ($samples as $s) {
            $duration = max($duration, (int)$s['dts']);
        }
        if ($duration > 0) $duration += 40;
        $tkhd = self::tkhd(self::VIDEO_TRACK_ID, 0, (int)($video['width'] ?? 0), (int)($video['height'] ?? 0), $duration);
        $mdhd = self::mdhd(self::VIDEO_TIMESCALE, $duration);
        $hdlr = self::hdlr('vide', 'VideoHandler');
        $vmhd = self::vmhd();
        $dinf = self::dinf();

        $isHEVC = ($video['codec'] ?? 'h264') === 'h265';
        $sampleEntry = $isHEVC ? self::hvc1($video) : self::avc1($video);
        $stsd = self::box('stsd', pack('N', 0) . pack('N', 1) . $sampleEntry);

        // stts：每样本一个条目（dts 差即时长）
        $sttsEntries = '';
        $prevDts = null;
        foreach ($samples as $s) {
            $dts = (int)$s['dts'];
            $dur = $prevDts === null ? 0 : max(0, $dts - $prevDts);
            if ($dur <= 0) $dur = 40;
            $sttsEntries .= pack('NN', 1, $dur);
            $prevDts = $dts;
        }
        if ($sttsEntries === '') $sttsEntries = pack('NN', 1, 40);
        $stts = self::box('stts', pack('N', 0) . pack('N', count($samples)) . $sttsEntries);

        // stsc：全部样本连续存放，一个 chunk
        $stsc = self::box('stsc', pack('N', 0) . pack('N', 1) . pack('NNN', 1, 1, 1));

        // stsz：sample_size=0（每样本独立），sample_count=样本数
        $stsz = self::box('stsz', pack('N', 0) . pack('N', 0) . pack('N', count($samples)) . self::packSizes(array_column($samples, 'size')));

        // stco：mdat 数据区起点为 0（mdat 紧跟 moov），偏移由 patchStco 回填
        $stco = self::box('stco', pack('N', 0) . pack('N', count($samples)) . str_repeat("\x00\x00\x00\x00", count($samples)));

        $stbl = self::box('stbl', $stsd . $stts . $stsc . $stsz . $stco);
        $minf = self::box('minf', $vmhd . $dinf . $stbl);
        $mdia = self::box('mdia', $mdhd . $hdlr . $minf);
        return self::box('trak', $tkhd . $mdia);
    }

    /**
     * 生成标准 MP4 音频 trak。
     *
     * @param array{esds?:string,channels?:int,samplerate?:int} $audio 音频描述
     * @param array<int, array{dts:int,dur:int,size:int,offset:int,file:string}> $samples 音频样本
     * @return string trak box
     */
    private static function standardAudioTrak(array $audio, array $samples): string
    {
        $duration = 0;
        foreach ($samples as $s) {
            $duration = max($duration, (int)$s['dts']);
        }
        if ($duration > 0) $duration += 23;
        $tkhd = self::tkhd(self::AUDIO_TRACK_ID, 0x0100, 0, 0, $duration);
        $mdhd = self::mdhd(self::AUDIO_TIMESCALE, $duration);
        $hdlr = self::hdlr('soun', 'SoundHandler');
        $smhd = self::smhd();
        $dinf = self::dinf();
        $stsd = self::box('stsd', pack('N', 0) . pack('N', 1) . self::mp4a($audio));

        $sttsEntries = '';
        $prevDts = null;
        foreach ($samples as $s) {
            $dts = (int)$s['dts'];
            $dur = $prevDts === null ? 0 : max(0, $dts - $prevDts);
            if ($dur <= 0) $dur = 23;
            $sttsEntries .= pack('NN', 1, $dur);
            $prevDts = $dts;
        }
        if ($sttsEntries === '') $sttsEntries = pack('NN', 1, 23);
        $stts = self::box('stts', pack('N', 0) . pack('N', count($samples)) . $sttsEntries);
        $stsc = self::box('stsc', pack('N', 0) . pack('N', 1) . pack('NNN', 1, 1, 1));
        $stsz = self::box('stsz', pack('N', 0) . pack('N', 0) . pack('N', count($samples)) . self::packSizes(array_column($samples, 'size')));
        $stco = self::box('stco', pack('N', 0) . pack('N', count($samples)) . str_repeat("\x00\x00\x00\x00", count($samples)));

        $stbl = self::box('stbl', $stsd . $stts . $stsc . $stsz . $stco);
        $minf = self::box('minf', $smhd . $dinf . $stbl);
        $mdia = self::box('mdia', $mdhd . $hdlr . $minf);
        return self::box('trak', $tkhd . $mdia);
    }

    /**
     * 打包样本大小数组（每样本 4 字节）。
     */
    private static function packSizes(array $sizes): string
    {
        $out = '';
        foreach ($sizes as $size) {
            $out .= pack('N', (int)$size);
        }
        return $out;
    }

    /**
     * 生成单个轨道的 moof（tfhd + tfdt + trun）。
     *
     * @param array<int, array{dts:int,dur:int,cts:int,size:int,flags:int}> $samples
     */
    public static function buildTrackFragment(int $sequence, int $trackId, array $samples, int $timescale, int $baseDecodeTime): string
    {
        $count = count($samples);
        if ($count === 0) {
            return '';
        }

        $hasCts = false;
        foreach ($samples as $s) {
            if (!empty($s['cts'])) {
                $hasCts = true;
                break;
            }
        }

        // trun flags：data-offset(0x1) + first-sample-flags(0x4) + sample-duration(0x100) + sample-size(0x200)
        $flags = 0x000001 | 0x000004 | 0x000100 | 0x000200;
        if ($hasCts) {
            $flags |= 0x000800; // sample-composition-time-offset
        }

        $trunPayload = pack('N', $flags) . pack('N', $count) . pack('N', 0) . pack('N', (int)($samples[0]['flags'] ?? 0x02000000));
        foreach ($samples as $s) {
            $trunPayload .= pack('N', (int)$s['dur']);
            $trunPayload .= pack('N', (int)$s['size']);
            if ($hasCts) {
                $trunPayload .= pack('N', (int)$s['cts'] & 0xFFFFFFFF);
            }
        }

        $tfhd = self::box('tfhd', pack('N', 0x020000) . pack('N', $trackId));
        $tfdt = self::box('tfdt', "\x01\x00\x00\x00" . pack('NN', ($baseDecodeTime >> 32) & 0xFFFFFFFF, $baseDecodeTime & 0xFFFFFFFF));
        $trun = self::box('trun', $trunPayload);
        $mfhd = self::box('mfhd', "\x00\x00\x00\x00" . pack('N', $sequence));

        $traf = self::box('traf', $tfhd . $tfdt . $trun);
        $moof = self::box('moof', $mfhd . $traf);

        // 修正 trun.data_offset：default-base-is-moof，基准为 moof 起始；mdat 紧随 moof，
        // 其数据区位于 moof 之后再偏移 8 字节（mdat box 头）。
        $dataOffsetPos = 8 + strlen($mfhd) + 8 + strlen($tfhd) + strlen($tfdt) + 8 + 8;
        $dataOffset = strlen($moof) + 8;
        $moof = substr_replace($moof, pack('N', $dataOffset), $dataOffsetPos, 4);

        return $moof;
    }

    public static function mdat(string $data): string
    {
        return self::box('mdat', $data);
    }

    //--------------------------------
    //		moov 子 box
    //--------------------------------

    protected static function videoTrack(array $v): string
    {
        $tkhd = self::tkhd(self::VIDEO_TRACK_ID, 0, (int)$v['width'], (int)$v['height']);
        $mdhd = self::mdhd(self::VIDEO_TIMESCALE);
        $hdlr = self::hdlr('vide', 'VideoHandler');
        $vmhd = self::vmhd();
        $dinf = self::dinf();
        $isHEVC = (($v['codec'] ?? 'h264') === 'h265');
        $sampleEntry = $isHEVC ? self::hvc1($v) : self::avc1($v);
        $stsd = self::box('stsd', pack('N', 0) . pack('N', 1) . $sampleEntry);
        $stbl = self::box('stbl', $stsd . self::emptyStts() . self::emptyStsc() . self::emptyStsz() . self::emptyStco());
        $minf = self::box('minf', $vmhd . $dinf . $stbl);
        $mdia = self::box('mdia', $mdhd . $hdlr . $minf);
        return self::box('trak', $tkhd . $mdia);
    }

    protected static function audioTrack(array $a): string
    {
        $tkhd = self::tkhd(self::AUDIO_TRACK_ID, 0x0100, 0, 0);
        $mdhd = self::mdhd(self::AUDIO_TIMESCALE);
        $hdlr = self::hdlr('soun', 'SoundHandler');
        $smhd = self::smhd();
        $dinf = self::dinf();
        $stsd = self::box('stsd', pack('N', 0) . pack('N', 1) . self::mp4a($a));
        $stbl = self::box('stbl', $stsd . self::emptyStts() . self::emptyStsc() . self::emptyStsz() . self::emptyStco());
        $minf = self::box('minf', $smhd . $dinf . $stbl);
        $mdia = self::box('mdia', $mdhd . $hdlr . $minf);
        return self::box('trak', $tkhd . $mdia);
    }

    /**
     * 生成 mvhd box。
     *
     * @param int $trackCount 轨道数量
     * @param int $duration 影片时长，单位为 timescale（1000）；fMP4 头部固定传 0
     */
    protected static function mvhd(int $trackCount, int $duration = 0): string
    {
        $p = "\x00\x00\x00\x00"
            . pack('N', 0) . pack('N', 0)          // creation_time, modification_time
            . pack('N', 1000)                       // timescale
            . pack('N', $duration)                  // duration
            . pack('N', 0x00010000)                 // rate 1.0
            . pack('n', 0x0100)                     // volume 1.0
            . "\x00\x00"                            // reserved
            . "\x00\x00\x00\x00\x00\x00\x00\x00"    // reserved
            . pack('N', 0x00010000) . pack('N', 0) . pack('N', 0)
            . pack('N', 0) . pack('N', 0x00010000) . pack('N', 0)
            . pack('N', 0) . pack('N', 0) . pack('N', 0x40000000)
            . pack('N', 0) . pack('N', 0) . pack('N', 0)
            . pack('N', 0) . pack('N', 0) . pack('N', 0)
            . pack('N', $trackCount + 1);           // next_track_ID
        return self::box('mvhd', $p);
    }

    /**
     * 生成 tkhd box。
     *
     * @param int $duration 轨道时长，单位为轨道 timescale；fMP4 头部固定传 0
     */
    protected static function tkhd(int $trackId, int $volume, int $width, int $height, int $duration = 0): string
    {
        $p = "\x00\x00\x00\x03"                     // version 0, flags 3
            . pack('N', 0) . pack('N', 0)           // creation_time, modification_time
            . pack('N', $trackId)
            . pack('N', 0)                          // reserved
            . pack('N', $duration)                  // duration
            . "\x00\x00\x00\x00\x00\x00\x00\x00"    // reserved
            . pack('n', 0) . pack('n', 0)           // layer, alternate_group
            . pack('n', $volume)                    // volume
            . "\x00\x00"                            // reserved
            . pack('N', 0x00010000) . pack('N', 0) . pack('N', 0)
            . pack('N', 0) . pack('N', 0x00010000) . pack('N', 0)
            . pack('N', 0) . pack('N', 0) . pack('N', 0x40000000)
            . pack('N', $width << 16) . pack('N', $height << 16);
        return self::box('tkhd', $p);
    }

    /**
     * 生成 mdhd box。
     *
     * @param int $timescale 媒体 timescale
     * @param int $duration 媒体时长，单位为 $timescale；fMP4 头部固定传 0
     */
    protected static function mdhd(int $timescale, int $duration = 0): string
    {
        $p = "\x00\x00\x00\x00"
            . pack('N', 0) . pack('N', 0)
            . pack('N', $timescale)
            . pack('N', $duration)
            . pack('n', 0x55C4)                     // language 'und'
            . pack('n', 0);
        return self::box('mdhd', $p);
    }

    protected static function hdlr(string $handlerType, string $name): string
    {
        $p = "\x00\x00\x00\x00"
            . pack('N', 0)
            . $handlerType
            . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . $name . "\x00";
        return self::box('hdlr', $p);
    }

    protected static function vmhd(): string
    {
        return self::box('vmhd', "\x00\x00\x00\x01" . "\x00\x00" . "\x00\x00\x00\x00\x00\x00");
    }

    protected static function smhd(): string
    {
        return self::box('smhd', "\x00\x00\x00\x00" . "\x00\x00" . "\x00\x00");
    }

    protected static function dinf(): string
    {
        $dref = self::box('dref', "\x00\x00\x00\x00" . pack('N', 1) . self::box('url ', "\x00\x00\x00\x01"));
        return self::box('dinf', $dref);
    }

    protected static function emptyStts(): string
    {
        return self::box('stts', "\x00\x00\x00\x00" . pack('N', 0));
    }

    protected static function emptyStsc(): string
    {
        return self::box('stsc', "\x00\x00\x00\x00" . pack('N', 0));
    }

    protected static function emptyStsz(): string
    {
        return self::box('stsz', "\x00\x00\x00\x00" . pack('N', 0) . pack('N', 0));
    }

    protected static function emptyStco(): string
    {
        return self::box('stco', "\x00\x00\x00\x00" . pack('N', 0));
    }

    protected static function mvex(int $videoTrackId, int $audioTrackId): string
    {
        $p = '';
        if ($videoTrackId) {
            $p .= self::trex($videoTrackId);
        }
        if ($audioTrackId) {
            $p .= self::trex($audioTrackId);
        }
        return self::box('mvex', $p);
    }

    protected static function trex(int $trackId): string
    {
        $p = "\x00\x00\x00\x00"
            . pack('N', $trackId)
            . pack('N', 1)                          // default_sample_description_index
            . pack('N', 0)                          // default_sample_duration
            . pack('N', 0)                          // default_sample_size
            . pack('N', 0x00010000);                // default_sample_flags (non-sync)
        return self::box('trex', $p);
    }

    //--------------------------------
    //		stsd 样本条目
    //--------------------------------

    protected static function avc1(array $v): string
    {
        $entry = "\x00\x00\x00\x00\x00\x00" . pack('n', 1)
            . "\x00\x00\x00\x00"
            . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . pack('n', (int)$v['width']) . pack('n', (int)$v['height'])
            . pack('N', 0x00480000) . pack('N', 0x00480000)
            . pack('N', 0) . pack('n', 1)
            . "\x0dAVC Coding" . str_repeat("\x00", 32 - 11)
            . pack('n', 0x0018) . pack('n', 0xFFFF)
            . self::box('avcC', $v['avcC']);
        return self::box('avc1', $entry);
    }

    /**
     * HEVC 样本条目 hvc1：结构与 avc1 相同，仅编解码配置 box 换成 hvcC。
     *
     * compressorname 是「1 字节长度 + 最多 31 字节字符串 + 补零」的定长 32 字节字段，
     * 长度字节写错会让解析器错位（表现为 Invalid NAL unit 0），因此这里显式对齐。
     *
     * @param array{hvcC:string,width?:int,height?:int} $v
     * @return string
     */
    protected static function hvc1(array $v): string
    {
        $name = 'HEVC Coding';
        $compressorName = chr(strlen($name)) . $name . str_repeat("\x00", 31 - strlen($name));
        $entry = "\x00\x00\x00\x00\x00\x00" . pack('n', 1)
            . "\x00\x00\x00\x00"
            . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . pack('n', (int)$v['width']) . pack('n', (int)$v['height'])
            . pack('N', 0x00480000) . pack('N', 0x00480000)
            . pack('N', 0) . pack('n', 1)
            . $compressorName
            . pack('n', 0x0018) . pack('n', 0xFFFF)
            . self::box('hvcC', $v['hvcC']);
        return self::box('hvc1', $entry);
    }

    protected static function mp4a(array $a): string
    {
        $entry = "\x00\x00\x00\x00\x00\x00" . pack('n', 1)
            . pack('n', 0) . pack('n', 0) . pack('N', 0)
            . pack('n', (int)$a['channels']) . pack('n', 16)
            . pack('n', 0) . pack('n', 0)
            . pack('N', ((int)$a['samplerate']) << 16)
            . self::esds($a['esds']);
        return self::box('mp4a', $entry);
    }

    protected static function esds(string $audioSpecificConfig): string
    {
        $dsi = "\x05" . self::descriptorLength(strlen($audioSpecificConfig)) . $audioSpecificConfig;
        $decConfig = "\x04" . self::descriptorLength(13 + strlen($dsi))
            . "\x40\x15" . "\x00\x00\x00" . "\x00\x00\x00\x00" . "\x00\x00\x00\x00"
            . $dsi;
        $sl = "\x06\x01\x02";
        $es = "\x03" . self::descriptorLength(3 + strlen($decConfig) + strlen($sl))
            . "\x00\x00\x00" . $decConfig . $sl;
        return self::box('esds', "\x00\x00\x00\x00" . $es);
    }

    protected static function descriptorLength(int $len): string
    {
        $bytes = '';
        while ($len > 127) {
            $bytes = chr(($len & 0x7F) | 0x80) . $bytes;
            $len >>= 7;
        }
        return chr($len) . $bytes;
    }

    //--------------------------------
    //		样本数据提取
    //--------------------------------

    /**
     * 提取 H264 NALU 样本（AVCC 长度前缀格式），跳过 FLV 视频 tag 头与 AVC 分包头。
     */
    public static function videoSampleData(VideoFrame $frame): string
    {
        $avc = $frame->getAVCPacket();
        return $avc->stream->readRaw();
    }

    /**
     * 提取 HEVC NALU 样本（4 字节长度前缀格式），跳过 FLV 视频 tag 头与 HEVC 分包头。
     *
     * @param VideoFrame $frame
     * @return string
     */
    public static function hevcSampleData(VideoFrame $frame): string
    {
        return $frame->getHEVCPacket()->readPayload();
    }

    /**
     * 提取 FLV HEVC 序列头中的原始 hvcC（HEVCDecoderConfigurationRecord）。
     *
     * @param VideoFrame $frame
     * @return string
     */
    public static function hvcCFromSequence(VideoFrame $frame): string
    {
        return $frame->getHEVCPacket()->readPayload();
    }

    /**
     * 提取 AAC 裸样本。
     */
    public static function audioSampleData(AudioFrame $frame): string
    {
        $aac = $frame->getAACPacket();
        return $aac->stream->readRaw();
    }

    /**
     * 提取 FLV AVC 序列头中的原始 avcC（AVCDecoderConfigurationRecord）。
     */
    public static function avcCFromSequence(VideoFrame $frame): string
    {
        $avc = $frame->getAVCPacket();
        return $avc->stream->readRaw();
    }

    /**
     * 提取 FLV AAC 序列头中的原始 AudioSpecificConfig。
     */
    public static function audioSpecificConfigFromSequence(AudioFrame $frame): string
    {
        $aac = $frame->getAACPacket();
        return $aac->stream->readRaw();
    }

    //--------------------------------
    //		工具
    //--------------------------------

    public static function box(string $type, string $payload): string
    {
        return pack('N', strlen($payload) + 8) . $type . $payload;
    }
}
