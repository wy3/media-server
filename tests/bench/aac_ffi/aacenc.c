/* AAC 编码 FFI 封装：用真实 libavcodec 头文件编译，暴露极简 C ABI 给 PHP FFI */
#include <libavcodec/avcodec.h>
#include <libavutil/opt.h>
#include <libavutil/channel_layout.h>
#include <libavutil/frame.h>
#include <string.h>
#include <stdlib.h>

typedef struct AacEnc {
    AVCodecContext *ctx;
    AVFrame *frame;
    AVPacket *pkt;
    int frame_size;
    int64_t pts;
} AacEnc;

AacEnc *aacenc_open(int sample_rate, int channels, int bitrate) {
    const AVCodec *codec = avcodec_find_encoder(AV_CODEC_ID_AAC);
    if (!codec) return NULL;
    AacEnc *e = calloc(1, sizeof(AacEnc));
    if (!e) return NULL;
    e->ctx = avcodec_alloc_context3(codec);
    if (!e->ctx) { free(e); return NULL; }
    e->ctx->sample_rate = sample_rate;
    av_channel_layout_default(&e->ctx->ch_layout, channels);
    e->ctx->sample_fmt = AV_SAMPLE_FMT_FLTP;
    e->ctx->bit_rate = bitrate;
    e->ctx->time_base = (AVRational){1, sample_rate};
    e->ctx->strict_std_compliance = -2;
    if (avcodec_open2(e->ctx, codec, NULL) < 0) {
        avcodec_free_context(&e->ctx);
        free(e);
        return NULL;
    }
    e->frame_size = e->ctx->frame_size;
    e->frame = av_frame_alloc();
    e->frame->nb_samples = e->frame_size;
    e->frame->format = AV_SAMPLE_FMT_FLTP;
    e->frame->sample_rate = sample_rate;
    av_channel_layout_default(&e->frame->ch_layout, channels);
    if (av_frame_get_buffer(e->frame, 0) < 0) {
        av_frame_free(&e->frame);
        avcodec_free_context(&e->ctx);
        free(e);
        return NULL;
    }
    e->pkt = av_packet_alloc();
    e->pts = 0;
    return e;
}

int aacenc_frame_size(AacEnc *e) { return e->frame_size; }

/* 编码一帧 s16le 单声道 PCM（frame_size 个采样），输出 ADTS 字节到 out。
 * 返回写入字节数，负值表示错误。 */
int aacenc_encode_s16_mono(AacEnc *e, const int16_t *pcm, int nb_samples, uint8_t *out, int out_cap) {
    if (nb_samples != e->frame_size) return -1000;
    if (av_frame_make_writable(e->frame) < 0) return -1001;
    float *dst = (float *)e->frame->data[0];
    for (int i = 0; i < nb_samples; i++) {
        dst[i] = pcm[i] / 32768.0f;
    }
    e->frame->pts = e->pts;
    e->pts += nb_samples;
    int ret = avcodec_send_frame(e->ctx, e->frame);
    if (ret < 0) return ret;
    int written = 0;
    while (1) {
        ret = avcodec_receive_packet(e->ctx, e->pkt);
        if (ret == AVERROR(EAGAIN) || ret == AVERROR_EOF) break;
        if (ret < 0) return ret;
        if (written + e->pkt->size > out_cap) { av_packet_unref(e->pkt); return -1002; }
        memcpy(out + written, e->pkt->data, e->pkt->size);
        written += e->pkt->size;
        av_packet_unref(e->pkt);
    }
    return written;
}

int aacenc_flush(AacEnc *e, uint8_t *out, int out_cap) {
    int ret = avcodec_send_frame(e->ctx, NULL);
    if (ret < 0 && ret != AVERROR_EOF) return ret;
    int written = 0;
    while (1) {
        ret = avcodec_receive_packet(e->ctx, e->pkt);
        if (ret == AVERROR(EAGAIN) || ret == AVERROR_EOF) break;
        if (ret < 0) return ret;
        if (written + e->pkt->size > out_cap) { av_packet_unref(e->pkt); return -1002; }
        memcpy(out + written, e->pkt->data, e->pkt->size);
        written += e->pkt->size;
        av_packet_unref(e->pkt);
    }
    return written;
}

void aacenc_close(AacEnc *e) {
    if (!e) return;
    av_packet_free(&e->pkt);
    av_frame_free(&e->frame);
    avcodec_free_context(&e->ctx);
    free(e);
}
