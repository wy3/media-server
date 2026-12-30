<?php

/**
 * 冒烟测试：不启动服务、不依赖 ffmpeg，仅验证核心纯逻辑可用。
 *
 * 覆盖：
 *  - Composer 自动加载与 PSR-4 映射
 *  - MP4 box 生成的字节结构（长度前缀、类型标识）
 *  - RTMP 握手 S1/S2 的长度与回显字段
 *  - AVC SPS 的 Exp-Golomb 解析与分辨率/档次识别
 *  - HTTP chunked 流式解析、跨包 chunk、溢出检测、连接关闭清理
 *  - 录像路径安全化与 SQLite 索引 schema 建表
 *  - 刷帧预算、慢连接状态机、共享内存环满丢帧
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use MediaServer\MediaReader\AVCSequenceParameterSet;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\PushServer\PlaySendStateTrait;
use MediaServer\PushServer\PlayStreamInterface;
use MediaServer\Recorder\Mp4Muxer;
use MediaServer\Recorder\RecordIndex;
use MediaServer\Recorder\RecorderManager;
use MediaServer\Rtmp\RtmpHandshake;
use MediaServer\ServerConfig;
use MediaServer\Utils\PlayPackCache;
use MediaServer\Utils\PlaySendState;
use MediaServer\Utils\SharedMemoryFrameBus;
use MediaServer\Utils\SharedMemoryFrameBusConsumer;
use MediaServer\Utils\StreamRegistryClient;
use Evenement\EventEmitterTrait;
use MediaServer\Http\ExtHttpProtocol;
use MediaServer\Http\RequestBodyStream;
use MediaServer\Http\PushInputStream;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;

$passed = 0;
$failed = 0;

/**
 * 断言辅助：条件为真则计入通过，否则记录失败。
 *
 * @param string $name 断言名称
 * @param bool $condition 断言结果
 * @param string $detail 失败时的补充信息
 */
function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  {$name}\n";
        return;
    }
    $failed++;
    echo "  FAIL  {$name}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

echo "== 自动加载 ==\n";
$classes = [
    MediaServer\Rtmp\RtmpStream::class,
    MediaServer\Flv\FlvPlayStream::class,
    MediaServer\Http\HttpWMServer::class,
    MediaServer\Recorder\Mp4Recorder::class,
    MediaServer\Admin\AdminAuth::class,
];
foreach ($classes as $class) {
    check('class_exists ' . $class, class_exists($class));
}
check('function timestamp()', function_exists('timestamp') && timestamp() > 0);

echo "== MP4 box ==\n";
$ftyp = Mp4Muxer::ftyp();
check('ftyp 长度前缀与实际一致', unpack('N', substr($ftyp, 0, 4))[1] === strlen($ftyp));
check('ftyp 类型标记', substr($ftyp, 4, 4) === 'ftyp');

$payload = 'payload';
$box = Mp4Muxer::box('mdat', $payload);
check('box 长度 = 8 + payload', strlen($box) === 8 + strlen($payload));
check('box 长度前缀与实际一致', unpack('N', substr($box, 0, 4))[1] === strlen($box));
check('box 类型标记', substr($box, 4, 4) === 'mdat');
check('box 载荷完整', substr($box, 8) === $payload);

$moov = Mp4Muxer::moov(
    ['avcC' => str_repeat("\x01", 32), 'width' => 1280, 'height' => 720],
    ['esds' => str_repeat("\x05", 16), 'channels' => 2, 'samplerate' => 44100]
);
check('moov 长度前缀与实际一致', unpack('N', substr($moov, 0, 4))[1] === strlen($moov));
check('moov 含 mvhd', str_contains($moov, 'mvhd'));
check('moov 含视频 trak', str_contains($moov, 'avc1'));
check('moov 含音频 trak', str_contains($moov, 'mp4a'));
check('moov 含 mvex', str_contains($moov, 'mvex'));

$samples = [
    ['dts' => 0, 'dur' => 40, 'cts' => 0, 'size' => 100, 'flags' => 0x02000000],
    ['dts' => 40, 'dur' => 40, 'cts' => 80, 'size' => 50, 'flags' => 0x01010000],
];
$moof = Mp4Muxer::buildTrackFragment(1, 1, $samples, 1000, 0);
check('moof 含 mfhd/traf/trun', str_contains($moof, 'mfhd') && str_contains($moof, 'traf') && str_contains($moof, 'trun'));
check('moof 长度前缀与实际一致', unpack('N', substr($moof, 0, 4))[1] === strlen($moof));
// 有非零 CTS 时必须带上 sample-composition-time-offset（0x000800）
check('存在 CTS 时 trun flags 含 0x800', (unpack('N', substr($moof, strpos($moof, 'trun') + 4, 4))[1] & 0x800) === 0x800);

echo "== RTMP 握手 ==\n";
$c1 = pack('NNa1528', 12345, 0, make_random_str(1528));
$s0s1s2 = RtmpHandshake::handshakeGenerateS0S1S2($c1);
check('S0S1S2 总长 1+1536+1536', strlen($s0s1s2) === 3073);
check('S0 版本号 = 3', ord($s0s1s2[0]) === 3);
// 布局：S0(1) + S1(1536) + S2(1536)
$s2 = substr($s0s1s2, 1 + 1536);
check('S2 长度 1536', strlen($s2) === 1536);
check('S2 回显 C1 时间戳', unpack('N', substr($s2, 0, 4))[1] === 12345);
check('S2 回显 C1 随机数', substr($s2, 8) === substr($c1, 8));

echo "== AVC SPS 解析 ==\n";
// 1280x720 High profile 的最小 avcC：configurationVersion + profile + compat + level + 0xFF + 0xE1 + len + sps
// 这里直接构造一段已知 SPS 字节，校验 Exp-Golomb 读取路径不会崩溃且能取到 profile/level。
$avcC = "\x01\x64\x00\x1f\xff\xe1\x00\x0d" . "\x67\x64\x00\x1f\xac\xd9\x40\x50\x05\xbb\x01\x10\x00";
$sps = null;
try {
    $sps = new AVCSequenceParameterSet(substr($avcC, 8));
    check('SPS 解析无异常', true);
    check('SPS profile = 100 (High)', $sps->profile === 100, 'got ' . $sps->profile);
    check('SPS profile 名称', $sps->getAVCProfileName() === 'High', 'got ' . $sps->getAVCProfileName());
} catch (Throwable $e) {
    check('SPS 解析无异常', false, $e->getMessage());
}

echo "== HEVC 解析 ==\n";
// Enhanced RTMP 首字节：0x90 = 1(扩展标志) + 001(关键帧) + 0000(packetType=0)
// 随后 4 字节 FourCC + hvcC。此处构造最小 hvcC（含 VPS/SPS/PPS 数组）。
$hvcC = "\x01" . chr(0x01 | (95 << 3 & 0xF8))  // 占位，仅验证不崩
    . str_repeat("\x00", 10)
    . chr(120) . "\x00\x00" . "\x0F\x00" . "\x00"
    . "\x03\x00\x00";
$enhancedFrame = chr(0x90) . 'hvc1' . $hvcC;
$vf = new VideoFrame($enhancedFrame, 0);
check('Enhanced RTMP 被识别', $vf->isEnhanced === true);
check('Enhanced RTMP frameType = 1（关键帧）', $vf->frameType === 1, 'got ' . $vf->frameType);
check('Enhanced RTMP packetType = 0（序列头）', $vf->exPacketType === 0, 'got ' . $vf->exPacketType);
check('Enhanced RTMP FourCC = hvc1', $vf->exVideoFourCC === 'hvc1', 'got ' . $vf->exVideoFourCC);
check('codecId=0 仍能认出 H265', $vf->getVideoCodecName() === 'H265', 'got ' . $vf->getVideoCodecName());
check('isHEVC() 为真', $vf->isHEVC() === true);

// CodedFramesX（packetType=3）：0xA3 = 1 + 010 + 0011，不带 CTS
$codedX = new VideoFrame(chr(0xA3) . 'hvc1' . "\x00\x00\x03\xe8" . "\x00\x00\x00", 0);
$hp = $codedX->getHEVCPacket();
check('CodedFramesX packetType = 3', $hp->hevcPacketType === 3, 'got ' . $hp->hevcPacketType);
check('CodedFramesX 被认作编码帧', $hp->isCodedFrame() === true);
check('CodedFramesX CTS 为 0', $hp->compositionTime === 0, 'got ' . $hp->compositionTime);

// legacy codecId=12：首字节 0x1C = 0001(关键帧) + 1100(12)
$legacy = new VideoFrame(chr(0x1C) . "\x00" . "\x00\x00\x28" . "\x00\x00\x00\x01", 0);
$lhp = $legacy->getHEVCPacket();
check('legacy codecId=12 被识别为 HEVC', $legacy->isHEVC() === true);
check('legacy packetType = 0', $lhp->hevcPacketType === 0, 'got ' . $lhp->hevcPacketType);
check('legacy 不被当作 Enhanced', $legacy->isEnhanced === false);

echo "== 刷帧调度 ==\n";
putenv('MP_POLL_BUDGET_MS=7.5');
ServerConfig::loadFromEnv();
check('MP_POLL_BUDGET_MS 生效', ServerConfig::$pollBudgetMs === 7.5, 'got ' . ServerConfig::$pollBudgetMs);
putenv('MP_POLL_BUDGET_MS');
ServerConfig::$pollBudgetMs = 4.0;

