<?php

declare(strict_types=1);

namespace MediaServer\Utils;


use Evenement\EventEmitterInterface;
use Workerman\Connection\TcpConnection;

interface WMChunkStreamInterface extends EventEmitterInterface
{

    public function connection(): ?TcpConnection;

    public function write(string $data): void;

    public function end(?string $data = null): void;

    public function close(): void;

}