<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\WsFlv;

use Evenement\EventEmitter;
use MediaServer\Flv\FlvPublisherStream;
use MediaServer\RemoteSource\Common\AsyncWebSocketClient;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;

/**
 * WS-FLV 拉流配置实例。
 *
 * 服务端通过 WebSocket binary message 持续发送 FLV 字节；
 * 这里解出二进制帧后复用 FlvPublisherStream，和 HTTP-FLV 走同一条解析/发布链路。
 */
final class WsFlvSource extends EventEmitter
{
    private AsyncWebSocketClient $client;
    private RemoteRelayPublisher $publisher;
    private bool $stopped = false;

    /**
     * @param array<string, mixed> $task
     */
    public function __construct(array $task)
    {
        $headers = is_array($task['headers'] ?? null) ? $task['headers'] : [];
        $proxy = !empty($task['useProxy']) ? (string)($task['proxyUrl'] ?? '') : '';
        $this->client = new AsyncWebSocketClient((string)$task['url'], $headers, 5.0, 15.0, 16777216, $proxy);
        $this->publisher = new RemoteRelayPublisher(
            (string)$task['id'],
            (string)$task['localPath'],
            (int)$task['epoch'],
            (string)($task['audioPolicy'] ?? 'use')
        );
    }

    public function publisher(): RemoteRelayPublisher
    {
        return $this->publisher;
    }

    public function start(): void
    {
        $flv = new FlvPublisherStream(new WsBodyEmitter(), $this->publisher->getPublishPath());
        $flv->on('on_publish_ready', function (): void {
            $this->publisher->status('RUNNING', '');
        });
        $flv->on('on_frame', function ($frame): void {
            $this->publisher->feedFrame($frame);
        });
        $flv->on('on_error', function (\Throwable $e): void {
            $this->emit('error', [$e->getMessage()]);
            $this->stop();
        });

        $this->publisher->onStatus(function (string $status, string $reason, array $info): void {
            $this->emit('status', [$status, $reason, $info]);
        });
        $this->publisher->register();

        $this->client->onOpen(function (): void {
            $this->emit('status', ['CONNECTING', 'websocket connected', []]);
        });
        $this->client->onData(function (string $data) use ($flv): void {
            if ($this->stopped) {
                return;
            }
            $this->publisher->feedBytes($data);
            if (!$this->publisher->isRegistered()) {
                return;
            }
            $flv->onStreamData($data);
        });
        $this->client->onError(function (string $reason): void {
            $this->emit('error', [$reason]);
            $this->stop();
        });
        $this->client->onClose(function (): void {
            $this->emit('close');
        });
        $this->client->start();
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->client->close();
        $this->publisher->close();
    }
}

/**
 * WsBodyEmitter 只用于满足 FlvPublisherStream 对 EventEmitter 输入的接口要求。
 */
final class WsBodyEmitter extends EventEmitter
{
}
