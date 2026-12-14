<?php
/**
 * FFI 关键帧截图统一测试（H264 + H265）
 *
 * 验证内容：
 *  1. FFI 加载精简构建库（vendor/ffmpeg/lib）
 *  2. H264/H265 序列头构造（avcC / hvcC）
 *  3. 共享内存零拷贝取帧（shmat 直连）
 *  4. 解码 → MJPEG 编码 → JPEG 输出
 *
 * 运行（WSL/Linux）：
 *   php tests/ffi_keyframe_snapshot.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use MediaServer\Utils\SharedMemoryFrameBus;

// ---------------------------------------------------------------------------
// 1. FFI：libavutil + libavcodec（精简构建，vendor/ffmpeg/lib）
// ---------------------------------------------------------------------------

putenv('LD_LIBRARY_PATH=' . __DIR__ . '/../vendor/ffmpeg/lib');

$ffi = FFI::cdef(<<<'C'
    typedef struct AVRational { int num; int den; } AVRational;
    typedef struct AVBufferRef { struct AVBuffer *buffer; uint8_t *data; size_t size; } AVBufferRef;
    typedef struct AVFrameSideData AVFrameSideData;
    typedef struct AVFrame {
        uint8_t *data[8]; int linesize[8]; uint8_t **extended_data;
        int width, height; int nb_samples; int format;
        int64_t pts; int64_t pkt_dts; int quality; void *opaque;
        int repeat_pict; int sample_rate;
        AVBufferRef *buf[8]; AVBufferRef **extended_buf; int nb_extended_buf;
        AVFrameSideData **side_data; int nb_side_data; int flags;
        int color_range; int color_primaries; int color_trc; int colorspace;
        int chroma_location; int64_t best_effort_timestamp; int64_t pkt_pos;
        int64_t pkt_duration; void *metadata; int decode_error_flags;
        int channels; int pkt_size; void *hw_frames_ctx; void *opaque_ref;
        size_t crop_top; size_t crop_bottom; size_t crop_left; size_t crop_right;
        void *private_ref;
        struct { int order; int nb_channels; union { uint64_t mask; void *map; } u; void *opaque; } ch_layout;
        int64_t duration;
    } AVFrame;
    void av_frame_free(AVFrame **frame);
    AVFrame *av_frame_alloc(void);
C
    , 'libavutil.so.58'
);

$avcodec = FFI::cdef(<<<'C'
    typedef struct AVRational { int num; int den; } AVRational;
    typedef struct AVCodec AVCodec;
    typedef struct AVFrame {
        uint8_t *data[8]; int linesize[8]; uint8_t **extended_data;
        int width, height; int nb_samples; int format;
        int64_t pts; int64_t pkt_dts; int quality; void *opaque;
        int repeat_pict; int sample_rate;
        void *buf[8]; void **extended_buf; int nb_extended_buf;
        void **side_data; int nb_side_data; int flags;
        int color_range; int color_primaries; int color_trc; int colorspace;
        int chroma_location; int64_t best_effort_timestamp; int64_t pkt_pos;
        int64_t pkt_duration; void *metadata; int decode_error_flags;
        int channels; int pkt_size; void *hw_frames_ctx; void *opaque_ref;
        size_t crop_top; size_t crop_bottom; size_t crop_left; size_t crop_right;
        void *private_ref;
        struct { int order; int nb_channels; union { uint64_t mask; void *map; } u; void *opaque; } ch_layout;
        int64_t duration;
    } AVFrame;
    typedef struct AVCodec AVCodec;
    typedef struct AVPacket AVPacket;
    typedef struct AVCodecContext {
        const void *av_class; int log_level_offset; int codec_type;
        const AVCodec *codec; int codec_id; unsigned int codec_tag;
        void *priv_data; void *internal; void *opaque; int64_t bit_rate;
        int bit_rate_tolerance; int global_quality; int compression_level;
        int flags; int flags2; uint8_t *extradata; int extradata_size;
        AVRational time_base; int ticks_per_frame; int delay;
        int width, height; int coded_width, coded_height; int gop_size;
        int pix_fmt; void *draw_horiz_band; void *get_format; int max_b_frames;
        float b_quant_factor; float b_quant_offset; int has_b_frames;
        float i_quant_factor; float i_quant_offset; float lumi_masking;
        float temporal_cplx_masking; float spatial_cplx_masking; float p_masking;
        float dark_masking; int slice_count; int *slice_offset;
        AVRational sample_aspect_ratio; int me_cmp; int me_sub_cmp; int mb_cmp;
        int ildct_cmp; int dia_size; int last_predictor_count; int me_pre_cmp;
        int pre_dia_size; int me_subpel_quality; int me_range; int slice_flags;
        int mb_decision; uint16_t *intra_matrix; uint16_t *inter_matrix;
        int intra_dc_precision; int skip_top; int skip_bottom; int mb_lmin;
        int mb_lmax; int bidir_refine; int keyint_min; int refs; int mv0_threshold;
        int color_primaries; int color_trc; int colorspace; int color_range;
        int chroma_sample_location; int slices; int field_order; int sample_rate;
        int channels; int sample_fmt; int frame_size; int frame_number;
        int block_align; int cutoff; uint64_t channel_layout;
        uint64_t request_channel_layout; int audio_service_type; int request_sample_fmt;
        void *get_buffer2; float qcompress; float qblur; int qmin; int qmax;
        int max_qdiff; int rc_buffer_size; int rc_override_count; void *rc_override;
        int64_t rc_max_rate; int64_t rc_min_rate; float rc_max_available_vbv_use;
        float rc_min_vbv_overflow_use; int rc_initial_buffer_occupancy; int trellis;
        char *stats_out; char *stats_in; int workaround_bugs; int strict_std_compliance;
        int error_concealment; int debug; int err_recognition; int64_t reordered_opaque;
        void *hwaccel; void *hwaccel_context; uint64_t error[8]; int dct_algo;
        int idct_algo; int bits_per_coded_sample; int bits_per_raw_sample; int lowres;
        int thread_count; int thread_type; int active_thread_type; void *execute;
        void *execute2; int nsse_weight; int profile; int level; int skip_loop_filter;
        int skip_idct; int skip_frame; uint8_t *subtitle_header; int subtitle_header_size;
        int initial_padding; AVRational framerate; int sw_pix_fmt; AVRational pkt_timebase;
        const void *codec_descriptor; int64_t pts_correction_num_faulty_pts;
        int64_t pts_correction_num_faulty_dts; int64_t pts_correction_last_pts;
        int64_t pts_correction_last_dts; char *sub_charenc; int sub_charenc_mode;
        int skip_alpha; int seek_preroll; uint16_t *chroma_intra_matrix;
        uint8_t *dump_separator; char *codec_whitelist; unsigned properties;
        void *coded_side_data; int nb_coded_side_data; void *hw_frames_ctx;
        int trailing_padding; int64_t max_pixels; void *hw_device_ctx; int hwaccel_flags;
        int apply_cropping; int extra_hw_frames; int discard_damaged_percentage;
        int64_t max_samples; int export_side_data; void *get_encode_buffer;
        struct { int order; int nb_channels; union { uint64_t mask; void *map; } u; void *opaque; } ch_layout;
        int64_t frame_num;
    } AVCodecContext;
    const AVCodec *avcodec_find_decoder(int64_t id);
    const AVCodec *avcodec_find_encoder(int64_t id);
    AVCodecContext *avcodec_alloc_context3(const AVCodec *codec);
    int avcodec_open2(AVCodecContext *ctx, const AVCodec *codec, void *options);
    int avcodec_send_packet(AVCodecContext *ctx, const void *avpkt);
    int avcodec_receive_frame(AVCodecContext *ctx, AVFrame *frame);
    void avcodec_free_context(AVCodecContext **ctx);
    int avcodec_send_frame(AVCodecContext *ctx, const AVFrame *frame);
    int avcodec_receive_packet(AVCodecContext *ctx, AVPacket *pkt);
    typedef struct AVPacket {
        void *buf; int64_t pts; int64_t dts; uint8_t *data; int size;
        int stream_index; int flags; void *side_data; int side_data_elems;
        int64_t duration; int64_t pos; void *opaque; void *opaque_ref; AVRational time_base;
    } AVPacket;
    void av_packet_unref(AVPacket *pkt);
    AVFrame *av_frame_alloc(void);
    void av_frame_free(AVFrame **frame);
C
    , 'libavcodec.so.60'
);

// shm 系统调用（零拷贝取帧）
$libc = FFI::cdef(<<<'C'
    int shmget(unsigned long key, size_t size, int shmflg);
    void *shmat(int shmid, const void *shmaddr, int shmflg);
    int shmdt(const void *shmaddr);
C
    , 'libc.so.6'
);

// ---------------------------------------------------------------------------
// 2. 序列头构造
// ---------------------------------------------------------------------------

/** 从 Annex-B 流提取 avcC（H264） */
function makeAvcSequence(string $annexb): string
{
    $sps = ''; $pps = '';
    $i = 0; $len = strlen($annexb);
    while ($i < $len) {
        $start = 0;
        if (substr($annexb, $i, 4) === "\x00\x00\x00\x01") { $start = 4; }
        elseif (substr($annexb, $i, 3) === "\x00\x00\x01") { $start = 3; }
        if ($start === 0) break;
        $i += $start;
        $next = strpos($annexb, "\x00\x00\x01", $i);
        if ($next === false) $next = $len;
        $nalu = substr($annexb, $i, $next - $i);
        $type = ord($nalu[0]) & 0x1F;
        if ($type === 7) $sps = $nalu;
        elseif ($type === 8) $pps = $nalu;
        $i = $next;
    }
    if ($sps === '' || $pps === '') {
        throw new RuntimeException('H264: SPS/PPS not found');
    }
    return "\x01" . $sps[1] . $sps[2] . $sps[3] . "\xff"
        . "\x01" . pack('n', strlen($sps)) . $sps
        . "\x01" . pack('n', strlen($pps)) . $pps;
}

