<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 二进制输入流：顺序追加字节，按读游标 _index 向前消费。
 *
 * 用于 TCP 接收缓冲、RTMP chunk 重组、AMF 解码与音视频帧解析。
 * appendRaw/push 只追加数据、不推进 _index，使得「先追加、再顺着读」不会错位。
 */
class BinaryInputStream
{
    protected int $_index = 0;
    protected string $_data = '';

    public function __construct(string $data = "")
    {
        $this->_data = $data;
    }

    public function appendRaw(string $data): void
    {
        $this->_data .= $data;
    }

    public function push(string $data): self
    {
        $this->_data .= $data;
        return $this;
    }

    public function reset(): void
    {
        $this->_index = 0;
    }

    public function skip(int $length): void
    {
        $this->_index += $length;
    }

    public function flush(int $length = -1): string
    {
        if ($length == -1) {
            $d = $this->_data;
            $this->_data = "";
        } else {
            $d = substr($this->_data, 0, $length);
            $this->_data = substr($this->_data, $length);
        }
        $this->_index = 0;
        return $d;
    }

    public function dump(): string
    {
        return $this->_data;
    }

    public function has(int $len): bool
    {
        $pos = $len - 1;
        return isset($this->_data[$this->_index + $pos]);
    }

    public function clear(): void
    {
        $this->_data = substr($this->_data, $this->_index);
        $this->_index = 0;
    }

    public function begin(): self
    {
        $this->_index = 0;
        return $this;
    }

    public function move(int $pos): self
    {
        $this->_index = max(array(0, min(array($pos, strlen($this->_data)))));
        return $this;
    }

    public function end(): self
    {
        $this->_index = strlen($this->_data);
        return $this;
    }

    public function readByte(): int
    {
        if (!isset($this->_data[$this->_index])) {
            throw new \Exception('Buffer underrun at position: ' . $this->_index . '. Trying to fetch 1 bytes');
        }
        $pos = $this->_index;
        $this->_index = $pos + 1;
        return ord($this->_data[$pos]);
    }

    public function readTinyInt(): int
    {
        return $this->readByte();
    }

    public function readInt16(): int
    {
        $pos = $this->_index;
        $this->_index = $pos + 2;
        return (ord($this->_data[$pos]) << 8) | ord($this->_data[$pos + 1]);
    }

    public function readInt16LE(): int
    {
        $pos = $this->_index;
        $this->_index = $pos + 2;
        return ord($this->_data[$pos]) | (ord($this->_data[$pos + 1]) << 8);
    }

    public function readInt24(): int
    {
        $pos = $this->_index;
        $this->_index = $pos + 3;
        return (ord($this->_data[$pos]) << 16)
            | (ord($this->_data[$pos + 1]) << 8)
            | ord($this->_data[$pos + 2]);
    }

    public function readInt(): int
    {
        return $this->readInt16();
    }

    public function readLong(): int
    {
        return $this->readInt32();
    }

    public function readInt32(): int
    {
        return $this->read("N", 4);
    }

    public function readInt32LE(): int
    {
        return $this->read("V", 4);
    }

    public function readDouble(): float
    {
        $pos = $this->_index;
        $this->_index = $pos + 8;
        $result = unpack('E', substr($this->_data, $pos, 8));
        return (float)$result[1];
    }

    public function readBuffer(int $length): string
    {
        if ($length > strlen($this->_data) - $this->_index) {
            throw new \Exception('Buffer underrun at position: ' . $this->_index . '. Trying to fetch ' . $length . ' bytes');
        }
        if ($length === 0) {
            return '';
        }
        return $this->readRaw($length);
    }

    public function isEnd(): bool
    {
        return !isset($this->_data[$this->_index + 1]);
    }

    public function readRaw(int $length = 0): string
    {
        if ($length == 0)
            $length = strlen($this->_data) - $this->_index;
        $datas = substr($this->_data, $this->_index, $length);
        $this->_index += $length;
        return $datas;
    }

    public function readRawRemaining(): string
    {
        return substr($this->_data, $this->_index);
    }

    private function read(string $type, int $size): int
    {
        $m = unpack("$type", substr($this->_data, $this->_index, $size));
        $this->_index += $size;
        return $m[1];
    }

    protected int $tagPos = 0;

    public function tag(): void
    {
        $this->tagPos = $this->_index;
    }

    public function rollBack(): void
    {
        $this->_index = $this->tagPos;
    }
}
