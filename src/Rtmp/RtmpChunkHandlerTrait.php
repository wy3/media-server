<?php

declare(strict_types=1);

namespace MediaServer\Rtmp;

use \Exception;
use MediaServer\Utils\BinaryStream;

/**
 * Trait RtmpChunkHandlerTrait
 * @package MediaServer\Rtmp
 */
trait RtmpChunkHandlerTrait
{

    /**
     * 解析缓冲区里的 chunk 流，直到数据不足或全部处理完。
     *
     * 与早期实现（每次递归一层处理一个 chunk）相比：
     *  - 迭代推进，不再为每个 chunk 递归一层（chunk=128 时一帧 55 层）；
     *  - basic header 只解析一次（不再 tag/readTinyInt/rollBack 探测后再读一遍）；
     *  - type-3 续传走快速路径：只有一个 basic header，不必重建 message header；
     *  - basic header 长度按真实编码形式计算（0 → 2 字节，1 → 3 字节，其它 → 1 字节），
     *    修掉旧实现把 `$csId` 当下标查 `BASE_HEADER_SIZES` 导致的「多等 1~3 字节」。
     *
     * 数据不足时回滚尚未消费完的 chunk 头并直接返回，等下一次 TCP 数据到达后接着解析。
     *
     * @return void
     */
    public function onChunkData(): void
    {
        /**
         * @var $stream BinaryStream
         */
        $stream = $this->buffer;

        while (true) {
            // 上一条 chunk 的 message header 已解析，只差 payload
            if ($this->chunkState === RtmpChunk::CHUNK_STATE_CHUNK_READY) {
                if (false === $this->onPacketHandler()) {
                    return;
                }
                continue;
            }

            //------------------- basic header（fmt + csid）-------------------
            if (!$stream->has(1)) {
                return;
            }

            $header = $stream->readTinyInt();
            $fmt = $header >> 6;
            $csId = $header & 0x3f;
            $baseHeaderLen = 1;

            if ($csId < 2) {
                // 0 / 1 是「扩展 basic header」标记，需再读 1 / 2 字节
                $need = $csId === 0 ? 1 : 2;
                if (!$stream->has($need)) {
                    // 头部不完整，等下一个数据包；把已读的字节还回去
                    $stream->skip(-1);
                    return;
                }
                if ($csId === 0) {
                    $csId = 64 + $stream->readTinyInt();
                    $baseHeaderLen = 2;
                } else {
                    //小端
                    $csId = 64 + $stream->readInt16LE();
                    $baseHeaderLen = 3;
                }
            }

            //------------------- type-3 续传快速路径 -------------------
            // 默认 128B chunk 下一个 7KB 消息 = 1 个头 + 54 个 type-3，
            // 这里跳过「找包 → 重建 message header → 状态机分发」的整条链路。
            if ($fmt === RtmpChunk::CHUNK_TYPE_3) {
                $p = $this->allPackets[$csId] ?? null;
                if (
                    $p !== null
                    && $p->bytesRead > 0               // 必须是「已开始的 message」的续传
                    && $p->bytesRead < $p->length
                    && $p->bytesRead % $this->inChunkSize === 0   // 必须落在 chunk 边界
                ) {
                    $remain = $p->length - $p->bytesRead;
                    $size = $remain < $this->inChunkSize ? $remain : $this->inChunkSize;

                    $hasExtTimestamp = $p->timestamp === RtmpPacket::MAX_TIMESTAMP;
                    $need = $hasExtTimestamp ? $size + 4 : $size;
                    if (!$stream->has($need)) {
                        $stream->skip(-$baseHeaderLen);
                        return;
                    }
                    if ($hasExtTimestamp) {
                        $stream->readInt32();
                        $p->hasExtTimestamp = true;
                    }

                    $p->payload .= $stream->readRaw($size);
                    $p->bytesRead += $size;
                    $p->chunkType = RtmpChunk::CHUNK_TYPE_3;
                    $p->state = RtmpPacket::PACKET_STATE_PAYLOAD;

                    if ($p->bytesRead === $p->length) {
                        // 消息组装完成，交给业务层
                        $this->currentPacket = $p;
                        $this->chunkState = RtmpChunk::CHUNK_STATE_BEGIN;
                        $this->rtmpHandler($p);
                        $p->free();
                    }
                    continue;
                }
            }

            //------------------- message header -------------------
            $msgHeaderLen = RtmpChunk::MSG_HEADER_SIZES[$fmt];
            if ($msgHeaderLen > 0 && !$stream->has($msgHeaderLen)) {
                $stream->skip(-$baseHeaderLen);
                return;
            }

            //找出当前的流所属的包
            $p = $this->allPackets[$csId] ?? null;
            if ($p === null) {
                logger()->info("new packet csid {$csId}");
                $p = new RtmpPacket();
                $p->chunkStreamId = $csId;
                $this->allPackets[$csId] = $p;
            }

            //set fmt
            $p->chunkType = $fmt;
            $p->baseHeaderLen = $baseHeaderLen;
            //更新长度数据
            $p->chunkHeaderLen = $baseHeaderLen + $msgHeaderLen;
            $p->msgHeaderLen = $msgHeaderLen;

            $this->currentPacket = $p;
            $this->chunkState = RtmpChunk::CHUNK_STATE_CHUNK_READY;

            if ($p->chunkType === RtmpChunk::CHUNK_TYPE_3) {
                //直接进入判断是否需要读取扩展时间戳的流程
                $p->state = RtmpPacket::PACKET_STATE_EXT_TIMESTAMP;
            } else {
                //当前包的状态初始化
                $p->state = RtmpPacket::PACKET_STATE_MSG_HEADER;
            }
        }
    }