/** 从 mp4 提取 hvcC（H265） */
function makeHvcCFromMp4(string $mp4): string
{
    $hvcCOffset = strpos($mp4, 'hvcC');
    if ($hvcCOffset === false) {
        throw new RuntimeException('H265: hvcC box not found in mp4');
    }
    $boxSize = unpack('N', substr($mp4, $hvcCOffset - 4, 4))[1];
    return substr($mp4, $hvcCOffset + 4, $boxSize - 8);
}

/** 从 Annex-B 流提取 HEVC NALU（VPS=32/SPS=33/PPS=34） */
function extractHevcNalus(string $annexb): array
{
    $vps = ''; $sps = ''; $pps = ''; $key = '';
    $i = 0; $len = strlen($annexb);
    while ($i < $len) {
        $start = 0;
        if (substr($annexb, $i, 4) === "\x00\x00\x00\x01") { $start = 4; }
        elseif (substr($annexb, $i, 3) === "\x00\x00\x01") { $start = 3; }
        if ($start === 0) break;
        $i += $start;
        $next = strpos($annexb, "\x00\x00\x01", $i);
        if ($next === false) $next = $len;
        $nalu = substr($annexb, $i, $next - $i);
        $type = (ord($nalu[0]) >> 1) & 0x3F;
        if ($type === 32) $vps = $nalu;
        elseif ($type === 33) $sps = $nalu;
        elseif ($type === 34) $pps = $nalu;
        else $key .= pack('N', strlen($nalu)) . $nalu;
        $i = $next;
    }
    return [$vps, $sps, $pps, $key];
}

