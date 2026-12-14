<?php

declare(strict_types=1);

namespace MediaServer\Http;

use Evenement\EventEmitter;

/**
 * 可推入的字节流：把外部写入的字节转换为 data 事件。
 *
 * 作为 FlvPublisherStream 的输入源：后者要求 EventEmitter，并监听
 * data / error / close 三个事件。HTTP chunked 与 WS 二进制帧都写入本流，
 * 区别只在字节从哪里来（RequestBodyStream 负责解析 chunked）。
 */
class PushInputStream extends EventEmitter
{
    protected bool $ended = false;

    /** @var list<string> 尚未有 data 监听器时缓存的已写入数据 */
    private array $pendingChunks = [];

    public function on($event, callable $listener)
    {
        $result = parent::on($event, $listener);
        if ($event === 'data' && $this->pendingChunks !== []) {
            foreach ($this->pendingChunks as $chunk) {
                $this->emit('data', [$chunk]);
            }
            $this->pendingChunks = [];
        }
        return $result;
    }

    /**
     * 写入一段已解码的字节，立即 emit('data')。
     */
    public function push(string $data): void
    {
        if ($this->ended || $data === '') {
            return;
        }
        if ($this->listeners('data') === []) {
            $this->pendingChunks[] = $data;
            return;
        }
        $this->emit('data', [$data]);
    }

    public function end(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        $this->emit('end');
        $this->emit('close');
    }

    public function fail(\Throwable $e): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        $this->emit('error', [$e]);
        $this->emit('close');
    }

    public function isEnded(): bool
    {
        return $this->ended;
    }
}
