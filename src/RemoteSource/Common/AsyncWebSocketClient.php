<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use Workerman\Connection\AsyncTcpConnection;
use Workerman\Protocols\Ws;

/**
 * 异步 WebSocket 客户端（客户端视角，拉 FLV 用）。
 *
 * 底层连接、ws/wss、HTTP Upgrade 握手、帧编解码与 ping/pong 全部复用
 * Workerman 官方 AsyncTcpConnection + Ws 协议；本类只做回调适配与超时控制。
 */
final class AsyncWebSocketClient
{
    private ?AsyncTcpConnection $conn = null;
    private bool $opened = false;
    private bool $closed = false;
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
        $host = (string)$parts['host'];
        $port = (int)($parts['port'] ?? ($scheme === 'wss' ? 443 : 80));
        $path = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $proxy = $this->proxyUrl !== '' ? parse_url($this->proxyUrl) : false;
        $useProxy = is_array($proxy) && isset($proxy['host']);

        // 官方 Ws 协议要求 remoteURI 为路径；wss 走 ssl:// transport，由 Workerman 完成非阻塞 TLS 握手。
        // 代理场景：WS 走 proxyHttp CONNECT，Workerman 也原生支持。
        $transport = $scheme === 'wss' ? 'ssl' : 'tcp';
        $conn = new AsyncTcpConnection(
            $transport . '://' . $host . ':' . $port . $path,
            ['ssl' => ['peer_name' => $host]]
        );
        $conn->protocol = Ws::class;
        $conn->headers = $this->headers;
        $conn->maxPackageSize = $this->maxFrameBytes;
        $conn->websocketType = Ws::BINARY_TYPE_ARRAYBUFFER;

        if ($useProxy) {
            $conn->proxyHttp = (string)$proxy['host'] . ':' . (int)($proxy['port'] ?? 80);
            if (isset($proxy['user'])) {
                $conn->proxyAuthorization = 'Basic ' . base64_encode(
                    rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? ''))
                );
            }
        }

        $this->conn = $conn;
        $this->lastActivity = microtime(true);

        $conn->onWebSocketConnect = function (): void {
            $this->opened = true;
            $this->lastActivity = microtime(true);
            if ($this->onOpen !== null) {
                ($this->onOpen)();
            }
        };
        $conn->onMessage = function ($conn, $data): void {
            if ($this->closed) {
                return;
            }
            $this->lastActivity = microtime(true);
            if ($this->onData !== null && $data !== '') {
                ($this->onData)((string)$data);
            }
        };
        $conn->onError = function ($conn, int $code, string $msg): void {
            $this->fail('ws error ' . $code . ': ' . $msg);
        };
        $conn->onClose = function (): void {
            if ($this->closed) {
                return;
            }
            $this->closed = true;
            $this->cleanupTimer();
            if ($this->onClose !== null) {
                ($this->onClose)();
            }
        };

        $conn->connect();
        $this->timer = \Workerman\Timer::add(0.5, function (): void {
            if ($this->closed) {
                return;
            }
            $now = microtime(true);
            if (!$this->opened && ($now - $this->lastActivity) > $this->connectTimeout) {
                $this->fail('connect timeout');
                return;
            }
            if ($this->opened && ($now - $this->lastActivity) > $this->readTimeout) {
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
        $this->cleanupTimer();
        if ($this->conn !== null) {
            $this->conn->close();
            $this->conn = null;
        }
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
    }

    private function cleanupTimer(): void
    {
        if ($this->timer > 0) {
            \Workerman\Timer::del($this->timer);
            $this->timer = 0;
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
}
