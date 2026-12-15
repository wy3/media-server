<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Hls;

use Evenement\EventEmitter;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\RemoteSource\Common\AsyncHttpClient;
use MediaServer\RemoteSource\Common\RelayPacer;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;

/**
 * HLS 拉流配置实例：m3u8 解析 + TS 分片下载 + TS 解复用。
 */
final class HlsSource extends EventEmitter
{
    private AsyncHttpClient $playlistClient;
    private RemoteRelayPublisher $publisher;
    private ?AsyncHttpClient $segmentClient = null;
    private bool $stopped = false;
    private int $nextSequence = 0;
    /** @var array<string, true> */
    private array $seenSegments = [];
    private string $baseUrl = '';
    /** @var array<string, string> */
    private array $headers = [];
    private string $proxy = '';
    private ?MpegTsDemuxer $demuxer = null;
    private string $sourceId = '';
    private float $nextRefreshAt = 0;

    /**
     * @param array<string, mixed> $task
     */
    public function __construct(array $task)
    {
        $headers = is_array($task['headers'] ?? null) ? $task['headers'] : [];
        $this->headers = $headers;
        $this->proxy = !empty($task['useProxy']) ? (string)($task['proxyUrl'] ?? '') : '';
        $this->sourceId = (string)$task['id'];
        $this->playlistClient = new AsyncHttpClient((string)$task['url'], $headers, 5.0, 10.0, 65536, false, $this->proxy);
        $this->publisher = new RemoteRelayPublisher(
            (string)$task['id'],
            (string)$task['localPath'],
            (int)$task['epoch'],
            (string)($task['audioPolicy'] ?? 'use')
        );
        $this->baseUrl = (string)$task['url'];
    }

    public function publisher(): RemoteRelayPublisher
    {
        return $this->publisher;
    }

    public function start(): void
    {
        $this->publisher->onStatus(function (string $status, string $reason, array $info): void {
            if ($status === 'ERROR') {
                $this->emit('error', [$reason]);
                $this->stop();
                return;
            }
            $this->emit('status', [$status, $reason, $info]);
        });
        $this->publisher->register();
        $this->demuxer = new MpegTsDemuxer($this->publisher);
        $reportedRunning = false;
        $this->demuxer->setFrameHandler(function (\MediaServer\MediaReader\MediaFrame $frame, int $pts) use (&$reportedRunning): void {
            RelayPacer::instance()->enqueue($this->sourceId, $frame, $pts);
            if (!$reportedRunning) {
                $reportedRunning = true;
                $this->publisher->status('RUNNING', 'frames flowing');
            }
        });
        RelayPacer::instance()->register($this->sourceId, $this->publisher);
        $this->nextRefreshAt = microtime(true) + 1.0;
        $this->fetchPlaylist();
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->playlistClient->close();
        $this->segmentClient?->close();
        RelayPacer::instance()->unregister($this->sourceId);
        $this->publisher->close();
    }

    private function fetchPlaylist(): void
    {
        if ($this->stopped) {
            return;
        }
        $body = '';
        $client = new AsyncHttpClient($this->baseUrl, $this->headers, 5.0, 10.0, 65536, false, $this->proxy);
        $this->playlistClient = $client;
        $client->onData(function (string $chunk) use (&$body): void {
            $body .= $chunk;
        });
        $client->onEnd(function () use (&$body): void {
            $this->handlePlaylist($body);
        });
        $client->onError(function (string $reason): void {
            $this->emit('error', ['m3u8: ' . $reason]);
        });
        $client->start();
    }

    private function handlePlaylist(string $body): void
    {
        if ($this->stopped || trim($body) === '') {
            return;
        }
        $playlist = M3u8Parser::parse($body, $this->baseUrl);
        if ($playlist['variant']) {
            $this->baseUrl = $playlist['variant'];
            $this->seenSegments = [];
            $this->fetchPlaylist();
            return;
        }
        if ($playlist['segments'] === []) {
            $this->emit('error', ['m3u8 has no segments']);
            return;
        }
        $this->currentSegments = $playlist['segments'];
        $this->nextSequence = max($this->nextSequence, (int)$playlist['sequence']);
        $this->downloadNext($playlist['segments']);
        $interval = max(1, (int)$playlist['targetDuration']);
        $this->nextRefreshAt = microtime(true) + $interval;
    }

    /**
     * 全局 timer 驱动：到点刷新播放列表。
     */
    public function tick(): void
    {
        if (!$this->stopped && microtime(true) >= $this->nextRefreshAt) {
            $this->fetchPlaylist();
        }
    }

    /**
     * @param list<array{uri:string,duration:float}> $segments
     */
    private function downloadNext(array $segments): void
    {
        if ($this->stopped || $this->segmentClient !== null) {
            return;
        }
        $segment = null;
        foreach ($segments as $item) {
            $uri = (string)$item['uri'];
            if (!isset($this->seenSegments[$uri])) {
                $segment = $uri;
                break;
            }
        }
        if ($segment === null) {
            return;
        }
        $this->seenSegments[$segment] = true;
        if (count($this->seenSegments) > 256) {
            $this->seenSegments = array_slice($this->seenSegments, -128, 128, true);
        }
        $client = new AsyncHttpClient($segment, $this->headers, 5.0, 60.0, 1048576, false, $this->proxy);
        $this->segmentClient = $client;
        $client->onData(function (string $chunk): void {
            // 边下载边解复用：TS 按 188 字节包增量喂，收到的帧按 PTS 送入 shm。
            $this->publisher->feedBytes($chunk);
            if ($this->publisher->isRegistered() && $this->demuxer !== null) {
                $this->demuxer->feed($chunk);
            }
        });
        $client->onEnd(function (): void {
            $this->segmentClient = null;
            $this->downloadNext($this->currentSegments);
        });
        $client->onError(function (string $reason): void {
            $this->segmentClient = null;
            $this->emit('error', ['segment: ' . $reason]);
        });
        $client->start();
    }

    /** @var list<array{uri:string,duration:float}> */
    private array $currentSegments = [];
}



