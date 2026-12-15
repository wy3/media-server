<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use Evenement\EventEmitter;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\MediaServer;
use MediaServer\PushServer\PublishStreamInterface;

/**
 * 拉流配置在本地的 publisher：把拉流解析出的 MediaFrame 接入现有发布链路。
 */
final class RemoteRelayPublisher extends EventEmitter implements PublishStreamInterface
{
    public string $id = '';

    public bool $isMetaData = false;
    public ?MetaDataFrame $metaDataFrame = null;

    public bool $isAVCSequence = false;
    public ?VideoFrame $avcSequenceHeaderFrame = null;
    public bool $isHEVCSequence = false;
    public ?VideoFrame $hevcSequenceHeaderFrame = null;
    public bool $isAACSequence = false;
    public ?AudioFrame $aacSequenceHeaderFrame = null;

    public bool $hasAudio = false;
    public bool $hasVideo = false;
    public int $audioCodec = 0;
    public string $audioCodecName = '';
    public int $audioSamplerate = 0;
    public int $audioChannels = 1;
    public string $audioProfileName = '';
    public int $videoCodec = 0;
    public string $videoCodecName = '';
    public string $videoProfileName = '';
    public int|float $videoLevel = 0;
    public int $videoWidth = 0;
    public int $videoHeight = 0;
    public int|float $videoFps = 0;
    public int $videoCount = 0;
    public bool $videoFpsCountPending = false;
    public bool $is_on_frame = false;

    /** @var list<int> 最近视频帧的 PTS（滑动窗口算 fps，乱序 PTS 排序后取中位间隔） */
    private array $fpsArrivals = [];
    private const FPS_WINDOW = 60;

    public int $bytesRead = 0;
    public float $bytesReadRate = 0;
    public int $startTimestamp = 0;

    /** @var MediaFrame[] */
    public array $gopCacheQueue = [];

    /** @var callable|null */
    private $statusHandler = null;

    private bool $registered = false;
    private bool $closed = false;
    private bool $started = false;
    private bool $statsRateInit = false;
    private int $statsWindowBytes = 0;
    private float $statsWindowTime = 0;

    public function __construct(
        private readonly string $sourceId,
        private readonly string $path,
        private readonly int $epoch,
        private readonly string $audioPolicy,
        /** @var array<string, mixed> */
        private readonly array $streamInfo = []
    ) {
        $this->id = generateNewSessionID();
        $this->startTimestamp = timestamp();
        $this->statsWindowTime = microtime(true);
    }

    public function onStatus(callable $fn): void
    {
        $this->statusHandler = $fn;
    }

    public function sourceId(): string
    {
        return $this->sourceId;
    }

    public function epoch(): int
    {
        return $this->epoch;
    }

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    public function register(): void
    {
        $client = MediaServer::$registryClient;
        if ($client === null) {
            $this->error('registry client unavailable');
            return;
        }
        $client->request('publish.req', [
            'path' => $this->path,
            'pid' => getmypid(),
            'role' => 'relay',
            'sourceId' => $this->sourceId,
            'shm' => [
                'frameSlots' => \MediaServer\ServerConfig::$shmFrameSlots ?: 200,
                'gopKb' => \MediaServer\ServerConfig::$shmDataKb ?: 2048,
            ],
        ], function (?array $reply): void {
            if ($reply === null || ($reply['ok'] ?? false) !== true) {
                $this->error((string)($reply['reason'] ?? 'publish.req timeout'));
                return;
            }
            if ($this->closed) {
                return;
            }
            $shm = is_array($reply['shm'] ?? null) ? $reply['shm'] : [];
            if ($shm === []) {
                $this->error('publish.req missing shm layout');
                return;
            }
            MediaServer::setStreamShmLayout($this->path, $shm);
            // 先建 shm 段再完成注册：play 收到 notify.publish 时段必须已存在
            if (\MediaServer\MediaServer::getFrameBus() instanceof \MediaServer\Utils\SharedMemoryFrameBusPublisher) {
                \MediaServer\MediaServer::getFrameBus()->ensureSegment($this->path);
            }
            if (!MediaServer::addPublish($this)) {
                $this->error('local path busy');
                return;
            }
            $this->registered = true;
            $this->started = false;
            $this->status('CONNECTING', 'publish registered');
        });
    }

    public function feedBytes(string $data): void
    {
        $this->bytesRead += strlen($data);
    }

    /** 是否已经开始收到媒体帧；未注册或空壳流不能对外上报 RUNNING。 */
    public function hasStarted(): bool
    {
        return $this->started;
    }

