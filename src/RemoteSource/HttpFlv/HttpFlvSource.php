<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\HttpFlv;

use Evenement\EventEmitter;
use MediaServer\Flv\FlvPublisherStream;
use MediaServer\RemoteSource\Common\AsyncHttpClient;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;

/**
 * HTTP-FLV 拉流配置实例。
 *
 * AsyncHttpClient 只负责网络读取，FlvPublisherStream 负责 FLV 解析；
 * 解析出的 MediaFrame 由 RemoteRelayPublisher 统一接入共享内存帧总线。
 */
final class HttpFlvSource extends EventEmitter
{
    private AsyncHttpClient $client;
    private RemoteRelayPublisher $publisher;
    private bool $stopped = false;

    /**
     * @param array<string, mixed> $task
     */
    public function __construct(array $task)
    {
        $headers = is_array($task['headers'] ?? null) ? $task['headers'] : [];
        $proxy = !empty($task['useProxy']) ? (string)($task['proxyUrl'] ?? '') : '';
        $this->client = new AsyncHttpClient((string)$task['url'], $headers, 5.0, 15.0, 65536, true, $proxy);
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
        $flv = new FlvPublisherStream(new HttpBodyEmitter(), $this->publisher->getPublishPath());
        $flv->on('on_publish_ready', function () use ($flv): void {
            $this->publisher->status('RUNNING', '');
        });
        $flv->on('on_frame', function ($frame, $stream) use ($flv): void {
            $this->publisher->feedFrame($frame);
        });
        $flv->on('on_error', function (\Throwable $e) use ($flv): void {
            $this->emit('error', [$e->getMessage()]);
            $this->stop();
        });

        $this->publisher->onStatus(function (string $status, string $reason, array $info): void {
            $this->emit('status', [$status, $reason, $info]);
        });
        $this->publisher->register();

        $this->client->onHeaders(function (int $code, array $headers): void {
            $this->emit('status', ['CONNECTING', 'http ' . $code, []]);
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
        $this->client->onEnd(function (): void {
            $this->emit('error', ['remote stream ended']);
            $this->stop();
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
 * HttpBodyEmitter 仅满足 FlvPublisherStream 对 Evenement 输入对象的接口要求；
 * 数据由 AsyncHttpClient 主动 feed，这里不产生数据。
 */
final class HttpBodyEmitter extends EventEmitter
{
}