$consumer = new SharedMemoryFrameBusConsumer(new StreamRegistryClient('127.0.0.1:1'), 0.01, false);
$dispatchReflection = new ReflectionMethod(SharedMemoryFrameBusConsumer::class, 'dispatch');
check('dispatch 支持 deadline 与帧数上限', count($dispatchReflection->getParameters()) === 4);

echo "== 播放端发送状态 ==\n";
check('PlaySendState 状态值', PlaySendState::RUNNING === 0 && PlaySendState::PAUSED === 1 && PlaySendState::WAIT_KEYFRAME === 2);

/**
 * 测试用播放端：记录序列头与帧，验证 WAIT_KEYFRAME 恢复时的缓存隔离。
 */
final class SmokePlayStream implements PlayStreamInterface
{
    use EventEmitterTrait;
    use PlaySendStateTrait;

    public array $frames = [];
    public int $sequenceHeaders = 0;
    public ?PlayPackCache $lastCache = null;

    public function isPlayerIdling(): bool { return false; }
    public function startPlay(): void {}
    public function playClose(): void {}
    public function getPlayPath(): string { return '/live/test'; }
    public function isEnableAudio(): bool { return true; }
    public function isEnableVideo(): bool { return true; }
    public function isEnableGop(): bool { return true; }
    public function setEnableAudio(bool $status): void {}
    public function setEnableVideo(bool $status): void {}
    public function setEnableGop(bool $status): void {}

    public function sendSequenceHeaders(): void
    {
        $this->sequenceHeaders++;
    }

    public function frameSend(MediaFrame $frame, ?PlayPackCache $playPackCache = null): PlayPackCache
    {
        $this->frames[] = $frame;
        $this->lastCache = $playPackCache ?? new SmokePlayPackCache();
        return $this->lastCache;
    }
}

/**
 * 测试用组包载体。
 */
final class SmokePlayPackCache extends PlayPackCache
{
}

$playing = new SmokePlayStream();
$waiting = new SmokePlayStream();
$waiting->setSendState(PlaySendState::WAIT_KEYFRAME);
$paused = new SmokePlayStream();
$paused->setSendState(PlaySendState::PAUSED);
\MediaServer\MediaServer::$playerStream['/live/test'] = [
    spl_object_id($playing) => $playing,
    spl_object_id($waiting) => $waiting,
    spl_object_id($paused) => $paused,
];

$keyFrame = new VideoFrame(chr(0x17) . str_repeat("\x00", 8), 0);
\MediaServer\MediaServer::sendToPlayersByPath($keyFrame, '/live/test');
check('RUNNING 播放端收到关键帧', count($playing->frames) === 1);
check('PAUSED 播放端跳过帧', count($paused->frames) === 0);
check('WAIT_KEYFRAME 收到关键帧', count($waiting->frames) === 1);
check('WAIT_KEYFRAME 重发序列头', $waiting->sequenceHeaders === 1);
check('WAIT_KEYFRAME 恢复 RUNNING', $waiting->sendState() === PlaySendState::RUNNING);
check('WAIT_KEYFRAME 恢复时使用独立缓存链', $waiting->lastCache !== $playing->lastCache);
unset(\MediaServer\MediaServer::$playerStream['/live/test']);

echo "== 环满丢帧 ==\n";
$shmPath = '/live/smoke-ring-' . bin2hex(random_bytes(4));
$smokeArena = random_int(1, 100000);
$smokeSlotSize = 4096 + 4 * 65536 + 32 * 40 + 1 * 4096;
$bus = new SharedMemoryFrameBus($shmPath, true, $smokeArena, 0, 4, $smokeSlotSize, 32, 1);
$keyPayload = str_repeat('K', 2048);
$smallPayload = str_repeat('P', 256);
check('I 帧写入成功', $bus->write($keyPayload, true) > 0);
$keySeq = $bus->seqState()['writeSeq'];
$lastSmallSeq = 0;
for ($i = 0; $i < 7; $i++) {
    $lastSmallSeq = $bus->write($smallPayload);
}
check('环满时 write 返回 0', ($ret = $bus->write(str_repeat('B', 384))) === 0, 'got ' . $ret);
check('环满时 writeSeq 不推进', $bus->seqState()['writeSeq'] === $lastSmallSeq);
$keyFrameData = $bus->read($keySeq);
check('环满不覆盖 I 帧', $keyFrameData !== null && $keyFrameData['payload'] === $keyPayload);
check('环满后当前 GOP 标记为 broken', $bus->seqState()['gopBroken'] === 1);
check('broken GOP 后续小帧不再写入', $bus->write(str_repeat('S', 128)) === 0);
check('broken GOP writeSeq 不推进', $bus->seqState()['writeSeq'] === $lastSmallSeq);
$recoverySeq = $bus->write(str_repeat('K2', 1024), true);
check('下一个 I 帧恢复写入', $recoverySeq > $lastSmallSeq);
check('下一个 I 帧清除 broken 状态', $bus->seqState()['gopBroken'] === 0);
check('恢复后可写普通帧', $bus->write(str_repeat('S', 128)) > $recoverySeq);
$bus->destroy();

echo "== 共享内存布局默认值 ==\n";
// 模拟段头尚未写完的消费者：构造参数提供权威布局，read() 不应因 frameSlots=0 除零。
$layoutArena = random_int(100001, 200000);
$layoutSlotSize = 4096 + 4 * 65536 + 24 * 40 + 1 * 4096;
$layoutPath = '/live/smoke-layout-' . bin2hex(random_bytes(4));
$layoutKey = SharedMemoryFrameBus::keyForArena($layoutArena);
$layoutShm = @shmop_open($layoutKey, 'n', 0644, $layoutSlotSize * 4);
if ($layoutShm !== false) {
    shmop_write($layoutShm, str_repeat("\0", $layoutSlotSize), $layoutSlotSize);
    $layoutBus = new SharedMemoryFrameBus(
        $layoutPath,
        false,
        $layoutArena,
        1,
        4,
        $layoutSlotSize,
        24,
        1
    );
    check('消费者构造参数保留 frameSlots', $layoutBus->frameSlots() === 24);
    check('消费者构造参数保留 gopBlocks', $layoutBus->gopBlocks() === 1);
    check('段头未就绪时 read 不除零', $layoutBus->read(1) === null);
    $layoutBus->close();
    shmop_delete($layoutShm);
    shmop_close($layoutShm);
} else {
    check('消费者构造参数保留 frameSlots', false, 'failed to create layout shm');
    check('消费者构造参数保留 gopBlocks', false, 'failed to create layout shm');
    check('段头未就绪时 read 不除零', false, 'failed to create layout shm');
}

echo "== mp4 hvc1 box ==\n";
$hvcMoov = Mp4Muxer::moov(['codec' => 'h265', 'hvcC' => str_repeat("\x01", 64), 'width' => 1920, 'height' => 1080]);
check('HEVC moov 含 hvc1 样本条目', str_contains($hvcMoov, 'hvc1'));
check('HEVC moov 含 hvcC 配置', str_contains($hvcMoov, 'hvcC'));
check('HEVC moov 不含 avc1', !str_contains($hvcMoov, 'avc1'));
check('HEVC moov 长度前缀正确', unpack('N', substr($hvcMoov, 0, 4))[1] === strlen($hvcMoov));
check('HEVC ftyp 含 hvc1 brand', str_contains(Mp4Muxer::ftypHEVC(), 'hvc1'));

/**
 * 构造带 ExtHttpProtocol 的 TcpConnection，用于协议层测试。
 *
 * @return TcpConnection
 */
function smokeHttpConnection(): TcpConnection
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($server === false) {
        throw new RuntimeException('Unable to create test socket: ' . $errstr);
    }
    $address = stream_socket_get_name($server, false);
    $client = stream_socket_client("tcp://$address", $cerrno, $cerrstr, 1);
    stream_socket_accept($server, 1);
    fclose($server);
    if ($client === false) {
        throw new RuntimeException('Unable to connect test socket: ' . $cerrstr);
    }
    $connection = new TcpConnection(new Select(), $client, '127.0.0.1:1234');
    $connection->protocol = ExtHttpProtocol::class;
    $connection->context = new stdClass();
    return $connection;
}

echo "== HTTP chunked 流式解析 ==\n";
$chunkedHeader = "POST /live/x.flv HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n";
$chunkedConn = smokeHttpConnection();
$headerLength = ExtHttpProtocol::input($chunkedHeader, $chunkedConn);
check('POST chunked 只返回 header 长度', $headerLength === strlen($chunkedHeader), 'got ' . var_export($headerLength, true));
check('POST chunked 建立 bodyStream', isset($chunkedConn->context->bodyStream));
$bodyStream = $chunkedConn->context->bodyStream;
$chunks = [];
$bodyStream->on('data', static function (string $data) use (&$chunks): void {
    $chunks[] = $data;
});
$firstConsumed = $bodyStream->feed("3\r\nab");
check('跨包 chunk：首包未重复解析', $chunks === [] && $firstConsumed > 0);
$secondConsumed = $bodyStream->feed("c\r\n0\r\n\r\nNEXT");
check('跨包 chunk：尾包完成解析', $chunks === ['abc'], 'got ' . json_encode($chunks));
check('跨包 chunk：正确结束', $bodyStream->isEnded());
check('跨包 chunk：终止块后保留 pipelined 字节', $secondConsumed < strlen("c\r\n0\r\n\r\nNEXT"));

$overflowStream = new RequestBodyStream(null);
$overflowError = null;
$overflowStream->on('error', static function (Throwable $e) use (&$overflowError): void {
    $overflowError = $e->getMessage();
});
$overflowStream->feed("FFFFFFFFFFFFFFFF\r\n");
check('chunk size 溢出报错', $overflowError !== null, 'got ' . var_export($overflowError, true));

