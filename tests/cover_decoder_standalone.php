<?php
/**
 * CoverDecoder 独立验证（WSL/Linux）：
 *   生成 H264 关键帧 + avcC，直接调用 CoverDecoder::decodeToJpeg。
 *
 * 运行：php tests/cover_decoder_standalone.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use MediaServer\Utils\CoverDecoder;

$tmp = tempnam(sys_get_temp_dir(), 'h264_');
shell_exec(sprintf(
    'ffmpeg -y -f lavfi -i testsrc=size=640x360:rate=1 -frames:v 1 '
    . '-c:v libx264 -preset ultrafast -x264-params keyint=1:min-keyint=1 '
    . "-f h264 $tmp 2>/dev/null"
));
$annexb = file_get_contents($tmp);
unlink($tmp);
if (strlen($annexb) < 100) {
    fwrite(STDERR, "ffmpeg failed\n");
    exit(1);
}

$sps = $pps = '';
$keyframe = '';
$i = 0;
$len = strlen($annexb);
while ($i < $len) {
    $start = 0;
    if (substr($annexb, $i, 4) === "\x00\x00\x00\x01") $start = 4;
    elseif (substr($annexb, $i, 3) === "\x00\x00\x01") $start = 3;
    if ($start === 0) break;
    $i += $start;
    $next = strpos($annexb, "\x00\x00\x01", $i);
    if ($next === false) $next = $len;
    $nalu = substr($annexb, $i, $next - $i);
    $type = ord($nalu[0]) & 0x1F;
    if ($type === 7) $sps = $nalu;
    elseif ($type === 8) $pps = $nalu;
    else $keyframe .= pack('N', strlen($nalu)) . $nalu;
    $i = $next;
}
$avcc = "\x01" . $sps[1] . $sps[2] . $sps[3] . "\xff"
    . "\x01" . pack('n', strlen($sps)) . $sps
    . "\x01" . pack('n', strlen($pps)) . $pps;

fwrite(STDOUT, "avcC=" . strlen($avcc) . "B keyframe=" . strlen($keyframe) . "B\n");

$jpeg = CoverDecoder::decodeToJpeg($avcc, [$keyframe], CoverDecoder::CODEC_H264);
if ($jpeg === null) {
    fwrite(STDERR, "decode failed\n");
    exit(1);
}
file_put_contents(__DIR__ . '/cover_decoder_standalone.jpg', $jpeg);
fwrite(STDOUT, "jpeg ok: " . strlen($jpeg) . " bytes\n");
exit(0);
