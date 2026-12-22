<?php

declare(strict_types=1);

/**
 * cover 进程：封面截图 worker。
 *
 * 职责：从共享内存帧总线取关键帧 + 序列头，FFI 解码为 JPEG，写入 public/covers/。
 *
 * 触发来源：
 *   - 自带定时器（默认 60s）：扫描共享内存流目录，自主发现所有活跃流并截图，
 *     不依赖 control 下发，control 崩溃/重启也不影响封面刷新
 *   - 后台手动刷新（admin.cover.refresh → control → notify.cover.refresh）：立即截一张
 *
 * 独立进程：FFI/libav 崩溃只影响自己，不影响推流主服务（见 docs/server-side-cover-snapshot.md §6.3）。
 */

namespace MediaServer\Process;

use MediaServer\MediaReader\AVCPacket;
use MediaServer\MediaReader\HEVCPacket;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\ServerConfig;
use MediaServer\Utils\CoverDecoder;
use MediaServer\Utils\SharedMemoryFrameBus;
use MediaServer\Utils\ShmStreamDirectory;
use MediaServer\Utils\StreamRegistryClient;
use Workerman\Timer;
use Workerman\Worker;

final class CoverProcess
{
    /** 封面输出目录（相对项目根） */
    public static string $coverDir = '';

    /**
     * 从关键帧起最多读取的帧数（供解码器重排序缓冲）。
     *
     * H.265 有重排序延迟，实测送 4 帧才输出第一帧画面；
     * 取 8 留余量，同时避免一次读太多帧。
     */
    private const DECODE_LOOKAHEAD = 8;

    public static function run(string $registryAddr, string $coverDir = ''): Worker
    {
        $worker = new Worker('tcp://127.0.0.1:0');   // 无监听端口
        $worker->name = 'cover';
        $worker->onWorkerStart = function ($w) use ($registryAddr, $coverDir) {
            if ($coverDir !== '') {
                self::$coverDir = rtrim($coverDir, '/\\');
            } else {
                self::$coverDir = dirname(__DIR__, 2) . '/public/covers';
            }
            if (!is_dir(self::$coverDir) && !mkdir(self::$coverDir, 0777, true) && !is_dir(self::$coverDir)) {
                fwrite(STDERR, "[cover] mkdir fail: {$coverDir}\n");
            }

            // 多进程分片：按 worker id 取模，每个进程只负责自己那一批流。
            // 分片键用 path 的 crc32（稳定），避免流在进程间抖动导致重复截图。
            $shardId = (int)($w->id ?? 0);
            $shardCount = max(1, (int)($w->count ?? 1));

            // control 通道：手动刷新通知 + 定时截图结果回报索引
            $client = new StreamRegistryClient($registryAddr, 'cover');
            $client->onNotify(function (array $ev) use ($client, $shardId, $shardCount): void {
                if ((string)($ev['op'] ?? '') === 'notify.cover.refresh') {
                    self::refreshCoverFromEvent($ev, $client, $shardId, $shardCount);
                }
            }, 'cover');
            $client->connect();

            // 自带定时器：扫描共享内存目录，不依赖 control 下发
            $interval = max(5, ServerConfig::$coverRefreshInterval);
            Timer::add($interval, static function () use ($shardId, $shardCount, $client): void {
                self::refreshAllFromDirectory($shardId, $shardCount, $client);
            });
        };
        return $worker;
    }

    /**
     * 扫描共享内存流目录，为「本进程负责的那一批」活跃流刷新封面。
     *
     * 多进程分片：按 path 的 crc32 对 shardCount 取模，命中 shardId 的流由本进程处理。
     * 用 path 而非下标分片，保证同一路流始终落在同一进程（避免多进程重复截图、
     * 也避免流增减导致分片漂移）。
     *
     * @param int $shardId 本进程分片号（0 .. shardCount-1）
     * @param int $shardCount 分片总数（= cover 进程数）
     */
    private static function refreshAllFromDirectory(int $shardId, int $shardCount, ?StreamRegistryClient $client = null): void
    {
        $dir = ShmStreamDirectory::open(false);
        if ($dir === null) {
            // 还没有任何生产者创建过目录段：本轮无流可截
            return;
        }
        try {
            // 一次整块读完成「回收死条目 + 列举活跃流」，
            // 避免 purgeDead() + list() 各读一次 80KB 条目区。
            $entries = $dir->listAlivePurgingDead();
        } finally {
            $dir->close();
        }
        foreach ($entries as $entry) {
            // 分片过滤：只处理落在本进程分片的流
            if ($shardCount > 1 && (crc32($entry['path']) % $shardCount) !== $shardId) {
                continue;
            }
            // 调试：MP_COVER_TRACE=1 时把「进程 id → 处理的 path」写入独立文件，
            // 用于验证多进程分片没有重复处理。
            if (getenv('MP_COVER_TRACE') === '1') {
                @file_put_contents(
                    sys_get_temp_dir() . "/cover_trace_{$shardId}.log",
                    getmypid() . "\t" . $entry['path'] . "\n",
                    FILE_APPEND
                );
            }
            self::captureCover(
                $entry['path'],
                $entry['arena'],
                $entry['slot'],
                $entry['slotsPerArena'],
                $entry['slotSize'],
                $client
            );
        }
    }