$closeConn = smokeHttpConnection();
$closeStream = new RequestBodyStream(null);
$closeConn->context->bodyStream = $closeStream;
$closeError = null;
$closeStream->on('error', static function (Throwable $e) use (&$closeError): void {
    $closeError = $e->getMessage();
});
ExtHttpProtocol::onClose($closeConn);
check('连接关闭触发 bodyStream 清理', $closeError !== null);

echo "== PushInputStream（WS-FLV 推流输入） ==\n";
$pushStream = new PushInputStream();
$buffered = [];
$pushStream->push('a');
$pushStream->push('b');
$pushStream->on('data', static function (string $data) use (&$buffered): void {
    $buffered[] = $data;
});
check('push 前缓存的字节在绑定监听器后回放', $buffered === ['a', 'b'], json_encode($buffered));
$pushStream->push('c');
check('push 直接触发 data', $buffered === ['a', 'b', 'c'], json_encode($buffered));
$closed = false;
$pushStream->on('close', static function () use (&$closed): void { $closed = true; });
$pushStream->end();
check('end 触发 close', $closed);
check('end 后 isEnded', $pushStream->isEnded());
$pushStream->push('ignored');
check('end 后 push 被忽略', $buffered === ['a', 'b', 'c'], json_encode($buffered));

echo "== 录像路径与索引 ==\n";
check('sanitizePath 归一斜杠', RecorderManager::sanitizePath('/live/cam1') === 'live_cam1');
check('sanitizePath 空路径降级', RecorderManager::sanitizePath('//') === 'default');

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ms_smoke_' . bin2hex(random_bytes(4));
@mkdir($tmpRoot, 0777, true);
RecorderManager::$recordPath = $tmpRoot;
$dir = RecorderManager::recordDir('/live/cam1');
check('recordDir 落在 recordPath 下', str_starts_with($dir, $tmpRoot));

$appended = RecordIndex::appendSegment('/live/cam1', ['video' => ['width' => 1280]], [
    'file' => 'seg_1.mp4',
    'start' => 1000,
    'end' => 2000,
    'duration' => 1000,
    'size' => 4096,
]);
check('索引写入成功', $appended === true);
$files = RecorderManager::listRecordFiles('/live/cam1');
check('索引可读回 1 条', count($files) === 1, 'got ' . count($files));
check('索引含起始时间', ($files[0]['start'] ?? null) === 1000);
check('索引含文件名', ($files[0]['file'] ?? null) === 'seg_1.mp4');
check('recordings.db 已创建', is_file($tmpRoot . '/recordings.db'));

echo "== RelaySourceManager（数字字符串 id） ==\n";
$relayDb = $tmpRoot . '/relay_sources.db';
$relayPdo = \MediaServer\RemoteSource\Common\RelaySourceStore::open($relayDb);
$now = timestamp();
$st = $relayPdo->prepare('INSERT INTO relay_sources
    (id, name, type, url, local_path, auto_start, auto_record, audio_policy, headers_json, created_at, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$st->execute(['301', 'test', 'rtsp', 'rtsp://127.0.0.1/stream', '/live/test', 0, 0, 'use', '{}', $now, $now]);
$st = $relayPdo->prepare('INSERT INTO relay_runtime
    (source_id, status, reason, retry_count, owner_pid, epoch, desired_running, last_start_at, last_connected_at,
     last_error_at, bytes_read_rate, video_codec_name, audio_codec_name, video_width, video_height, video_fps, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$st->execute(['301', 'CONNECTING', '', 0, 0, 0, 0, 0, 0, 0, 0, '', '', 0, 0, 0, $now]);
$manager = new \MediaServer\RemoteSource\Common\RelaySourceManager(
    $relayDb,
    static function (int $pid, array $event): void {},
    static function (string $path): bool { return false; }
);
$listed = $manager->list();
check('数字字符串 id 恢复运行状态不崩溃', count($listed) === 1);
check('数字字符串 id 列表保持字符串', ($listed[0]['id'] ?? null) === '301');
check('数字字符串 id 状态归一为 STOPPED', ($listed[0]['status'] ?? null) === 'STOPPED');

// 清理临时库（WAL 模式下可能残留 -wal/-shm）
foreach (['', '-wal', '-shm'] as $suffix) {
    @unlink($tmpRoot . '/recordings.db' . $suffix);
    @unlink($tmpRoot . '/relay_sources.db' . $suffix);
}
@rmdir($tmpRoot);

/**
 * 构造一个 188 字节 TS 包。
 *
 * @param int $pid PID
 * @param string $payload 载荷（184 字节以内）
 * @param int $pusi payload_unit_start_indicator
 * @return string TS 包字节
 */
function tsPacket(int $pid, string $payload, int $pusi = 0): string
{
    $header = chr(0x47) . chr(($pusi << 6) | (($pid >> 8) & 0x1F)) . chr($pid & 0xFF) . chr(0x10);
    return $header . $payload . str_repeat("\x00", 188 - 4 - strlen($payload));
}

/**
 * 构造最小 MPEG-TS 字节流：PAT + 一条 PMT + 指定 PES。
 *
 * @param array $pmtStreams PMT 的 ES 列表 [[stream_type, es_pid], ...]
 * @param array $pes PES 列表 [[pid, payload], ...]
 * @return string TS 字节流
 */
function buildTsWithPmt(array $pmtStreams, array $pes): string
{
    $ts = '';
    // PAT：program 1 → PMT PID 100
    $patPayload = chr(0x00) . chr(0xB0) . chr(0x0D) . chr(0x00) . chr(0x01) . chr(0xE0) . chr(0x00) . chr(0x01) . "\x00\x00\x00\x00";
    $ts .= tsPacket(0x00, $patPayload);
    // PMT
    $pmtBody = chr(0xE0) . chr(0x00) . chr(0x32) . chr(0x00) . chr(0x01) . chr(0x00) . chr(0x00) . chr(0x00);
    $esInfo = '';
    foreach ($pmtStreams as [$type, $pid]) {
        $esInfo .= chr($type) . chr(0xE0 | (($pid >> 8) & 0x1F)) . chr($pid & 0xFF) . chr(0xF0) . chr(0x00);
    }
    $pmtBody = substr($pmtBody, 0, 9) . chr(strlen($esInfo)) . $esInfo . "\x00\x00\x00";
    $pmtPayload = chr(0x00) . $pmtBody;
    $ts .= tsPacket(0x100, $pmtPayload);
    // PES
    foreach ($pes as [$pid, $payload]) {
        $pesPackets = pesToTsPackets($pid, $payload);
        $ts .= implode('', $pesPackets);
    }
    return $ts;
}

/**
 * 把 PES 载荷打成 TS 包（每包 188 字节，含 PES 头）。
 *
 * @param int $pid PID
 * @param string $payload PES 载荷
 * @return list<string> TS 包列表
 */
function pesToTsPackets(int $pid, string $payload): array
{
    $pes = "\x00\x00\x01" . chr(0xE0) . chr(0x00) . chr(0x00) . chr(0x00) . chr(0x00) . chr(0x00) . chr(0x00) . chr(0x00) . chr(0x00) . chr(strlen($payload)) . chr(0x00) . $payload;
    $out = [];
    $offset = 0;
    $first = true;
    while ($offset < strlen($pes) || $first) {
        $first = false;
        $chunk = substr($pes, $offset, 184 - 4);
        $offset += strlen($chunk);
        $pusi = $offset >= strlen($pes) ? 0 : 0x40;
        $af = chr(0x10) . chr(0x00);
        $out[] = tsPacket($pid, $af . $chunk, $pusi);
    }
    return $out;
}

echo "== CodecConverter（Annex-B / ADTS 转换） ==\n";
use MediaServer\RemoteSource\Common\CodecConverter;

// 构造最小 SPS/PPS（真实 SPS 字节由 ffmpeg 生成，这里用合法结构验证组装）
$sps = "\x67\x64\x00\x1f\xac\xd9\x40\x50\x05\xbb\x01\x10\x00";
$pps = "\x68\xce\x3c\x80";
$nalus = CodecConverter::splitAnnexB(
    "\x00\x00\x00\x01" . $sps . "\x00\x00\x01" . $pps . "\x00\x00\x01" . "\x65\x88\x84\x21"
);
check('splitAnnexB 切出 3 个 NALU', count($nalus) === 3, 'got ' . count($nalus));
check('splitAnnexB 去除起始码', str_starts_with($nalus[0], "\x67"));
check('splitAnnexB 去除尾零填充', substr($nalus[2], -1) !== "\x00");

$avcC = CodecConverter::buildAvcC($sps, $pps);
check('avcC 含 configurationVersion=1', ord($avcC[0]) === 1);
check('avcC profile 取自 SPS', ord($avcC[1]) === ord($sps[1]));
check('avcC 含 lengthSizeMinusOne=0xff', $avcC[4] === "\xff");
check('avcC 含 numSPS=0xe1', $avcC[5] === "\xe1");
check('avcC SPS 长度前缀正确', unpack('n', substr($avcC, 6, 2))[1] === strlen($sps));

$seqFrame = CodecConverter::buildAvcSequenceFrame($sps, $pps);
$seqData = (string)$seqFrame;
check('序列头帧首字节 0x17（关键帧+AVC）', ord($seqData[0]) === 0x17);
check('序列头帧 packetType=0', ord($seqData[1]) === 0);

$idr = "\x65\x88\x84\x21";
$naluFrame = CodecConverter::buildAvcNaluFrame([$idr], 100, 100);
$naluData = (string)$naluFrame;
check('NALU 帧首字节 0x17（IDR 关键帧）', ord($naluData[0]) === 0x17);
check('NALU 帧 packetType=1', ord($naluData[1]) === 1);
check('NALU 帧时间戳取 dts', $naluFrame->timestamp === 100);
$pFrame = CodecConverter::buildAvcNaluFrame([$idr], 100, 60);
$pData = (string)$pFrame;
check('NALU 帧 CTS=pts-dts', ord($pData[2]) === 0 && ord($pData[3]) === 0 && ord($pData[4]) === 40);
check('NALU 帧跳过 SPS/PPS/AUD', CodecConverter::buildAvcNaluFrame([$sps, $pps], 0, 0) === null);

// ADTS 帧：profile 字段存 audioObjectType-1（2bit），值 1 → profile=2(LC)；sampleIndex=3(48000)
$adts = chr(0xff) . chr(0xf1) . chr((1 << 6) | (3 << 2)) . chr(0) . chr(10 >> 3) . chr((10 & 7) << 5) . "\x00" . "\x01\x02\x03";
$adtsFrames = CodecConverter::stripAdts($adts);
check('stripAdts 解析 1 帧', count($adtsFrames) === 1, 'got ' . count($adtsFrames));
check('stripAdts 剥离头取 raw', $adtsFrames[0]['raw'] === "\x01\x02\x03");
check('stripAdts 采样率 48000', $adtsFrames[0]['sampleRate'] === 48000);
check('stripAdts 头字段 profile=2', $adtsFrames[0]['header']['profile'] === 2);
check('stripAdts 头字段 channel=0', $adtsFrames[0]['header']['channel'] === 0);
check('stripAdts 非法同步字停止', CodecConverter::stripAdts("\x01\x02\x03") === []);

$aacSeq = CodecConverter::buildAacSequenceFrame("\x01\x02\x03", $adtsFrames[0]['header']);
$aacSeqData = (string)$aacSeq;
check('AAC 序列头首字节 0xAF', ord($aacSeqData[0]) === 0xaf);
check('AAC 序列头 packetType=0', ord($aacSeqData[1]) === 0);
check('AAC 序列头 config 2 字节', strlen($aacSeqData) === 4);
$aacRaw = CodecConverter::buildAacRawFrame("\x01\x02\x03", 500);
$aacRawData = (string)$aacRaw;
check('AAC raw 帧 packetType=1', ord($aacRawData[1]) === 1);
check('AAC raw 帧时间戳', $aacRaw->timestamp === 500);

echo "== RtpDepacketizer（RTP 解包） ==\n";
use MediaServer\RemoteSource\Rtsp\RtpDepacketizer;

/**
 * 构造 RTP 包。
 *
 * @param int $pt 负载类型
 * @param int $seq 序号
 * @param int $ts 90kHz 时间戳
 * @param int $marker marker 位
 * @param string $payload 载荷
 * @return string RTP 包字节
 */
function smokeRtpPacket(int $pt, int $seq, int $ts, int $marker, string $payload): string
{
    // 第 0 字节：V(2bit)=2 | P(1bit)=0 | X(1bit)=0 | CC(4bit)=0
    // 第 1 字节：M(1bit) | PT(7bit)
    $b0 = (2 << 6);
    $b1 = ($marker << 7) | ($pt & 0x7f);
    return chr($b0) . chr($b1) . chr(($seq >> 8) & 0xff) . chr($seq & 0xff)
        . chr(($ts >> 24) & 0xff) . chr(($ts >> 16) & 0xff) . chr(($ts >> 8) & 0xff) . chr($ts & 0xff)
        . str_repeat("\x00", 4) . $payload;
}

$dep = new RtpDepacketizer();
$videoFrames = [];
$seqFrames = [];
$dep->setFrameHandler(function ($frame, $pts, $dts) use (&$videoFrames): void {
    $videoFrames[] = ['frame' => $frame, 'pts' => $pts, 'dts' => $dts];
});
$dep->setSequenceHandler(function ($frame) use (&$seqFrames): void {
    $seqFrames[] = $frame;
});

// 一个访问单元 = SPS(FU-A 两片) + PPS(单包) + IDR(FU-A 两片)，同一 RTP 时间戳，仅末包 marker=1
$fuIndicator = chr(0x7c); // NRI=3, type=28
$fuHeaderSps1 = chr(0x80 | 7);  // S=1, type=7
$fuHeaderSps2 = chr(0x40 | 7);  // E=1, type=7
$fuHeaderIdr1 = chr(0x80 | 5);
$fuHeaderIdr2 = chr(0x40 | 5);
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 1, 900, 0, $fuIndicator . $fuHeaderSps1 . "aaaa"));
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 2, 900, 0, $fuIndicator . $fuHeaderSps2 . "bbbb"));
check('FU-A SPS 重组未完成不出帧', $videoFrames === [] && count($seqFrames) === 0);
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 3, 900, 0, chr(0x68) . "\x01")); // PPS 单 NALU（NRI=3, type=8）
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 4, 900, 0, $fuIndicator . $fuHeaderIdr1 . "cccc"));
check('访问单元 marker 到达前不产出帧', $videoFrames === [] && count($seqFrames) === 0);
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 5, 900, 1, $fuIndicator . $fuHeaderIdr2 . "dddd"));
check('SPS+PPS 就绪下发序列头', count($seqFrames) === 1, 'got ' . count($seqFrames));
check('序列头帧首字节 0x17', ord(substr((string)$seqFrames[0], 0, 1)) === 0x17);
check('FU-A IDR 重组产出 1 帧', count($videoFrames) === 1, 'got ' . count($videoFrames));
check('IDR 帧关键帧标记', ord(substr((string)$videoFrames[0]['frame'], 0, 1)) === 0x17);
check('首帧时间戳锚定到 0', $videoFrames[0]['pts'] === 0 && $videoFrames[0]['dts'] === 0, json_encode([$videoFrames[0]['pts'], $videoFrames[0]['dts']]));

