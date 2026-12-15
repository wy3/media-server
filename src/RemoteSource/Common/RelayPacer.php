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
    private const CATCHUP_MS = 3000;     // 落后超过 3s 才追赶，避免累积延迟
    private const PRIMING_FRAMES = 90;   // 首批快速喂入帧数（约 3 秒@30fps），缩短首屏等待

    private static ?RelayPacer $instance = null;

    private int $timer = 0;

    /** @var array<string, array{
     *     publisher:RemoteRelayPublisher,
     *     queue:list<array{frame:MediaFrame,pts:int}>,
     *     head:int,
     *     basePts:int|null,
     *     baseWall:float,
     *     lastPts:int,
     *     primed:int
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
            'primed' => 0,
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
     * 入队一帧，按 pts 等待喂入。
     */
    public function enqueue(string $id, MediaFrame $frame, int $pts): void
    {
        if (!isset($this->sources[$id])) {
            return;
        }
        $this->sources[$id]['queue'][] = ['frame' => $frame, 'pts' => $pts];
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
     * @param array{publisher:RemoteRelayPublisher,queue:list<array{frame:MediaFrame,pts:int}>,head:int,basePts:int|null,baseWall:float,lastPts:int,primed:int} $src
     */
    private function pump(string $id, array &$src, float $now): void
    {
        $queue = &$src['queue'];
        $head = &$src['head'];
        $pending = count($queue) - $head;
        if ($pending <= 0) {
            // 队列消费完，重置索引释放数组
            if ($head > 0) {
                $queue = [];
                $head = 0;
            }
            return;
        }

        $first = $queue[$head];
        if ($src['basePts'] === null) {
            $src['basePts'] = $first['pts'];
            $src['baseWall'] = $now;
            $src['lastPts'] = $first['pts'];
        }

        // PTS 回跳（VOD loop / discontinuity）：重置基准，避免等待一个过期的时间线
        if ($first['pts'] + self::CATCHUP_MS * 1000 < $src['lastPts']) {
            $src['basePts'] = $first['pts'];
            $src['baseWall'] = $now;
        }

        $fed = 0;
        while ($head < count($queue) && $fed < self::MAX_PER_TICK) {
            $item = $queue[$head];

            // 首批帧快速喂入，尽快建立 shm 缓冲，缩短首屏等待
            if ($src['primed'] < self::PRIMING_FRAMES) {
                $head++;
                $src['publisher']->feedFrame($item['frame']);
                $src['primed']++;
                $src['basePts'] = $item['pts'];
                $src['lastPts'] = max($src['lastPts'], $item['pts']);
                $src['baseWall'] = $now;
                $fed++;
                continue;
            }

            $targetWall = $src['baseWall'] + ($item['pts'] - $src['basePts']) / 1000.0;

            // 还没到播放时间：等下一个 tick（下载缓冲不受影响）
            if ($targetWall > $now) {
                break;
            }

            $head++;
            $src['publisher']->feedFrame($item['frame']);
            $src['lastPts'] = max($src['lastPts'], $item['pts']);
            $fed++;

            // 追赶：持续落后时把基准前移，避免延迟无限累积
            if ($targetWall < $now - self::CATCHUP_MS / 1000.0) {
                $src['baseWall'] += self::CATCHUP_MS / 1000.0;
            }
        }

        // head 推进后定期压缩数组，避免无限增长
        if ($head > 0 && $head * 2 >= count($queue)) {
            $queue = array_slice($queue, $head);
            $head = 0;
        }
    }
}

