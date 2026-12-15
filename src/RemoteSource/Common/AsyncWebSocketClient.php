<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

/**
 * 极简异步 WebSocket 客户端（客户端视角）。
 *
 * 只实现拉 FLV 所需能力：
 *   - ws:// 与 wss://
 *   - HTTP Upgrade 握手与 Sec-WebSocket-Accept 校验
 *   - 服务端→客户端 unmasked 帧解析（binary / continuation / ping / pong / close）
 *   - 自定义请求头（token 等）
 *
 * Workerman 自带 Ws/Websocket 协议是服务端视角（要求客户端帧 masked），
 * 不能直接用于客户端解析服务端下发的帧，所以这里单独实现。
 */
final class AsyncWebSocketClient
{
    /** @var resource|null */
    private $socket = null;

    private string $buffer = '';
    private bool $connected = false;
    private bool $handshaken = false;
    private bool $closed = false;
    private string $host = '';
    private int $port = 80;
    private string $path = '/';
    private string $secKey = '';
    private string $fragment = '';
    private int $timer = 0;
    private float $lastActivity = 0;

    /** @var callable|null */
    private $onData = null;
    /** @var callable|null */
    private $onOpen = null;
    /** @var callable|null */
    private $onClose = null;
    /** @var callable|null */
    private $onError = null;

    public function __construct(
        private readonly string $url,
        /** @var array<string, string> */
        private readonly array $headers = [],
        private readonly float $connectTimeout = 5.0,
        private readonly float $readTimeout = 15.0,
        private readonly int $maxFrameBytes = 16777216,
        private readonly string $proxyUrl = ''
    ) {
    }

    public function onData(callable $fn): void { $this->onData = $fn; }
    public function onOpen(callable $fn): void { $this->onOpen = $fn; }
    public function onClose(callable $fn): void { $this->onClose = $fn; }
    public function onError(callable $fn): void { $this->onError = $fn; }