// 丢包：seq 10 开新分片，seq 12 跳号到达（丢 11），孤儿分片被丢弃
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 10, 2700, 0, $fuIndicator . $fuHeaderIdr1 . "eeee"));
$dep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 12, 2700, 1, $fuIndicator . $fuHeaderIdr2 . "ffff"));
check('丢包后 FU-A 缓冲被清空不产出帧', count($videoFrames) === 1, 'got ' . count($videoFrames));

// RTCP 包（PT=200）混在交织流里不得干扰 RTP 序号检查：
// 曾经 RTCP 先于 codec 过滤参与 checkSequenceGap，误判丢包清空 FU-A 缓冲，
// 导致解出的 NALU 缺少起始码、播放报 "No start code"。
$rtcpDep = new RtpDepacketizer();
$rtcpFrames = [];
$rtcpDep->setFrameHandler(function ($frame, $pts, $dts) use (&$rtcpFrames): void {
    $rtcpFrames[] = $frame;
});
$rtcpDep->feedRtp(smokeRtpPacket(200, 99, 0, 0, str_repeat("\x00", 8))); // RTCP SR
$rtcpDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 1, 900, 0, chr(0x67) . "aaaa"));
$rtcpDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 2, 900, 0, chr(0x68) . "\x01"));
$rtcpDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 3, 900, 1, chr(0x65) . "bbbb"));
$rtcpDep->feedRtp(smokeRtpPacket(200, 100, 0, 0, str_repeat("\x00", 8))); // 中间插入 RTCP
$rtcpDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 4, 1800, 1, chr(0x41) . "cccc"));
check('RTCP 包不干扰 RTP FU-A 重组', count($rtcpFrames) === 2, 'got ' . count($rtcpFrames));

// STAP-A：两个 NALU 聚合（类型 5 与 1，避开 SPS/PPS 被缓存）。
// 序列头未就绪时 handleVideo 不产出帧（与 MpegTsDemuxer 一致），先喂 SPS+PPS。
$stapDep = new RtpDepacketizer();
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 1, 900, 1, chr(0x67) . "aaaa"));
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 2, 900, 1, chr(0x68) . "\x01"));
$stap = chr(0x18) . pack('n', 1) . "\x65" . pack('n', 1) . "\x41";
$dep2 = $stapDep;
$stapFrames = [];
$dep2->setFrameHandler(function ($frame, $pts, $dts) use (&$stapFrames): void {
    $stapFrames[] = $frame;
});
$dep2->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 3, 900, 1, $stap));
check('STAP-A 拆分产出 1 帧', count($stapFrames) === 1, 'got ' . count($stapFrames));
// 帧体 = 2 个 NALU ×（4 字节长度前缀 + 1 字节数据），加 5 字节 FLV 头
check('STAP-A 帧含两个 NALU', strlen((string)$stapFrames[0]) === 5 + (4 + 1) * 2);

