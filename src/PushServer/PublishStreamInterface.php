<?php

declare(strict_types=1);

namespace MediaServer\PushServer;


use Evenement\EventEmitterInterface;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;

/**
 * Interface PublishStreamInterface
 * @package MediaServer\PushServer
 */
interface PublishStreamInterface extends EventEmitterInterface
{
    /**
     * 获取当前推流路径
     */
    public function getPublishPath(): string;

    /**
     * Have meta data
     */
    public function isMetaData(): bool;

    public function getMetaDataFrame(): ?MetaDataFrame;

    /**
     * Have aac sequence header
     */
    public function isAACSequence(): bool;

    public function getAACSequenceFrame(): ?AudioFrame;

    /**
     * Have avc sequence header
     */
    public function isAVCSequence(): bool;

    public function getAVCSequenceFrame(): ?VideoFrame;

    /**
     * Have hevc sequence header
     */
    public function isHEVCSequence(): bool;

    public function getHEVCSequenceFrame(): ?VideoFrame;

    /**
     * 是否包含音频
     */
    public function hasAudio(): bool;

    /**
     * 是否包含视频
     */
    public function hasVideo(): bool;

    /**
     * 获取gop
     * @param int $fromSeq 调用方已发送到的 seq（0 = 从关键帧开始）
     * @param int|null $lastSentSeq 输出：本次实际发到的 seq
     * @return MediaFrame[]
     */
    public function getGopCacheQueue(int $fromSeq = 0, ?int &$lastSentSeq = null): array;

    public function getPublishStreamInfo(): array;

}