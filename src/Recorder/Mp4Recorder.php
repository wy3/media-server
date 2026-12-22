<?php

declare(strict_types=1);

namespace MediaServer\Recorder;

use MediaServer\MediaReader\AACPacket;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\AVCPacket;
use MediaServer\MediaReader\HEVCPacket;
use MediaServer\MediaReader\HEVCSequenceParameterSet;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\PublishStreamInterface;

/**
 * fMP4 实时录制器。
 *
 * 订阅推流 on_frame 事件，将 H264/AAC 样本按片段（关键帧边界）封装为
 * moof+mdat 增量写入分段 .mp4 文件；分段结束时写入统一时间线索引（SQLite recordings.db）。
 *
 * 每个分段内部时间戳自 0 起，索引记录分段首个样本的墙钟时间，用于回放换算。
 */
class Mp4Recorder
{
    /** @var resource|null */
    protected $fileHandle = null;

    protected string $segmentFile = '';
    protected int $segmentSeq = 0;
    protected int $segmentStartWall = 0;
    protected bool $segmentHasAudio = false;

    /** 编码元数据，随分段写入统一时间线索引（SQLite recordings.db） */
    protected array $streamMeta = [];

    /** 当前分段首个样本的原始时间戳，用于归一化 dts */
    protected ?int $firstDts = null;
    protected int $fragmentSeq = 0;
    protected ?int $fragmentStartDts = null;

    protected bool $videoConfigReady = false;
    protected string $avcC = '';
    /** HEVC 的 hvcC 配置记录 */
    protected string $hvcC = '';
    /** 视频编码：h264 / h265 */
    protected string $videoCodec = 'h264';
    protected int $videoWidth = 0;
    protected int $videoHeight = 0;

    protected bool $audioConfigReady = false;
    protected string $audioSpecificConfig = '';
    protected int $audioChannels = 2;
    protected int $audioSamplerate = 44100;

    /** @var array<int, array{dts:int,cts:int,data:string,key:bool}> */
    protected array $videoSamples = [];

    /** @var array<int, array{dts:int,cts:int,data:string}> */
    protected array $audioSamples = [];

    protected array $index = [];

    /** 当前分段创建时的清理代次；与记录的代次不一致时丢弃该分段 */
    protected int $segmentGenerationGlobal = 0;
    protected int $segmentGenerationPath = 0;

    public function __construct(protected PublishStreamInterface $publisher)
    {
        $this->resetGeneration();
    }

    /**
     * 记录当前全局与单流清理代次。
     */
    protected function resetGeneration(): void
    {
        $path = $this->publisher->getPublishPath();
        $this->segmentGenerationGlobal = RecordGeneration::currentGlobal();
        $this->segmentGenerationPath = RecordGeneration::currentPath($path);
    }

    public function onFrame(MediaFrame $frame): void
    {
        if (RecordGeneration::stale($this->publisher->getPublishPath(), $this->segmentGenerationGlobal, $this->segmentGenerationPath)) {
            if ($this->segmentActive()) {
                $this->discardSegment();
            }
            $this->resetGeneration();
        }
        switch ($frame->FRAME_TYPE) {
            case MediaFrame::VIDEO_FRAME:
                $this->handleVideoFrame($frame);
                break;
            case MediaFrame::AUDIO_FRAME:
                $this->handleAudioFrame($frame);
                break;
            default:
                break;
        }
    }

    public function onClose(): void
    {
        if ($this->segmentActive()) {
            $this->finalizeFragment();
            $this->finalizeSegment();
        }
        $this->fileHandle = null;
    }

    //--------------------------------
    //		视频
    //--------------------------------

    /**
     * HEVC 视频帧处理。与 H.264 共用分段/分片逻辑，仅序列头与样本提取方式不同。
     *
     * @param VideoFrame $frame
     * @return void
     */
    protected function handleHEVCVideoFrame(VideoFrame $frame): void
    {
        $hevc = $frame->getHEVCPacket();

        if ($hevc->hevcPacketType === HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START) {
            $this->hvcC = $hevc->readPayload();
            $set = new HEVCSequenceParameterSet($this->hvcC);
            $this->videoCodec = 'h265';
            $this->videoWidth = $set->width;
            $this->videoHeight = $set->height;
            $this->videoConfigReady = true;
            return;
        }

        if (!$this->videoConfigReady) {
            return;
        }

        // 序列结束、colorInfo 等元数据包不含画面，直接跳过
        if (!$hevc->isCodedFrame()) {
            return;
        }

        $isKey = $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
            || $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_GENERATED_KEY_FRAME;

        $dts = $this->beginVideoSample($frame, $isKey);
        if ($dts === null) {
            return;
        }

        $data = $hevc->readPayload();
        if ($data === '') {
            return;
        }

        $this->videoSamples[] = [
            'dts' => $dts,
            'cts' => $hevc->compositionTime & 0xFFFFFFFF,
            'data' => $data,
            'key' => $isKey,
        ];
    }

