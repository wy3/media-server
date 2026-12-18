<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Hls;

use Evenement\EventEmitter;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\RemoteSource\Common\AsyncHttpClient;
use MediaServer\RemoteSource\Common\RelayPacer;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;
use Workerman\Timer;

/**
 * HLS 拉流配置实例：m3u8 解析 + TS 分片下载 + TS 解复用。
 */
final class HlsSource extends EventEmitter
{
    private ?AsyncHttpClient $playlistClient = null;
    private RemoteRelayPublisher $publisher;
    private bool $stopped = false;
    /** @var array<string, true> 已解复用完成的分片 uri，避免 playlist 滑动窗口重复下载 */
    private array $seenSegments = [];
    private string $baseUrl = '';
    /** @var array<string, string> */
    private array $headers = [];
    private string $proxy = '';
    private ?MpegTsDemuxer $demuxer = null;
    private string $sourceId = '';
    private int $tickTimer = 0;
    private float $nextRefreshAt = 0;
    private float $nextPumpAt = 0;
    /** @var int 上次 m3u8 的 MEDIA-SEQUENCE，用于判断是否真的有新分片 */
    private int $lastSequence = -1;
    /** @var float 基准刷新间隔（秒），来自 targetDuration / EXTINF / Cache-Control */
    private float $refreshBaseInterval = 2.0;
    /** @var float 当前刷新间隔（秒），无新分片时退避放大 */
    private float $refreshInterval = 2.0;
    /** @var array<string, true> master→variant 嵌套解析时已访问过的 m3u8，防止循环 */
    private array $visitedPlaylists = [];
    /** @var int 当前 variant 嵌套深度 */
    private int $variantDepth = 0;
    /** master→variant 最大嵌套层数，超过视为异常 */
    private const MAX_VARIANT_DEPTH = 5;
    /** @var list<array{uri:string,duration:float}> 当前 playlist 分片（按播放顺序） */
    private array $currentSegments = [];
    /** @var list<string> 待解复用的分片 uri（按播放顺序） */
    private array $pendingDemux = [];
    /** @var array<string, array{client:?AsyncHttpClient,data:string,demuxer:?MpegTsDemuxer,frames:list<array{frame:\MediaServer\MediaReader\MediaFrame,pts:int,dts:int}>,sequence:int,done:bool,failed:bool,attempts:int}> uri => 下载状态 */
    private array $downloads = [];

    /** 并行预取分片数：并发下载到内存，按 m3u8 序号顺序解复用 */
    private const MAX_CONCURRENT = 4;
    /** 单分片内出现 PTS 回跳（B 帧重排）的阈值：超过该毫秒差视为非单调 */
    private const PTS_REORDER_THRESHOLD_MS = 100;
    /** 单个分片最大重试次数 */
    private const MAX_SEGMENT_RETRY = 5;

    /**
     * @param array<string, mixed> $task
     */
    public function __construct(array $task)
    {
        $headers = is_array($task['headers'] ?? null) ? $task['headers'] : [];
        $this->headers = $headers;
        $this->proxy = !empty($task['useProxy']) ? (string)($task['proxyUrl'] ?? '') : '';
        $this->sourceId = (string)$task['id'];
        $this->publisher = new RemoteRelayPublisher(
            (string)$task['id'],
            (string)$task['localPath'],
            (int)$task['epoch'],
            (string)($task['audioPolicy'] ?? 'use')
        );
        $this->publisher->setFpsByFrameCount(true);
        $this->baseUrl = (string)$task['url'];
    }

    public function publisher(): RemoteRelayPublisher
    {
        return $this->publisher;
    }

    /** @var array<string, string> 跨 m3u8 请求复用的 cookie（MediaMTX 等用 cookie 维持 HLS 会话） */
    private array $cookies = [];

    /**
     * 创建一个配置统一的 AsyncHttpClient（注入共享 cookie）。
     *
     * @param array<string, string> $headers
     */
    private function newClient(string $url, array $headers, float $connectTimeout, float $readTimeout, int $maxHeaderBytes, bool $requireFlv = false): AsyncHttpClient
    {
        $client = new AsyncHttpClient($url, $headers, $connectTimeout, $readTimeout, $maxHeaderBytes, $requireFlv, $this->proxy);
        $client->setCookies($this->cookies);
        return $client;
    }