    /**
     * @param $packet
     * @return string
     */
    public function rtmpChunksCreate(RtmpPacket &$packet): string
    {
        $baseHeader = $this->rtmpChunkBasicHeaderCreate($packet->chunkType, $packet->chunkStreamId);
        $baseHeader3 = $this->rtmpChunkBasicHeaderCreate(RtmpChunk::CHUNK_TYPE_3, $packet->chunkStreamId);

        $msgHeader = $this->rtmpChunkMessageHeaderCreate($packet);

        $useExtendedTimestamp = $packet->timestamp >= RtmpPacket::MAX_TIMESTAMP;

        $timestampBin = pack('N', $packet->timestamp);
        $out = $baseHeader . $msgHeader;
        if ($useExtendedTimestamp) {
            $out .= $timestampBin;
        }

        //读取payload
        $readOffset = 0;
        $chunkSize = $this->outChunkSize;
        while ($remain = $packet->length - $readOffset) {

            $size = min($remain, $chunkSize);
            //logger()->debug("rtmpChunksCreate remain {$remain} size {$size}");
            $out .= substr($packet->payload, $readOffset, $size);
            $readOffset += $size;
            if ($readOffset < $packet->length) {
                //payload 还没读取完
                $out .= $baseHeader3;
                if ($useExtendedTimestamp) {
                    $out .= $timestampBin;
                }
            }

        }

        return $out;
    }


    /**
     * @param $fmt
     * @param $cid
     */
    public function rtmpChunkBasicHeaderCreate(int $fmt, int $cid): string
    {
        if ($cid >= 64 + 255) {
            //cid 小端字节序
            return pack('CS', $fmt << 6 | 1, $cid - 64);
        } elseif ($cid >= 64) {
            return pack('CC', $fmt << 6 | 0, $cid - 64);
        } else {
            return pack('C', $fmt << 6 | $cid);
        }
    }


    /**
     * @param $packet RtmpPacket
     */
    public function rtmpChunkMessageHeaderCreate(RtmpPacket $packet): string
    {
        $out = "";
        if ($packet->chunkType <= RtmpChunk::CHUNK_TYPE_2) {
            //timestamp
            $out .= substr(pack('N', $packet->timestamp >= RtmpPacket::MAX_TIMESTAMP ? RtmpPacket::MAX_TIMESTAMP : $packet->timestamp), 1, 3);
        }

        if ($packet->chunkType <= RtmpChunk::CHUNK_TYPE_1) {
            //payload len and stream type
            $out .= substr(pack('N', $packet->length), 1, 3);
            //stream type
            $out .= pack('C', $packet->type);
        }

        if ($packet->chunkType == RtmpChunk::CHUNK_TYPE_0) {
            //stream id  小端字节序
            $out .= pack('L', $packet->streamId);
        }

        //logger()->debug("rtmpChunkMessageHeaderCreate " . bin2hex($out));

        return $out;
    }


    public function sendACK(int $size): void
    {
        $buf = hex2bin('02000000000004030000000000000000');
        $buf = substr_replace($buf, pack('N', $size), 12);
        $this->write($buf);
    }

    public function sendWindowACK(int $size): void
    {
        $buf = hex2bin('02000000000004050000000000000000');
        $buf = substr_replace($buf, pack('N', $size), 12);
        $this->write($buf);
    }

    public function setPeerBandwidth(int $size, int $type): void
    {
        $buf = hex2bin('0200000000000506000000000000000000');
        $buf = substr_replace($buf, pack('NC', $size, $type), 12);
        $this->write($buf);

    }

    public function setChunkSize(int $size): void
    {
        $buf = hex2bin('02000000000004010000000000000000');
        $buf = substr_replace($buf, pack('N', $size), 12);
        $this->write($buf);
    }


}