    public function feedFrame(MediaFrame $frame): void
    {
        if ($this->closed || !$this->registered) {
            return;
        }
        if ($frame instanceof AudioFrame && $this->audioPolicy === 'ignore') {
            return;
        }
        $this->started = true;
        $this->trackFrame($frame);
        if ($frame instanceof VideoFrame && !$this->isSequenceFrame($frame)) {
            $this->trackFps($frame->timestamp);
        }
        $this->emit('on_frame', [$frame, $this]);
        if ($frame instanceof VideoFrame) {
            $frame->destroy();
        } elseif ($frame instanceof AudioFrame) {
            $frame->destroy();
        }
    }

    /**
     * 判断是否为序列头帧（不参与 fps 统计）。
     */
    private function isSequenceFrame(VideoFrame $frame): bool
    {
        if ($frame->frameType !== VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME) {
            return false;
        }
        if ($frame->isHEVC()) {
            return $frame->getHEVCPacket()->hevcPacketType === \MediaServer\MediaReader\HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START;
        }
        return $frame->codecId === VideoFrame::VIDEO_CODEC_ID_AVC
            && $frame->getAVCPacket()->avcPacketType === \MediaServer\MediaReader\AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER;
    }

    /**
     * 用帧的媒体时间戳（PTS）计算 fps。
     *
     * MPEG-TS 里 PTS 是显示时间，编码顺序因 B 帧重排而乱序，
     * 所以不能直接按到达顺序差分。取窗口内 PTS 排序后的相邻间隔中位数。
     */
    private function trackFps(int $pts): void
    {
        if ($pts <= 0) {
            return;
        }
        $this->fpsArrivals[] = $pts;
        if (count($this->fpsArrivals) > self::FPS_WINDOW) {
            array_shift($this->fpsArrivals);
        }
        if (count($this->fpsArrivals) < 10) {
            return;
        }
        $sorted = $this->fpsArrivals;
        sort($sorted, SORT_NUMERIC);
        $diffs = [];
        for ($i = 1; $i < count($sorted); $i++) {
            $d = $sorted[$i] - $sorted[$i - 1];
            if ($d > 0) {
                $diffs[] = $d;
            }
        }
        if ($diffs === []) {
            return;
        }
        sort($diffs, SORT_NUMERIC);
        $median = $diffs[intdiv(count($diffs), 2)];
        if ($median > 0) {
            $fps = (int)round(1000 / $median);
            // 限制在合理范围，避免异常 PTS 导致离谱值
            if ($fps >= 1 && $fps <= 240) {
                $this->videoFps = $fps;
                $this->videoFpsCountPending = false;
            }
        }
    }

    public function updateDataStats(): void
    {
        $now = microtime(true);
        $elapsed = $now - $this->statsWindowTime;
        if ($elapsed <= 0) {
            return;
        }
        $instantRate = ($this->bytesRead - $this->statsWindowBytes) * 8 / $elapsed;
        // HLS 按分片下载，瞬时速率会在「下载中/下载间隔」之间跳变到 0，
        // 不可信。用指数滑动平均平滑，且窗口天然覆盖多个分片周期。
        if ($this->statsRateInit) {
            $this->bytesReadRate = $this->bytesReadRate * 0.75 + $instantRate * 0.25;
        } else {
            $this->bytesReadRate = $instantRate;
            $this->statsRateInit = true;
        }
        $this->statsWindowBytes = $this->bytesRead;
        $this->statsWindowTime = $now;
    }