// AAC-hbr（RFC 3640）：AU-headers-length（单位 bit）+ 位域 AU 头（sizelength=13/indexlength=3）+ AU 数据。
// 两个 AU 打包在同一 RTP 包：头区 32 位 = 2 个头，各 2 字节 (size<<3)|index。
$aacPayload = pack('n', 32) . pack('n', (3 << 3) | 0) . pack('n', (2 << 3) | 1) . "\x01\x02\x03" . "\x04\x05";
$dep3 = new RtpDepacketizer();
$dep3->setAacSequenceFrame("\x12\x34"); // SDP 提供的 AudioSpecificConfig
$aacFrames = [];
$dep3->setFrameHandler(function ($frame, $pts, $dts) use (&$aacFrames): void {
    $aacFrames[] = ['frame' => $frame, 'pts' => $pts];
});
$aacSeqs = [];
$dep3->setSequenceHandler(function ($frame) use (&$aacSeqs): void {
    $aacSeqs[] = $frame;
});
$dep3->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_AAC, 1, 960, 1, $aacPayload));
check('AAC 首个包下发序列头', count($aacSeqs) === 1);
check('AAC 序列头来自 SDP config', (string)$aacSeqs[0] === "\xaf\x00\x12\x34");
check('AAC 一个包拆出 2 个 raw 帧', count($aacFrames) === 2, 'got ' . count($aacFrames));
$aacRawData = (string)$aacFrames[0]['frame'];
check('AAC raw 帧 packetType=1', ord(substr($aacRawData, 1, 1)) === 1);
check('AAC 首帧载荷正确', substr($aacRawData, 2) === "\x01\x02\x03");
check('AAC 第二帧载荷正确', substr((string)$aacFrames[1]['frame'], 2) === "\x04\x05");
check('AAC 帧间隔按 1024 采样推进（48kHz）', $aacFrames[1]['pts'] - $aacFrames[0]['pts'] === 21, 'got ' . ($aacFrames[1]['pts'] - $aacFrames[0]['pts']));

// 视频重排（B 帧）：按解码顺序到达的 PTS 回跳，输出 DTS 必须单调递增、CTS = PTS - DTS ≥ 0
$reorderDep = new RtpDepacketizer();
$reorderDep->setPayloadType(96, 'hevc');
$reorderFrames = [];
$reorderDep->setFrameHandler(function ($frame, $pts, $dts) use (&$reorderFrames): void {
    $reorderFrames[] = ['frame' => $frame, 'pts' => $pts, 'dts' => $dts];
});
$reorderDep->setSequenceHandler(function ($frame): void {
});
// 解码顺序 I(pts=7200) P(pts=18000) B(pts=0) B(pts=3600)，帧间隔 3600（25fps@90kHz）
$hevcVcl = [
    [chr(0x26) . "\x01" . "idr", 7200],
    [chr(0x02) . "\x01" . "ppp", 18000],
    [chr(0x00) . "\x01" . "bbb", 0],
    [chr(0x00) . "\x01" . "ccc", 3600],
    [chr(0x26) . "\x01" . "idr2", 43200],
    [chr(0x02) . "\x01" . "ppp2", 54000],
    [chr(0x00) . "\x01" . "bbb2", 36000],
    [chr(0x00) . "\x01" . "ccc2", 39600],
];
$reorderSeq = 1;
// 首帧带 VPS/SPS/PPS（同一访问单元）以建立 HEVC 序列头
$reorderDep->feedRtp(smokeRtpPacket(96, $reorderSeq++, 7200, 0, chr(0x40) . chr(0x01)));
$reorderDep->feedRtp(smokeRtpPacket(96, $reorderSeq++, 7200, 0, chr(0x42) . chr(0x01) . str_repeat("\0", 13)));
$reorderDep->feedRtp(smokeRtpPacket(96, $reorderSeq++, 7200, 0, chr(0x44) . chr(0x01)));
foreach ($hevcVcl as $i => [$nalu, $ts]) {
    $reorderDep->feedRtp(smokeRtpPacket(96, $reorderSeq++, $ts, $i === 0 ? 0 : 1, $nalu));
}
$reorderDep->flush();
check('重排流输出全部 8 帧', count($reorderFrames) === 8, 'got ' . count($reorderFrames));
$dtsList = array_column($reorderFrames, 'dts');
$dtsOk = true;
for ($i = 1; $i < count($dtsList); $i++) {
    if ($dtsList[$i] <= $dtsList[$i - 1]) {
        $dtsOk = false;
    }
}
check('重排流 DTS 严格递增（解码顺序）', $dtsOk, implode(',', $dtsList));
$ctsList = [];
foreach ($reorderFrames as $item) {
    $ctsList[] = $item['pts'] - $item['dts'];
}
check('重排流 CTS 非负', min($ctsList) >= 0, implode(',', $ctsList));
check('重排流 CTS 呈现解码延迟', max($ctsList) > 0, implode(',', $ctsList));
check('重排流首帧关键帧', ord(substr((string)$reorderFrames[0]['frame'], 0, 1)) === 0x91);

// 32 位 RTP 时间戳回绕：0xFFFFFF00 之后回到 0x00000100，时间戳必须连续而不是跳变
$wrapDep = new RtpDepacketizer();
$wrapFrames = [];
$wrapDep->setFrameHandler(function ($frame, $pts, $dts) use (&$wrapFrames): void {
    $wrapFrames[] = ['pts' => $pts, 'dts' => $dts];
});
$wrapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 1, 0xFFFFF000, 0, chr(0x67) . "aaaa"));
$wrapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 2, 0xFFFFF000, 0, chr(0x68) . "\x01"));
$wrapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 3, 0xFFFFF000, 1, chr(0x65) . "bbbb"));
$wrapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 4, 0xFFFFF000 + 3600, 1, chr(0x41) . "cccc"));
$wrapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_H264, 5, (0xFFFFF000 + 7200) & 0xFFFFFFFF, 1, chr(0x41) . "dddd"));
check('RTP 时间戳回绕后时间轴连续', count($wrapFrames) === 3
    && $wrapFrames[1]['dts'] - $wrapFrames[0]['dts'] === 40
    && $wrapFrames[2]['dts'] - $wrapFrames[1]['dts'] === 40,
    json_encode($wrapFrames));

// 非法 RTP 版本
check('非法 RTP 版本被忽略', (function () use ($dep, &$videoFrames) {
    $before = count($videoFrames);
    $dep->feedRtp(chr(0x00) . str_repeat("\x00", 20));
    return count($videoFrames) === $before;
})());

echo "== HEVC（RTP / Annex-B） ==\n";
// HEVC NALU：VPS(32) SPS(33) PPS(34) IDR(19/20) CRA(21)
// 2 字节头：forbidden(1) + type(6) + layer_id(6) + temporal_id(3)
$vps = chr(0x40) . chr(0x01);                    // type=32
// 真实 SPS 至少 15 字节（profile_tier_level 12B + 后续语法），这里用合法结构填充
$sps = chr(0x42) . chr(0x01) . str_repeat(chr(0x00), 13); // type=33
$pps = chr(0x44) . chr(0x01);   // type=34
$idr = chr(0x28) . chr(0x01) . "idrbod"; // type=20 (IDR_W_RADL)
$idr2 = chr(0x2A) . chr(0x01) . "idrbod2"; // type=21 (CRA)
$idr3 = chr(0x26) . chr(0x01) . "idrbod3"; // type=19 (IDR_N_LP)

$hevcDep = new RtpDepacketizer();
$hevcSeqs = [];
$hevcFrames = [];
$hevcDep->setSequenceHandler(function ($frame) use (&$hevcSeqs): void {
    $hevcSeqs[] = $frame;
});
$hevcDep->setFrameHandler(function ($frame, $pts, $dts) use (&$hevcFrames): void {
    $hevcFrames[] = ['frame' => $frame, 'pts' => $pts, 'dts' => $dts];
});
// 单 NALU：VPS → SPS → PPS → IDR（同一访问单元：同一时间戳，仅最后一包 marker=1）
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 1, 900, 0, $vps));
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 2, 900, 0, $sps));
check('HEVC SPS 未到齐不出序列头', count($hevcSeqs) === 0);
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 3, 900, 0, $pps));
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 4, 900, 1, $idr));
check('HEVC VPS+SPS+PPS 就绪下发序列头', count($hevcSeqs) === 1, 'got ' . count($hevcSeqs));
$hevcData = (string)$hevcSeqs[0];
check('HEVC 序列头首字节 0x90（0x90 = 关键帧+SEQUENCE_START）', ord(substr($hevcData, 0, 1)) === 0x90);
check('HEVC 序列头 FourCC hvc1', substr($hevcData, 1, 4) === 'hvc1');
check('HEVC 序列头含 hvcC', str_contains($hevcData, "\x01"));
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 5, 1800, 1, $idr));
check('HEVC 两个访问单元产出 2 帧', count($hevcFrames) === 2, 'got ' . count($hevcFrames));
$hevcFrameData = (string)$hevcFrames[0]['frame'];
check('HEVC IDR 帧关键帧标记', ord(substr($hevcFrameData, 0, 1)) === 0x91);
check('HEVC IDR 帧 FourCC hvc1', substr($hevcFrameData, 1, 4) === 'hvc1');
check('HEVC IDR 帧跳过 VPS/SPS/PPS', !str_contains(substr($hevcFrameData, 8), $vps) && !str_contains(substr($hevcFrameData, 8), $sps));
check('HEVC IDR 帧含 IDR NALU', str_contains(substr($hevcFrameData, 8), $idr));
check('首帧时间戳锚定到 0', $hevcFrames[0]['pts'] === 0 && $hevcFrames[0]['dts'] === 0);
check('RTP 时间戳相对首帧换算毫秒', $hevcFrames[1]['pts'] === 10, 'got ' . $hevcFrames[1]['pts']);
// CRA 也算关键帧
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 6, 2700, 1, $idr2));
check('HEVC CRA 帧关键帧标记', ord(substr((string)$hevcFrames[2]['frame'], 0, 1)) === 0x91);
check('CRA 帧时间戳 20ms', $hevcFrames[2]['pts'] === 20, 'got ' . $hevcFrames[2]['pts']);
// 普通帧（非 IDR/CRA）
$pFrame = chr(0x02) . chr(0x01) . "pframe";
$hevcDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 7, 3600, 1, $pFrame));
check('HEVC 普通帧非关键帧标记', ord(substr((string)$hevcFrames[3]['frame'], 0, 1)) === 0xA1);

