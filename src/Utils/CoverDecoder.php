<?php

declare(strict_types=1);

namespace MediaServer\Utils;

/**
 * 封面解码器：PHP FFI 调 libav，只解码关键帧并编码为 JPEG。
 *
 * 依赖精简构建的 libavcodec.so.60 + libavutil.so.58（vendor/ffmpeg/lib），
 * 仅 H264/H265 解码 + MJPEG 编码。详见 docs/server-side-cover-snapshot.md。
 *
 * 仅 Linux（FFI + .so）。Windows 开发环境无 FFI 时 isAvailable() 返回 false。
 */
final class CoverDecoder
{
    /** H264 解码器 ID */
    public const CODEC_H264 = 27;

    /** H265 解码器 ID */
    public const CODEC_H265 = 173;

    /** MJPEG 编码器 ID */
    public const CODEC_MJPEG = 7;

    private static ?\FFI $avutil = null;

    private static ?\FFI $avcodec = null;

    /**
     * FFI 是否可用（ext-ffi + 精简库存在）。
     */
    public static function isAvailable(): bool
    {
        return extension_loaded('ffi') && is_file(__DIR__ . '/../../vendor/ffmpeg/lib/libavcodec.so.60');
    }

    private static function avutil(): \FFI
    {
        if (self::$avutil !== null) return self::$avutil;
        putenv('LD_LIBRARY_PATH=' . __DIR__ . '/../../vendor/ffmpeg/lib');
        self::$avutil = \FFI::cdef(<<<'C'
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
        return self::$avutil;
    }

    private static function avcodec(): \FFI
    {
        if (self::$avcodec !== null) return self::$avcodec;
        putenv('LD_LIBRARY_PATH=' . __DIR__ . '/../../vendor/ffmpeg/lib');
        self::$avcodec = \FFI::cdef(<<<'C'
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
        return self::$avcodec;
    }

    /**
     * 解码关键帧并编码为 JPEG。
     *
     * @param string $sequenceHeader avcC（H264）或 hvcC（H265）
     * @param list<string> $frames   从关键帧起的连续帧（AVCC 格式 NALU 区）
     * @param int    $codecId        CoverDecoder::CODEC_H264 / CODEC_H265
     * @return string|null JPEG 字节；失败返回 null
     */
    public static function decodeToJpeg(string $sequenceHeader, array $frames, int $codecId): ?string
    {
        if (!$sequenceHeader || $frames === []) return null;
        $avcodec = self::avcodec();
        $avutil = self::avutil();

        $codec = $avcodec->avcodec_find_decoder($codecId);
        if ($codec == null) return null;

        $ctx = $avcodec->avcodec_alloc_context3($codec);
        // owned=true（默认）：由 PHP 管理内存生命周期，函数返回后自动释放。
        // 若传 false，FFI 不持有该内存，GC 不会释放，每次解码泄漏一块 extradata。
        $extradata = $avutil->new('uint8_t[' . strlen($sequenceHeader) . ']');
        \FFI::memcpy($extradata, $sequenceHeader, strlen($sequenceHeader));
        $ctx->extradata = $avutil->cast('uint8_t*', \FFI::addr($extradata));
        $ctx->extradata_size = strlen($sequenceHeader);
        if ($avcodec->avcodec_open2($ctx, $codec, null) < 0) {
            $avcodec->avcodec_free_context(\FFI::addr($ctx));
            return null;
        }

        $avframe = $avcodec->av_frame_alloc();

        // 逐帧送入，直到解出画面。
        // H.265 解码器有重排序延迟（实测送 4 帧才输出 1 帧），
        // 只送一帧必然 EAGAIN；H.264 通常第一帧就能出，循环同样适用。
        $got = false;
        foreach ($frames as $i => $nalu) {
            if ($nalu === '') continue;

            $packet = $avcodec->new('AVPacket');
            \FFI::memset($packet, 0, \FFI::sizeof($packet));
            $pktData = $avutil->new('uint8_t[' . strlen($nalu) . ']');
            \FFI::memcpy($pktData, $nalu, strlen($nalu));
            $packet->data = $avutil->cast('uint8_t*', \FFI::addr($pktData));
            $packet->size = strlen($nalu);
            $packet->pts = $i;

            if ($avcodec->avcodec_send_packet($ctx, \FFI::addr($packet)) < 0) {
                // data 由 PHP 侧分配，buf 为 null，unref 不会释放 PHP 内存；保留调用以对称清理
                $avcodec->av_packet_unref(\FFI::addr($packet));
                continue;
            }
            if ($avcodec->avcodec_receive_frame($ctx, $avframe) >= 0) {
                $got = true;
                $avcodec->av_packet_unref(\FFI::addr($packet));
                break;
            }
            $avcodec->av_packet_unref(\FFI::addr($packet));
        }

        if (!$got) {
            // extradata 由 PHP 侧分配，free 前解除引用，避免 C 侧误 free PHP 内存
            $ctx->extradata = null;
            $ctx->extradata_size = 0;
            $avcodec->avcodec_free_context(\FFI::addr($ctx));
            $avcodec->av_frame_free(\FFI::addr($avframe));
            return null;
        }

        // MJPEG 编码（解码帧直喂，格式一致）
        $jpegCodec = $avcodec->avcodec_find_encoder(self::CODEC_MJPEG);
        $encCtx = $avcodec->avcodec_alloc_context3($jpegCodec);
        $encCtx->width = $avframe->width;
        $encCtx->height = $avframe->height;
        $encCtx->pix_fmt = $avframe->format;
        $encCtx->strict_std_compliance = -2;
        $rb = $avcodec->new('AVRational'); $rb->num = 1; $rb->den = 1;
        $encCtx->time_base = $rb;
        if ($avcodec->avcodec_open2($encCtx, $jpegCodec, null) < 0) {
            $avcodec->avcodec_free_context(\FFI::addr($encCtx));
            $avcodec->avcodec_free_context(\FFI::addr($ctx));
            $avcodec->av_frame_free(\FFI::addr($avframe));
            return null;
        }

        $encPacket = $avcodec->new('AVPacket');
        \FFI::memset($encPacket, 0, \FFI::sizeof($encPacket));
        $avframe->pts = 0;
        $avcodec->avcodec_send_frame($encCtx, $avframe);
        $ret = $avcodec->avcodec_receive_packet($encCtx, \FFI::addr($encPacket));

        $jpeg = null;
        if ($ret >= 0 && $encPacket->size > 0) {
            $jpeg = '';
            for ($i = 0; $i < $encPacket->size; $i++) {
                $jpeg .= chr($encPacket->data[$i]);
            }
        }
        // receive_packet 产出的 buf 由 libavcodec 分配（JPEG 数据），必须 unref 归还；
        // 否则每帧泄漏约 30-50KB。这是此前 cover worker 内存持续增长的根因。
        $avcodec->av_packet_unref(\FFI::addr($encPacket));

        $avcodec->avcodec_free_context(\FFI::addr($encCtx));
        // extradata 由 PHP 侧分配，free 前解除引用，避免 C 侧误 free PHP 内存
        $ctx->extradata = null;
        $ctx->extradata_size = 0;
        $avcodec->avcodec_free_context(\FFI::addr($ctx));
        $avcodec->av_frame_free(\FFI::addr($avframe));
        return $jpeg;
    }
}
