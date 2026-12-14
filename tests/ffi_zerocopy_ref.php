<?php
/**
 * FFI 零拷贝关键帧截图验证（参考版）
 *
 * 与 ffi_keyframe_snapshot.php 的区别：
 *   旧：shm ──shmop_read──→ PHP string ──FFI::memcpy──→ FFI buffer → 解码（2 次拷贝）
 *   新：shm ──shmat──→ 指针直连，AVPacket.data 直接指向段内帧数据（0 次拷贝）
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use MediaServer\Utils\SharedMemoryFrameBus;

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

$libc = FFI::cdef(<<<'C'
    int shmget(unsigned long key, size_t size, int shmflg);
    void *shmat(int shmid, const void *shmaddr, int shmflg);
    int shmdt(const void *shmaddr);
C
    , 'libc.so.6'
);

// 生产者：写入 avcC + 关键帧
putenv('LD_LIBRARY_PATH='); // 生成帧用系统 ffmpeg
$bus = new SharedMemoryFrameBus('test/zerocopy', 0, 0, true, 0, 0);

$annexb = shell_exec(
    'ffmpeg -y -f lavfi -i testsrc=size=320x240:rate=1 -frames:v 1 '
    . '-c:v libx264 -preset ultrafast -x264-params keyint=1:min-keyint=1 -f h264 - 2>/dev/null'
);
if ($annexb === null || $annexb === '') {
    throw new RuntimeException('ffmpeg failed');
}

$sps = ''; $pps = ''; $key = '';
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
    else $key .= pack('N', strlen($nalu)) . $nalu;
    $i = $next;
}
$avcc = "\x01" . $sps[1] . $sps[2] . $sps[3] . "\xff\x01"
    . pack('n', strlen($sps)) . $sps . "\x01" . pack('n', strlen($pps)) . $pps;

$bus->write($avcc, true, 1, 0, 2);
$bus->write($key, true, 1, 0);

$seqHeader = $bus->readAvcSequence();
$keySeq = $bus->seqState()['lastKeySeq'];
if ($seqHeader === null) {
    throw new RuntimeException('readAvcSequence failed');
}

// 零拷贝：shmat 直连 shm 段
const HEADER_SIZE = 4096;
const SEQ_SLOT_SIZE = 65536;
const FRAME_HEAD = 40;

$key = SharedMemoryFrameBus::keyForArena(0);
$shmid = $libc->shmget($key, 0, 0);
if ($shmid < 0) {
    throw new RuntimeException('shmget failed');
}
$base = $libc->shmat($shmid, null, 0);
if ($base == null) {
    throw new RuntimeException('shmat failed');
}
echo "shmat OK: shmid=$shmid\n";

$frameSlots = 200;
$slotOffset = 0;
$frameBase = $slotOffset + HEADER_SIZE + 4 * SEQ_SLOT_SIZE;
$idxOffset = $frameBase + ($keySeq % $frameSlots) * FRAME_HEAD;

$idxShm = shmop_open($key, 'a', 0, 0);
$idxRaw = shmop_read($idxShm, $idxOffset, FRAME_HEAD);
shmop_close($idxShm);
$h = unpack('Nlen/Jseq/Ncrc/Nflags/Jtimestamp/JdataOff', $idxRaw);
echo "index: seq={$h['seq']} len={$h['len']} dataOff={$h['dataOff']}\n";

$gopBase = $frameBase + $frameSlots * FRAME_HEAD;
$payloadPtr = FFI::cast('uint8_t*', $base) + $gopBase + $h['dataOff'];
$payloadLen = $h['len'];

// 解码
$codec = $avcodec->avcodec_find_decoder(27);
$ctx = $avcodec->avcodec_alloc_context3($codec);

$extradata = $ffi->new('uint8_t[' . strlen($seqHeader['payload']) . ']', false);
FFI::memcpy($extradata, $seqHeader['payload'], strlen($seqHeader['payload']));
$ctx->extradata = FFI::cast('uint8_t*', FFI::addr($extradata));
$ctx->extradata_size = strlen($seqHeader['payload']);
$ctx->width = 320;
$ctx->height = 240;
$avcodec->avcodec_open2($ctx, $codec, null);

$packet = $avcodec->new('AVPacket');
FFI::memset($packet, 0, FFI::sizeof($packet));
$packet->data = $payloadPtr;
$packet->size = $payloadLen;
$packet->pts = 0;

$ret = $avcodec->avcodec_send_packet($ctx, FFI::addr($packet));
if ($ret < 0) {
    throw new RuntimeException('avcodec_send_packet failed: ' . $ret);
}

$avframe = $avcodec->av_frame_alloc();
$ret = $avcodec->avcodec_receive_frame($ctx, $avframe);
if ($ret < 0) {
    throw new RuntimeException('avcodec_receive_frame failed: ' . $ret);
}

echo "decode OK: " . $avframe->width . "x" . $avframe->height . " fmt=" . $avframe->format . "\n";

// MJPEG 编码
$jpegCodec = $avcodec->avcodec_find_encoder(7);
$encCtx = $avcodec->avcodec_alloc_context3($jpegCodec);
$encCtx->width = $avframe->width;
$encCtx->height = $avframe->height;
$encCtx->pix_fmt = $avframe->format;
$encCtx->strict_std_compliance = -2;
$rb = $avcodec->new('AVRational');
$rb->num = 1;
$rb->den = 1;
$encCtx->time_base = $rb;
$avcodec->avcodec_open2($encCtx, $jpegCodec, null);

$encFrame = $avframe;
$encPacket = $avcodec->new('AVPacket');
FFI::memset($encPacket, 0, FFI::sizeof($encPacket));
$encFrame->pts = 0;

$avcodec->avcodec_send_frame($encCtx, $encFrame);
$avcodec->avcodec_receive_packet($encCtx, FFI::addr($encPacket));

$jpeg = '';
for ($i = 0; $i < $encPacket->size; $i++) {
    $jpeg .= chr($encPacket->data[$i]);
}
file_put_contents(__DIR__ . '/ffi_zerocopy.jpg', $jpeg);
echo "JPEG written: " . strlen($jpeg) . " bytes\n";

// 清理
$avcodec->av_packet_unref(FFI::addr($encPacket));
$avcodec->avcodec_free_context(FFI::addr($encCtx));
$avcodec->av_frame_free(FFI::addr($avframe));
$avcodec->avcodec_free_context(FFI::addr($ctx));
$libc->shmdt($base);
$bus->close();

echo "ALL OK (zero-copy)\n";
exit(0);