    /**
     * 视频关键帧驱动的分段/分片切分，返回该样本在当前分段内的 dts。
     *
     * @param VideoFrame $frame
     * @param bool $isKey
     * @return int|null 返回 null 表示当前帧应丢弃（分段尚未就绪）
     */
    protected function beginVideoSample(VideoFrame $frame, bool $isKey): ?int
    {
        if ($isKey) {
            $now = timestamp();
            if (!$this->segmentActive()) {
                $this->startSegment($now);
            }
            if (!$this->segmentActive()) {
                return null; // 目录创建失败等
            }

            $dts = $this->normalizeDts($frame->timestamp);
            $needNewFragment = $this->fragmentStartDts === null
                || $dts - $this->fragmentStartDts >= RecorderManager::$fragmentDurationMs;

            // 分段到期轮转优先于分片切分
            if ($now - $this->segmentStartWall >= RecorderManager::$segmentDurationMs) {
                $this->finalizeFragment();
                $this->finalizeSegment();
                $this->startSegment($now);
                $needNewFragment = true; // 新分段首样本
                if ($this->segmentActive()) {
                    // 新分段 firstDts 已重置，重新归一化当前关键帧 dts（新分段内自 0 起）；
                    // 否则 fragmentStartDts 会带着旧分段的大 dts，导致新分段内不再按分片时长切分。
                    $dts = $this->normalizeDts($frame->timestamp);
                }
            } elseif ($needNewFragment) {
                $this->finalizeFragment();
            }

            // 仅在真正开启新分片（首个样本或分片时长达标）时重置基准，
            // 避免在每个关键帧处重基准导致永远达不到分片时长。
            if ($needNewFragment) {
                $this->fragmentStartDts = $dts;
            }
            return $dts;
        }

        if ($this->fragmentStartDts === null) {
            return null; // 等待关键帧开启新片段，丢弃片头帧间帧
        }
        return $this->normalizeDts($frame->timestamp);
    }

    protected function handleVideoFrame(VideoFrame $frame): void
    {
        if ($frame->isHEVC()) {
            $this->handleHEVCVideoFrame($frame);
            return;
        }

        $avc = $frame->getAVCPacket();

        if ($avc->avcPacketType === AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) {
            $this->avcC = $avc->stream->readRaw();
            $set = $avc->getAVCSequenceParameterSet();
            $this->videoWidth = $set->width;
            $this->videoHeight = $set->height;
            $this->videoConfigReady = true;
            return;
        }

        if (!$this->videoConfigReady) {
            return;
        }

        $isKey = $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
            || $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_GENERATED_KEY_FRAME;

        $dts = $this->beginVideoSample($frame, $isKey);
        if ($dts === null) {
            return;
        }

        $data = $avc->stream->readRaw();
        if ($data === '') {
            return; // AVC END_OF_SEQUENCE 等无 NALU 载荷的空包，跳过
        }

        $this->videoSamples[] = [
            'dts' => $dts,
            'cts' => $avc->compositionTime & 0xFFFFFFFF,
            'data' => $data,
            'key' => $isKey,
        ];
    }

    //--------------------------------
    //		音频
    //--------------------------------