// ---------------------------------------------------------------------------
// 3. 解码 + 编码
// ---------------------------------------------------------------------------

function decodeAndEncode(
    string $seqHeader,
    string $keyframe,
    int $codecId,
    int $width,
    int $height
): array {
    global $avcodec, $ffi, $libc;
    $t0 = microtime(true);

    // 写入共享内存（生产者视角）
    $special = $codecId === 173 ? 4 : 2; // H265=hevcseq, H264=avcseq
    $bus = new SharedMemoryFrameBus('test/zerocopy-' . $codecId, 0, 0, true, 0, 0);
    $bus->write($seqHeader, true, 1, 0, $special);
    $bus->write($keyframe, true, 1, 0);

    $seqHeaderRead = $codecId === 173
        ? $bus->readHevcSequence()
        : $bus->readAvcSequence();
    $keySeq = $bus->seqState()['lastKeySeq'];
    $frame = $bus->read($keySeq);

    if ($seqHeaderRead === null || $frame === null) {
        throw new RuntimeException('shm read failed');
    }

    // 解码器
    $codec = $avcodec->avcodec_find_decoder($codecId);
    if ($codec == null) {
        throw new RuntimeException("avcodec_find_decoder($codecId) returned NULL");
    }
    $ctx = $avcodec->avcodec_alloc_context3($codec);
    $extradata = $ffi->new('uint8_t[' . strlen($seqHeaderRead['payload']) . ']', false);
    FFI::memcpy($extradata, $seqHeaderRead['payload'], strlen($seqHeaderRead['payload']));
    $ctx->extradata = FFI::cast('uint8_t*', FFI::addr($extradata));
    $ctx->extradata_size = strlen($seqHeaderRead['payload']);
    $ctx->width = $width;
    $ctx->height = $height;
    $avcodec->avcodec_open2($ctx, $codec, null);

    $t1 = microtime(true);

    // 零拷贝：shmat 直连 shm 段，AVPacket.data 指向段内帧数据
    $key = SharedMemoryFrameBus::keyForArena(0);
    $shmid = $libc->shmget($key, 0, 0);
    if ($shmid < 0) throw new RuntimeException('shmget failed');
    $base = $libc->shmat($shmid, null, 0);
    if ($base == null) throw new RuntimeException('shmat failed');

    // 帧索引（40B）用 shmop 读（小数据）
    $frameSlots = 200;
    $frameBase = 4096 + 4 * 65536;
    $idxOffset = $frameBase + ($keySeq % $frameSlots) * 40;
    $idxShm = shmop_open($key, 'a', 0, 0);
    $idxRaw = shmop_read($idxShm, $idxOffset, 40);
    shmop_close($idxShm);
    $h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp/JdataOff', $idxRaw);

    $gopBase = $frameBase + $frameSlots * 40;
    $payloadPtr = FFI::cast('uint8_t*', $base) + $gopBase + $h['dataOff'];
    $payloadLen = $h['len'];

    $packet = $avcodec->new('AVPacket');
    FFI::memset($packet, 0, FFI::sizeof($packet));
    $packet->data = $payloadPtr;
    $packet->size = $payloadLen;
    $packet->pts = 0;

    $avcodec->avcodec_send_packet($ctx, FFI::addr($packet));

    $avframe = $avcodec->av_frame_alloc();
    $ret = $avcodec->avcodec_receive_frame($ctx, $avframe);
    if ($ret < 0) {
        throw new RuntimeException("decode failed: $ret");
    }

    $t2 = microtime(true);

    // MJPEG 编码（解码帧直喂，格式一致）
    $jpegCodec = $avcodec->avcodec_find_encoder(7);
    $encCtx = $avcodec->avcodec_alloc_context3($jpegCodec);
    $encCtx->width = $avframe->width;
    $encCtx->height = $avframe->height;
    $encCtx->pix_fmt = $avframe->format;
    $encCtx->strict_std_compliance = -2;
    $rb = $avcodec->new('AVRational'); $rb->num = 1; $rb->den = 1;
    $encCtx->time_base = $rb;
    $avcodec->avcodec_open2($encCtx, $jpegCodec, null);

    $encFrame = $avframe;
    $encPacket = $avcodec->new('AVPacket');
    FFI::memset($encPacket, 0, FFI::sizeof($encPacket));
    $encFrame->pts = 0;
    $avcodec->avcodec_send_frame($encCtx, $encFrame);
    $avcodec->avcodec_receive_packet($encCtx, FFI::addr($encPacket));

    $t3 = microtime(true);

    $jpeg = '';
    for ($i = 0; $i < $encPacket->size; $i++) {
        $jpeg .= chr($encPacket->data[$i]);
    }

    // 清理：解码完成后才解除 shm 映射和关闭 bus
    $libc->shmdt($base);
    $bus->close();

    return [
        'open2' => ($t1 - $t0) * 1000,
        'decode' => ($t2 - $t1) * 1000,
        'encode' => ($t3 - $t2) * 1000,
        'total' => ($t3 - $t0) * 1000,
        'jpeg' => $jpeg,
        'fmt' => $avframe->format,
        'w' => $avframe->width,
        'h' => $avframe->height,
    ];
}

