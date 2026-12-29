<?php

declare(strict_types=1);

/**
 * RTMP chunk 解析（推流侧）微基准。
 *
 * 直接驱动真实的 `RtmpChunkHandlerTrait::onChunkData()` + `RtmpPacketTrait::onPacketHandler()`
 * 路径，不做替身实现，只把 `rtmpHandler()` 换成计数，避免进入 GOP/转推逻辑。
 *
 * 场景口径与 docs/performance-improvements.md「方案 2.2」一致：
 *   - 视频帧 7 KB，客户端未 setChunkSize（默认 128B）→ 1 个头 + N 个 type-3 头
 *   - 音频帧 440B（按真实帧比例混入）
 *
 * 用法：
 *   php tests/bench/bench_chunk_parse.php [rounds]
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use MediaServer\Rtmp\RtmpChunk;
use MediaServer\Rtmp\RtmpChunkHandlerTrait;
use MediaServer\Rtmp\RtmpPacket;
use MediaServer\Rtmp\RtmpPacketTrait;
use MediaServer\Utils\BinaryInputStream;

/**
 * 具备「整块喂入」能力的 buffer，语义等同 WMBufferStream 的 recvBuffer。
 */
class BenchBuffer extends BinaryInputStream
{
    /**
     * @param string $data 一次 TCP 读到的全部字节
     * @return $this
     */
    public function recvBuffer(string $data): self
    {
        $this->_data = $data;
        return $this->begin();
    }
}

/**
 * 最小宿主：只提供 chunk 状态机需要的字段。
 */
class ChunkParseHost
{
    use RtmpChunkHandlerTrait;
    use RtmpPacketTrait;

    protected int $chunkHeaderLen = 0;
    protected int $chunkState = RtmpChunk::CHUNK_STATE_BEGIN;

    /** @var RtmpPacket[] */
    protected array $allPackets = [];

    protected int $inChunkSize = 128;

    protected ?RtmpPacket $currentPacket = null;

    /** @var BenchBuffer */
    public $buffer;

    public int $frameCount = 0;
    public int $byteCount = 0;

    /** @var string 最近一帧重组结果，用于校验 */
    public string $lastPayload = '';

    /**
     * @param BenchBuffer $buffer 输入缓冲
     */
    public function __construct(BenchBuffer $buffer)
    {
        $this->buffer = $buffer;
    }

    /**
     * 替代真实业务处理，只做统计。
     *
     * @param RtmpPacket $p 已重组的完整消息
     * @return void
     */
    public function rtmpHandler(RtmpPacket $p): void
    {
        $this->frameCount++;
        $this->byteCount += $p->length;
        $this->lastPayload = $p->payload;
    }

    /**
     * 设置对端 chunk size（等价于收到 Set Chunk Size 控制消息）。
     *
     * @param int $size chunk 负载大小
     * @return void
     */
    public function setInChunkSize(int $size): void
    {
        $this->inChunkSize = $size;
    }
}

/**
 * 按 RTMP 分片规则构造一帧字节流。
 *
 * @param string $payload   消息负载
 * @param int $csid         chunk stream id（≥64 时使用多字节 basic header）
 * @param int $chunkSize    对端 chunk size
 * @param int $fmt          首个 chunk 的 fmt（0/1/2/3）
 * @param int $type         消息类型（8=音频，9=视频）
 * @param int $timestamp    时间戳
 * @return string
 */
function buildFrame(string $payload, int $csid, int $chunkSize, int $fmt, int $type, int $timestamp): string
{
    $basic = basicHeader($fmt, $csid);
    $out = $basic;
    if ($fmt <= 2) {
        $out .= substr(pack('N', $timestamp), 1);
    }
    if ($fmt <= 1) {
        $out .= substr(pack('N', strlen($payload)), 1) . chr($type);
    }
    if ($fmt === 0) {
        $out .= pack('V', 1);
    }

    $cont = basicHeader(RtmpChunk::CHUNK_TYPE_3, $csid);
    $len = strlen($payload);
    $off = 0;
    while (true) {
        $size = min($chunkSize, $len - $off);
        $out .= substr($payload, $off, $size);
        $off += $size;
        if ($off >= $len) {
            break;
        }
        $out .= $cont;
    }

    return $out;
}

/**
 * 生成 basic header（与 RtmpChunkHandlerTrait::rtmpChunkBasicHeaderCreate 对齐）。
 *
 * @param int $fmt  chunk 类型
 * @param int $csid chunk stream id
 * @return string
 */
function basicHeader(int $fmt, int $csid): string
{
    if ($csid >= 64 + 255) {
        return pack('CS', $fmt << 6 | 1, $csid - 64);
    }
    if ($csid >= 64) {
        return pack('CC', $fmt << 6, $csid - 64);
    }
    return pack('C', $fmt << 6 | $csid);
}

