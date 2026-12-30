<?php
/**
 * FFI libavcodec AAC 编码性能测试
 *
 * 测量 FFI 调用 libavcodec native AAC 编码器的吞吐（单路 48 kHz 单声道正弦波输入）。
 *
 * 前置：Linux/WSL，ext-ffi，libavcodec-dev（含 native AAC 编码器）；
 *       先编译 C 封装：bash tests/bench/aac_ffi/build.sh
 *
 * 用法：php tests/bench/aac_ffi/bench_aac_ffi.php [seconds]  默认 30 秒
 */

declare(strict_types=1);

$seconds = 30;
foreach (array_slice($argv, 1) as $arg) {
    if (ctype_digit($arg)) {
        $seconds = max(1, (int)$arg);
    }
}

$ffi = FFI::cdef(<<<'C'
    typedef struct AacEnc AacEnc;
    AacEnc *aacenc_open(int sample_rate, int channels, int bitrate);
    int aacenc_frame_size(AacEnc *e);
    int aacenc_encode_s16_mono(AacEnc *e, const int16_t *pcm, int nb_samples, uint8_t *out, int out_cap);
    int aacenc_flush(AacEnc *e, uint8_t *out, int out_cap);
    void aacenc_close(AacEnc *e);
C
    , __DIR__ . '/libaacenc.so');

$sampleRate = 48000;
$channels = 1;
$frameSamples = 1024;
$totalSamples = $sampleRate * $seconds;
$pcm = '';
for ($i = 0; $i < $totalSamples; $i++) {
    $val = (int)(sin($i * 2 * M_PI * 440 / $sampleRate) * 16000);
    $pcm .= pack('v', $val & 0xFFFF);
}

echo "测试参数: {$seconds}s, {$sampleRate}Hz, {$channels}ch, " . strlen($pcm) . " bytes PCM\n\n";
echo "=== FFI libavcodec AAC（C 封装）===\n";

$enc = $ffi->aacenc_open($sampleRate, $channels, 64000);
if ($enc === null) {
    echo "FFI: aacenc_open failed\n";
    exit(1);
}
$frameSize = $ffi->aacenc_frame_size($enc);
echo "ffmpeg frame_size = {$frameSize}\n";
$outBuf = FFI::new('uint8_t[' . 16384 . ']');
$inBuf = FFI::new('int16_t[' . $frameSize . ']');
$frames = 0;
$bytes = 0;
$t1 = microtime(true);
$offset = 0;
while ($offset < strlen($pcm)) {
    $chunk = substr($pcm, $offset, $frameSize * 2);
    $offset += strlen($chunk);
    if (strlen($chunk) < $frameSize * 2) break;
    FFI::memcpy($inBuf, $chunk, $frameSize * 2);
    $n = $ffi->aacenc_encode_s16_mono($enc, FFI::cast('int16_t*', FFI::addr($inBuf)), $frameSize, FFI::cast('uint8_t*', FFI::addr($outBuf)), 16384);
    if ($n < 0) {
        echo "FFI: encode failed ret=$n\n";
        break;
    }
    if ($n > 0) {
        $frames++;
        $bytes += $n;
    }
}
$n = $ffi->aacenc_flush($enc, FFI::cast('uint8_t*', FFI::addr($outBuf)), 16384);
if ($n > 0) { $frames++; $bytes += $n; }
$elapsed = microtime(true) - $t1;
echo sprintf("耗时: %.3fs, 帧数: %d, 输出: %d bytes, 吞吐: %.1f fps\n",
    $elapsed, $frames, $bytes, $frames / max(0.0001, $elapsed));

$ffi->aacenc_close($enc);