    /**
     * 处理 control 的手动刷新通知（沿用通知里携带的 shm 布局）。
     *
     * 多进程分片：只由「负责该 path 的那个进程」执行，避免 N 个进程同时
     * 截同一路流（重复解码、重复写同一文件）。分片规则与自动刷新一致。
     *
     * @param array<string, mixed> $ev
     * @param int $shardId 本进程分片号
     * @param int $shardCount 分片总数
     */
    private static function refreshCoverFromEvent(
        array $ev,
        StreamRegistryClient $client,
        int $shardId,
        int $shardCount
    ): void {
        $path = (string)($ev['path'] ?? '');
        $shm = is_array($ev['shm'] ?? null) ? $ev['shm'] : [];
        if ($path === '' || !isset($shm['arena'], $shm['slot'])) {
            return;
        }
        // 分片过滤：不归本进程负责的流直接跳过
        if ($shardCount > 1 && (crc32($path) % $shardCount) !== $shardId) {
            return;
        }
        self::captureCover(
            $path,
            (int)$shm['arena'],
            (int)$shm['slot'],
            isset($shm['slotsPerArena']) ? max(1, (int)$shm['slotsPerArena']) : 0,
            isset($shm['slotSize']) ? (int)$shm['slotSize'] : 0,
            $client
        );
    }