// HEVC FU-A：SPS 分两片（seq 1,2），PPS 单包（seq 3），IDR 分两片（seq 4,5）
// FU Indicator 2 字节：F(1) + type(6)=49 + layer_id(6) + temporal_id_plus1(3)
//   byte0 = 0<<7 | 49<<1 | 0>>5 = 0x62；byte1 = (0&0x1f)<<3 | 1 = 0x01
$fuIndicator = chr(0x62) . chr(0x01);
$fuHeaderSps1 = chr(0x80 | 33);  // S=1, type=33
$fuHeaderSps2 = chr(0x40 | 33);  // E=1, type=33
$fuHeaderIdr1 = chr(0x80 | 20);
$fuHeaderIdr2 = chr(0x40 | 20);
$fuDep = new RtpDepacketizer();
$fuSeqs = [];
$fuFrames = [];
$fuDep->setSequenceHandler(function ($frame) use (&$fuSeqs): void {
    $fuSeqs[] = $frame;
});
$fuDep->setFrameHandler(function ($frame, $pts, $dts) use (&$fuFrames): void {
    $fuFrames[] = $frame;
});
// 先喂 VPS（单 NALU），FU-A SPS 分两片，PPS 单 NALU
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 1, 900, 0, chr(0x40) . "\x01")); // VPS
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 2, 900, 0, $fuIndicator . $fuHeaderSps1 . "aaaa"));
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 3, 900, 0, $fuIndicator . $fuHeaderSps2 . "bbbb"));
check('HEVC FU-A SPS 重组未完成不出帧', $fuFrames === [] && count($fuSeqs) === 0);
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 4, 900, 1, chr(0x44) . "\x01")); // PPS 单 NALU（AU 末尾）
check('HEVC FU-A SPS+PPS 就绪下发序列头', count($fuSeqs) === 1, 'got ' . count($fuSeqs));
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 5, 1800, 0, $fuIndicator . $fuHeaderIdr1 . "cccc"));
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 6, 1800, 1, $fuIndicator . $fuHeaderIdr2 . "dddd"));
check('HEVC FU-A IDR 重组产出 1 帧', count($fuFrames) === 1, 'got ' . count($fuFrames));
$fuFrameData = (string)$fuFrames[0];
check('HEVC FU-A IDR 帧关键帧标记', ord(substr($fuFrameData, 0, 1)) === 0x91);
check('HEVC FU-A IDR 帧含重组 NALU', str_contains(substr($fuFrameData, 8), "cccc"));
// FU Indicator 首字节 0x62 的 bit0 是 layer_id 高位（0），不能误当 type 位：
// 重组后的 NALU 头必须保持 type=20（IDR_W_RADL，0x28），不能变成 21（CRA_NUT，0x2a）。
check('HEVC FU-A 重组 NALU 头保持 type=20', substr($fuFrameData, 12, 2) === "\x28\x01", 'got ' . bin2hex(substr($fuFrameData, 12, 2)));
// 丢包：seq 7 开新分片，seq 9 跳号到达（丢 8），孤儿分片被丢弃
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 7, 2700, 0, $fuIndicator . $fuHeaderIdr1 . "eeee"));
$fuDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 9, 2700, 1, $fuIndicator . $fuHeaderIdr2 . "ffff"));
check('HEVC 丢包后 FU-A 缓冲被清空不产出帧', count($fuFrames) === 1, 'got ' . count($fuFrames));

// HEVC STAP-A：两个 NALU 聚合（类型 1 与 2，避开 VPS/SPS/PPS 被缓存）
$stap = chr(0x60) . pack('n', 1) . "\x02" . pack('n', 1) . "\x41";
$stapDep = new RtpDepacketizer();
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 1, 900, 0, chr(0x40) . "\x01")); // VPS
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 2, 900, 0, chr(0x42) . "\x01")); // SPS
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 3, 900, 1, chr(0x44) . "\x01")); // PPS
$stapFrames = [];
$stapDep->setFrameHandler(function ($frame, $pts, $dts) use (&$stapFrames): void {
    $stapFrames[] = $frame;
});
$stapDep->feedRtp(smokeRtpPacket(RtpDepacketizer::PT_HEVC, 4, 900, 1, $stap));
check('HEVC STAP-A 拆分产出 1 帧', count($stapFrames) === 1, 'got ' . count($stapFrames));
// 帧体 = 2 个 NALU ×（4 字节长度前缀 + 1 字节数据），加 8 字节 FLV 头
// 帧体 = 1 个 VCL NALU（4 字节长度前缀 + 1 字节数据）+ 8 字节 FLV 头；
// VPS NALU（type=32）由 buildHevcNaluFrame 过滤，不进帧体。
check('HEVC STAP-A 帧过滤 VPS NALU', strlen((string)$stapFrames[0]) === 8 + (4 + 1), 'got ' . strlen((string)$stapFrames[0]));

// 动态 PT 映射：MediaMTX 的 H265 与 H264 都用 PT=96，必须按 SDP rtpmap 覆盖，
// 否则 96 走默认的 H264 解包路径，H265 帧全部丢弃（只有序列头、码率为 0）。
$dynamicPtDep = new RtpDepacketizer();
$dynamicPtDep->setPayloadType(96, 'hevc');
$dynamicPtFrames = [];
$dynamicPtDep->setFrameHandler(function ($frame, $pts, $dts) use (&$dynamicPtFrames): void {
    $dynamicPtFrames[] = $frame;
});
$dynamicPtDep->feedRtp(smokeRtpPacket(96, 1, 900, 0, chr(0x40) . "\x01")); // VPS
$dynamicPtDep->feedRtp(smokeRtpPacket(96, 2, 900, 0, chr(0x42) . "\x01")); // SPS
$dynamicPtDep->feedRtp(smokeRtpPacket(96, 3, 900, 1, chr(0x44) . "\x01")); // PPS
$dynamicPtDep->feedRtp(smokeRtpPacket(96, 4, 1800, 1, chr(0x26) . "\x01")); // IDR_NLP（type=19）
check('动态 PT=96 映射 HEVC 后产出帧', count($dynamicPtFrames) === 1, 'got ' . count($dynamicPtFrames));

// CodecConverter::buildHvcC / buildHevcSequenceFrame / buildHevcNaluFrame
$hvcC = CodecConverter::buildHvcC($vps, $sps, $pps);
check('hvcC configurationVersion=1', ord(substr($hvcC, 0, 1)) === 1);
check('hvcC profile 取自 SPS RBSP', ord(substr($hvcC, 1, 1)) === ord(substr($sps, 3, 1)));
check('hvcC level 取自 SPS RBSP', ord(substr($hvcC, 12, 1)) === ord(substr($sps, 14, 1)));
check('hvcC lengthSizeMinusOne=3（偏移 21）', ord(substr($hvcC, 21, 1)) === 0x0F);
check('hvcC numOfArrays=3（偏移 22）', ord(substr($hvcC, 22, 1)) === 3);
check('hvcC 数组含 VPS(32)', str_contains($hvcC, chr(32) . pack('n', 1) . pack('n', 2) . $vps));
check('hvcC 数组含 SPS(33)', str_contains($hvcC, chr(33) . pack('n', 1) . pack('n', strlen($sps)) . $sps));
check('hvcC 数组含 PPS(34)', str_contains($hvcC, chr(34) . pack('n', 1) . pack('n', 2) . $pps));

$hevcSeqFrame = CodecConverter::buildHevcSequenceFrame($hvcC);
$hevcSeqData = (string)$hevcSeqFrame;
check('HEVC 序列头帧首字节 0x90', ord(substr($hevcSeqData, 0, 1)) === 0x90);
check('HEVC 序列头帧 FourCC hvc1', substr($hevcSeqData, 1, 4) === 'hvc1');
check('HEVC 序列头帧时间戳 0', $hevcSeqFrame->timestamp === 0);

$hevcNaluFrame = CodecConverter::buildHevcNaluFrame([$idr], 100, 100);
$hevcNaluData = (string)$hevcNaluFrame;
check('HEVC NALU 帧首字节 0x91（IDR 关键帧）', ord(substr($hevcNaluData, 0, 1)) === 0x91);
check('HEVC NALU 帧 FourCC hvc1', substr($hevcNaluData, 1, 4) === 'hvc1');
check('HEVC NALU 帧时间戳取 dts', $hevcNaluFrame->timestamp === 100);
check('HEVC NALU 帧跳过 VPS/SPS/PPS', CodecConverter::buildHevcNaluFrame([$vps, $sps, $pps], 0, 0) === null);
check('HEVC NALU 帧 CTS=pts-dts', ord(substr((string)CodecConverter::buildHevcNaluFrame([$idr], 100, 60), 7, 1)) === 40);

echo "== RtspClient（SDP / Digest） ==\n";
use MediaServer\RemoteSource\Rtsp\RtspClient;

$sdp = "v=0\r\n"
    . "o=- 0 0 IN IP4 127.0.0.1\r\n"
    . "s=-\r\n"
    . "m=video 0 RTP/AVP 96\r\n"
    . "a=rtpmap:96 H264/90000\r\n"
    . "a=control:trackID=1\r\n"
    . "a=fmtp:96 packetization-mode=1; sprop-parameter-sets=Z0LpH4kAAAAwBAAAAP8AADrwAAAAADEBAbk=,aOvsss=\r\n"
    . "m=audio 0 RTP/AVP 97\r\n"
    . "a=rtpmap:97 mpeg4-generic/48000/2\r\n"
    . "a=control:trackID=2\r\n"
    . "a=fmtp:97 profile-level-id=1;mode=AAC-hbr;config=1208;\r\n";