    /** @var bool 是否已上报过 RUNNING */
    private bool $reportedRunning = false;
    /** @var array<string, true> 已发送过的序列头 payload hash，避免每个 ts 重复发送造成 B 帧参考错乱 */
    private array $sentSequences = [];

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
        // 主 demuxer 仅作为占位；实际解复用由每个分片自己的 demuxer 完成。
        $this->demuxer->setSequenceHandler($this->newSequenceHandler());
        RelayPacer::instance()->register($this->sourceId, $this->publisher);
        $this->nextRefreshAt = microtime(true) + 1.0;
        // 高频 tick：分片下载完成事件与 registry 的 5s 定时器都可能不及时，
        // 直接 feedFrame 的 B 帧流若帧堆积数秒会撑爆 shm GOP 环（帧被覆盖 → 花屏）。
        // 20ms 粒度及时 flushReadySegments，保证帧按解码顺序尽快写入。
        $this->tickTimer = Timer::add(0.02, function (): void {
            $this->tick();
        });
        $this->fetchPlaylist();
    }

    /**
     * 序列头回调：同一份 SPS/PPS/AAC 配置只发一次，避免多个分片重复插入序列头打断帧序列。
     */
    private function newSequenceHandler(): callable
    {
        return function (\MediaServer\MediaReader\MediaFrame $frame): void {
            $payload = (string)$frame;
            $hash = md5($payload);
            if (isset($this->sentSequences[$hash])) {
                return;
            }
            $this->sentSequences[$hash] = true;
            RelayPacer::instance()->enqueueImmediate($this->sourceId, $frame);
        };
    }

    /**
     * 分片帧回调：帧先攒在该分片自己的缓冲，flush 时按 playlist 顺序送入 pacer。
     * @param callable(MediaFrame, int, int): void $frameHandler (frame, pts, dts)
     */
    private function newFrameHandler(string $uri): callable
    {
        return function (\MediaServer\MediaReader\MediaFrame $frame, int $pts, int $dts) use ($uri): void {
            if (!isset($this->downloads[$uri])) {
                return;
            }
            $this->downloads[$uri]['frames'][] = ['frame' => $frame, 'pts' => $pts, 'dts' => $dts];
            if (!$this->reportedRunning) {
                $this->reportedRunning = true;
                $this->publisher->status('RUNNING', 'frames flowing');
            }
        };
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        if ($this->tickTimer > 0) {
            Timer::del($this->tickTimer);
            $this->tickTimer = 0;
        }
        $this->playlistClient?->close();
        foreach ($this->downloads as $state) {
            $state['client']?->close();
        }
        $this->downloads = [];
        $this->pendingDemux = [];
        RelayPacer::instance()->unregister($this->sourceId);
        $this->publisher->close();
    }

    private function fetchPlaylist(): void
    {
        if ($this->stopped) {
            return;
        }
        $body = '';
        $maxAge = 0.0;
        $client = $this->newClient($this->baseUrl, $this->headers, 5.0, 10.0, 65536);
        $this->playlistClient = $client;
        $client->onHeaders(function (int $code, array $headers) use (&$maxAge, $client): void {
            $this->cookies = $client->cookies();
            // 用响应缓存有效期参与刷新间隔计算，避免对所有流写死固定时间。
            $cc = strtolower((string)($headers['cache-control'] ?? ''));
            if (preg_match('~\bmax-age\s*=\s*(\d+)~', $cc, $m)) {
                $maxAge = (float)$m[1];
            }
        });
        $client->onData(function (string $chunk) use (&$body): void {
            $body .= $chunk;
        });
        $client->onEnd(function () use (&$body, &$maxAge): void {
            $this->handlePlaylist($body, $maxAge);
        });
        $client->onError(function (string $reason): void {
            $this->playlistClient = null;
            // 播放列表偶发失败不致命，下一轮 tick 会重试；连续失败由上层状态机处理。
            $this->nextRefreshAt = microtime(true) + 2.0;
        });
        $client->start();
    }

    private function handlePlaylist(string $body, float $maxAge = 0.0): void
    {
        if ($this->stopped || trim($body) === '') {
            return;
        }
        $playlist = M3u8Parser::parse($body, $this->baseUrl);
        if ($playlist['variant']) {
            // master → variant 可能嵌套多层（a→b→c）；记录已访问 URL 防环，并限制深度。
            $variantUrl = $playlist['variant'];
            if ($this->variantDepth >= self::MAX_VARIANT_DEPTH || isset($this->visitedPlaylists[$variantUrl])) {
                $this->emit('error', ['m3u8 variant loop or too deep: ' . $variantUrl]);
                $this->stop();
                return;
            }
            $this->visitedPlaylists[$this->baseUrl] = true;
            $this->variantDepth++;
            $this->baseUrl = $variantUrl;
            $this->seenSegments = [];
            $this->lastSequence = -1;
            $this->fetchPlaylist();
            return;
        }
        // 到达 media playlist：后续刷新都针对该 URL，重置嵌套解析状态。
        $this->visitedPlaylists = [];
        $this->variantDepth = 0;
        if ($playlist['segments'] === []) {
            $this->nextRefreshAt = microtime(true) + 2.0;
            return;
        }

        // 刷新间隔严格参照 m3u8 文件本身：
        // - #EXTINF（最后一个分片时长）：直播中新分片大约每这么久出现一次，是刷新的主依据；
        // - EXT-X-TARGETDURATION：协议规定的最大分片时长，作为上限保护，防止极端短 EXTINF 导致刷爆；
        // - Cache-Control: max-age：服务端明确要求缓存时，取更保守（更大）的间隔。
        $target = max(1, (int)$playlist['targetDuration']);
        $durations = array_column($playlist['segments'], 'duration');
        $lastSegmentDuration = $durations !== [] ? (float)end($durations) : (float)$target;
        $segmentBased = $lastSegmentDuration > 0 ? $lastSegmentDuration : (float)$target;
        // 基准 = min(分片时长, targetDuration)，再与 max-age 取较大者（尊重服务端缓存要求）。
        $base = max(0.5, min($segmentBased, (float)$target));
        if ($maxAge > 0) {
            $base = max($base, min($maxAge, (float)$target));
        }
        $sequence = (int)$playlist['sequence'];
        $hasNewSequence = $this->lastSequence < 0 || $sequence > $this->lastSequence;
        if ($hasNewSequence) {
            $this->refreshBaseInterval = $base;
            $this->refreshInterval = $base;
            $this->lastSequence = $sequence;
        } else {
            // sequence 没变说明刷新早了，逐次退避，但不超过 targetDuration 的两倍。
            $this->refreshInterval = min($base * 2.0, $this->refreshInterval * 1.5);
        }
        $this->nextRefreshAt = microtime(true) + $this->refreshInterval;

        $this->currentSegments = $playlist['segments'];
        // 把新出现的分片追加到待解复用队列；用 m3u8 的 MEDIA-SEQUENCE 作为排序键，
        // 并发下载完成后必须按序号解复用，保证 TS/PES 与 B 帧参考连续。
        foreach ($playlist['segments'] as $item) {
            $uri = (string)$item['uri'];
            if (isset($this->seenSegments[$uri]) || isset($this->downloads[$uri])) {
                continue;
            }
            $segSeq = (int)($item['sequence'] ?? 0);
            $this->seenSegments[$uri] = true;
            $this->pendingDemux[] = $uri;
            $this->downloads[$uri] = ['client' => null, 'data' => '', 'demuxer' => null, 'frames' => [], 'sequence' => $segSeq, 'done' => false, 'failed' => false, 'attempts' => 0, 'startedAt' => 0.0];
        }
        // pendingDemux 按 sequence 升序，确保后续严格按播放/编码顺序解复用。
        usort($this->pendingDemux, function (string $a, string $b): int {
            return ($this->downloads[$a]['sequence'] ?? 0) <=> ($this->downloads[$b]['sequence'] ?? 0);
        });
        if (count($this->seenSegments) > 512) {
            $this->seenSegments = array_slice($this->seenSegments, -256, 256, true);
        }
        $this->pumpDownloads();
    }

    /**
     * 全局 timer 驱动：刷新播放列表 + 按序喂解复用器。
     */
    public function tick(): void
    {
        if ($this->stopped) {
            return;
        }
        $now = microtime(true);
        if ($now >= $this->nextRefreshAt) {
            $this->fetchPlaylist();
        }
        if ($now >= $this->nextPumpAt) {
            $this->nextPumpAt = $now + 0.02;
            // 下载超时兜底：单个分片超过 15s 未完成（如源站 keep-alive 未关闭、
            // 分片已被滚动删除），强制结束，避免队首卡住导致后续所有分片不 flush。
            foreach ($this->downloads as $uri => $state) {
                if (!$state['done'] && $state['startedAt'] > 0 && $now - $state['startedAt'] > 15.0) {
                    $state['client']?->close();
                    $state['client'] = null;
                    $state['done'] = true;
                    $this->downloads[$uri] = $state;
                }
            }
            $this->pumpDownloads();
            $this->flushReadySegments();
        }
    }

    /**
     * 并行预取：并发未满时启动所有待下载分片。
     * 下载完成后按 m3u8 sequence 顺序交给单一 demuxer 解帧，保证 B 帧参考连续。
     */
    private function pumpDownloads(): void
    {
        if ($this->stopped) {
            return;
        }
        $active = 0;
        foreach ($this->downloads as $state) {
            if ($state['client'] !== null && !$state['done'] && !$state['failed']) {
                $active++;
            }
        }
        foreach ($this->pendingDemux as $uri) {
            if ($active >= self::MAX_CONCURRENT) {
                break;
            }
            $state = $this->downloads[$uri] ?? null;
            if ($state === null || $state['done'] || $state['client'] !== null) {
                continue;
            }
            $this->startSegmentDownload($uri);
            $active++;
        }
    }

    private function startSegmentDownload(string $uri): void
    {
        $state = $this->downloads[$uri];
        $state['attempts']++;
        $state['startedAt'] = microtime(true);
        $client = $this->newClient($uri, $this->headers, 5.0, 60.0, 1048576);
        $client->onHeaders(function (int $code, array $headers) use ($client): void {
            $this->cookies = $client->cookies();
        });
        $state['client'] = $client;
        $state['data'] = '';
        // 每个分片独立 demuxer 并发解复用；帧先攒在该分片缓冲，按 playlist 顺序送入 pacer。
        $demuxer = new MpegTsDemuxer($this->publisher);
        $demuxer->setFrameHandler($this->newFrameHandler($uri));
        $demuxer->setSequenceHandler($this->newSequenceHandler());
        $state['demuxer'] = $demuxer;
        $this->downloads[$uri] = $state;
        $client->onData(function (string $chunk) use ($uri): void {
            if (!isset($this->downloads[$uri])) {
                return;
            }
            $this->publisher->feedBytes($chunk);
            $demuxer = $this->downloads[$uri]['demuxer'];
            if ($demuxer !== null && $this->publisher->isRegistered()) {
                $demuxer->feed($chunk);
            } else {
                $this->downloads[$uri]['data'] .= $chunk;
            }
        });
        $client->onEnd(function () use ($uri): void {
            if (!isset($this->downloads[$uri])) {
                return;
            }
            // flush 该分片残留 PES，避免分片边界丢最后一帧。
            $demuxer = $this->downloads[$uri]['demuxer'];
            if ($demuxer !== null) {
                $demuxer->finish();
            }
            $this->downloads[$uri]['client'] = null;
            $this->downloads[$uri]['done'] = true;
            $this->flushReadySegments();
        });
        $client->onError(function (string $reason) use ($uri): void {
            if (!isset($this->downloads[$uri])) {
                return;
            }
            $this->downloads[$uri]['client'] = null;
            $this->downloads[$uri]['data'] = '';
            $this->downloads[$uri]['demuxer'] = null;
            $state = $this->downloads[$uri];
            // 分片已被源站滚动删除（404）：重试无意义，直接跳过。
            $gone = str_contains($reason, 'http status 404');
            if (!$gone && $state['attempts'] < self::MAX_SEGMENT_RETRY) {
                // 可重试：下一轮 pumpDownloads 会重新发起
                $state['done'] = false;
                $state['failed'] = false;
            } else {
                // 最终失败：标记为可消费，避免队首失败分片永久阻塞后续所有分片。
                $state['done'] = true;
                $state['failed'] = true;
            }
            $this->downloads[$uri] = $state;
            $this->pumpDownloads();
            $this->flushReadySegments();
        });
        $client->start();
    }

    /**
     * 按 sequence 顺序清理已完成分片；分片数据已在下载过程中由各自 demuxer 流式解出。
     * 仅 publisher 注册未完成而暂存的字节需要在这里补喂。
     */
    private function flushReadySegments(): void
    {
        while (!$this->stopped && $this->pendingDemux !== []) {
            $uri = $this->pendingDemux[0];
            $state = $this->downloads[$uri] ?? null;
            if ($state === null) {
                array_shift($this->pendingDemux);
                continue;
            }
            if (!$state['done']) {
                break; // 严格按 playlist/sequence 顺序：前面的分片没消费完，后面的不提前送帧
            }
            array_shift($this->pendingDemux);
            // publisher 注册完成前暂存的字节，此刻补喂给该分片自己的 demuxer；
            // demuxer 解出的帧同样通过 frameHandler 进入该分片 frames，下面统一送入 pacer。
            if ($state['data'] !== '' && $state['demuxer'] !== null && $this->publisher->isRegistered()) {
                $state['demuxer']->feed($state['data']);
                $state['demuxer']->finish(); // 补喂的字节也要 flush 残留 PES
            }
            // 统一按 DTS（解码顺序）入队：DTS 单调递增，pacer 按解码时间轴匀速发送。
            // 分片边界的 PTS 会因 B 帧重排或时间戳跳变导致回跳，用 PTS 会触发
            // pacer 反复重锚定、只剩约 1fps；DTS 无此问题，H264/H265 一致。
            foreach ($state['frames'] as $item) {
                if ($item['frame'] instanceof \MediaServer\MediaReader\AudioFrame) {
                    // 音频用独立时间基准，不参与视频 PTS 时间轴。
                    RelayPacer::instance()->enqueueImmediate($this->sourceId, $item['frame']);
                    continue;
                }
                RelayPacer::instance()->enqueue($this->sourceId, $item['frame'], $item['dts']);
            }
            unset($this->downloads[$uri]);
        }
        $this->pumpDownloads();
    }
}



