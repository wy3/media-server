<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

/**
 * 非阻塞 HTTP 客户端：解析状态行、响应头和流式响应体。
 */
final class AsyncHttpClient
{
    /** @var resource|null */
    private $socket = null;

    private string $buffer = '';
    private bool $connected = false;
    private bool $closed = false;
    private int $statusCode = 0;
    private string $statusReason = '';
    /** @var array<string, string> */
    private array $responseHeaders = [];
    private bool $headersDone = false;
    private bool $chunked = false;
    private int $contentLength = -1;
    private int $bodyBytes = 0;
    /** @var callable|null */
    private $onData = null;
    /** @var callable|null */
    private $onHeaders = null;
    /** @var callable|null */
    private $onEnd = null;
    /** @var callable|null */
    private $onClose = null;
    /** @var callable|null */
    private $onError = null;
    private int $timer = 0;
    private float $lastActivity = 0;
    private string $proxyUrl = '';

    public function __construct(
        private readonly string $url,
        /** @var array<string, string> */
        private readonly array $headers = [],
        private readonly float $connectTimeout = 5.0,
        private readonly float $readTimeout = 15.0,
        private readonly int $maxHeaderBytes = 65536,
        private readonly bool $requireFlvContentType = false,
        string $proxyUrl = ''
    ) {
        $this->proxyUrl = $proxyUrl;
    }

    public function onData(callable $fn): void
    {
        $this->onData = $fn;
    }

    public function onHeaders(callable $fn): void
    {
        $this->onHeaders = $fn;
    }

    public function onClose(callable $fn): void
    {
        $this->onClose = $fn;
    }

    public function onEnd(callable $fn): void
    {
        $this->onEnd = $fn;
    }

    public function onError(callable $fn): void
    {
        $this->onError = $fn;
    }

    /** @var string GET 请求的目标 URL（代理时用绝对形式） */
    private string $requestTarget = '';

    private int $connectStage = 0; // 0=TCP连接中 1=等待CONNECT响应 2=正常HTTP响应

    public function start(): void
    {
        $parts = parse_url($this->url);
        if (!is_array($parts) || !isset($parts['host'])) {
            $this->fail('bad url');
            return;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $this->fail('unsupported scheme');
            return;
        }
        $host = (string)$parts['host'];
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $proxy = $this->proxyUrl !== '' ? parse_url($this->proxyUrl) : false;
        $useProxy = is_array($proxy) && isset($proxy['host']);
        $connectHost = $useProxy ? (string)$proxy['host'] : $host;
        $connectPort = $useProxy ? (int)($proxy['port'] ?? 80) : $port;

        // 请求目标：HTTP 走代理用绝对 URL；HTTPS 走代理先 CONNECT，之后用 origin-form
        $originPath = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $originPath .= '?' . $parts['query'];
        }
        $this->requestTarget = ($useProxy && $scheme === 'http')
            ? $scheme . '://' . $host . ($port === 80 ? '' : ':' . $port) . $originPath
            : $originPath;

