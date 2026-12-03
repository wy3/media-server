<?php

declare(strict_types=1);

namespace MediaServer\PushServer;


use Evenement\EventEmitterInterface;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\Utils\PlayPackCache;

interface PlayStreamInterface extends EventEmitterInterface
{

    public function isPlayerIdling(): bool;

    /**
     * 播放开始
     */
    public function startPlay(): void;

    /**
     * 发送一帧数据。
     *
     * @param MediaFrame $frame 待发送的帧
     * @param PlayPackCache|null $playPackCache 上一个播放端组好的数据。
     *        命中时直接发送其中的 chunks，只改写与连接相关的字段，
     *        既不再组包也不再创建载体对象。
     * @return PlayPackCache 本端组好的数据，供下一个播放端复用
     */
    public function frameSend(MediaFrame $frame, ?PlayPackCache $playPackCache = null): PlayPackCache;

    public function playClose(): void;

    /**
     * 获取当前发送状态。
     */
    public function sendState(): int;

    /**
     * 设置发送状态并重置停留计时。
     */
    public function setSendState(int $state): void;

    /**
     * 当前非 RUNNING 状态是否已超过超时时间。
     *
     * @param float $timeout 超时秒数
     */
    public function isStalled(float $timeout): bool;

    /**
     * 当前状态已停留的秒数。
     */
    public function stalledFor(): float;

    /**
     * 当前发送状态的稳定日志标签。
     */
    public function sendStateLabel(): string;

    /**
     * 观测到的最大发送缓冲字节数。
     */
    public function peakSendBufferSize(): int;

    /**
     * 重发解码配置（meta / AVC / HEVC / AAC 序列头），不重发 FLV 文件头与 GOP 历史帧。
     */
    public function sendSequenceHeaders(): void;

    /**
     * 获取当前路径
     */
    public function getPlayPath(): string;

    /**
     * 是否启用音频
     */
    public function isEnableAudio(): bool;

    /**
     * 是否启用视频
     */
    public function isEnableVideo(): bool;

    /**
     * 是否启用gop，关闭能降低延迟
     */
    public function isEnableGop(): bool;

    public function setEnableAudio(bool $status): void;

    public function setEnableVideo(bool $status): void;

    public function setEnableGop(bool $status): void;
}