// ---------------------------------------------------------------------------
// 4. 测试 H264
// ---------------------------------------------------------------------------

// 生成帧用系统 ffmpeg，清除 LD_LIBRARY_PATH 避免精简库干扰
putenv('LD_LIBRARY_PATH=');

echo "=== H264 1080p ===\n";

$tmpH264 = tempnam(sys_get_temp_dir(), 'h264_');
shell_exec(sprintf(
    'ffmpeg -y -f lavfi -i testsrc=size=1920x1080:rate=1 -frames:v 1 '
    . '-c:v libx264 -preset ultrafast -x264-params keyint=1:min-keyint=1 '
    . "-f h264 $tmpH264 2>/dev/null"
));
$annexb264 = file_get_contents($tmpH264);
unlink($tmpH264);
if (strlen($annexb264) < 100) {
    throw new RuntimeException('H264: ffmpeg failed');
}

$avcc = makeAvcSequence($annexb264);
$key264 = '';
$i = 0; $len = strlen($annexb264);
while ($i < $len) {
    $start = 0;
    if (substr($annexb264, $i, 4) === "\x00\x00\x00\x01") { $start = 4; }
    elseif (substr($annexb264, $i, 3) === "\x00\x00\x01") { $start = 3; }
    if ($start === 0) break;
    $i += $start;
    $next = strpos($annexb264, "\x00\x00\x01", $i);
    if ($next === false) $next = $len;
    $nalu = substr($annexb264, $i, $next - $i);
    $type = ord($nalu[0]) & 0x1F;
    if ($type !== 7 && $type !== 8) {
        $key264 .= pack('N', strlen($nalu)) . $nalu;
    }
    $i = $next;
}