    public function statusInfo(): array
    {
        return [
            'bytesReadRate' => $this->bytesReadRate,
            'videoCodecName' => $this->videoCodecName,
            'audioCodecName' => $this->audioCodecName,
            'videoWidth' => $this->videoWidth,
            'videoHeight' => $this->videoHeight,
            'videoFps' => $this->videoFps,
        ];
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->registered) {
            $this->emit('on_close');
            MediaServer::clearStreamShmLayout($this->path);
        }
        $this->started = false;
        $this->removeAllListeners();
    }

    public function getPublishPath(): string
    {
        return $this->path;
    }

    public function isMetaData(): bool
    {
        return $this->isMetaData;
    }

    public function getMetaDataFrame(): ?MetaDataFrame
    {
        return $this->metaDataFrame;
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

    public function isHEVCSequence(): bool
    {
        return $this->isHEVCSequence;
    }

    public function getHEVCSequenceFrame(): ?VideoFrame
    {
        return $this->hevcSequenceHeaderFrame;
    }

    public function hasAudio(): bool
    {
        return $this->audioPolicy === 'ignore' ? false : $this->isAACSequence;
    }

    public function hasVideo(): bool
    {
        return $this->isAVCSequence || $this->isHEVCSequence;
    }

    /**
     * @return MediaFrame[]
     */
    public function getGopCacheQueue(int $fromSeq = 0, ?int &$lastSentSeq = null): array
    {
        $lastSentSeq = 0;
        return $this->gopCacheQueue;
    }

    public function getPublishStreamInfo(): array
    {
        return [
            'id' => $this->id,
            'bytesRead' => $this->bytesRead,
            'bytesReadRate' => $this->bytesReadRate,
            'startTimestamp' => $this->startTimestamp,
            'currentTimestamp' => timestamp(),
            'publishStreamPath' => $this->path,
            'hasAudio' => $this->hasAudio(),
            'hasVideo' => $this->hasVideo(),
            'videoWidth' => $this->videoWidth,
            'videoHeight' => $this->videoHeight,
            'videoFps' => (int)$this->videoFps,
            'videoCodecName' => $this->videoCodecName,
            'videoProfileName' => $this->videoProfileName,
            'videoLevel' => $this->videoLevel,
            'audioSamplerate' => $this->audioSamplerate,
            'audioChannels' => $this->audioChannels,
            'audioProfileName' => $this->audioProfileName,
            'audioCodecName' => $this->audioCodecName,
        ];
    }

    private function trackFrame(MediaFrame $frame): void
    {
        if ($frame instanceof MetaDataFrame) {
            $this->isMetaData = true;
            $this->metaDataFrame = $frame;
            return;
        }
        if ($frame instanceof AudioFrame) {
            if ($this->audioCodec === 0) {
                $this->audioCodec = $frame->soundFormat;
                $this->audioCodecName = $frame->getAudioCodecName();
                $this->audioSamplerate = $frame->getAudioSamplerate();
                $this->audioChannels = $frame->soundType + 1;
            }
            if ($frame->soundFormat === AudioFrame::SOUND_FORMAT_AAC) {
                $pack = $frame->getAACPacket();
                if ($pack->aacPacketType === \MediaServer\MediaReader\AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) {
                    $this->isAACSequence = true;
                    $this->aacSequenceHeaderFrame = $frame;
                    $set = $pack->getAACSequenceParameterSet();
                    $this->audioProfileName = $set->getAACProfileName();
                    $this->audioSamplerate = $set->sampleRate;
                    $this->audioChannels = $set->channels ?? 1;
                } elseif ($this->isAACSequence) {
                    $this->gopCacheQueue[] = $frame;
                }
            }
            return;
        }
        if (!$frame instanceof VideoFrame) {
            return;
        }
        if ($this->videoCodecName === '') {
            $name = $frame->getVideoCodecName();
            if ($name !== '') {
                $this->videoCodec = $frame->codecId;
                $this->videoCodecName = $name;
            }
        }
        if ($frame->isHEVC()) {
            $pack = $frame->getHEVCPacket();
            if ($pack->hevcPacketType === \MediaServer\MediaReader\HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START) {
                $this->isHEVCSequence = true;
                $this->hevcSequenceHeaderFrame = $frame;
                $set = $pack->getHEVCSequenceParameterSet();
                $this->videoWidth = $set->width;
                $this->videoHeight = $set->height;
                $this->videoProfileName = $set->getHEVCProfileName();
                $this->videoLevel = $set->level;
            }
            if ($this->isHEVCSequence) {
                if ($frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME && $pack->isCodedFrame()) {
                    $this->gopCacheQueue = [];
                }
                if ($pack->hevcPacketType !== \MediaServer\MediaReader\HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START) {
                    $this->gopCacheQueue[] = $frame;
                }
            }
            return;
        }
        if ($frame->codecId === VideoFrame::VIDEO_CODEC_ID_AVC) {
            $pack = $frame->getAVCPacket();
            if ($pack->avcPacketType === \MediaServer\MediaReader\AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) {
                $this->isAVCSequence = true;
                $this->avcSequenceHeaderFrame = $frame;
                $set = $pack->getAVCSequenceParameterSet();
                $this->videoWidth = $set->width;
                $this->videoHeight = $set->height;
                $this->videoProfileName = $set->getAVCProfileName();
                $this->videoLevel = $set->level;
            }
            if ($this->isAVCSequence) {
                if ($frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
                    && $pack->avcPacketType === \MediaServer\MediaReader\AVCPacket::AVC_PACKET_TYPE_NALU) {
                    $this->gopCacheQueue = [];
                }
                if (!($frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
                    && $pack->avcPacketType === \MediaServer\MediaReader\AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER)) {
                    $this->gopCacheQueue[] = $frame;
                }
            }
        }
    }

    public function status(string $status, string $reason): void
    {
        if ($this->statusHandler !== null) {
            ($this->statusHandler)($status, $reason, $this->statusInfo());
        }
    }

    private function error(string $reason): void
    {
        $this->status('ERROR', $reason);
        $this->close();
    }
}


