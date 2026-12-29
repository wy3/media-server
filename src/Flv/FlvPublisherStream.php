<?php

declare(strict_types=1);

namespace MediaServer\Flv;


use Evenement\EventEmitter;
use Exception;
use MediaServer\MediaReader\AACPacket;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\AVCPacket;
use MediaServer\MediaReader\HEVCPacket;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\PublishStreamInterface;
use MediaServer\Utils\BinaryInputStream;
use Workerman\Connection\TcpConnection;

class FlvPublisherStream extends EventEmitter implements PublishStreamInterface
{
    const FLV_STATE_FLV_HEADER = 0;
    const FLV_STATE_TAG_HEADER = 1;
    const FLV_STATE_TAG_DATA = 2;

    public string $id = '';

    private EventEmitter|TcpConnection $input;
    private bool $closed = false;


    /**
     * @var BinaryInputStream|null
     */
    protected ?BinaryInputStream $buffer = null;


    public ?FlvHeader $flvHeader = null;
    public bool $hasFlvHeader = false;

    public bool $hasAudio = false;
    public bool $hasVideo = false;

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


    public bool $isMetaData = false;
    /**
     * @var MetaDataFrame|null
     */
    public ?MetaDataFrame $metaDataFrame = null;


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
    public int $videoWidth = 0;
    public int $videoHeight = 0;
    public int|float $videoFps = 0;
    public int $videoCount = 0;

    /**
     * fps 探测中标记：首个视频帧置 true，由全局 fps Timer 结算 videoFps。
     */
    public bool $videoFpsCountPending = false;

    public string $videoProfileName = '';
    public int|float $videoLevel = 0;

    public int $videoCodec = 0;
    public string $videoCodecName = '';


    public int $startTimestamp = 0;
    public int $bytesRead = 0;
    public float $bytesReadRate = 0;

    /**
     * 统计窗口基线：窗口起始时的累计字节数与时间戳。
     * bytesReadRate = 窗口内字节增量 × 8 ÷ 窗口时长（bps）。
     */
    private int $statsWindowBytes = 0;
    private float $statsWindowTime = 0.0;


    /**
     * @var string
     */
    public string $publishPath = '';

    /**
     * @var MediaFrame[]
     */
    public array $gopCacheQueue = [];

    /**
     * 是否已注册 on_frame 事件监听（由 MediaServer 动态赋值，显式声明以避免 PHP 8.2+ 动态属性弃用）
     */
    public bool $is_on_frame = false;

    public function __destruct()
    {
        logger()->info("publisher flv stream {path} destruct", ['path' => $this->publishPath]);
    }

    /**
     * FlvStream constructor.
     * @param EventEmitter|TcpConnection $input
     * @param string $path
     */
    public function __construct(EventEmitter|TcpConnection $input, string $path)
    {
        //先随机生成个id
        $this->id = generateNewSessionID();
        $this->input = $input;
        $this->publishPath = $path;
        $this->startTimestamp = timestamp();
        $this->buffer = new BinaryInputStream();
    }

    /**
     * 接入输入流并开始读取数据。
     *
     * 必须与 MediaServer::addPublish() 的 on_frame 挂载配合：addPublish 先挂载
     * on_frame，再调用本方法。否则 PushInputStream 缓存的 HTTP/WS 数据在构造时
     * 立即回放，序列头会在 on_frame 监听挂载前 emit，导致 avcC/hvcC/esds 永远
     * 写不进 shm（RTMP 拉流表现为 missing picture / No start code）。
     */
    public function attachInput(): void
    {
        $input = $this->input;
        if ($input instanceof EventEmitter) {
            $input->on('data', [$this, 'onStreamData']);
            $input->on('error', [$this, 'onStreamError']);
            $input->on('close', [$this, 'onStreamClose']);
        }
    }


    /**
     * @var FlvTag|null
     */
    protected ?FlvTag $currentTag = null;


    protected int $steamStatus = self::FLV_STATE_FLV_HEADER;