    public function start(): void
    {
        $parts = parse_url($this->url);
        if (!is_array($parts) || !isset($parts['host'])) {
            $this->fail('bad url');
            return;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? 'ws'));
        if (!in_array($scheme, ['ws', 'wss'], true)) {
            $this->fail('unsupported scheme');
            return;
        }
        $this->host = (string)$parts['host'];
        $this->port = (int)($parts['port'] ?? ($scheme === 'wss' ? 443 : 80));
        $this->path = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $this->path .= '?' . $parts['query'];
        }
        $this->secKey = base64_encode(random_bytes(16));

        $proxy = $this->proxyUrl !== '' ? parse_url($this->proxyUrl) : false;
        $useProxy = is_array($proxy) && isset($proxy['host']);
        $connectHost = $useProxy ? (string)$proxy['host'] : $this->host;
        $connectPort = $useProxy ? (int)($proxy['port'] ?? 80) : $this->port;

        $remote = ($scheme === 'wss' && !$useProxy ? 'ssl://' : 'tcp://') . $connectHost . ':' . $connectPort;
        $context = stream_context_create(['ssl' => ['peer_name' => $this->host]]);
        $socket = @stream_socket_client($remote, $errno, $errstr, 0, STREAM_CLIENT_ASYNC_CONNECT, $context);
        if ($socket === false) {
            $this->fail($errstr !== '' ? $errstr : 'connect failed');
            return;
        }
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->lastActivity = microtime(true);

        $loop = \Workerman\Worker::getEventLoop();
        $loop->onWritable($socket, function () use ($loop, $socket, $scheme, $useProxy, $proxy): void {
            $loop->offWritable($socket);
            if ($this->closed) {
                return;
            }
            if (stream_socket_get_name($socket, true) === false) {
                $this->fail('connect failed');
                return;
            }

            // wss 走 HTTP CONNECT 代理时，先升级 TLS
            if ($scheme === 'wss' && $useProxy) {
                if (!$this->proxyConnect($socket, $proxy)) {
                    return;
                }
            }

            $this->sendHandshake($socket, $useProxy, $proxy);
            $loop->onReadable($socket, $this->onReadable(...));
        });

        $this->timer = \Workerman\Timer::add(0.5, function (): void {
            if ($this->closed) {
                return;
            }
            $now = microtime(true);
            if (!$this->connected && ($now - $this->lastActivity) > $this->connectTimeout) {
                $this->fail('connect timeout');
                return;
            }
            if ($this->connected && ($now - $this->lastActivity) > $this->readTimeout) {
                $this->fail('read timeout');
            }
        });
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->timer > 0) {
            \Workerman\Timer::del($this->timer);
            $this->timer = 0;
        }
        if ($this->socket !== null) {
            $loop = \Workerman\Worker::getEventLoop();
            $loop?->offReadable($this->socket);
            $loop?->offWritable($this->socket);
            fclose($this->socket);
            $this->socket = null;
        }
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
    }

    private function sendHandshake($socket, bool $useProxy, $proxy): void
    {
        $req = "GET {$this->path} HTTP/1.1\r\n";
        $req .= 'Host: ' . $this->host . ($this->port === 80 || $this->port === 443 ? '' : ':' . $this->port) . "\r\n";
        $req .= "Upgrade: websocket\r\nConnection: Upgrade\r\n";
        $req .= 'Sec-WebSocket-Key: ' . $this->secKey . "\r\n";
        $req .= "Sec-WebSocket-Version: 13\r\n";
        $req .= "User-Agent: media-server-relay-ws/1.0\r\n";
        if ($useProxy && is_array($proxy) && isset($proxy['user'])) {
            $auth = base64_encode(rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? '')));
            $req .= 'Proxy-Authorization: Basic ' . $auth . "\r\n";
        }
        foreach ($this->headers as $name => $value) {
            $req .= $name . ': ' . $value . "\r\n";
        }
        $req .= "\r\n";
        fwrite($socket, $req);
    }

    private function onReadable(): void
    {
        if ($this->socket === null || $this->closed) {
            return;
        }
        $data = fread($this->socket, 65536);
        if ($data === false || $data === '') {
            if (feof($this->socket)) {
                $this->fail('remote closed');
            }
            return;
        }
        $this->lastActivity = microtime(true);
        $this->buffer .= $data;

        if (!$this->handshaken) {
            $pos = strpos($this->buffer, "\r\n\r\n");
            if ($pos === false) {
                if (strlen($this->buffer) > 65536) {
                    $this->fail('handshake too large');
                }
                return;
            }
            $head = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 4);
            if (!preg_match('~^HTTP/\d\.\d\s+101\b~', $head)) {
                $this->fail('websocket handshake failed: ' . str_replace("\r\n", ' ', substr($head, 0, 200)));
                return;
            }
            $expected = base64_encode(sha1($this->secKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            if (!preg_match('~Sec-WebSocket-Accept:\s*([^\r\n]+)~i', $head, $m) || trim($m[1]) !== $expected) {
                $this->fail('websocket accept mismatch');
                return;
            }
            $this->handshaken = true;
            $this->connected = true;
            if ($this->onOpen !== null) {
                ($this->onOpen)();
            }
        }

        $this->parseFrames();
    }

    private function parseFrames(): void
    {
        while (strlen($this->buffer) >= 2) {
            $first = ord($this->buffer[0]);
            $second = ord($this->buffer[1]);
            $fin = ($first & 0x80) !== 0;
            $opcode = $first & 0x0f;
            $masked = ($second & 0x80) !== 0; // 服务端发给客户端理论上不 mask，但兼容异常实现
            $len = $second & 0x7f;
            $offset = 2;

            if ($len === 126) {
                if (strlen($this->buffer) < $offset + 2) return;
                $len = unpack('n', substr($this->buffer, $offset, 2))[1];
                $offset += 2;
            } elseif ($len === 127) {
                if (strlen($this->buffer) < $offset + 8) return;
                $hi = unpack('N', substr($this->buffer, $offset, 4))[1];
                $lo = unpack('N', substr($this->buffer, $offset + 4, 4))[1];
                if ($hi > 0) {
                    $this->fail('frame too large');
                    return;
                }
                $len = $lo;
                $offset += 8;
            }
            $mask = '';
            if ($masked) {
                if (strlen($this->buffer) < $offset + 4) return;
                $mask = substr($this->buffer, $offset, 4);
                $offset += 4;
            }
            if ($len > $this->maxFrameBytes) {
                $this->fail('frame too large');
                return;
            }
            if (strlen($this->buffer) < $offset + $len) {
                return;
            }
            $payload = substr($this->buffer, $offset, $len);
            $this->buffer = substr($this->buffer, $offset + $len);
            if ($masked) {
                $key = str_repeat($mask, (int)ceil($len / 4));
                $payload = $payload ^ substr($key, 0, $len);
            }

            if ($opcode === 0x9) { // ping -> pong
                $this->sendFrame(0xa, $payload);
                continue;
            }
            if ($opcode === 0xa) { // pong
                continue;
            }
            if ($opcode === 0x8) { // close
                $this->fail('websocket closed by remote');
                return;
            }
            if ($opcode === 0x0 || $opcode === 0x1 || $opcode === 0x2) {
                $this->fragment .= $payload;
                if (strlen($this->fragment) > $this->maxFrameBytes) {
                    $this->fail('message too large');
                    return;
                }
                if ($fin) {
                    $message = $this->fragment;
                    $this->fragment = '';
                    if ($this->onData !== null && $message !== '') {
                        ($this->onData)($message);
                    }
                }
                continue;
            }
            $this->fail('bad websocket opcode ' . $opcode);
            return;
        }
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        if ($this->socket === null || $this->closed) {
            return;
        }
        $len = strlen($payload);
        $head = chr(0x80 | $opcode);
        if ($len < 126) {
            $head .= chr(0x80 | $len); // 客户端帧必须 mask
        } elseif ($len < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $head .= chr(0x80 | 127) . pack('NN', 0, $len);
        }
        $mask = random_bytes(4);
        $key = str_repeat($mask, (int)ceil($len / 4));
        fwrite($this->socket, $head . $mask . ($payload ^ substr($key, 0, $len)));
    }

    private function proxyConnect($socket, $proxy): bool
    {
        $connect = "CONNECT {$this->host}:{$this->port} HTTP/1.1\r\n";
        $connect .= 'Host: ' . $this->host . ':' . $this->port . "\r\n";
        if (is_array($proxy) && isset($proxy['user'])) {
            $auth = base64_encode(rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? '')));
            $connect .= 'Proxy-Authorization: Basic ' . $auth . "\r\n";
        }
        $connect .= "Proxy-Connection: keep-alive\r\n\r\n";
        fwrite($socket, $connect);
        $head = '';
        while (strpos($head, "\r\n\r\n") === false && strlen($head) < 65536) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $head .= $chunk;
        }
        if (!preg_match('~^HTTP/\d\.\d\s+200\b~', $head)) {
            $this->fail('proxy CONNECT failed');
            return false;
        }
        stream_set_blocking($socket, true);
        $ok = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        stream_set_blocking($socket, false);
        if ($ok !== true) {
            $this->fail('proxy TLS handshake failed');
            return false;
        }
        return true;
    }

    private function fail(string $reason): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->onError !== null) {
            ($this->onError)($reason);
        }
        $this->close();
    }
}
