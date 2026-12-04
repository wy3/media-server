<?php

declare(strict_types=1);

namespace MediaServer\Http;

use Evenement\EventEmitter;
use Workerman\Protocols\Http\Request;

/**
 * HTTP 请求体的持续流封装。
 *
 * 协议层每收到一段原始 chunked 字节就调用 feed()，内部增量解析 chunk 边界，
 * 每解析出一个完整 chunk 立即 emit('data')；0-chunk 时 emit('end')/emit('close')。
 */
class RequestBodyStream extends EventEmitter
{
    private ?Request $request;
    private string $buffer = '';
    private bool $ended = false;

    /** @var list<string> 尚未有 data 监听器时缓存的已解析 chunk */
    private array $pendingChunks = [];

    public function __construct(?Request $request = null, private readonly int $maxBufferSize = 10485760)
    {
        $this->request = $request;
    }

    public function setRequest(?Request $request): void
    {
        $this->request = $request;
    }

    public function getRequest(): ?Request
    {
        return $this->request;
    }

    /**
     * 推入原始 chunked 字节，增量解析并立即把完整 chunk 作为 data 事件发出。
     *
     * @return int 应从 TcpConnection recvBuffer 消费的字节数：
     *             未到终止块时消费全部输入；到终止块时只消费到终止 CRLF，
     *             保留其后的 pipelined 字节给 Workerman 继续解析。
     */
    public function feed(string $data): int
    {
        if ($this->ended || $data === '') {
            return 0;
        }
        $inputLength = \strlen($data);
        if (\strlen($this->buffer) + $inputLength > $this->maxBufferSize) {
            $this->fail(new \RuntimeException('Chunked body exceeds maxPackageSize.'));
            return $inputLength;
        }
        $this->buffer .= $data;
        $consumedFromInput = $inputLength;

        while (true) {
            $lineEnd = \strpos($this->buffer, "\r\n");
            if (false === $lineEnd) {
                return $consumedFromInput;
            }

            $semiPos = \strpos($this->buffer, ';');
            $hexEnd = (false !== $semiPos && $semiPos < $lineEnd) ? $semiPos : $lineEnd;
            $hexStr = \trim(\substr($this->buffer, 0, $hexEnd));
            if ($hexStr === '' || !\ctype_xdigit($hexStr) || isset($hexStr[16])) {
                $this->fail(new \RuntimeException('Invalid chunk size line.'));
                return $consumedFromInput;
            }

            $chunkSize = \hexdec($hexStr);
            if (\is_float($chunkSize)) {
                $this->fail(new \RuntimeException('Chunk size overflow.'));
                return $consumedFromInput;
            }
            $pos = $lineEnd + 2;

            if ($chunkSize === 0) {
                while (true) {
                    $lineEnd = \strpos($this->buffer, "\r\n", $pos);
                    if (false === $lineEnd) {
                        return $consumedFromInput;
                    }
                    if ($lineEnd === $pos) {
                        $total = $lineEnd + 2;
                        $trailing = \strlen($this->buffer) - $total;
                        $consumedFromInput = \max(0, $inputLength - $trailing);
                        $this->buffer = \substr($this->buffer, $total);
                        $this->end();
                        return $consumedFromInput;
                    }
                    $pos = $lineEnd + 2;
                }
            }

            if (\strlen($this->buffer) < $pos + $chunkSize + 2) {
                return $consumedFromInput;
            }
            if (\substr($this->buffer, $pos + $chunkSize, 2) !== "\r\n") {
                $this->fail(new \RuntimeException('Invalid chunk terminator.'));
                return $consumedFromInput;
            }

            $payload = \substr($this->buffer, $pos, $chunkSize);
            $total = $pos + $chunkSize + 2;
            $this->buffer = \substr($this->buffer, $total);
            $this->push($payload);
        }
    }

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
     * 推入一段已经解码好的 body 数据。
     */
    public function push(string $data): void
    {
        if ($this->ended || $data === '') {
            return;
        }
        $listeners = $this->listeners('data');
        if ($listeners === []) {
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

    /**
     * 一次性请求（Content-Length）使用：把 Request 的 body 推出去并结束。
     */
    public function read(): string
    {
        $body = $this->request?->rawBody() ?? '';
        $this->push($body);
        $this->end();
        return $body;
    }
}
