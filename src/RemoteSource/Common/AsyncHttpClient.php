<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use Workerman\Connection\AsyncTcpConnection;

/**
 * 非阻塞 HTTP 客户端：底层连接复用 Workerman AsyncTcpConnection（TLS/代理隧道由其处理），
 * 本类只负责 HTTP 状态行、响应头与流式响应体解析。
 */
final class AsyncHttpClient
{
    private ?AsyncTcpConnection $conn = null;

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
    /** @var int 已跟随的重定向次数 */
    private int $redirects = 0;
    /** @var bool 重定向切换连接中，屏蔽旧连接的 onClose */
    private bool $redirecting = false;
    /** @var array<string, string> 响应 cookie（name => value），重定向时回传 */
    private array $cookies = [];

    /** 301/302/303/307/308 最多跟随次数，超过视为异常 */
    private const MAX_REDIRECTS = 5;

    /** @var string 当前请求 URL（重定向后会更新） */
    private string $url;

    public function __construct(
        string $url,
        /** @var array<string, string> */
        private readonly array $headers = [],
        private readonly float $connectTimeout = 5.0,
        private readonly float $readTimeout = 15.0,
        private readonly int $maxHeaderBytes = 65536,
        private readonly bool $requireFlvContentType = false,
        string $proxyUrl = ''
    ) {
        $this->url = $url;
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

        // 请求目标：HTTP 走代理用绝对 URL；HTTPS 走代理先 CONNECT，之后用 origin-form
        $originPath = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $originPath .= '?' . $parts['query'];
        }
        $this->requestTarget = ($useProxy && $scheme === 'http')
            ? $scheme . '://' . $host . ($port === 80 ? '' : ':' . $port) . $originPath
            : $originPath;

        // 底层连接交给 Workerman AsyncTcpConnection：ssl:// 自带非阻塞 TLS 握手，
        // proxyHttp 自带 HTTP CONNECT 隧道（含 200 响应校验），不再手写握手流程。
        $transport = $scheme === 'https' ? 'ssl' : 'tcp';
        $conn = new AsyncTcpConnection(
            $transport . '://' . $host . ':' . $port,
            ['ssl' => ['peer_name' => $host]]
        );
        $this->conn = $conn;

        if ($useProxy) {
            $conn->proxyHttp = (string)$proxy['host'] . ':' . (int)($proxy['port'] ?? 80);
            if (isset($proxy['user'])) {
                $conn->proxyAuthorization = 'Basic ' . base64_encode(
                    rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? ''))
                );
            }
        }

        $conn->onConnect = function () use ($conn, $host, $port, $useProxy, $proxy): void {
            if ($this->closed) {
                $conn->close();
                return;
            }
            $this->connected = true;
            $this->lastActivity = microtime(true);
            $this->sendHttpRequest($conn, $host, $port, $useProxy, $proxy);
        };
        $conn->onMessage = function ($conn, $data): void {
            if ($this->closed) {
                return;
            }
            $this->lastActivity = microtime(true);
            $this->buffer .= (string)$data;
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
        };
        $conn->onError = function ($conn, int $code, string $msg): void {
            $this->fail('connect error ' . $code . ': ' . $msg);
        };
        $conn->onClose = function (): void {
            // 重定向切换连接时旧连接的关闭事件不代表响应结束。
            if ($this->redirecting) {
                return;
            }
            // 对端关闭：若响应体已收完会先走 complete()；否则按未收完处理。
            if (!$this->closed) {
                $this->complete();
            }
        };

        $conn->connect();
        $this->lastActivity = microtime(true);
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

    /**
     * 发送 HTTP GET 请求行和头。
     *
     * @param array<string, mixed>|false $proxy
     */
    private function sendHttpRequest(AsyncTcpConnection $conn, string $host, int $port, bool $useProxy, $proxy): void
    {
        $request = 'GET ' . $this->requestTarget . " HTTP/1.1\r\n";
        $request .= 'Host: ' . $host . ($port === 80 || $port === 443 ? '' : ':' . $port) . "\r\n";
        $request .= "User-Agent: media-server-relay/1.0\r\n";
        $request .= "Accept: */*\r\n";
        $request .= "Connection: keep-alive\r\n";
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $request .= 'Cookie: ' . implode('; ', $pairs) . "\r\n";
        }
        if ($useProxy && is_array($proxy) && isset($proxy['user'])) {
            $auth = base64_encode(rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? '')));
            $request .= 'Proxy-Authorization: Basic ' . $auth . "\r\n";
        }
        foreach ($this->headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        $request .= "\r\n";
        $conn->send($request);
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
        if ($this->conn !== null) {
            $this->conn->close();
            $this->conn = null;
        }
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * 设置初始 cookie（跨请求复用，如 HLS master→variant）。
     *
     * @param array<string, string> $cookies
     */
    public function setCookies(array $cookies): void
    {
        $this->cookies = $cookies;
    }

    /**
     * 获取当前 cookie（含本次响应 Set-Cookie），供后续请求复用。
     *
     * @return array<string, string>
     */
    public function cookies(): array
    {
        return $this->cookies;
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
            if ($name === 'set-cookie') {
                $cookie = trim(substr($line, $p + 1));
                $pair = explode(';', $cookie, 2)[0];
                $kv = explode('=', $pair, 2);
                if (count($kv) === 2) {
                    $this->cookies[trim($kv[0])] = trim($kv[1]);
                }
            }
        }
        if ($this->statusCode >= 300 && $this->statusCode < 400) {
            $location = trim((string)($this->responseHeaders['location'] ?? ''));
            if ($location === '') {
                $this->fail('redirect without location');
                return;
            }
            if ($this->redirects >= self::MAX_REDIRECTS) {
                $this->fail('too many redirects');
                return;
            }
            $this->redirects++;
            $next = self::resolveUrl($this->url, $location);
            // 复用现有回调，静默重连重定向目标（不触发 onError/onClose）。
            $this->redirecting = true;
            $this->url = $next;
            $this->buffer = '';
            $this->connected = false;
            $this->headersDone = false;
            $this->statusCode = 0;
            $this->statusReason = '';
            $this->responseHeaders = [];
            $this->chunked = false;
            $this->contentLength = -1;
            $this->bodyBytes = 0;
            if ($this->timer > 0) {
                \Workerman\Timer::del($this->timer);
                $this->timer = 0;
            }
            $this->conn?->close();
            $this->conn = null;
            $this->redirecting = false;
            $this->start();
            return;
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

    /**
     * 解析 Location：支持绝对 URL、以 / 开头的绝对路径、相对路径与仅 query。
     */
    private static function resolveUrl(string $base, string $location): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts)) {
            return $location;
        }
        $scheme = (string)($parts['scheme'] ?? 'http');
        $host = (string)($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $origin = $scheme . '://' . $host . $port;
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string)($parts['path'] ?? '/');
        if (str_starts_with($location, '?')) {
            return $origin . $path . $location;
        }
        $dir = substr($path, 0, strrpos($path, '/') + 1);
        return $origin . $dir . $location;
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