    /**
     * 结算 5s 统计窗口，口径与 RTMP 推流一致。
     *
     * @return void
     */
    public function updateDataStats(): void
    {
        $now = microtime(true);
        if ($this->statsWindowTime <= 0) {
            $this->statsWindowBytes = $this->bytesRead;
            $this->statsWindowTime = $now;
            return;
        }
        $elapsed = $now - $this->statsWindowTime;
        if ($elapsed > 0) {
            $this->bytesReadRate = ($this->bytesRead - $this->statsWindowBytes) * 8 / $elapsed;
        }
        $this->statsWindowBytes = $this->bytesRead;
        $this->statsWindowTime = $now;
    }

    /**
     * @param string $data
     * @throws Exception
     * @internal
     */
    public function onStreamData(string $data): void
    {
        //若干秒后没有收到数据断开
        $this->buffer->push($data);
        $this->bytesRead += strlen($data);
        switch ($this->steamStatus) {
            case self::FLV_STATE_FLV_HEADER:
                if ($this->buffer->has(9)) {
                    $this->flvHeader = new FlvHeader($this->buffer->readRaw(9));
                    $this->hasFlvHeader = true;
                    $this->hasAudio = $this->flvHeader->hasAudio;
                    $this->hasVideo = $this->flvHeader->hasVideo;

                    $this->buffer->clear();
                    logger()->info("publisher {path} recv flv header.", ['path' => $this->publishPath]);
                    $this->emit("on_publish_ready");
                    $this->steamStatus = self::FLV_STATE_TAG_HEADER;
                } else {
                    break;
                }
                break;
            default:
                //进入tag flv 处理流程
                $this->flvTagHandler();
                break;
        }

    }

    /**
     * @throws Exception
     */
    public function flvTagHandler(): void
    {
        //若干秒后没有收到数据断开
        switch ($this->steamStatus) {
            case self::FLV_STATE_TAG_HEADER:
                if ($this->buffer->has(15)) {
                    //除去pre tag size 4byte
                    $this->buffer->skip(4);
                    $tag = new FlvTag();
                    $tag->type = $this->buffer->readTinyInt();
                    $tag->dataSize = $this->buffer->readInt24();
                    $tag->timestamp = $this->buffer->readInt24() | $this->buffer->readTinyInt() << 24;
                    $tag->streamId = $this->buffer->readInt24();
                    $this->currentTag = $tag;
                    //进入等待 Data
                    $this->steamStatus = self::FLV_STATE_TAG_DATA;
                } else {
                    break;
                }
                break;
            case self::FLV_STATE_TAG_DATA:
                $curTag = $this->currentTag;
                if ($this->buffer->has($curTag->dataSize)) {
                    $curTag->data = $this->buffer->readRaw($curTag->dataSize);

                    //处理tag
                    $this->onTagEvent();

                    $this->buffer->clear();
                    //进入等待header流程
                    $this->steamStatus = self::FLV_STATE_TAG_HEADER;
                } else {
                    break;
                }
                break;
            default:
                //跑一下看看剩余的数据够不够
                $this->flvTagHandler();
                break;
        }
    }


