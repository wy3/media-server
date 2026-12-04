<?php

declare(strict_types=1);

namespace MediaServer\Utils;

use Workerman\Events\EventInterface;
use Workerman\Worker;

/**
 * 支持 0 间隔自续的定时器。
 *
 * 为什么不用 Workerman\Timer：它把 time_interval <= 0 视为非法参数，
 * 打印 "bad time_interval" 并拒绝注册，因此无法表达「本轮有数据就立即
 * 进入下一轮」的自适应轮询。
 *
 * 本类直接使用 Worker::$globalEvent 的 EV_TIMER_ONCE，在回调末尾重排下一轮，
 * 间隔可以是 0。持久定时器（EV_TIMER）做不到这点：ext-event 的 addTimer(0)
 * 只会触发一次，实测 0.2 秒内仅 1 次。
 *
 * 0 间隔的代价：回调返回后立刻再次执行，实测约 40~47 万次/秒并打满单核。
 * 因此只在回调确实有活干时返回 true，空闲必须退避，否则单线程事件循环
 * 会被这个定时器独占，IO 与其它定时器全部停摆。
 */
final class Timer
{
    /**
     * 存活的自续会话。
     *
     * [session => ['handle' => 当前待触发那一轮的定时器 ID（回调执行期间为 null）,
     *              'cancelled' => 是否已取消]]
     *
     * @var array<int, array{handle: int|null, cancelled: bool}>
     */
    private static array $sessions = [];

    /** 会话 ID 自增。 */
    private static int $nextSession = 1;

    /**
     * 注册自适应自续定时器。
     *
     * 每轮执行 $callback，并按返回值决定下一轮的间隔：
     * 返回 true  → $activeInterval（默认 0，立即重排）；
     * 返回 false → $idleInterval（退避）。
     *
     * 第一轮使用 $activeInterval，调用方无需额外触发一次。
     *
     * @param callable(): bool $callback       每轮回调，返回本轮是否产生了数据
     * @param float            $idleInterval   无数据时的退避间隔（秒）
     * @param float            $activeInterval 有数据时的下一轮间隔（秒），0 表示立即
     * @return int|false 定时器 ID；事件循环未就绪或注册失败返回 false
     */
    public static function addAdaptive(
        callable $callback,
        float $idleInterval = 0.01,
        float $activeInterval = 0.0
    ): int|false {
        if (Worker::$globalEvent === null) {
            return false;
        }

        $session = self::$nextSession++;
        self::$sessions[$session] = ['handle' => null, 'cancelled' => false];

        self::arm($session, $activeInterval, $callback, $idleInterval, $activeInterval);

        // arm() 在注册失败时会清掉会话，这里据此返回失败
        return isset(self::$sessions[$session]) ? $session : false;
    }

    /**
     * 取消自续定时器。
     *
     * 若当前正处在回调内（handle 已置空），只标记取消，回调结束后不再重排。
     *
     * @param int $session addAdaptive() 返回的 ID
     */
    public static function del(int $session): bool
    {
        if (!isset(self::$sessions[$session])) {
            return false;
        }

        $handle = self::$sessions[$session]['handle'];
        self::$sessions[$session]['cancelled'] = true;
        unset(self::$sessions[$session]);

        if ($handle !== null && Worker::$globalEvent !== null) {
            Worker::$globalEvent->del($handle, EventInterface::EV_TIMER_ONCE);
        }

        return true;
    }

    /**
     * 该会话是否仍在自续。
     */
    public static function exists(int $session): bool
    {
        return isset(self::$sessions[$session]);
    }

    /**
     * 排下一轮。
     *
     * 用静态闭包避免把 $this 绑定进事件回调，减少一次引用持有。
     *
     * @param int              $session       会话 ID
     * @param float            $delay         本轮延迟（秒）
     * @param callable(): bool $callback      业务回调
     * @param float            $idleInterval  空闲退避间隔（秒）
     * @param float            $activeInterval 有数据时间隔（秒）
     */
    private static function arm(
        int $session,
        float $delay,
        callable $callback,
        float $idleInterval,
        float $activeInterval
    ): void {
        if (!isset(self::$sessions[$session])) {
            return;
        }

        $event = Worker::$globalEvent;
        if ($event === null) {
            unset(self::$sessions[$session]);
            return;
        }

        $handle = $event->add(max(0.0, $delay), EventInterface::EV_TIMER_ONCE, static function () use (
            $session,
            $callback,
            $idleInterval,
            $activeInterval
        ): void {
            if (!isset(self::$sessions[$session])) {
                return;
            }

            // 本轮已被取出，期间 del() 只能靠会话是否还在来判定
            self::$sessions[$session]['handle'] = null;

            $active = (bool)$callback();

            self::arm(
                $session,
                $active ? $activeInterval : $idleInterval,
                $callback,
                $idleInterval,
                $activeInterval
            );
        });

        if ($handle === false) {
            unset(self::$sessions[$session]);
            return;
        }

        self::$sessions[$session]['handle'] = (int)$handle;
    }
}
