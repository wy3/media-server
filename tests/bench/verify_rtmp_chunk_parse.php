<?php

declare(strict_types=1);

/**
 * RTMP chunk 解析正确性验证。
 *
 * 覆盖「方案 2.2」快速路径最容易出错的边界：
 *  - TCP 任意切分（逐字节喂入 + 遍历所有切点）
 *  - csid 2 / 3 / 4 / 5 / 63 / 64 / 65 / 100 / 319 / 320 / 400（1/2/3 字节 basic header）
 *  - fmt 0 / 1 / 2 / 3 任意序列
 *  - 扩展时间戳（timestamp = 0xFFFFFF，type-0 与 type-3 都要吃掉 4 字节）
 *  - 极短 payload（0 / 1 / 2 / 3 字节），验证不会因为「多等字节」卡住
 *
 * 用法：
 *   php tests/bench/verify_rtmp_chunk_parse.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use MediaServer\Rtmp\RtmpChunk;
use MediaServer\Rtmp\RtmpChunkHandlerTrait;
use MediaServer\Rtmp\RtmpPacket;
use MediaServer\Rtmp\RtmpPacketTrait;
use MediaServer\Utils\BinaryInputStream;

/**
 * 分批喂入的 buffer（模拟 TCP 分片）。
 */
class FragBuffer extends BinaryInputStream
{
    /** @var string 已到达但未消费的字节 */
    public string $pending = '';

    /** @var int 已消费的字节数（用于断言不丢字节） */
    public int $consumed = 0;

    /**
     * 追加一段 TCP 数据。
     *
     * @param string $data 新到达字节
     * @return void
     */
    public function feedBytes(string $data): void
    {
        $this->pending .= $data;
    }

    /**
     * 把未消费字节交给解析器（等价 WMBufferStream::recvBuffer）。
     *
     * @return void
     */
    public function load(): void
    {
        $this->_data = $this->pending;
        $this->begin();
    }

    /**
     * 消费已解析字节（等价 WMBufferStream::clearConnectionRecvBuffer）。
     *
     * @return void
     */
    public function commit(): void
    {
        $this->consumed += $this->_index;
        $this->pending = substr($this->pending, $this->_index);
        $this->_index = 0;
    }
}

/**
 * 最小宿主。
 */
class VerifyHost
{
    use RtmpChunkHandlerTrait;
    use RtmpPacketTrait;

    protected int $chunkHeaderLen = 0;
    protected int $chunkState = RtmpChunk::CHUNK_STATE_BEGIN;

    /** @var RtmpPacket[] */
    protected array $allPackets = [];

    protected int $inChunkSize = 128;

    protected ?RtmpPacket $currentPacket = null;

    /** @var FragBuffer */
    public $buffer;

    /** @var array<int,array{type:int,payload:string,clock:int,streamId:int,ext:bool}> */
    public array $messages = [];

    /**
     * @param FragBuffer $buffer 输入缓冲
     */
    public function __construct(FragBuffer $buffer)
    {
        $this->buffer = $buffer;
    }

    /**
     * @param RtmpPacket $p 重组完成的包
     * @return void
     */
    public function rtmpHandler(RtmpPacket $p): void
    {
        $this->messages[] = [
            'type' => $p->type,
            'payload' => $p->buffer->dump(),
            'clock' => $p->clock,
            'streamId' => $p->streamId,
            'ext' => $p->hasExtTimestamp,
        ];
    }

    /**
     * @param int $size chunk size
     * @return void
     */
    public function setInChunkSize(int $size): void
    {
        $this->inChunkSize = $size;
    }

    /**
     * 喂入一段数据并解析。
     *
     * @param string $data 新到达字节
     * @return void
     */
    public function feed(string $data): void
    {
        $this->buffer->feedBytes($data);
        $this->buffer->load();
        $this->onChunkData();
        $this->buffer->commit();
    }
}

/**
 * 生成 basic header（与 RtmpChunkHandlerTrait::rtmpChunkBasicHeaderCreate 对齐）。
 *
 * @param int $fmt  chunk 类型
 * @param int $csid chunk stream id
 * @return string
 */
function basic_header(int $fmt, int $csid): string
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
 * 输出 payload 部分：首 chunk 之外都要补 type-3 续传头。
 *
 * @param string $payload 消息负载
 * @param int $csid      chunk stream id
 * @param int $chunkSize chunk size
 * @param string $ext    type-3 续传头后附带的扩展时间戳字节（无则空串）
 * @return string
 */
