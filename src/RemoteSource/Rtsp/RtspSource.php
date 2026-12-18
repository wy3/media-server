<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Rtsp;

use Evenement\EventEmitter;
use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\RemoteSource\Common\RemoteRelayPublisher;

/**
 * RTSP 拉流配置实例：信令握手 + RTP 解包 → MediaFrame → 统一发布链路。
 *
 * 与 HttpFlvSource 同构：start() 先注册 publisher（向 control 申请 shm 布局），
 * 连接建立后、序列头就绪前的数据按 isRegistered() 门控暂存，注册完成后逐帧 feedFrame。
 *
 * 序列头去重与 HlsSource 一致：同一份 SPS/PPS/AAC 配置只发一次，
 * 避免重复插入序列头打断帧序列。
 */
final class RtspSource extends EventEmitter
{
    /** @var string 拉流源 id（RelayPacer 注册 key） */
    private string $sourceId;

    private RtspClient $client;
    private RemoteRelayPublisher $publisher;
    private RtpDepacketizer $depacketizer;
    private bool $stopped = false;

    /** @var array<string, true> 已发送过的序列头 payload hash */
    private array $sentSequences = [];

    /** @var bool 是否已上报过 RUNNING */
    private bool $reportedRunning = false;

    /**
     * @param array<string, mixed> $task
     */
    public function __construct(array $task)
    {
        $this->sourceId = (string)$task['id'];
        $headers = is_array($task['headers'] ?? null) ? $task['headers'] : [];
        $proxy = !empty($task['useProxy']) ? (string)($task['proxyUrl'] ?? '') : '';
        $url = (string)$task['url'];
        // 凭据从 URL 提取后从 URL 中剥离，避免进入日志
        $credentials = '';
        $parts = parse_url($url);
        if (is_array($parts) && isset($parts['user'])) {
            $pass = $parts['pass'] ?? '';
            $credentials = (string)$parts['user'] . ':' . $pass;
            $url = $parts['scheme'] . '://' . $parts['host']
                . (isset($parts['port']) ? ':' . $parts['port'] : '')
                . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }
        $this->client = new RtspClient($url, $headers, $proxy);
        $this->client->setCredentials($credentials);
        $this->publisher = new RemoteRelayPublisher(
            (string)$task['id'],
            (string)$task['localPath'],
            (int)$task['epoch'],
            (string)($task['audioPolicy'] ?? 'use')
        );
        $this->depacketizer = new RtpDepacketizer($this->publisher);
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

        $this->depacketizer->setSequenceHandler(function (MediaFrame $frame): void {
            $payload = (string)$frame;
            $hash = md5($payload);
            if (isset($this->sentSequences[$hash])) {
                return;
            }
            $this->sentSequences[$hash] = true;
            // RTSP 路径没有原始字节流入口，按封装后的帧字节计入码率统计。
            $this->publisher->feedBytes($payload);
            $this->publisher->feedFrame($frame);
        });
        $this->depacketizer->setFrameHandler(function (MediaFrame $frame, int $pts, int $dts): void {
            if (!$this->reportedRunning) {
                $this->reportedRunning = true;
                $this->publisher->status('RUNNING', 'frames flowing');
            }
            // RTP 是实时流，直接按到达顺序喂帧（不重排、不延迟）——
            // 重排会破坏 FU-A 重组的 NALU 顺序与音视频交织，导致解码器报 "No start code"。
            $this->publisher->feedBytes((string)$frame);
            $this->publisher->feedFrame($frame);
        });

        $this->client->on('sdp', function (array $sdpTracks): void {
            $this->configureDepacketizer($sdpTracks);
        });
        $this->client->on('rtp', function (string $packet): void {
            $this->depacketizer->feedRtp($packet);
        });
        $this->client->on('error', function (string $reason): void {
            $this->emit('error', [$reason]);
            $this->stop();
        });
        $this->client->on('close', function (): void {
            $this->emit('close');
        });

        $this->client->start(function (): void {
            $this->publisher->status('RUNNING', 'rtsp session established');
        });
    }