/**
 * 运行一个场景并输出 µs/帧。
 *
 * @param string $name      场景名
 * @param array<int,array{0:string,1:int,2:int,3:int}> $frames [payload, csid, fmt, type]
 * @param int $chunkSize    对端 chunk size
 * @param int $rounds       重复轮数
 * @param bool $verify      是否校验重组结果
 * @return void
 */
function runScenario(string $name, array $frames, int $chunkSize, int $rounds, bool $verify = false): void
{
    $buffer = new BenchBuffer();
    $host = new ChunkParseHost($buffer);
    $host->setInChunkSize($chunkSize);

    $encoded = [];
    $ts = 0;
    foreach ($frames as [$payload, $csid, $fmt, $type]) {
        $ts += 33;
        $encoded[] = buildFrame($payload, $csid, $chunkSize, $fmt, $type, $ts);
    }

    if ($verify) {
        $ok = true;
        foreach ($encoded as $i => $bytes) {
            $buffer->recvBuffer($bytes);
            $before = $host->frameCount;
            $host->onChunkData();
            if ($host->frameCount !== $before + 1 || $host->lastPayload !== $frames[$i][0]) {
                $ok = false;
                printf("  !! 校验失败: frame #%d\n", $i);
                break;
            }
        }
        printf("  校验[%s]: %s\n", $name, $ok ? 'OK' : 'FAILED');
        if (!$ok) {
            exit(2);
        }
    }

    $wireBytes = 0;
    $payloadBytes = 0;
    foreach ($encoded as $i => $e) {
        $wireBytes += strlen($e);
        $payloadBytes += strlen($frames[$i][0]);
    }
    $totalFrames = $rounds * count($frames);

    $t0 = hrtime(true);
    for ($r = 0; $r < $rounds; $r++) {
        foreach ($encoded as $bytes) {
            $buffer->recvBuffer($bytes);
            $host->onChunkData();
        }
    }
    $t1 = hrtime(true);

    $elapsed = $t1 - $t0;
    printf(
        "%-40s %8.2f us/帧  %6.2f ns/线缆字节  (%d 帧, %d B 线缆, %d B 负载)\n",
        $name,
        $elapsed / 1e3 / $totalFrames,
        $elapsed / $totalFrames / $wireBytes,
        $totalFrames,
        (int)($wireBytes / count($encoded)),
        (int)($payloadBytes / count($encoded))
    );
}

$rounds = (int)($argv[1] ?? 3000);

$v7k = str_repeat("\xA5", 7000);
$v16k = str_repeat("\xC3", 16000);
$a440 = str_repeat("\x5A", 440);

echo "=== RTMP chunk 解析基准（PHP " . PHP_VERSION . " / " . PHP_OS_FAMILY . "）===\n";

// 1) 文档口径：7KB 视频帧 + 128B chunk（1 个 fmt0 + 54 个 type-3）
runScenario('7KB fmt0 +54x type3 @chunk128', [[$v7k, 5, 0, 9]], 128, $rounds, true);
// 2) 稳态常见形态：fmt1 首 chunk（带 length/type，不带 streamId）
runScenario('7KB fmt1 +54x type3 @chunk128', [[$v7k, 5, 1, 9]], 128, $rounds, true);
// 3) 稳态续帧：先 fmt1 建立 length/type，之后全走 fmt3（长度类型都不变）
runScenario('7KB fmt1 后接 fmt3 续帧 @chunk128', [[$v7k, 5, 1, 9], [$v7k, 5, 3, 9]], 128, $rounds, true);
// 4) 真实混合：视频 30fps + 音频 15fps（每种流先 fmt0 建流，之后交替 fmt1/fmt3）
$mix = [
    [$v7k, 5, 0, 9],
    [$a440, 4, 0, 8],
];
for ($i = 0; $i < 59; $i++) {
    $mix[] = [$v7k, 5, $i % 2 ? 1 : 3, 9];
    if ($i % 2 === 0) {
        $mix[] = [$a440, 4, 1, 8];
    }
}
runScenario('混合 30fps 视频+15fps 音频 @chunk128', $mix, 128, max(1, intdiv($rounds, 90)), true);
// 5) 对照：16KB 帧 + 4096 chunk（文档另一口径）
runScenario('16KB fmt0 @chunk4096', [[$v16k, 5, 0, 9]], 4096, $rounds, true);
// 6) 对照：对端已 setChunkSize 的大 chunk
runScenario('7KB fmt0 @chunk60000', [[$v7k, 5, 0, 9]], 60000, $rounds, true);