    protected function handleAudioFrame(AudioFrame $frame): void
    {
        $aac = $frame->getAACPacket();

        if ($aac->aacPacketType === AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) {
            $this->audioSpecificConfig = $aac->stream->readRaw();
            $set = $aac->getAACSequenceParameterSet();
            $this->audioSamplerate = $set->sampleRate;
            $this->audioChannels = $set->channels ?? 1;
            $this->audioConfigReady = true;
            return;
        }

        if (!$this->audioConfigReady) {
            return;
        }

        if (!$this->publisher->hasVideo()) {
            // 纯音频流：由音频驱动分段轮转与分片切分
            $now = timestamp();
            $dts = $this->normalizeDts($frame->timestamp);
            if (!$this->segmentActive()) {
                $this->startSegment($now);
                if (!$this->segmentActive()) {
                    return;
                }
                $dts = $this->normalizeDts($frame->timestamp);
            } elseif ($now - $this->segmentStartWall >= RecorderManager::$segmentDurationMs) {
                $this->finalizeFragment();
                $this->finalizeSegment();
                $this->startSegment($now);
                if (!$this->segmentActive()) {
                    return;
                }
                $dts = $this->normalizeDts($frame->timestamp);
            }
            if ($this->fragmentStartDts === null || $dts - $this->fragmentStartDts >= RecorderManager::$fragmentDurationMs) {
                if ($this->fragmentStartDts !== null) {
                    $this->finalizeFragment();
                }
                $this->fragmentStartDts = $dts;
            }
        } elseif (!$this->segmentHasAudio || $this->fragmentStartDts === null) {
            return; // 音视频流：等待视频关键帧开片，丢弃片头音频
        }

        $data = $aac->stream->readRaw();
        if ($data === '') {
            return; // 空音频包，跳过
        }

        $this->audioSamples[] = [
            'dts' => $this->normalizeDts($frame->timestamp),
            'cts' => 0,
            'data' => $data,
        ];
    }

    //--------------------------------
    //		分段 / 分片
    //--------------------------------

    protected function segmentActive(): bool
    {
        return $this->fileHandle !== null && is_resource($this->fileHandle);
    }

    protected function startSegment(int $now): void
    {
        // 流含视频/音频则需对应编码配置就绪后才落盘
        if (($this->publisher->hasVideo() && !$this->videoConfigReady)
            || ($this->publisher->hasAudio() && !$this->audioConfigReady)) {
            return;
        }

        $dir = RecorderManager::recordDir($this->publisher->getPublishPath());
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            logger()->error('mkdir record dir fail {dir}', ['dir' => $dir]);
            return;
        }

        // 文件名带毫秒时间戳，避免同一秒内重复推流导致序号从 0 重新计数时冲突覆盖
        $ms = str_pad((string)((int)(microtime(true) * 1000) % 1000), 3, '0', STR_PAD_LEFT);
        $base = RecorderManager::sanitizePath($this->publisher->getPublishPath())
            . '_' . date('Ymd_His') . $ms . '_' . $this->segmentSeq;
        $this->segmentFile = $dir . DIRECTORY_SEPARATOR . $base . '.mp4';
        $this->segmentSeq++;
        $this->segmentStartWall = $now;
        $this->segmentHasAudio = $this->audioConfigReady;
        $this->firstDts = null;
        $this->fragmentSeq = 0;
        $this->fragmentStartDts = null;
        $this->videoSamples = [];
        $this->audioSamples = [];

        // 编码元数据（视频/音频）随分段写入统一时间线索引
        $hasVideo = $this->videoConfigReady;
        $this->streamMeta = [
            'video' => $hasVideo
                ? ['codec' => $this->videoCodec, 'width' => $this->videoWidth, 'height' => $this->videoHeight]
                : null,
            'audio' => $this->segmentHasAudio
                ? ['codec' => 'aac', 'samplerate' => $this->audioSamplerate, 'channels' => $this->audioChannels]
                : null,
        ];

        $handle = @fopen($this->segmentFile, 'wb');
        if ($handle === false) {
            logger()->error('open record file fail {file}', ['file' => $this->segmentFile]);
            $this->fileHandle = null;
            return;
        }
        $this->fileHandle = $handle;

        $moov = Mp4Muxer::moov(
            $hasVideo
                ? ($this->videoCodec === 'h265'
                    ? ['codec' => 'h265', 'hvcC' => $this->hvcC, 'width' => $this->videoWidth, 'height' => $this->videoHeight]
                    : ['codec' => 'h264', 'avcC' => $this->avcC, 'width' => $this->videoWidth, 'height' => $this->videoHeight])
                : [],
            $this->segmentHasAudio
                ? ['esds' => $this->audioSpecificConfig, 'channels' => $this->audioChannels, 'samplerate' => $this->audioSamplerate]
                : []
        );
        fwrite($this->fileHandle, ($this->videoCodec === 'h265' ? Mp4Muxer::ftypHEVC() : Mp4Muxer::ftyp()) . $moov);

