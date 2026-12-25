<?php

declare(strict_types=1);

namespace MediaServer\Rtmp;


use Evenement\EventEmitter;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\DuplexMediaStreamInterface;
use MediaServer\Utils\WMBufferStream;


/**
 * Class RtmpStream
 * @package MediaServer\Rtmp
 */
class RtmpStream extends EventEmitter implements DuplexMediaStreamInterface
{

    use RtmpHandshakeTrait,
        RtmpChunkHandlerTrait,
        RtmpPacketTrait,
        RtmpTrait,
        RtmpPublisherTrait,
        RtmpPlayerTrait;

    /**
     * @var int handshake state
     */
    public int $handshakeState = 0;

    public string $id = '';

    public string $ip = '';

    public int $port = 0;


    protected int $chunkHeaderLen = 0;
    protected int $chunkState = RtmpChunk::CHUNK_STATE_BEGIN;

    /**
     * @var RtmpPacket[]
     */
    protected array $allPackets = [];

    /**
     * @var int 接收数据时的  chunk size
     */
    protected int $inChunkSize = 128;
    /**
     * @var int 发送数据时的 chunk size
     */
    protected int $outChunkSize = 60000;


    /**
     * @var RtmpPacket|null
     */
    protected ?RtmpPacket $currentPacket = null;


    public int $startTimestamp = 0;

    public int $objectEncoding = 0;

    public int $streams = 0;

    public int $playStreamId = 0;
    public string $playStreamPath = '';
    public array $playArgs = [];

    public bool $isStarting = false;

    public ?array $connectCmdObj = null;

    public string $appName = '';

    public bool $isReceiveAudio = true;
    public bool $isReceiveVideo = true;


    /**
     * @var int|null
     */
    /**
     * @var int ping 间隔（秒）。全局 ping Timer 按此间隔给每个活跃连接发 User Control ping。
     */
    public int $pingTime = 60;
    public ?array $bitrateCache = null;


    public ?string $publishStreamPath = null;
    public array $publishArgs = [];
    public int $publishStreamId = 0;


    /**
     * @var int 发送ack的长度
     */
    protected int $ackSize = 0;

    /**
     * @var int 当前size统计
     */
    protected int $inAckSize = 0;
    /**
     * @var int 上次ack的size
     */
    protected int $inLastAck = 0;

    public bool $isMetaData = false;
    /**
     * @var MetaDataFrame|null
     */
    public ?MetaDataFrame $metaDataFrame = null;


    public int $videoWidth = 0;
    public int $videoHeight = 0;
    public int|float $videoFps = 0;
    public int $videoCount = 0;

    /**
     * fps 探测中标记：首个视频帧置 true，由全局 fps Timer 结算 videoFps。
     * 取代旧实现「每路一个一次性 Timer」。
     */
    public bool $videoFpsCountPending = false;

    public string $videoProfileName = '';
    public int|float $videoLevel = 0;

    public int $videoCodec = 0;
    public string $videoCodecName = '';
    public bool $isAVCSequence = false;
    /**
     * @var VideoFrame|null
     */
    public ?VideoFrame $avcSequenceHeaderFrame = null;

    /** 是否已收到 HEVC 序列头 */
    public bool $isHEVCSequence = false;
    /**
     * @var VideoFrame|null
     */
    public ?VideoFrame $hevcSequenceHeaderFrame = null;

    public int $audioCodec = 0;
    public string $audioCodecName = '';
    public int $audioSamplerate = 0;
    public int $audioChannels = 1;
    public bool $isAACSequence = false;
    /**
     * @var AudioFrame|null
     */
    public ?AudioFrame $aacSequenceHeaderFrame = null;
    public string $audioProfileName = '';

    public bool $isPublishing = false;
    public bool $isPlaying = false;

    /**
     * 是否已注册 on_frame 事件监听（由 MediaServer 动态赋值，显式声明以避免 PHP 8.2+ 动态属性弃用）
     */
    public bool $is_on_frame = false;

    public bool $enableGop = true;

    /**
     * @var MediaFrame[]
     */
    public array $gopCacheQueue = [];


    /**
     * @var WMBufferStream|null
     */
    protected ?WMBufferStream $buffer = null;