function encode_payload_chunks(string $payload, int $csid, int $chunkSize, string $ext = ''): string
{
    $cont = basic_header(RtmpChunk::CHUNK_TYPE_3, $csid) . $ext;
    $len = strlen($payload);
    if ($len === 0) {
        return '';
    }

    $out = '';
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
 * 构造一条完整消息的 chunk 序列。
 *
 * @param array $m {csid,fmt,type,streamId,timestamp,payload}
 * @param int $chunkSize 对端 chunk size
 * @return string
 */
function encode_message(array $m, int $chunkSize): string
{
    $fmt = $m['fmt'];
    $csid = $m['csid'];
    $ts = $m['timestamp'];
    $hasExt = $fmt <= 2 && $ts >= RtmpPacket::MAX_TIMESTAMP;

    $out = basic_header($fmt, $csid);
    if ($fmt <= 2) {
        $out .= substr(pack('N', $hasExt ? RtmpPacket::MAX_TIMESTAMP : $ts), 1);
    }
    if ($fmt <= 1) {
        $out .= substr(pack('N', strlen($m['payload'])), 1) . chr($m['type']);
    }
    if ($fmt === 0) {
        $out .= pack('V', $m['streamId']);
    }
    if ($hasExt) {
        // fmt0/1/2 的首 chunk 在 message header 之后紧跟 4 字节扩展时间戳
        $out .= pack('N', $ts);
    }

    return $out . encode_payload_chunks($m['payload'], $csid, $chunkSize, $hasExt ? pack('N', $ts) : '');
}

$passed = 0;
$failed = 0;

/**
 * @param string $name 用例名
 * @param bool $cond 断言
 * @param string $detail 失败细节
 * @return void
 */
function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  {$name}\n";
        return;
    }
    $failed++;
    echo "  FAIL  {$name}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

/**
 * 用给定切分方式把 $stream 喂入，返回宿主。
 *
 * @param string $stream      完整字节流
 * @param int[] $cuts         切点（升序），末尾自动补 strlen
 * @param int $chunkSize      对端 chunk size
 * @return VerifyHost
 */
function run_split(string $stream, array $cuts, int $chunkSize): VerifyHost
{
    $host = new VerifyHost(new FragBuffer());
    $host->setInChunkSize($chunkSize);

    $prev = 0;
    foreach ($cuts as $cut) {
        if ($cut > $prev) {
            $host->feed(substr($stream, $prev, $cut - $prev));
            $prev = $cut;
        }
    }
    if ($prev < strlen($stream)) {
        $host->feed(substr($stream, $prev));
    }

    return $host;
}

/**
 * 期望值与实际值对比。
 *
 * @param VerifyHost $host 宿主
 * @param array $expect 期望消息列表（顺序一致）
 * @return bool
 */
function messages_match(VerifyHost $host, array $expect): bool
{
    if (count($host->messages) !== count($expect)) {
        return false;
    }
    foreach ($expect as $i => $e) {
        $a = $host->messages[$i];
        if (
            $a['type'] !== $e['type']
            || $a['payload'] !== $e['payload']
            || $a['streamId'] !== ($e['streamId'] ?? 0)
        ) {
            return false;
        }
    }
    return true;
}

echo "=== RTMP chunk 解析正确性验证 ===\n";

//--------------------------------------------------
echo "-- 1. csid 编码形式（1/2/3 字节 basic header） --\n";
$csidList = [2, 3, 4, 5, 6, 63, 64, 65, 100, 319, 320, 400];
foreach ($csidList as $csid) {
    $payload = 'payload-for-csid-' . $csid;
    $stream = encode_message([
        'csid' => $csid, 'fmt' => 0, 'type' => RtmpPacket::TYPE_VIDEO,
        'streamId' => 1, 'timestamp' => 100, 'payload' => $payload,
    ], 128);
    $host = run_split($stream, [], 128);
    check(
        "csid={$csid} 整包喂入",
        messages_match($host, [['type' => 9, 'payload' => $payload, 'streamId' => 1]]),
        'messages=' . count($host->messages)
    );
}