        $this->index = [
            'path' => $this->publisher->getPublishPath(),
            'file' => basename($this->segmentFile),
            'start' => $now,
            'end' => $now,
            'duration' => 0,
        ];
    }

    protected function normalizeDts(int $timestamp): int
    {
        if ($this->firstDts === null) {
            $this->firstDts = $timestamp;
        }
        return max(0, $timestamp - $this->firstDts);
    }

    protected function finalizeFragment(): void
    {
        if (empty($this->videoSamples) && empty($this->audioSamples)) {
            return;
        }

        $out = '';
        if ($this->videoSamples) {
            $out .= $this->buildFragment(Mp4Muxer::VIDEO_TRACK_ID, $this->videoSamples);
        }
        if ($this->audioSamples) {
            $out .= $this->buildFragment(Mp4Muxer::AUDIO_TRACK_ID, $this->audioSamples);
        }

        if ($out !== '') {
            $this->writeSegment($out);
        }

        $this->fragmentSeq++;
        $this->videoSamples = [];
        $this->audioSamples = [];
    }

    /**
     * @param array<int, array{dts:int,cts:int,data:string,key?:bool}> $samples
     */
    protected function buildFragment(int $trackId, array $samples): string
    {
        $n = count($samples);
        // 末样本无后继可求差：沿用前一真实帧间隔；音频标称帧时长按 1024 采样计算，
        // 避免固定 40ms 造成音轨时长虚高（AAC 44.1kHz 实际约 23ms）
        $fallbackDur = $trackId === Mp4Muxer::AUDIO_TRACK_ID
            ? max(1, (int)round(1024 * 1000 / max(1, $this->audioSamplerate)))
            : 40;
        $moofSamples = [];
        foreach ($samples as $i => $s) {
            if ($i + 1 < $n) {
                $dur = (int)$samples[$i + 1]['dts'] - (int)$s['dts'];
            } else {
                $dur = $n > 1 ? (int)$samples[$n - 1]['dts'] - (int)$samples[$n - 2]['dts'] : $fallbackDur;
            }
            if ($dur <= 0) {
                $dur = $fallbackDur;
            }
            $moofSamples[] = [
                'dts' => $s['dts'],
                'dur' => $dur,
                'cts' => (int)$s['cts'],
                'size' => strlen($s['data']),
                'flags' => $trackId === Mp4Muxer::AUDIO_TRACK_ID || !empty($s['key'])
                    ? 0x02000000
                    : 0x01010000,
            ];
        }

        $mdat = '';
        foreach ($samples as $s) {
            $mdat .= $s['data'];
        }

        return Mp4Muxer::buildTrackFragment(
            $this->fragmentSeq,
            $trackId,
            $moofSamples,
            $trackId === Mp4Muxer::AUDIO_TRACK_ID ? Mp4Muxer::AUDIO_TIMESCALE : Mp4Muxer::VIDEO_TIMESCALE,
            $moofSamples[0]['dts']
        ) . Mp4Muxer::mdat($mdat);
    }

    protected function writeSegment(string $data): void
    {
        if (!$this->segmentActive()) {
            return;
        }
        fwrite($this->fileHandle, $data);
        $this->index['end'] = timestamp();
        $this->index['duration'] = max(0, $this->index['end'] - $this->index['start']);
    }

    protected function finalizeSegment(): void
    {
        if (!$this->segmentActive()) {
            return;
        }
        $this->closeSegmentHandle();
        if (RecordGeneration::stale(
            $this->publisher->getPublishPath(),
            $this->segmentGenerationGlobal,
            $this->segmentGenerationPath
        )) {
            $this->removeSegmentFile();
            return;
        }

        $this->index['end'] = timestamp();
        $this->index['duration'] = max(0, $this->index['end'] - $this->index['start']);
        $this->index['size'] = (int)@filesize($this->segmentFile);

        // 写入统一时间线索引（SQLite recordings.db）
        $ok = RecorderManager::appendSegmentToIndex(
            $this->publisher->getPublishPath(),
            $this->streamMeta,
            $this->index
        );
        logger()->info(
            'recorder segment saved {file} indexed={ok}',
            ['file' => $this->segmentFile, 'ok' => $ok ? 1 : 0]
        );
    }

    /**
     * 丢弃当前分段：关闭句柄并删除文件，不写入索引。
     */
    protected function discardSegment(): void
    {
        $this->closeSegmentHandle();
        $this->removeSegmentFile();
        $this->segmentFile = '';
        $this->index = [];
    }

    /**
     * 关闭当前分段文件句柄。
     */
    protected function closeSegmentHandle(): void
    {
        if (is_resource($this->fileHandle)) {
            fflush($this->fileHandle);
            fclose($this->fileHandle);
        }
        $this->fileHandle = null;
    }

    /**
     * 删除当前分段文件（清理后不让它复活）。
     */
    protected function removeSegmentFile(): void
    {
        if ($this->segmentFile !== '' && is_file($this->segmentFile)) {
            @unlink($this->segmentFile);
        }
    }
}