    /**
     * 按 SDP 轨道配置解包器：负载类型映射 + AAC 序列头。
     *
     * @param array<int, array<string, mixed>> $tracks
     */
    private function configureDepacketizer(array $tracks): void
    {
        foreach ($tracks as $track) {
            $pt = (int)$track['payloadType'];
            $codecName = strtolower((string)$track['codecName']);
            if (str_contains($codecName, 'h264')) {
                $this->depacketizer->setPayloadType($pt, 'h264');
            } elseif (str_contains($codecName, 'h265') || str_contains($codecName, 'hevc')) {
                $this->depacketizer->setPayloadType($pt, 'hevc');
            } elseif (str_contains($codecName, 'mpeg4-generic') || str_contains($codecName, 'aac')) {
                $this->depacketizer->setPayloadType($pt, 'aac');
            }
            if ($track['type'] === 'audio') {
                $this->depacketizer->setAacSampleRate((int)$track['clockRate']);
                $config = $this->parseHexConfig((string)$track['config']);
                if ($config !== '') {
                    $this->depacketizer->setAacSequenceFrame($config);
                }
                continue;
            }
            // 视频：H.264 的 sprop-parameter-sets（base64 SPS,PPS）与
            // H.265 的 sprop-vps/sprop-sps/sprop-pps（base64）供序列头构造
            if (str_contains((string)$track['codecName'], 'H264')) {
                $this->applySpropParameterSets((string)$track['sprop']);
            } elseif (str_contains((string)$track['codecName'], 'H265')) {
                $this->applyHevcSprop((string)$track['spropVps'], (string)$track['spropSps'], (string)$track['spropPps']);
            }
        }
    }

    /**
     * 解析 SDP 的 hex AudioSpecificConfig（每字节两位十六进制）。
     *
     * @param string $hex hex 字符串
     * @return string 二进制字节；非法输入返回空串
     */
    private function parseHexConfig(string $hex): string
    {
        $hex = preg_replace('/\s+/', '', $hex);
        if ($hex === '' || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
            return '';
        }
        return hex2bin($hex);
    }

    /**
     * 解析 sprop-parameter-sets（base64 SPS,base64 PPS）并注入解包器。
     *
     * RTP 载荷里没有 SPS/PPS 的可靠来源（摄像头可能每个 IDR 前发，也可能只在
     * SDP 里给一次）。SDP 里给了就用它构造序列头；解包器收到 RTP 里的
     * SPS/PPS 时会优先用 RTP 的（更完整），这里作为兜底。
     *
     * @param string $sprop base64 逗号分隔
     */
    private function applySpropParameterSets(string $sprop): void
    {
        if ($sprop === '') {
            return;
        }
        $sets = explode(',', $sprop);
        $sps = '';
        $pps = '';
        foreach ($sets as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $decoded = base64_decode($item, true);
            if ($decoded === false) {
                continue;
            }
            $type = ord($decoded[0]) & 0x1f;
            if ($type === 7 && $sps === '') {
                $sps = $decoded;
            } elseif ($type === 8 && $pps === '') {
                $pps = $decoded;
            }
        }
        if ($sps !== '' && $pps !== '') {
            $this->depacketizer->setAvcSequence($sps, $pps);
        }
    }

    /**
     * 解析 H.265 的 sprop-vps / sprop-sps / sprop-pps（各自独立 base64）并注入解包器。
     *
     * 与 H.264 的 sprop-parameter-sets（逗号分隔）不同，H.265 的三个 NALU
     * 在 SDP 里是独立属性。摄像头可能只在 SDP 给一次 RTP 不再重复发，
     * 此时必须靠 SDP 注入才能构造序列头。
     *
     * @param string $vpsB64 base64 VPS
     * @param string $spsB64 base64 SPS
     * @param string $ppsB64 base64 PPS
     */
    private function applyHevcSprop(string $vpsB64, string $spsB64, string $ppsB64): void
    {
        $vps = $this->decodeSpropNalu($vpsB64);
        $sps = $this->decodeSpropNalu($spsB64);
        $pps = $this->decodeSpropNalu($ppsB64);
        if ($vps !== '' && $sps !== '' && $pps !== '') {
            $this->depacketizer->setHevcSequence($vps, $sps, $pps);
        }
    }

    /**
     * 解码单个 base64 sprop NALU。
     *
     * @param string $b64 base64 字符串
     * @return string NALU 字节；非法输入返回空串
     */
    private function decodeSpropNalu(string $b64): string
    {
        $b64 = trim($b64);
        if ($b64 === '') {
            return '';
        }
        $decoded = base64_decode($b64, true);
        return $decoded === false ? '' : $decoded;
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->client->stop();
        $this->publisher->close();
    }
}