$tracks = RtspClient::parseSdp($sdp);
check('SDP 解析出 2 个轨道', count($tracks) === 2, 'got ' . count($tracks));
check('视频轨道 H264', $tracks[0]['codecName'] === 'H264');
check('视频轨道 PT=96', $tracks[0]['payloadType'] === 96);
check('视频轨道时钟 90000', $tracks[0]['clockRate'] === 90000);
check('视频轨道 control', $tracks[0]['control'] === 'trackID=1');
check('视频轨道 sprop 非空', $tracks[0]['sprop'] !== '');
check('音频轨道 PT=97', $tracks[1]['payloadType'] === 97);
check('音频轨道时钟 48000', $tracks[1]['clockRate'] === 48000);

check('音频轨道 config', $tracks[1]['config'] === '1208');
check('音频轨道未声明 sizelength 时为 0（走缺省）', $tracks[1]['sizeLength'] === 0 && $tracks[1]['indexLength'] === 0 && $tracks[1]['indexDeltaLength'] === 0);

// H.265 RTSP SDP：codecName=H265、三个独立 sprop 属性
$sdp265 = "v=0\r\n"
    . "o=- 0 0 IN IP4 127.0.0.1\r\n"
    . "s=-\r\n"
    . "m=video 0 RTP/AVP 98\r\n"
    . "a=rtpmap:98 H265/90000\r\n"
    . "a=control:trackID=1\r\n"
    . "a=fmtp:98 profile-id=1; level-id=93; sprop-vps=QExaS1ZQLQ==; sprop-sps=QjAwU1BT; sprop-pps=QzAwUFBT\r\n"
    . "m=audio 0 RTP/AVP 97\r\n"
    . "a=rtpmap:97 mpeg4-generic/48000/2\r\n"
    . "a=fmtp:97 config=1208;\r\n";
$tracks265 = RtspClient::parseSdp($sdp265);
// MediaMTX 的 AAC-hbr fmtp：带 sizelength/indexlength/indexdeltalength，解包器按这些宽度解析 AU 头
$sdpAacHbr = "m=audio 0 RTP/AVP 97\r\n"
    . "a=rtpmap:97 mpeg4-generic/44100/1\r\n"
    . "a=fmtp:97 config=1208; indexdeltalength=3; indexlength=3; mode=AAC-hbr; profile-level-id=1; sizelength=13; streamtype=5\r\n";
$tracksAacHbr = RtspClient::parseSdp($sdpAacHbr);
check('AAC-hbr fmtp 解析 sizelength=13', $tracksAacHbr[0]['sizeLength'] === 13, json_encode($tracksAacHbr[0]));
check('AAC-hbr fmtp 解析 indexlength=3', $tracksAacHbr[0]['indexLength'] === 3);
check('AAC-hbr fmtp 解析 indexdeltalength=3', $tracksAacHbr[0]['indexDeltaLength'] === 3);
check('H265 SDP 解析出 2 个轨道', count($tracks265) === 2, 'got ' . count($tracks265));
check('H265 视频 codecName', $tracks265[0]['codecName'] === 'H265', 'got ' . $tracks265[0]['codecName']);
check('H265 视频 PT=98', $tracks265[0]['payloadType'] === 98);
check('H265 视频时钟 90000', $tracks265[0]['clockRate'] === 90000);
check('H265 sprop-vps', $tracks265[0]['spropVps'] === 'QExaS1ZQLQ==');
check('H265 sprop-sps', $tracks265[0]['spropSps'] === 'QjAwU1BT');
check('H265 sprop-pps', $tracks265[0]['spropPps'] === 'QzAwUFBT');
check('H265 无逗号 sprop-parameter-sets', $tracks265[0]['sprop'] === '');

// RtspSource::applyHevcSprop 注入路径（反射调用私有方法）
$hevcDep2 = new RtpDepacketizer();
$injectedSeqs = [];
$hevcDep2->setSequenceHandler(function ($f) use (&$injectedSeqs): void {
    $injectedSeqs[] = $f;
});
$rtspSourceStub = new \MediaServer\RemoteSource\Rtsp\RtspSource([
    'id' => 't', 'localPath' => '/live/t', 'epoch' => 1, 'url' => 'rtsp://127.0.0.1:1/x',
]);
$depProp = new ReflectionProperty($rtspSourceStub, 'depacketizer');
$depProp->setAccessible(true);
$depProp->setValue($rtspSourceStub, $hevcDep2);
$mApply = new ReflectionMethod($rtspSourceStub, 'applyHevcSprop');
$mApply->setAccessible(true);
// 用真实 base64 的 VPS/SPS/PPS（与 CodecConverter::buildHvcC 测试一致）
$vpsB64 = base64_encode($vps);
$spsB64 = base64_encode($sps);
$ppsB64 = base64_encode($pps);
$mApply->invoke($rtspSourceStub, $vpsB64, $spsB64, $ppsB64);
check('H265 SDP 注入构造序列头', count($injectedSeqs) === 1, 'got ' . count($injectedSeqs));
check('H265 注入序列头首字节 0x90', count($injectedSeqs) === 1 && ord(substr((string)$injectedSeqs[0], 0, 1)) === 0x90);
check('H265 注入序列头 FourCC hvc1', count($injectedSeqs) === 1 && substr((string)$injectedSeqs[0], 1, 4) === 'hvc1');
$mApply->invoke($rtspSourceStub, $vpsB64, $spsB64, $ppsB64);
check('H265 序列头重复注入不重复下发', count($injectedSeqs) === 1, 'got ' . count($injectedSeqs));

// Digest：RFC 2069 与 RFC 2617（qop=auth）兼容断言。
$user = 'Mufasa';
$realm = 'testrealm@host.org';
$pass = 'Circle Of Life';
$nonce = 'dcd98b7102dd2f0e8b11d0f600bfb0c093';
$method = 'DESCRIBE';
$uri = '/live/cam1';
$ha1 = md5($user . ':' . $realm . ':' . $pass);
$ha2 = md5($method . ':' . $uri);
$expected = md5($ha1 . ':' . $nonce . ':' . $ha2);
$challenge = [
    'username' => $user,
    'realm' => $realm,
    'nonce' => $nonce,
    'algorithm' => 'MD5',
    'qop' => '',
    'opaque' => null,
    'cnonce' => '',
    'nc' => 0,
    'ha1' => $ha1,
];
$auth = RtspClient::digestAuthorization($method, $uri, $challenge);
check('Digest username', str_contains($auth, 'username="' . $user . '"'));
check('Digest realm', str_contains($auth, 'realm="' . $realm . '"'));
check('Digest nonce', str_contains($auth, 'nonce="' . $nonce . '"'));
check('Digest uri', str_contains($auth, 'uri="' . $uri . '"'));
check('Digest algorithm 裸 token', str_contains($auth, ', algorithm=MD5'));
check('Digest response 可复算（RFC 2069）', str_contains($auth, 'response="' . $expected . '"'), $auth);
check('RTSP 方法保持大写参与 HA2', $ha2 === md5('DESCRIBE:' . $uri));

// RFC 2617 官方示例：qop=auth + nc + cnonce 时 response 必须按 H(HA1:nonce:nc:cnonce:qop:HA2) 计算。
$rfc2617Realm = 'testrealm@host.com';
$rfc2617Nonce = 'dcd98b7102dd2f0e8b11d0f600bfb0c093';
$rfc2617Opaque = '5ccc069c403ebaf9f0171e9517f40e41';
$rfc2617Cnonce = '0a4f113b';
$rfc2617Uri = '/dir/index.html';
$rfc2617Ha1 = md5('Mufasa:' . $rfc2617Realm . ':Circle Of Life');
$rfc2617Ha2 = md5('GET:' . $rfc2617Uri);
$rfc2617Expected = md5($rfc2617Ha1 . ':' . $rfc2617Nonce . ':00000001:' . $rfc2617Cnonce . ':auth:' . $rfc2617Ha2);
$rfc2617Auth = RtspClient::digestAuthorization('GET', $rfc2617Uri, [
    'username' => 'Mufasa',
    'realm' => $rfc2617Realm,
    'nonce' => $rfc2617Nonce,
    'algorithm' => 'MD5',
    'qop' => 'auth',
    'opaque' => $rfc2617Opaque,
    'cnonce' => $rfc2617Cnonce,
    'nc' => 0,
    'ha1' => $rfc2617Ha1,
]);
check('Digest qop=auth 官方 response', str_contains($rfc2617Auth, 'response="' . $rfc2617Expected . '"'), $rfc2617Auth);
check('Digest qop/nc 裸 token', str_contains($rfc2617Auth, ', qop=auth, nc=00000001'));
check('Digest cnonce 回传', str_contains($rfc2617Auth, ', cnonce="' . $rfc2617Cnonce . '"'));
check('Digest opaque 回传', str_contains($rfc2617Auth, ', opaque="' . $rfc2617Opaque . '"'));

