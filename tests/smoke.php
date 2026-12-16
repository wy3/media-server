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

// 清理临时库（WAL 模式下可能残留 -wal/-shm）
foreach (['', '-wal', '-shm'] as $suffix) {
    @unlink($tmpRoot . '/recordings.db' . $suffix);
}
@rmdir($tmpRoot);

echo "\n";
echo $failed === 0
    ? "ALL {$passed} CHECK(S) PASSED\n"
    : "{$failed} OF " . ($passed + $failed) . " CHECK(S) FAILED\n";
exit($failed === 0 ? 0 : 1);