    public int $frameCount = 0;
    public float $frameTimeCount = 0;
    public int $bytesRead = 0;
    public float $bytesReadRate = 0;

    /**
     * 统计窗口基线：窗口起始时的累计字节数与时间戳。
     * bytesReadRate = 窗口内字节增量 / 窗口时长（瞬时速率，非累计平均）。
     */
    protected int $statsWindowBytes = 0;
    protected float $statsWindowTime = 0.0;

    /**
     * 上次收到 ping 请求的时间戳（timestamp() 口径），供全局 ping Timer 判断保活间隔。
     */
    public int $lastPingAt = 0;

    /**
     * PlayerStream constructor.
     * @param WMBufferStream $bufferStream
     */
    public function __construct(WMBufferStream $bufferStream)
    {
        //先随机生成个id
        $this->id = generateNewSessionID();
        $this->handshakeState = RtmpHandshake::RTMP_HANDSHAKE_UNINIT;
        $this->ip = '';
        $this->isStarting = true;
        $this->buffer = $bufferStream;
        $bufferStream->on('onData', [$this, 'onStreamData']);
        $bufferStream->on('onError', [$this, 'onStreamError']);
        $bufferStream->on('onClose', [$this, 'onStreamClose']);
        $this->initPlaySendState($bufferStream->connection);
    }

    /**
     * 结算本连接的 5s 统计窗口（由 MediaServer 的全局 Timer 周期调用，不再每连接挂 Timer）。
     *
     * 统计三个量：
     *  - frameCount / frameTimeCount：窗口内 onData 调用次数与累计耗时（解析耗时观测）
     *  - bytesRead：连接累计接收字节
     *  - bytesReadRate：窗口字节增量 / 窗口时长（bps）。
     *    旧实现用「累计字节 ÷ 累计时长」是平均速率而非瞬时速率，窗口化后修正。
     *
     * @return void
     */
    public function updateDataStats(): void
    {
        $this->frameCount = 0;
        $this->frameTimeCount = 0;

        $connection = $this->buffer->connection ?? null;
        if ($connection === null) {
            return;
        }

        $now = microtime(true);
        if ($this->statsWindowTime <= 0) {
            // 首个窗口：只建基线，不产出速率
            $this->statsWindowBytes = $connection->bytesRead;
            $this->statsWindowTime = $now;
            $this->bytesRead = $connection->bytesRead;
            return;
        }

        $elapsed = $now - $this->statsWindowTime;
        $curBytes = $connection->bytesRead;
        if ($elapsed > 0) {
            $this->bytesReadRate = (int)(($curBytes - $this->statsWindowBytes) * 8 / $elapsed);
        }
        $this->bytesRead = $curBytes;
        $this->statsWindowBytes = $curBytes;
        $this->statsWindowTime = $now;
    }

    public function onStreamData(...$args): void
    {
        //若干秒后没有收到数据断开
        $b = microtime(true);

        if ($this->handshakeState < RtmpHandshake::RTMP_HANDSHAKE_C2) {
            $this->onHandShake();
        }

        if ($this->handshakeState === RtmpHandshake::RTMP_HANDSHAKE_C2) {
            $this->onHandShake();
            $this->onChunkData();

            $this->inAckSize += $this->buffer->recvSize();
            if ($this->inAckSize >= 0xf0000000) {
                $this->inAckSize = 0;
                $this->inLastAck = 0;
            }
            if ($this->ackSize > 0 && $this->inAckSize - $this->inLastAck >= $this->ackSize) {
                //每次收到的数据超过ack设的值
                $this->inLastAck = $this->inAckSize;
                $this->sendACK($this->inAckSize);
            }
        }
        $this->frameTimeCount += microtime(true) - $b;
        $this->frameCount++;


        //logger()->info("[rtmp on data] per sec handler times: ".(1/($end?:1)));
    }


    public function onStreamClose(): void
    {
        $this->stop();
    }


    public function onStreamError(): void
    {
        $this->stop();
    }


    public function write(string $data): ?bool
    {
        return $this->buffer->connection->send($data, true);
    }

/*    public function __destruct()
    {
        logger()->info("[RtmpStream __destruct] id={$this->id}");
    }*/



}