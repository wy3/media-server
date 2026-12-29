<?php

declare(strict_types=1);

namespace MediaServer\Rtmp;


use MediaServer\Utils\BinaryInputStream;

/**
 * Trait RtmpHandshakeTrait
 * @package MediaServer\Rtmp
 */
trait RtmpHandshakeTrait
{

    public function onHandShake(): void
    {
        $stream = $this->buffer;
        $state = $this->handshakeState;
        if ($state === RtmpHandshake::RTMP_HANDSHAKE_UNINIT && $stream->has(1)) {
            logger()->info('RTMP_HANDSHAKE_UNINIT');
            $stream->readByte();
            $this->handshakeState = RtmpHandshake::RTMP_HANDSHAKE_C0;
            $state = RtmpHandshake::RTMP_HANDSHAKE_C0;
        }
        if ($state === RtmpHandshake::RTMP_HANDSHAKE_C0 && $stream->has(1536)) {
            logger()->info('RTMP_HANDSHAKE_C0');
            $c1 = $stream->readRaw(1536);
            $s0s1s2 = RtmpHandshake::handshakeGenerateS0S1S2($c1);
            $this->write($s0s1s2);
            $this->handshakeState = RtmpHandshake::RTMP_HANDSHAKE_C1;
            $state = RtmpHandshake::RTMP_HANDSHAKE_C1;
        }
        if ($state === RtmpHandshake::RTMP_HANDSHAKE_C1 && $stream->has(1536)) {
            logger()->info('RTMP_HANDSHAKE_C1');
            $stream->readRaw(1536);
            $this->handshakeState = RtmpHandshake::RTMP_HANDSHAKE_C2;
            $this->chunkState = RtmpChunk::CHUNK_STATE_BEGIN;
        }
    }
}