    /**
     * 截取一路流的封面。
     *
     * @param string $path 推流路径
     * @param int $arena arena 段序号
     * @param int $slot arena 内槽位序号
     * @param int $slotsPerArena 每段槽数
     * @param StreamRegistryClient|null $client 非 null 时回报封面索引给 control
     */
    private static function captureCover(
        string $path,
        int $arena,
        int $slot,
        int $slotsPerArena,
        int $slotSize,
        ?StreamRegistryClient $client
    ): void {
        try {
            $bus = new SharedMemoryFrameBus(
                $path, false,
                $arena,
                $slot,
                $slotsPerArena,
                $slotSize,
                isset($shm['frameSlots']) ? max(1, (int)$shm['frameSlots']) : 0,
                isset($shm['gopBlocks']) ? max(1, (int)$shm['gopBlocks']) : 0
            );
            // 一次读完整段头 364B：同时完成「归属校验 + 发布进度 + 编码类型判定」。
            // 若先 validate() 再 seqState() 会读两次（264B + 92B），
            // 封面每 60s 每流一次，读整块 364B 的绝对开销更小。
            $h = $bus->header();
            if ($h['magic'] !== 'MSFR' || $h['path'] !== $path) {
                $bus->close();
                return;
            }

            $keySeq = $h['lastKeySeq'];
            $writeSeq = $h['writeSeq'];

            // 用段头的 *Seq 字段判断编码类型（write() 写序列头时会同步更新）。
            // HEVC 流有 hvcC 序列头，avcSeq 为 0；H264 反之。
            $isHevc = $h['hevcSeq'] > 0 && $h['avcSeq'] === 0;
            $sequence = $isHevc ? $bus->readHevcSequence() : $bus->readAvcSequence();

            // 收集从关键帧起的连续帧：H.265 解码器有重排序延迟，
            // 只送关键帧一帧会 EAGAIN（实测需 4 帧才输出画面），
            // H.264 通常第一帧就够，多收几帧无副作用。
            $frames = [];
            if ($keySeq > 0) {
                $end = min($writeSeq, $keySeq + self::DECODE_LOOKAHEAD - 1);
                for ($seq = $keySeq; $seq <= $end; $seq++) {
                    $f = $bus->read($seq);
                    if ($f === null || $f['frameType'] !== 1) continue;
                    $frames[] = $f;
                }
            }
            $bus->close();

            if ($sequence === null || $frames === [] || !$frames[0]['isKey']) {
                logger()->warning('[cover] {path} no keyframe/sequence yet', ['path' => $path]);
                return;
            }

            if (!CoverDecoder::isAvailable()) {
                logger()->warning('[cover] {path} FFI/libav unavailable', ['path' => $path]);
                return;
            }

            // shm 存的是 FLV 视频标签原始载荷（首字节 frameType+codecId / packetType+CTS 前缀），
            // 解码器要的是裸 avcC/hvcC 与 AVCC NALU 区，这里先剥掉封装层。
            $config = self::unwrapVideoPayload($sequence['payload'], true);
            if ($config === null) {
                logger()->warning('[cover] {path} unexpected sequence layout', ['path' => $path]);
                return;
            }
            $nalus = [];
            foreach ($frames as $f) {
                $nalu = self::unwrapVideoPayload($f['payload'], false);
                if ($nalu !== null && $nalu !== '') $nalus[] = $nalu;
            }
            if ($nalus === []) {
                logger()->warning('[cover] {path} unexpected frame layout', ['path' => $path]);
                return;
            }

            $codecId = $isHevc ? CoverDecoder::CODEC_H265 : CoverDecoder::CODEC_H264;
            $jpeg = CoverDecoder::decodeToJpeg($config, $nalus, $codecId);
            if ($jpeg === null) {
                logger()->warning('[cover] {path} decode failed', ['path' => $path]);
                return;
            }

            $file = self::writeCover($path, $jpeg);
            if ($file === '') return;

            $client?->send('admin.cover.set', [
                'path' => $path,
                'file' => $file,
                'generatedAt' => timestamp(),
                'source' => 'shm',
            ]);
            logger()->info('[cover] {path} cover written {file}', ['path' => $path, 'file' => $file]);
        } catch (\Throwable $e) {
            logger()->error('[cover] {path} refresh fail {msg}', ['path' => $path, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * 从 shm 里的 FLV 视频载荷中剥出解码器需要的裸数据。
     *
     * shm 存的是 MediaFrame::__toString()，即 FLV 视频标签体：
     *  - 普通 AVC：`frameType(4bit)+codecId(4bit)` + packetType(1B) + CTS(3B) + 载荷
     *  - Enhanced RTMP HEVC：`1+frameType(3bit)+packetType(4bit)` + FourCC(4B) + [CTS] + 载荷
     *
     * @param string $payload shm 原始载荷
     * @param bool   $isSequence 是否为序列头（avcC/hvcC）
     * @return string|null 裸配置记录或 NALU 区；布局不符返回 null
     */
    private static function unwrapVideoPayload(string $payload, bool $isSequence): ?string
    {
        if ($payload === '') return null;

        $frame = new VideoFrame($payload);
        if ($frame->isHEVC()) {
            $packet = $frame->getHEVCPacket();
            if ($isSequence) {
                return $packet->hevcPacketType === HEVCPacket::HEVC_PACKET_TYPE_SEQUENCE_START
                    ? $packet->readPayload()
                    : null;
            }
            return $packet->isCodedFrame() ? $packet->readPayload() : null;
        }

        $packet = $frame->getAVCPacket();
        if ($isSequence) {
            return $packet->avcPacketType === AVCPacket::AVC_PACKET_TYPE_SEQUENCE_HEADER
                ? $packet->stream->readRawRemaining()
                : null;
        }
        return $packet->avcPacketType === AVCPacket::AVC_PACKET_TYPE_NALU
            ? $packet->stream->readRawRemaining()
            : null;
    }

    /**
     * 写封面文件（按流路径命名，与录像目录命名规则一致）。
     *
     * @return string 文件名；失败返回 ''
     */
    private static function writeCover(string $path, string $jpeg): string
    {
        $name = \MediaServer\Recorder\RecorderManager::sanitizePath($path);
        $file = $name . '.jpg';
        $target = self::$coverDir . DIRECTORY_SEPARATOR . $file;
        if (file_put_contents($target, $jpeg) === false) {
            logger()->error('[cover] write fail {file}', ['file' => $target]);
            return '';
        }
        return $file;
    }
}
