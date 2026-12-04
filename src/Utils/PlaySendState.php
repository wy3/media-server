<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 播放端发送状态。
 *
 * 慢连接先进入 PAUSED 停止广播，缓冲排空后进入 WAIT_KEYFRAME，
 * 等广播流下一个关键帧重新建立解码基准。
 */
final class PlaySendState
{
    /** 正常广播帧。 */
    public const RUNNING = 0;

    /** 发送缓冲满，暂停向该连接发送。 */
    public const PAUSED = 1;

    /** 缓冲已排空，等待广播流中的关键帧恢复。 */
    public const WAIT_KEYFRAME = 2;
}