    /**
     * @throws Exception
     */
    public function onTagEvent(): void
    {
        $tag = $this->currentTag;
        switch ($tag->type) {
            case Flv::SCRIPT_TAG:
                // 传入已有的 buffer，避免再 new 一个 BinaryInputStream 与一次 tag data 切片
                $metaData = Flv::scriptFrameDataRead($this->buffer);
                logger()->info("publisher {path} metaData: " . json_encode($metaData));
                // AMF 数字以 float 反序列化，强类型下需转 int 后再赋值；stereo 为 bool 需换算为声道数
                $this->videoWidth = (int)($metaData['dataObj']['width'] ?? 0);
                $this->videoHeight = (int)($metaData['dataObj']['height'] ?? 0);
                $this->videoFps = $metaData['dataObj']['framerate'] ?? 0;

                $this->audioSamplerate = (int)($metaData['dataObj']['audiosamplerate'] ?? 0);
                $this->audioChannels = isset($metaData['dataObj']['stereo']) ? ($metaData['dataObj']['stereo'] ? 2 : 1) : 1;

                $this->metaDataFrame = new MetaDataFrame($tag->data);
                $this->isMetaData = true;
                $this->emit('on_frame', [$this->metaDataFrame, $this]);
                break;
            case Flv::VIDEO_TAG:
                //视频数据
                $videoFrame = new VideoFrame($tag->data, $tag->timestamp);
                if ($this->videoCodecName === '') {
                    // Enhanced RTMP 的 codecId 恒为 0，不能再用 videoCodec == 0 作为判定条件。
                    // 只在能解析出非空名称时才落库：首帧未必是序列头/可识别帧，
                    // 若把空串写死，后续正确帧就再也不会更新 codec 名。
                    $codecName = $videoFrame->getVideoCodecName();
                    if ($codecName !== '') {
                        $this->videoCodec = $videoFrame->codecId;
                        $this->videoCodecName = $codecName;
                    }
                }

                if ($this->videoFps === 0) {
                    // 探测 fps：首帧起 5s 后采样一次，由全局 fps Timer 结算（见 enableConnectionTimers）
                    $this->videoCount++;
                    $this->videoFpsCountPending = true;
                }

                if ($videoFrame->isHEVC()) {
                    //h265：Enhanced RTMP 与 legacy codecId=12 均由 HEVCPacket 统一解析
                    $hevcPack = $videoFrame->getHEVCPacket();
                    if ($hevcPack->hevcPacketType === HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START) {
                        $this->isHEVCSequence = true;
                        $this->hevcSequenceHeaderFrame = $videoFrame;
                        $set = $hevcPack->getHEVCSequenceParameterSet();
                        $this->videoWidth = $set->width;
                        $this->videoHeight = $set->height;
                        $this->videoProfileName = $set->getHEVCProfileName();
                        $this->videoLevel = $set->level;
                        logger()->info("publisher {path} recv hevc sequence.", ['path' => $this->publishPath]);
                    }

                    if ($this->isHEVCSequence) {
                        if ($videoFrame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
                            && $hevcPack->isCodedFrame()) {
                            $this->gopCacheQueue = [];
                        }

                        if ($hevcPack->hevcPacketType === HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START) {
                            //skip hevc sequence
                        } else {
                            $this->gopCacheQueue[] = $videoFrame;
                        }
                    }
                }

                if ($videoFrame->codecId === VideoFrame::VIDEO_CODEC_ID_AVC) {
                    //h264
                    $avcPack = $videoFrame->getAVCPacket();
                    //read avc
                    if ($avcPack->avcPacketType === AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) {
                        $this->isAVCSequence = true;
                        $this->avcSequenceHeaderFrame = $videoFrame;
                        $specificConfig = $avcPack->getAVCSequenceParameterSet();
                        $this->videoWidth = $specificConfig->width;
                        $this->videoHeight = $specificConfig->height;
                        $this->videoProfileName = $specificConfig->getAVCProfileName();
                        $this->videoLevel = $specificConfig->level;
                        logger()->info("publisher {path} recv avc sequence.", ['path' => $this->publishPath]);
                    }

                    if ($this->isAVCSequence) {
                        if ($videoFrame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
                            &&
                            $avcPack->avcPacketType === AVCPacket::AVC_PACKET_TYPE_NALU) {
                            $this->gopCacheQueue = [];
                        }

                        if ($videoFrame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME
                            &&
                            $avcPack->avcPacketType === AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER) {
                            //skip avc sequence
                        } else {
                            $this->gopCacheQueue[] = $videoFrame;
                        }
                    }
                }

                //数据处理与数据发送
                $this->emit('on_frame', [$videoFrame, $this]);
                //销毁AVC
                $videoFrame->destroy();
                break;
            case Flv::AUDIO_TAG:
                //音频数据
                $audioFrame = new AudioFrame($tag->data, $tag->timestamp);
                if ($this->audioCodec === 0) {
                    $this->audioCodec = $audioFrame->soundFormat;
                    $this->audioCodecName = $audioFrame->getAudioCodecName();
                    $this->audioSamplerate = $audioFrame->getAudioSamplerate();
                    // soundType 取值 0(单声道)/1(立体声)，+1 转换为声道数，避免自增修改 Frame 对象属性
                    $this->audioChannels = $audioFrame->soundType + 1;
                }

                if ($audioFrame->soundFormat === AudioFrame::SOUND_FORMAT_AAC) {
                    $aacPack = $audioFrame->getAACPacket();
                    if ($aacPack->aacPacketType === AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) {
                        $this->isAACSequence = true;
                        $this->aacSequenceHeaderFrame = $audioFrame;
                        $aacSet = $aacPack->getAACSequenceParameterSet();
                        $this->audioProfileName = $aacSet->getAACProfileName();
                        $this->audioSamplerate = $aacSet->sampleRate;
                        // channels 可能为 null，回退默认单声道
                        $this->audioChannels = $aacSet->channels ?? 1;
                        //logger()->info("publisher {path} recv acc sequence.", ['path' => $this->pathIndex]);
                    }

                    if ($this->isAACSequence) {
                        if ($aacPack->aacPacketType == AACPacket::AAC_PACKET_TYPE_SEQUENCE_HEADER) {

                        } else {
                            //音频关键帧缓存
                            $this->gopCacheQueue[] = $audioFrame;
                        }
                    }


                }

                $this->emit('on_frame', [$audioFrame, $this]);
                //logger()->info("rtmpAudioHandler");
                $audioFrame->destroy();
                break;
        }
    }


