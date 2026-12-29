<?php

declare(strict_types=1);

namespace MediaServer\Rtmp;


use MediaServer\Utils\BinaryInputStream;


/**
 * Trait RtmpPacketTrait
 * @package MediaServer\Rtmp
 */
trait RtmpPacketTrait
{

    public function onPacketHandler(): bool
    {
        $stream = $this->buffer;
        /** @var RtmpPacket $p */
        $p = $this->currentPacket;
        $state = $p->state;
        if ($state === RtmpPacket::PACKET_STATE_MSG_HEADER) {
            if (!$stream->has($p->msgHeaderLen)) {
                return false;
            }
            switch ($p->chunkType) {
                case RtmpChunk::CHUNK_TYPE_3:
                    break;
                case RtmpChunk::CHUNK_TYPE_2:
                    $p->timestamp = $stream->readInt24();
                    break;
                case RtmpChunk::CHUNK_TYPE_1:
                    $p->timestamp = $stream->readInt24();
                    $p->length = $stream->readInt24();
                    $p->type = $stream->readTinyInt();
                    break;
                case RtmpChunk::CHUNK_TYPE_0:
                    $p->timestamp = $stream->readInt24();
                    $p->length = $stream->readInt24();
                    $p->type = $stream->readTinyInt();
                    $p->streamId = $stream->readInt32LE();
                    break;
            }
            if ($p->chunkType == RtmpChunk::CHUNK_TYPE_0) {
                $p->hasAbsTimestamp = true;
            }
            $p->state = RtmpPacket::PACKET_STATE_EXT_TIMESTAMP;
            $state = RtmpPacket::PACKET_STATE_EXT_TIMESTAMP;
        }
        if ($state === RtmpPacket::PACKET_STATE_EXT_TIMESTAMP) {
            if ($p->timestamp === RtmpPacket::MAX_TIMESTAMP) {
                if ($stream->has(4)) {
                    $extTimestamp = $stream->readInt32();
                    logger()->info("chunk has ext timestamp {$extTimestamp}");
                    $p->hasExtTimestamp = true;
                } else {
                    return false;
                }
            } else {
                $extTimestamp = $p->timestamp;
            }
            if ($p->bytesRead == 0) {
                if ($p->chunkType == RtmpChunk::CHUNK_TYPE_0) {
                    $p->clock = $extTimestamp;
                } else {
                    $p->clock += $extTimestamp;
                }
            }
            $p->state = RtmpPacket::PACKET_STATE_PAYLOAD;
            $state = RtmpPacket::PACKET_STATE_PAYLOAD;
        }
        if ($state === RtmpPacket::PACKET_STATE_PAYLOAD) {
            $remain = $p->length - $p->bytesRead;
            $size = $remain < $this->inChunkSize ? $remain : $this->inChunkSize;
            if ($size > 0) {
                if ($stream->has($size)) {
                    $p->buffer->appendRaw($stream->readRaw($size));
                    $p->bytesRead += $size;
                } else {
                    return false;
                }
            }
            if ($p->isReady()) {
                $this->chunkState = RtmpChunk::CHUNK_STATE_BEGIN;
                $this->rtmpHandler($p);
                $p->free();
            } elseif (0 === $p->bytesRead % $this->inChunkSize) {
                $this->chunkState = RtmpChunk::CHUNK_STATE_BEGIN;
            }
        }
        return true;
    }
}