echo "avcC=" . strlen($avcc) . "B keyframe=" . strlen($key264) . "B\n";

$r = decodeAndEncode($avcc, $key264, 27, 1920, 1080);
printf("open2=%.2fms decode=%.2fms encode=%.2fms total=%.2fms fmt=%d %dx%d jpeg=%dKB\n",
    $r['open2'], $r['decode'], $r['encode'], $r['total'], $r['fmt'], $r['w'], $r['h'],
    strlen($r['jpeg']) / 1024);
file_put_contents(__DIR__ . '/ffi_h264.jpg', $r['jpeg']);

// ---------------------------------------------------------------------------
// 5. 测试 H265
// ---------------------------------------------------------------------------

echo "\n=== H265 1080p ===\n";

$tmpH265Mp4 = tempnam(sys_get_temp_dir(), 'h265_') . '.mp4';
shell_exec(sprintf(
    'ffmpeg -y -f lavfi -i testsrc=size=1920x1080:rate=1 -frames:v 1 '
    . '-c:v libx265 -preset ultrafast -x265-params keyint=1:min-keyint=1 '
    . '-pix_fmt yuv420p '
    . "-f mp4 $tmpH265Mp4 2>/dev/null"
));
$mp4data = file_get_contents($tmpH265Mp4);
$hvcC = makeHvcCFromMp4($mp4data);
echo "hvcC=" . strlen($hvcC) . "B\n";

$tmpH265Hevc = tempnam(sys_get_temp_dir(), 'h265_');
shell_exec("ffmpeg -y -i $tmpH265Mp4 -c copy -bsf:v hevc_mp4toannexb -f hevc $tmpH265Hevc 2>/dev/null");
$annexb265 = file_get_contents($tmpH265Hevc);
unlink($tmpH265Hevc);
unlink($tmpH265Mp4);
if (strlen($annexb265) < 100) {
    throw new RuntimeException('H265: annexb extract failed');
}

[$vps, $sps, $pps, $key265] = extractHevcNalus($annexb265);
echo "VPS=" . strlen($vps) . "B SPS=" . strlen($sps) . "B PPS=" . strlen($pps) . "B keyframe=" . strlen($key265) . "B\n";

$r = decodeAndEncode($hvcC, $key265, 173, 1920, 1080);
printf("open2=%.2fms decode=%.2fms encode=%.2fms total=%.2fms fmt=%d %dx%d jpeg=%dKB\n",
    $r['open2'], $r['decode'], $r['encode'], $r['total'], $r['fmt'], $r['w'], $r['h'],
    strlen($r['jpeg']) / 1024);
file_put_contents(__DIR__ . '/ffi_h265.jpg', $r['jpeg']);

echo "\nALL OK (H264 + H265)\n";
exit(0);