        // 直连 HTTPS 用 ssl://；走代理时先连 TCP，CONNECT 成功后再升级 TLS
        $remote = (!$useProxy && $scheme === 'https' ? 'ssl://' : 'tcp://') . $connectHost . ':' . $connectPort;
        $context = stream_context_create([
            'ssl' => ['peer_name' => $host],
        ]);
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            0,
            STREAM_CLIENT_ASYNC_CONNECT,
            $context
        );
        if ($socket === false) {
            $this->fail($errstr !== '' ? $errstr : 'connect failed');
            return;
        }
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->lastActivity = microtime(true);
        $this->connectStage = 0;
        $loop = \Workerman\Worker::getEventLoop();
        $loop->onWritable($socket, function () use ($loop, $socket, $parts, $host, $port, $useProxy, $proxy, $scheme): void {
            $loop->offWritable($socket);
            if ($this->connected || $this->closed) {
                return;
            }
            $peer = stream_socket_get_name($socket, true);
            if ($peer === false) {
                $this->fail('connect failed');
                return;
            }
            $this->lastActivity = microtime(true);

            if ($useProxy && $scheme === 'https') {
                // 发 CONNECT，等待 200 后再做 TLS 握手和 HTTP 请求
                $connect = "CONNECT {$host}:{$port} HTTP/1.1\r\n";
                $connect .= 'Host: ' . $host . ':' . $port . "\r\n";
                if (is_array($proxy) && isset($proxy['user'])) {
                    $auth = base64_encode(rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? '')));
                    $connect .= 'Proxy-Authorization: Basic ' . $auth . "\r\n";
                }
                $connect .= "Proxy-Connection: keep-alive\r\n\r\n";
                fwrite($socket, $connect);
                $this->connectStage = 1;
                $loop->onReadable($socket, $this->onProxyConnect(...));
                return;
            }

            $this->connected = true;
            $this->connectStage = 2;
            $this->sendHttpRequest($socket, $host, $port, $useProxy, $proxy);
            $loop->onReadable($socket, $this->onReadable(...));
        });
        $this->timer = \Workerman\Timer::add(0.5, function (): void {
            if ($this->closed) {
                return;
            }
            $now = microtime(true);
            if ($this->connectStage === 0 && ($now - $this->lastActivity) > $this->connectTimeout) {
                $this->fail('connect timeout');
                return;
            }
            if ($this->connected && ($now - $this->lastActivity) > $this->readTimeout) {
                $this->fail('read timeout');
            }
        });
    }

    /**
     * 发送 HTTP GET 请求行和头。
     *
     * @param resource $socket
     * @param array<string, mixed>|false $proxy
     */
    private function sendHttpRequest($socket, string $host, int $port, bool $useProxy, $proxy): void
    {
        $request = 'GET ' . $this->requestTarget . " HTTP/1.1\r\n";
        $request .= 'Host: ' . $host . ($port === 80 || $port === 443 ? '' : ':' . $port) . "\r\n";
        $request .= "User-Agent: media-server-relay/1.0\r\n";
        $request .= "Accept: */*\r\n";
        $request .= "Connection: keep-alive\r\n";
        if ($useProxy && is_array($proxy) && isset($proxy['user'])) {
            $auth = base64_encode(rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? '')));
            $request .= 'Proxy-Authorization: Basic ' . $auth . "\r\n";
        }
        foreach ($this->headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        $request .= "\r\n";
        fwrite($socket, $request);
    }

    /**
     * 处理 HTTP 代理 CONNECT 响应；成功后升级 TLS 并切到正常 HTTP 读取。
     */
    private function onProxyConnect(): void
    {
        if ($this->socket === null || $this->closed) {
            return;
        }
        $data = fread($this->socket, 4096);
        if ($data === false || $data === '') {
            return;
        }
        $this->lastActivity = microtime(true);
        // CONNECT 响应可能和后续 TLS 数据混在一起，先只解析头部
        $pos = strpos($data, "\r\n\r\n");
        if ($pos === false) {
            $this->buffer .= $data;
            return;
        }
        $head = substr($data, 0, $pos);
        $rest = substr($data, $pos + 4);
        if (!preg_match('~^HTTP/\d\.\d\s+200\b~', $head)) {
            $this->fail('proxy CONNECT failed: ' . str_replace("\r\n", ' ', $head));
            return;
        }
        $parts = parse_url($this->url);
        $host = (string)($parts['host'] ?? '');
        $loop = \Workerman\Worker::getEventLoop();
        $loop->offReadable($this->socket);
        // CONNECT 隧道建立后还没有 TLS 数据；非阻塞 socket 上 enable_crypto 会返回 false，
        // 这里临时切回阻塞完成握手（单个连接一次，耗时很短），成功后恢复非阻塞。
        stream_set_blocking($this->socket, true);
        $ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        stream_set_blocking($this->socket, false);
        if ($ok !== true) {
            $this->fail('proxy TLS handshake failed');
            return;
        }
        $this->connected = true;
        $this->connectStage = 2;
        $this->sendHttpRequest($this->socket, $host, (int)($parts['port'] ?? 443), true, parse_url($this->proxyUrl));
        if ($rest !== '') {
            $this->buffer .= $rest;
            $this->parseBody();
        }
        $loop->onReadable($this->socket, $this->onReadable(...));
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

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function statusReason(): string
    {
        return $this->statusReason;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->responseHeaders;
    }

    private function onReadable(): void
    {
        if ($this->socket === null || $this->closed) {
            return;
        }
        $data = fread($this->socket, 65536);
        if ($data === false || $data === '') {
            if (feof($this->socket)) {
                $this->complete();
            }
            return;
        }
        $this->lastActivity = microtime(true);
        $this->buffer .= $data;
        if (!$this->headersDone) {
            $this->parseHeaders();
            if (!$this->headersDone) {
                if (strlen($this->buffer) > $this->maxHeaderBytes) {
                    $this->fail('headers too large');
                }
                return;
            }
        }
        $this->parseBody();
    }

    private function parseHeaders(): void
    {
        $pos = strpos($this->buffer, "\r\n\r\n");
        if ($pos === false) {
            return;
        }
        $head = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos + 4);
        $lines = explode("\r\n", $head);
        $status = array_shift($lines) ?? '';
        if (!preg_match('~^HTTP/\d\.\d\s+(\d{3})(?:\s+(.*))?$~', $status, $m)) {
            $this->fail('bad status line');
            return;
        }
        $this->statusCode = (int)$m[1];
        $this->statusReason = trim((string)($m[2] ?? ''));
        foreach ($lines as $line) {
            $p = strpos($line, ':');
            if ($p === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $p)));
            $this->responseHeaders[$name] = trim(substr($line, $p + 1));
        }
        if ($this->statusCode < 200 || $this->statusCode >= 300) {
            $this->fail('http status ' . $this->statusCode . ' ' . $this->statusReason);
            return;
        }
        $contentType = strtolower($this->responseHeaders['content-type'] ?? '');
        if ($this->requireFlvContentType
            && !str_contains($contentType, 'video/x-flv')
            && !str_contains($contentType, 'application/octet-stream')) {
            $this->fail('unexpected content-type: ' . $contentType);
            return;
        }
        $te = strtolower($this->responseHeaders['transfer-encoding'] ?? '');
        $this->chunked = str_contains($te, 'chunked');
        if (!$this->chunked && isset($this->responseHeaders['content-length'])) {
            $this->contentLength = (int)$this->responseHeaders['content-length'];
        }        $this->headersDone = true;
        if ($this->onHeaders !== null) {
            ($this->onHeaders)($this->statusCode, $this->responseHeaders);
        }
    }

    private function parseBody(): void
    {
        if ($this->chunked) {
            while (true) {
                $lineEnd = strpos($this->buffer, "\r\n");
                if ($lineEnd === false) {
                    return;
                }
                $semi = strpos($this->buffer, ';', 0);
                $hexEnd = ($semi !== false && $semi < $lineEnd) ? $semi : $lineEnd;
                $hex = trim(substr($this->buffer, 0, $hexEnd));
                if ($hex === '' || !ctype_xdigit($hex)) {
                    $this->fail('bad chunk size');
                    return;
                }
                $size = hexdec($hex);
                $pos = $lineEnd + 2;
                if ($size === 0) {
                    $this->complete();
                    return;
                }
                if (strlen($this->buffer) < $pos + $size + 2) {
                    return;
                }
                if (substr($this->buffer, $pos + $size, 2) !== "\r\n") {
                    $this->fail('bad chunk terminator');
                    return;
                }
                $payload = substr($this->buffer, $pos, $size);
                $this->buffer = substr($this->buffer, $pos + $size + 2);
                $this->bodyBytes += $size;
                if ($this->onData !== null) {
                    ($this->onData)($payload);
                }
            }
        }
        if ($this->buffer !== '') {
            $payload = $this->buffer;
            $this->buffer = '';
            $this->bodyBytes += strlen($payload);
            if ($this->onData !== null) {
                ($this->onData)($payload);
            }
            if ($this->contentLength > 0 && $this->bodyBytes >= $this->contentLength) {
                $this->complete();
                return;
            }
        }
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

    private function complete(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->onEnd !== null) {
            ($this->onEnd)();
        }
        $this->close();
    }
}

