<?php

declare(strict_types=1);

namespace MediaServer\Rtmp;

use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;

trait RtmpPublisherTrait
{
    /**
     * 获取当前推流路径
     * @return string
     */
    public function getPublishPath(): string
    {
        return $this->publishStreamPath;
    }


    public function isAACSequence(): bool
    {
        return $this->isAACSequence;
    }

    public function getAACSequenceFrame(): ?AudioFrame
    {
        return $this->aacSequenceHeaderFrame;
    }

    public function isAVCSequence(): bool
    {
        return $this->isAVCSequence;
    }

    public function getAVCSequenceFrame(): ?VideoFrame
    {
        return $this->avcSequenceHeaderFrame;
    }

    /**
     * 是否已收到 HEVC 序列头。
     *
     * @return bool
     */
    public function isHEVCSequence(): bool
    {
        return $this->isHEVCSequence;
    }

    /**
     * HEVC 序列头帧（含 hvcC 配置记录）。
     *
     * @return VideoFrame|null
     */
    public function getHEVCSequenceFrame(): ?VideoFrame
    {
        return $this->hevcSequenceHeaderFrame;
    }


    public function isMetaData(): bool
    {
        return $this->isMetaData;
    }

    public function getMetaDataFrame(): ?MetaDataFrame
    {
        return $this->metaDataFrame;
    }

    public function hasAudio(): bool
    {
        return $this->isAACSequence();
    }

    public function hasVideo(): bool
    {
        return $this->isAVCSequence() || $this->isHEVCSequence();
    }

    public function getGopCacheQueue(int $fromSeq = 0, ?int &$lastSentSeq = null): array
    {
        // 单进程 publisher 的 GOP 队列按帧保存、不带 seq 索引，
        // 每次都返回完整队列，因此进度恒为 0（下次仍从队首开始）。
        $lastSentSeq = 0;
        return $this->gopCacheQueue;
    }

    public function getPublishStreamInfo(): array
    {
        return [
            "id"=>$this->id,
            "bytesRead"=>$this->bytesRead,
            "bytesReadRate"=>$this->bytesReadRate,
            "startTimestamp"=>$this->startTimestamp,
            "currentTimestamp"=>timestamp(),
            "publishStreamPath"=>$this->publishStreamPath,
            "hasAudio"=>$this->hasAudio(),
            "hasVideo"=>$this->hasVideo(),
            "videoWidth"=>$this->videoWidth,
            "videoHeight"=>$this->videoHeight,
            "videoFps"=> (int)$this->videoFps,
            "videoCodecName"=>$this->videoCodecName,
            "videoProfileName"=>$this->videoProfileName,
            "videoLevel"=>$this->videoLevel,
            "audioSamplerate"=>$this->audioSamplerate,
            "audioChannels"=>$this->audioChannels,
            "audioProfileName"=>$this->audioProfileName,
            "audioCodecName"=>$this->audioCodecName,
        ];
    }

}