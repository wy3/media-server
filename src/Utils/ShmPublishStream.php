<?php

declare(strict_types=1);

namespace MediaServer\Utils;

use Evenement\EventEmitterTrait;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\PublishStreamInterface;

/**
 * 共享内存版的 Publisher。
 *
 * play/record 进程用它替代真实推流对象，
 * 从 shm 段头索引读取 meta/AVC/AAC/HEVC 序列头和 GOP。
 *
 * 序列头帧会随环形缓冲被覆盖，但 RTMP 推流器在每个 GOP 都会重发序列头，
 * 所以索引指向的帧在活跃流中始终有效。
 */
final class ShmPublishStream implements PublishStreamInterface
{
    use EventEmitterTrait;

    public bool $is_on_frame = false;

    /** on_publish_ready 是否已触发（hasCompleteGop 达成时只发一次） */
    public bool $isPublishReadyEmitted = false;

    private SharedMemoryFrameBus $seg;
    /**
     * 已回填到的实时 seq（进程级）。
     *
     * 消费者按 path 维护单一读进度，多个播放端共享同一路实时流。
     * 这个值只用于把「消费者首次 dispatch 的起点」对齐到回填结束处，
     * 不会裁剪任何播放端的 GOP 回填范围。
     */
    public static array $gopBackfilledSeq = [];
    private ?MetaDataFrame $meta = null;
    private ?VideoFrame $avc = null;
    private ?VideoFrame $hevc = null;
    private ?AudioFrame $aac = null;

    public function __construct(
        private readonly string $path,
        private readonly array $shmLayout = []   // control 下发的 shm 布局（arena 槽位）
    ) {
        // 只支持 arena 模式；缺布局说明注册协议异常，直接抛错暴露。
        if (!isset($shmLayout['arena'], $shmLayout['slot'])) {
            throw new \RuntimeException("Missing arena layout for path: {$path}");
        }
        $frameSlots = isset($shmLayout['frameSlots']) ? (int)$shmLayout['frameSlots'] : 0;
        $gopKb = isset($shmLayout['gopKb']) ? (int)$shmLayout['gopKb'] : 0;
        $gopBlocks = $gopKb > 0 ? (int)ceil($gopKb * 1024 / 4096) : (int)($shmLayout['gopBlocks'] ?? 0);
        $this->seg = new SharedMemoryFrameBus(
            $path, false,
            (int)$shmLayout['arena'],
            (int)$shmLayout['slot'],
            isset($shmLayout['slotsPerArena']) ? max(1, (int)$shmLayout['slotsPerArena']) : 0,
            isset($shmLayout['slotSize']) ? (int)$shmLayout['slotSize'] : 0,
            $frameSlots,
            $gopBlocks
        );
    }

    public function getPublishPath(): string { return $this->path; }

    public function isMetaData(): bool { return $this->getMetaDataFrame() !== null; }
    public function getMetaDataFrame(): ?MetaDataFrame
    {
        if ($this->meta !== null) return $this->meta;
        $f = $this->seg->readMeta();
        if ($f !== null) {
            $this->meta = new MetaDataFrame($f['payload']);
        }
        return $this->meta;
    }

    public function isAVCSequence(): bool { return $this->getAVCSequenceFrame() !== null; }
    public function getAVCSequenceFrame(): ?VideoFrame
    {
        if ($this->avc !== null) return $this->avc;
        $f = $this->seg->readAvcSequence();
        if ($f !== null) {
            $this->avc = new VideoFrame($f['payload'], $f['timestamp']);
        }
        return $this->avc;
    }

    public function isHEVCSequence(): bool { return $this->getHEVCSequenceFrame() !== null; }
    public function getHEVCSequenceFrame(): ?VideoFrame
    {
        if ($this->hevc !== null) return $this->hevc;
        $f = $this->seg->readHevcSequence();
        if ($f !== null) {
            $this->hevc = new VideoFrame($f['payload'], $f['timestamp']);
        }
        return $this->hevc;
    }

    public function isAACSequence(): bool { return $this->getAACSequenceFrame() !== null; }
    public function getAACSequenceFrame(): ?AudioFrame
    {
        if ($this->aac !== null) return $this->aac;
        $f = $this->seg->readAacSequence();
        if ($f !== null) {
            $this->aac = new AudioFrame($f['payload'], $f['timestamp']);
        }
        return $this->aac;
    }

    public function hasAudio(): bool { return $this->isAACSequence(); }
    public function hasVideo(): bool { return $this->isAVCSequence() || $this->isHEVCSequence(); }

    /**
     * GOP：从最近关键帧到当前帧。
     * 起点必须不早于关键帧，保证每个播放端都能拿到可解码的完整 GOP。
     *
     * @param int $fromSeq 调用方已发送到的 seq（0 = 新播放端，从关键帧开始）
     * @param int|null $lastSentSeq 输出：本次实际发到的 seq（无帧时为 $start-1）
     * @return array<int, MediaFrame>
     */
    public function getGopCacheQueue(int $fromSeq = 0, ?int &$lastSentSeq = null): array
    {
        $h = $this->seg->seqState();
        $keySeq = $h['lastKeySeq'];
        $writeSeq = $h['writeSeq'];
        if ($keySeq <= 0 || $writeSeq <= 0) {
            $lastSentSeq = $fromSeq;
            return [];
        }

        // 起点取「调用方进度」与「关键帧」的较大值：
        // 新播放端 fromSeq=0 → 从关键帧开始；续传的播放端 → 从自己未发的下一帧继续。
        $start = max($keySeq, $fromSeq + 1);
        if ($start > $writeSeq) {
            $lastSentSeq = $fromSeq;
            return [];
        }

        $frames = [];
        $lastSent = 0;
        for ($seq = $start; $seq <= $writeSeq; $seq++) {
            $f = $this->seg->read($seq);
            if ($f === null) continue;
            $frame = match ($f['frameType']) {
                MediaFrame::VIDEO_FRAME => new VideoFrame($f['payload'], $f['timestamp']),
                MediaFrame::AUDIO_FRAME => new AudioFrame($f['payload'], $f['timestamp']),
                MediaFrame::META_FRAME => new MetaDataFrame($f['payload']),
                default => null,
            };
            if ($frame !== null) { $frames[] = $frame; $lastSent = $seq; }
        }
        // 逐帧读取时可能被新 GOP 覆盖导致空洞，用实际读到的最后一帧作为进度。
        $lastSentSeq = $lastSent > 0 ? $lastSent : $start - 1;
        // 记录进程内最远的回填位置，供消费者首次 dispatch 对齐。
        // 每个播放端仍从自己的 lastSentSeq 决定起点，互不影响。
        self::$gopBackfilledSeq[$this->path] = max(
            self::$gopBackfilledSeq[$this->path] ?? 0,
            $lastSentSeq
        );
        return $frames;
    }

    /**
     * 当前 GOP 是否完整可播：有关键帧且其后已有追加帧。
     * play 进程用它判断「探测到段就能播」，不依赖通知时序。
     */
    public function hasCompleteGop(): bool
    {
        $h = $this->seg->seqState();
        return $h['gopBroken'] !== 1 && $h['lastKeySeq'] > 0 && $h['writeSeq'] > $h['lastKeySeq'];
    }

    public function getPublishStreamInfo(): array
    {
        $h = $this->seg->seqState();
        return [
            'publishStreamPath' => $this->path,
            'writeSeq' => $h['writeSeq'],
            'lastKeySeq' => $h['lastKeySeq'],
        ];
    }
}