//--------------------------------------------------
echo "-- 2. 极短 payload（边界预判不能多等） --\n";
foreach ([0, 1, 2, 3, 10] as $n) {
    foreach ([5, 100, 400] as $csid) {
        $payload = str_repeat('A', $n);
        $stream = encode_message([
            'csid' => $csid, 'fmt' => 0, 'type' => RtmpPacket::TYPE_AUDIO,
            'streamId' => 1, 'timestamp' => 0, 'payload' => $payload,
        ], 4096);
        $host = run_split($stream, [], 4096);
        // 关键：喂完就该出包，不需要等后续消息
        check(
            "csid={$csid} payload={$n}B 立刻出包",
            messages_match($host, [['type' => 8, 'payload' => $payload, 'streamId' => 1]]),
            'messages=' . count($host->messages)
        );
    }
}

//--------------------------------------------------
echo "-- 3. 逐字节喂入（最常见 TCP 分片） --\n";
$frames = [
    ['csid' => 5, 'fmt' => 0, 'type' => 9, 'streamId' => 1, 'timestamp' => 33, 'payload' => str_repeat('V', 300)],
    ['csid' => 4, 'fmt' => 0, 'type' => 8, 'streamId' => 1, 'timestamp' => 33, 'payload' => str_repeat('A', 130)],
    ['csid' => 100, 'fmt' => 0, 'type' => 9, 'streamId' => 1, 'timestamp' => 66, 'payload' => str_repeat('W', 40)],
];
$stream = '';
foreach ($frames as $f) {
    $stream .= encode_message($f, 128);
}
$cuts = range(1, strlen($stream) - 1);
$host = run_split($stream, $cuts, 128);
check('逐字节喂入 3 条消息', messages_match($host, [
    ['type' => 9, 'payload' => $frames[0]['payload'], 'streamId' => 1],
    ['type' => 8, 'payload' => $frames[1]['payload'], 'streamId' => 1],
    ['type' => 9, 'payload' => $frames[2]['payload'], 'streamId' => 1],
]), 'messages=' . count($host->messages));

//--------------------------------------------------
echo "-- 4. 遍历所有切点（小帧全切分） --\n";
$small = encode_message([
    'csid' => 3, 'fmt' => 0, 'type' => RtmpPacket::TYPE_INVOKE,
    'streamId' => 1, 'timestamp' => 0, 'payload' => str_repeat('Z', 200),
], 128);
$allOk = true;
for ($cut = 1; $cut < strlen($small); $cut++) {
    $host = run_split($small, [$cut], 128);
    if (!messages_match($host, [['type' => RtmpPacket::TYPE_INVOKE, 'payload' => str_repeat('Z', 200), 'streamId' => 1]])) {
        $allOk = false;
        echo "    切点 {$cut} 失败（messages=" . count($host->messages) . "）\n";
        break;
    }
}
check('单一帧 ' . (strlen($small) - 1) . ' 个切点全部通过', $allOk);

//--------------------------------------------------
echo "-- 5. fmt 序列：0 → 1 → 2 → 3 → 3 --\n";
$csid = 6;
$p = str_repeat('Q', 500);
$stream = '';
// fmt0：完整 11 字节头
$stream .= encode_message(['csid' => $csid, 'fmt' => 0, 'type' => 9, 'streamId' => 7, 'timestamp' => 0, 'payload' => $p], 128);
// fmt1：新 timestamp delta + length + type（长度仍 500）
$stream .= basic_header(1, $csid) . substr(pack('N', 33), 1) . substr(pack('N', 500), 1) . chr(9)
    . encode_payload_chunks($p, $csid, 128);
// fmt2：只有 timestamp delta
$stream .= basic_header(2, $csid) . substr(pack('N', 33), 1) . encode_payload_chunks($p, $csid, 128);
// fmt3 × 2：完全复用上一条
$stream .= basic_header(3, $csid) . encode_payload_chunks($p, $csid, 128);
$stream .= basic_header(3, $csid) . encode_payload_chunks($p, $csid, 128);

$host = run_split($stream, [], 128);
check('fmt 0/1/2/3/3 链式解析出 5 条', count($host->messages) === 5, 'got ' . count($host->messages));
check('fmt 链 payload 全部正确', messages_match($host, array_fill(0, 5, ['type' => 9, 'payload' => $p, 'streamId' => 7])));

