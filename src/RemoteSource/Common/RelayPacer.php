<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use Workerman\Timer;

/**
 * 全局喂帧调度器（relay 进程内单例）。
 *
 * 只给文件型源（HLS）用：TS 分片一次性下载完后，帧按源 PTS 匀速送入 shm，
 * 避免一个分片几百帧瞬间冲爆环形缓冲。HTTP-FLV 是真实时流，不走这里。
 *
 * 一个进程只挂一个 timer，遍历所有注册源；不在每个源上单独建高频定时器。
 */
final class RelayPacer
{
    private const TICK = 0.02;           // 20ms 调度粒度
    private const MAX_PER_TICK = 240;    // 单轮最多喂帧数，防止卡住事件循环
    private const CATCHUP_MS = 3000;     // 落后超过 3s 就重新锚定，不补发爆发

    private static ?RelayPacer $instance = null;

    private int $timer = 0;

    /** @var array<string, array{
     *     publisher:RemoteRelayPublisher,
     *     queue:list<array{frame:MediaFrame,pts:int}>,
     *     head:int,
     *     basePts:int|null,
     *     baseWall:float,
     *     lastPts:int
     * }>
     */
    private array $sources = [];

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * 注册一个 paced 源。重复注册同一 id 会先清空旧队列。
     */
    public function register(string $id, RemoteRelayPublisher $publisher): void
    {
        $this->sources[$id] = [
            'publisher' => $publisher,
            'queue' => [],
            'head' => 0,
            'basePts' => null,
            'baseWall' => microtime(true),
            'lastPts' => 0,
        ];
        $this->ensureTimer();
    }

    public function unregister(string $id): void
    {
        unset($this->sources[$id]);
        if ($this->sources === [] && $this->timer > 0) {
            Timer::del($this->timer);
            $this->timer = 0;
        }
    }

    /**
     * 入队一帧，按 pts 有序插入。
     *
     * HLS 由单一 demuxer 按 m3u8 sequence 顺序解复用；同一分片内帧按解码顺序产生，
     * 但视频 PTS 因 B 帧重排而非单调，因此用有序插入让 pacer 按显示时间匀速喂帧。
     */
    public function enqueue(string $id, MediaFrame $frame, int $pts): void
    {
        if (!isset($this->sources[$id])) {
            return;
        }
        $s = &$this->sources[$id];
        $queue = &$s['queue'];
        $count = count($queue);
        if ($count === 0 || $pts >= $queue[$count - 1]['pts']) {
            $queue[] = ['frame' => $frame, 'pts' => $pts];
            return;
        }
        $lo = $s['head'];
        $hi = $count - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($queue[$mid]['pts'] <= $pts) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        array_splice($queue, $lo, 0, [['frame' => $frame, 'pts' => $pts]]);
    }

    /**
     * 当前队列里尚未播放的帧覆盖的时长（毫秒）。
     * HlsSource 据此决定是否需要继续预取分片。
     */
    public function bufferedMs(string $id): int
    {
        if (!isset($this->sources[$id])) {
            return 0;
        }
        $s = &$this->sources[$id];
        if ($s['basePts'] === null || count($s['queue']) <= $s['head']) {
            return 0;
        }
        $lastPts = $s['queue'][count($s['queue']) - 1]['pts'];
        $playedPts = $s['basePts'] + (int)((microtime(true) - $s['baseWall']) * 1000);
        return max(0, $lastPts - $playedPts);
    }

    /**
     * 序列头等配置帧立即喂入，不参与 pacing。
     */
    public function enqueueImmediate(string $id, MediaFrame $frame): void
    {
        if (!isset($this->sources[$id])) {
            return;
        }
        $this->sources[$id]['publisher']->feedFrame($frame);
    }

    public function queueSize(string $id): int
    {
        if (!isset($this->sources[$id])) {
            return 0;
        }
        $s = &$this->sources[$id];
        return count($s['queue']) - $s['head'];
    }

    private function ensureTimer(): void
    {
        if ($this->timer > 0) {
            return;
        }
        $this->timer = Timer::add(self::TICK, function (): void {
            $now = microtime(true);
            foreach ($this->sources as $id => &$src) {
                $this->pump($id, $src, $now);
            }
            unset($src);
        });
    }

    /**
     * @param array{publisher:RemoteRelayPublisher,queue:list<array{frame:MediaFrame,pts:int}>,head:int,basePts:int|null,baseWall:float,lastPts:int} $src
     */
    private function pump(string $id, array &$src, float $now): void
    {
        $queue = &$src['queue'];
        $head = &$src['head'];
        $pending = count($queue) - $head;
        if ($pending <= 0) {
            // 队列消费完：清空并重置 PTS 基准。
            // HLS 分片流式到达，队列会周期性耗尽；不重置基准的话，
            // 下一片 PTS 已前进数秒，pacer 会空等墙钟追上再瞬间爆发。
            if ($head > 0) {
                $queue = [];
                $head = 0;
            }
            $src['basePts'] = null;
            return;
        }

        $first = $queue[$head];
        if ($src['basePts'] === null) {
            // 首次/断档后重新锚定：以队首 PTS 为起点，按真实时间匀速发送
            $src['basePts'] = $first['pts'];
            $src['baseWall'] = $now;
            $src['lastPts'] = $first['pts'];
        }

        // PTS 回跳（VOD loop / discontinuity）：重置基准，避免等待过期时间线
        // CATCHUP_MS 与 pts 同为毫秒单位，直接比较，不能再乘 1000。
        if ($first['pts'] + self::CATCHUP_MS < $src['lastPts']) {
            $src['basePts'] = $first['pts'];
            $src['baseWall'] = $now;
            $src['lastPts'] = $first['pts'];
        }

        // PTS 前进跳跃（断档/跳分片后队首 PTS 远超上一已播帧）：重新锚定，
        // 避免 targetWall 落在未来数秒导致空等后瞬间爆发。
        // 注意必须对比 lastPts（上一已播帧），不能对比 basePts：正常播放时
        // basePts 固定在锚点，队首会随时间自然超前 basePts 超过阈值，若对比 basePts
        // 会每 tick 误重锚定，退化成每 tick 只喂 1 帧。
        if ($first['pts'] > $src['lastPts'] + self::CATCHUP_MS) {
            $src['basePts'] = $first['pts'];
            $src['baseWall'] = $now;
            $src['lastPts'] = $first['pts'];
        }

        $fed = 0;
        while ($head < count($queue) && $fed < self::MAX_PER_TICK) {
            $item = $queue[$head];

            $targetWall = $src['baseWall'] + ($item['pts'] - $src['basePts']) / 1000.0;

            // 还没到播放时间：等下一个 tick
            if ($targetWall > $now) {
                break;
            }

            // 落后超过阈值：重新锚定到当前帧，不补发爆发（避免一次撑爆 GOP 环）
            if ($targetWall < $now - self::CATCHUP_MS / 1000.0) {
                $src['basePts'] = $item['pts'];
                $src['baseWall'] = $now;
                $targetWall = $now;
            }

            $head++;
            $src['publisher']->feedFrame($item['frame']);
            $src['lastPts'] = max($src['lastPts'], $item['pts']);
            $fed++;
        }

        // head 推进后定期压缩数组，避免无限增长
        if ($head > 0 && $head * 2 >= count($queue)) {
            $queue = array_slice($queue, $head);
            $head = 0;
        }
    }
}