// MD5-sess：会话 HA1 = H(H(user:realm:pass):nonce:cnonce)。
$sessHa1 = md5($ha1 . ':' . $nonce . ':' . $rfc2617Cnonce);
$sessExpected = md5($sessHa1 . ':' . $nonce . ':00000001:' . $rfc2617Cnonce . ':auth:' . $ha2);
$sessAuth = RtspClient::digestAuthorization($method, $uri, [
    'username' => $user,
    'realm' => $realm,
    'nonce' => $nonce,
    'algorithm' => 'MD5-SESS',
    'qop' => 'auth',
    'opaque' => '',
    'cnonce' => $rfc2617Cnonce,
    'nc' => 0,
    'ha1' => $sessHa1,
]);
check('Digest MD5-sess response', str_contains($sessAuth, 'response="' . $sessExpected . '"'), $sessAuth);
check('Digest 空 opaque 原样回传', str_contains($sessAuth, ', opaque=""'));

// Session 头 timeout 解析：保活周期取 timeout 的一半，服务端未声明时缺省 60 秒
$parseTimeout = new ReflectionMethod(RtspClient::class, 'parseSessionTimeout');
$parseTimeout->setAccessible(true);
check('Session timeout=60', $parseTimeout->invoke(null, 'ABC123;timeout=60') === 60.0);
check('Session timeout=30', $parseTimeout->invoke(null, 'ABC123;timeout=30') === 30.0);
check('Session 无 timeout 缺省 60', $parseTimeout->invoke(null, 'ABC123') === 60.0);
check('Session timeout 下限 5', $parseTimeout->invoke(null, 'ABC123;timeout=1') === 5.0);

// 认证质询字段解析：支持算法/域/nonce 任意顺序及引号值。
$parseChallengeFields = new ReflectionMethod(RtspClient::class, 'parseChallengeFields');
$fields = $parseChallengeFields->invoke(null, 'Digest nonce="abc", algorithm="MD5", realm="cam", qop="auth"');
check('认证挑战字段乱序解析', $fields === ['nonce' => 'abc', 'algorithm' => 'MD5', 'realm' => 'cam', 'qop' => 'auth'], json_encode($fields));

/**
 * 用 Annex-B 起始码包裹 NALU 列表。
 *
 * @param list<string> $nalus NALU 列表
 * @return string Annex-B 字节流
 */
function buildAnnexB(array $nalus): string
{
    $out = '';
    foreach ($nalus as $nalu) {
        $out .= "\x00\x00\x00\x01" . $nalu;
    }
    return $out;
}

echo "== MpegTsDemuxer HEVC（HLS 侧） ==\n";
use MediaServer\RemoteSource\Hls\MpegTsDemuxer;

// 直接验证 handleHevcVideo / handleVideo 的分流逻辑（反射调用，绕开 TS 字节构造）
$hevcNalus = ["\x40\x01", "\x42\x01" . str_repeat("\x00", 13), "\x44\x01", "\x28\x01idrdata"];
$avcNalus = ["\x67\x64\x00\x1f", "\x68\xce\x3c\x80", "\x65\x88\x84\x21"];

$hevcDemux = new MpegTsDemuxer(new MediaServer\RemoteSource\Common\RemoteRelayPublisher('t', '/live/x', 1, 'use'));
$hevcSeqs = [];
$hevcFrames = [];
$hevcDemux->setSequenceHandler(function ($frame) use (&$hevcSeqs): void {
    $hevcSeqs[] = $frame;
});
$hevcDemux->setFrameHandler(function ($frame, $pts, $dts) use (&$hevcFrames): void {
    $hevcFrames[] = $frame;
});
$ref = new ReflectionMethod($hevcDemux, 'handleHevcVideo');
$ref->setAccessible(true);
$ref->invoke($hevcDemux, $hevcNalus, 100, 100);
check('HLS HEVC 下发序列头', count($hevcSeqs) === 1, 'got ' . count($hevcSeqs));
check('HLS HEVC 序列头首字节 0x90', count($hevcSeqs) === 1 && ord(substr((string)$hevcSeqs[0], 0, 1)) === 0x90);
check('HLS HEVC 产出 IDR 帧', count($hevcFrames) === 1, 'got ' . count($hevcFrames));
check('HLS HEVC IDR 帧关键帧标记', count($hevcFrames) === 1 && ord(substr((string)$hevcFrames[0], 0, 1)) === 0x91);

// H.264 回归：handleVideo 仍走 AVC 路径
$avcDemux = new MpegTsDemuxer(new MediaServer\RemoteSource\Common\RemoteRelayPublisher('t', '/live/y', 1, 'use'));
$avcSeqs = [];
$avcFrames = [];
$avcDemux->setSequenceHandler(function ($frame) use (&$avcSeqs): void {
    $avcSeqs[] = $frame;
});
$avcDemux->setFrameHandler(function ($frame, $pts, $dts) use (&$avcFrames): void {
    $avcFrames[] = $frame;
});
$ref2 = new ReflectionMethod($avcDemux, 'handleVideo');
$ref2->setAccessible(true);
$ref2->invoke($avcDemux, buildAnnexB($avcNalus), 100, 100);
check('HLS H264 回归：下发序列头', count($avcSeqs) === 1, 'got ' . count($avcSeqs));
check('HLS H264 回归：序列头首字节 0x17', count($avcSeqs) === 1 && ord(substr((string)$avcSeqs[0], 0, 1)) === 0x17);
check('HLS H264 回归：产出 IDR 帧', count($avcFrames) === 1, 'got ' . count($avcFrames));

// 回归：H.264 非 IDR 帧首字节 0x41（nal_ref_idc=2, type=1），右移 1 位得 32，
// 恰好落在 HEVC VPS/SPS/PPS 区间。旧实现用 isHevcNalus() 猜测编码会把整路
// H.264 误判成 HEVC，只剩约 1fps 的残帧；handleVideo 必须无条件走 AVC 路径。
$nonIdrNalus = ["\x67\x64\x00\x1f", "\x68\xce\x3c\x80", "\x41\x88\x84\x21"];
$nonIdrDemux = new MpegTsDemuxer(new MediaServer\RemoteSource\Common\RemoteRelayPublisher('t', '/live/z', 1, 'use'));
$nonIdrFrames = [];
$nonIdrDemux->setFrameHandler(function ($frame, $pts, $dts) use (&$nonIdrFrames): void {
    $nonIdrFrames[] = $frame;
});
$ref3 = new ReflectionMethod($nonIdrDemux, 'handleVideo');
$ref3->setAccessible(true);
$ref3->invoke($nonIdrDemux, buildAnnexB($nonIdrNalus), 100, 100);
check('HLS H264 非 IDR 帧（首字节 0x41）不被误判为 HEVC', count($nonIdrFrames) === 1, 'got ' . count($nonIdrFrames));
check('HLS H264 非 IDR 帧封装为 AVC 首字节 0x27', count($nonIdrFrames) === 1 && ord(substr((string)$nonIdrFrames[0], 0, 1)) === 0x27);

echo "== 注册中心客户端握手判定 ==\n";
$registryClient = new StreamRegistryClient('127.0.0.1:1', 'cover');
$handleMessage = new ReflectionMethod(StreamRegistryClient::class, 'handleMessage');
$handleMessage->setAccessible(true);
$handshakenProp = new ReflectionProperty(StreamRegistryClient::class, 'handshaken');
$outboxProp = new ReflectionProperty(StreamRegistryClient::class, 'outbox');

// 真实 hello 回复：未握手、mid=0、ok=true、无 op/paths → 握手成功并清空 outbox
$handshakenProp->setValue($registryClient, false);
$outboxProp->setValue($registryClient, [['mid' => 0, 'op' => 'stats.report']]);
$handleMessage->invoke($registryClient, ['mid' => 0, 'ok' => true]);
check('hello 回复触发握手', $handshakenProp->getValue($registryClient) === true);
check('握手成功后清空 outbox', $outboxProp->getValue($registryClient) === []);

// 带 op 的 mid=0 回复（admin.cover.set）不触发握手、不清空 outbox
$handshakenProp->setValue($registryClient, false);
$outboxProp->setValue($registryClient, [['mid' => 0, 'op' => 'stats.report']]);
$handleMessage->invoke($registryClient, ['mid' => 0, 'ok' => true, 'op' => 'admin.cover.set']);
check('带 op 的 mid=0 回复不触发握手', $handshakenProp->getValue($registryClient) === false);
check('带 op 的 mid=0 回复不清空 outbox', count($outboxProp->getValue($registryClient)) === 1);

// record.load 的 not registered 回复（带 op、ok=false）不触发握手
$handleMessage->invoke($registryClient, ['mid' => 0, 'ok' => false, 'reason' => 'not registered', 'op' => 'record.load']);
check('record.load not registered 回复不触发握手', $handshakenProp->getValue($registryClient) === false);

// 无 op 但 ok=false 的回复不触发握手
$handleMessage->invoke($registryClient, ['mid' => 0, 'ok' => false, 'reason' => 'unknown op: x']);
check('ok=false 的无 op 回复不触发握手', $handshakenProp->getValue($registryClient) === false);
check('ok=false 的无 op 回复不清空 outbox', count($outboxProp->getValue($registryClient)) === 1);

// 已握手后再次收到 mid=0 ok 回复不再进入握手分支，不清空 outbox
$handshakenProp->setValue($registryClient, true);
$outboxProp->setValue($registryClient, [['mid' => 0, 'op' => 'stats.report']]);
$handleMessage->invoke($registryClient, ['mid' => 0, 'ok' => true]);
check('已握手后 mid=0 ok 回复不清空 outbox', count($outboxProp->getValue($registryClient)) === 1);
check('已握手状态保持不变', $handshakenProp->getValue($registryClient) === true);

echo "\n";
echo $failed === 0
    ? "ALL {$passed} CHECK(S) PASSED\n"
    : "{$failed} OF " . ($passed + $failed) . " CHECK(S) FAILED\n";
exit($failed === 0 ? 0 : 1);
