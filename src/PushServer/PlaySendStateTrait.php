<?php

declare(strict_types=1);

namespace MediaServer\PushServer;

use MediaServer\Utils\PlaySendState;

/**
 * 播放端发送状态与 Workerman 缓冲回调的共用实现。
 *
 * 注册 onBufferFull/onBufferDrain 后，慢连接不再继续占用广播帧，
 * 缓冲排空时只切到 WAIT_KEYFRAME，由广播关键帧显式恢复。
 */
trait PlaySendStateTrait
{
    /** 当前发送状态。 */
    protected int $sendState = PlaySendState::RUNNING;

    /** 当前状态的起始时刻（微秒级浮点秒）。 */
    protected float $stateSince = 0.0;

    /** 曾经观测到的最大发送缓冲字节数，供超时日志诊断。 */
    protected int $peakSendBufferSize = 0;

    /**
     * 初始化发送状态并绑定底层连接的缓冲水位回调。
     *
     * @param object|null $connection Workerman 连接对象，需暴露 onBufferFull/onBufferDrain 与 getSendBufferQueueSize()
     */
    protected function initPlaySendState(?object $connection): void
    {
        $this->sendState = PlaySendState::RUNNING;
        $this->stateSince = microtime(true);
        $this->peakSendBufferSize = 0;
        if ($connection === null) {
            return;
        }

        $connection->onBufferFull = function (object $conn): void {
            if ($this->sendState === PlaySendState::RUNNING) {
                $this->sendState = PlaySendState::PAUSED;
                $this->stateSince = microtime(true);
            }
            $this->observeSendBufferSize($conn);
        };

        $connection->onBufferDrain = function (object $conn): void {
            if ($this->sendState === PlaySendState::PAUSED) {
                $this->sendState = PlaySendState::WAIT_KEYFRAME;
                $this->stateSince = microtime(true);
            }
            $this->observeSendBufferSize($conn);
        };
    }

    /**
     * 获取当前发送状态。
     */
    public function sendState(): int
    {
        return $this->sendState;
    }

    /**
     * 设置发送状态并重置停留计时。
     */
    public function setSendState(int $state): void
    {
        $this->sendState = $state;
        $this->stateSince = microtime(true);
    }

    /**
     * 当前非 RUNNING 状态是否已超过超时时间。
     *
     * @param float $timeout 超时秒数
     */
    public function isStalled(float $timeout): bool
    {
        if ($this->sendState === PlaySendState::RUNNING) {
            return false;
        }
        return microtime(true) - $this->stateSince > $timeout;
    }

    /**
     * 当前状态已停留的秒数。
     */
    public function stalledFor(): float
    {
        if ($this->sendState === PlaySendState::RUNNING) {
            return 0.0;
        }
        return microtime(true) - $this->stateSince;
    }

    /**
     * 当前发送状态的稳定日志标签。
     */
    public function sendStateLabel(): string
    {
        return match ($this->sendState) {
            PlaySendState::PAUSED => 'PAUSED',
            PlaySendState::WAIT_KEYFRAME => 'WAIT_KEYFRAME',
            default => 'RUNNING',
        };
    }

    /**
     * 观测到的最大发送缓冲字节数。
     */
    public function peakSendBufferSize(): int
    {
        return $this->peakSendBufferSize;
    }

    /**
     * 更新发送缓冲峰值。
     *
     * @param object $connection Workerman 连接对象
     */
    private function observeSendBufferSize(object $connection): void
    {
        if (!method_exists($connection, 'getSendBufferQueueSize')) {
            return;
        }
        $size = (int)$connection->getSendBufferQueueSize();
        if ($size > $this->peakSendBufferSize) {
            $this->peakSendBufferSize = $size;
        }
    }
}
