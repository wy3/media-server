<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 二进制输出流：只追加字节，不维护读游标。
 *
 * 用于 AMF 序列化输出与待发送的消息体组装。
 */
class BinaryOutputStream
{
    private string $_data = '';

    public function __construct(string $data = "")
    {
        $this->_data = $data;
    }

    public function appendRaw(string $data): void
    {
        $this->_data .= $data;
    }

    public function writeByte(int|string|bool $value): void
    {
        if ($value === true) $value = 1;
        elseif ($value === false) $value = 0;
        $this->_data .= is_int($value) ? chr($value) : $value;
    }

    public function writeBuffer(string $data): void
    {
        $this->_data .= $data;
    }

    public function writeInt16(int $value): void
    {
        $this->_data .= pack("n", $value);
    }

    public function writeInt16LE(int $value): void
    {
        $this->_data .= pack("v", $value);
    }

    public function writeInt(int $value): void
    {
        $this->_data .= pack("n", $value);
    }

    public function writeLong(int $value): void
    {
        $this->_data .= pack("N", $value);
    }

    public function writeInt24(int $value): void
    {
        $this->_data .= substr(pack("N", $value), 1);
    }

    public function writeInt32(int $value): void
    {
        $this->_data .= pack("N", $value);
    }

    public function writeDouble(float $value): void
    {
        $this->_data .= pack("E", $value);
    }

    public function writeInt32LE(int $value): void
    {
        $this->_data .= pack("V", $value);
    }

    public function write(string $value): void
    {
        $this->_data .= $value;
    }

    public function flush(): string
    {
        $d = $this->_data;
        $this->_data = '';
        return $d;
    }

    public function dump(): string
    {
        return $this->_data;
    }

    public function getRawData(): string
    {
        return $this->_data;
    }
}