    /**
     * @param Exception $e
     * @internal
     */
    public function onStreamError(\Exception $e): void
    {
        $this->emit('on_error', [$e]);
        $this->onStreamClose();
    }

    public function onStreamClose(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        $this->buffer = null;
        $this->gopCacheQueue = [];
        if ($this->input instanceof TcpConnection) {
            $this->input->close();
        }

        $this->emit('on_close');
        $this->removeAllListeners();
    }

    public function getPublishPath(): string
    {
        return $this->publishPath;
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

    /**
     * 是否已收到 HEVC 序列头。
     *
     * @return bool
     */
    public function isHEVCSequence(): bool
    {
        return $this->isHEVCSequence;
    }

    /**
     * HEVC 序列头帧（含 hvcC 配置记录）。
     *
     * @return VideoFrame|null
     */
    public function getHEVCSequenceFrame(): ?VideoFrame
    {
        return $this->hevcSequenceHeaderFrame;
    }

    public function hasAudio(): bool
    {
        return $this->hasAudio;
    }

    public function hasVideo(): bool
    {
        return $this->hasVideo;
    }
    public function getGopCacheQueue(int $fromSeq = 0, ?int $lastSentSeq = null): array
    {
        // 单进程 publisher 的 GOP 队列按帧保存、不带 seq 索引，
        // 每次都返回完整队列，因此进度恒为 0（下次仍从队首开始）。
        $lastSentSeq = 0;
        return $this->gopCacheQueue;
    }

    public function getPublishStreamInfo(): array
    {
        return [
            "id"=>$this->id,
            "bytesRead"=>$this->bytesRead,
            "bytesReadRate"=>$this->bytesReadRate,
            "startTimestamp"=>$this->startTimestamp,
            "currentTimestamp"=>timestamp(),
            "publishStreamPath" => $this->publishPath,
            "hasAudio"=>$this->hasAudio,
            "hasVideo"=>$this->hasVideo,
            "videoWidth" => $this->videoWidth,
            "videoHeight" => $this->videoHeight,
            "videoFps" => (int)$this->videoFps,
            "videoCodecName" => $this->videoCodecName,
            "videoProfileName" => $this->videoProfileName,
            "videoLevel" => $this->videoLevel,
            "audioSamplerate" => $this->audioSamplerate,
            "audioChannels" => $this->audioChannels,
            "audioProfileName"=>$this->audioProfileName,
            "audioCodecName" => $this->audioCodecName,
        ];
    }
}