//--------------------------------------------------
echo "-- 6. 扩展时间戳（timestamp = 0xFFFFFF） --\n";
// fmt0 / fmt1：单条消息即可自洽
foreach ([0, 1] as $fmt) {
    $payload = str_repeat('E', $fmt === 0 ? 1 : 700);
    $stream = encode_message([
        'csid' => 5, 'fmt' => $fmt, 'type' => 9, 'streamId' => 1,
        'timestamp' => RtmpPacket::MAX_TIMESTAMP, 'payload' => $payload,
    ], 128);
    $host = run_split($stream, [], 128);
    $ok = count($host->messages) === 1
        && $host->messages[0]['payload'] === $payload
        && $host->messages[0]['ext'] === true;
    check("fmt={$fmt} 扩展时间戳（含 type-3 续传）", $ok, 'messages=' . count($host->messages));
}

// fmt2 / fmt3 没有 length 字段，必须先由 fmt0/1 建立消息上下文
$payload = str_repeat('E', 700);
$base = encode_message([
    'csid' => 5, 'fmt' => 0, 'type' => 9, 'streamId' => 1,
    'timestamp' => RtmpPacket::MAX_TIMESTAMP, 'payload' => $payload,
], 128);
foreach ([2, 3] as $fmt) {
    $tail = basic_header($fmt, 5);
    if ($fmt === 2) {
        $tail .= substr(pack('N', RtmpPacket::MAX_TIMESTAMP), 1);
    }
    $stream = $base . $tail . pack('N', RtmpPacket::MAX_TIMESTAMP)
        . encode_payload_chunks($payload, 5, 128, pack('N', RtmpPacket::MAX_TIMESTAMP));

    $host = run_split($stream, [], 128);
    $ok = count($host->messages) === 2
        && $host->messages[1]['payload'] === $payload
        && $host->messages[1]['ext'] === true;
    check("fmt={$fmt} 扩展时间戳（承接 fmt0 消息）", $ok, 'messages=' . count($host->messages));
}

//--------------------------------------------------
echo "-- 7. 混合流交错 + chunk size 4096 --\n";
$v = str_repeat('V', 9000);
$a = str_repeat('A', 400);
$stream = '';
$stream .= encode_message(['csid' => 5, 'fmt' => 0, 'type' => 9, 'streamId' => 1, 'timestamp' => 0, 'payload' => $v], 4096);
$stream .= encode_message(['csid' => 4, 'fmt' => 0, 'type' => 8, 'streamId' => 1, 'timestamp' => 0, 'payload' => $a], 4096);
$stream .= basic_header(3, 5) . encode_payload_chunks($v, 5, 4096);
$stream .= basic_header(3, 4) . encode_payload_chunks($a, 4, 4096);
$host = run_split($stream, range(1, strlen($stream) - 1), 4096);
check('两条流交错 + 逐字节喂入', messages_match($host, [
    ['type' => 9, 'payload' => $v, 'streamId' => 1],
    ['type' => 8, 'payload' => $a, 'streamId' => 1],
    ['type' => 9, 'payload' => $v, 'streamId' => 1],
    ['type' => 8, 'payload' => $a, 'streamId' => 1],
]), 'messages=' . count($host->messages));

//--------------------------------------------------
echo "-- 8. 不丢字节（消费量 + 残留 = 输入量） --\n";
$host = new VerifyHost($buf = new FragBuffer());
$host->setInChunkSize(128);
$stream = encode_message(['csid' => 5, 'fmt' => 0, 'type' => 9, 'streamId' => 1, 'timestamp' => 0, 'payload' => str_repeat('D', 1000)], 128);
$partial = substr($stream, 0, 37);
$host->feed($partial);
check('半包时未产出消息', count($host->messages) === 0);
check(
    '半包时消费量 + 残留 = 输入量',
    $buf->consumed + strlen($buf->pending) === strlen($partial),
    'consumed=' . $buf->consumed . ' pending=' . strlen($buf->pending) . ' fed=' . strlen($partial)
);
check(
    '半包时残留是输入的后缀',
    $partial === substr($partial, 0, $buf->consumed) . $buf->pending
);
$host->feed(substr($stream, 37));
check('补齐后产出 1 条消息', count($host->messages) === 1);
check('补齐后消费全量字节', $buf->consumed === strlen($stream), 'consumed=' . $buf->consumed . '/' . strlen($stream));

//--------------------------------------------------
echo "\n";
echo $failed === 0
    ? "ALL {$passed} CHECK(S) PASSED\n"
    : "{$failed} OF " . ($passed + $failed) . " CHECK(S) FAILED\n";
exit($failed === 0 ? 0 : 1);
