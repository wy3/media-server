# RTSP 音频功能说明

本文说明 RTSP 拉流的音频处理能力：当前支持哪些编码、数据如何流转，以及 G.711 转 AAC 的设计方案与容量边界。RTSP 接入整体设计见 [rtsp-ingest-design.md](./rtsp-ingest-design.md)。

> **当前状态**：已实现的是 AAC-LC 直通与 `audioPolicy` 音频开关；G.711（PCMU/PCMA）转 AAC 为设计方案，尚未实现（实施计划见 [plans/2026-12-22-rtsp-g711-aac-ffi.md](./plans/2026-12-22-rtsp-g711-aac-ffi.md)）。下文第 3.2 节及之后标注为“设计方案”的内容描述该方案的实现方式与容量评估。

## 1. 支持范围

| 音频编码 | RTP 负载 | 处理方式 | 状态 |
|---|---|---|---|
| AAC-LC | 动态 PT，RFC 3640 AAC-hbr | 直通：拆出 raw AAC 帧，封装为 FLV audio tag | 已支持 |
| G.711A（PCMA） | 静态 PT 8 | PHP 查表反压扩为 PCM，FFI 调 libavcodec 编码为 AAC | 设计中，尚未实现 |
| G.711U（PCMU） | 静态 PT 0 | 同上 | 设计中，尚未实现 |
| G.726 / MP2 / G.722 等 | 动态 PT | 不在当前范围，遇到时按错误处理 | 未支持 |

摄像头默认音频编码多为 G.711（8 kHz、8 bit、常见 20 ms 一帧 = 160 采样 / 160 字节载荷）；播放端与录像端只接受 AAC，因此 G.711 需要转码。当前版本尚未实现该转码，SDP 中仅识别 H.264 / H.265 与 AAC 轨道。

## 2. 音频策略（audioPolicy）

拉流配置的 `audioPolicy` 字段决定音频处理方式：

| 取值 | 含义 |
|---|---|
| `use`（默认） | 使用音频。当前仅支持 AAC 直通；G.711 转码为设计方案（见 3.2） |
| `ignore` | 忽略音频。只取视频轨道 |

## 3. 数据流

### 3.1 AAC 直通

```text
摄像头 AAC-hbr RTP 包
  → RtspClient 收到交织 RTP → RtspSource 转发给 RtpDepacketizer::feedRtp
  → 按 SDP 的 rtpmap 映射识别 aac
  → handleAudio：解析 AU-headers-length 与位域 AU 头，按 size 切出 raw AAC 帧
  → CodecConverter::buildAacRawFrame 封装 FLV audio tag（0xAF + packetType=1 + raw）
  → RemoteRelayPublisher::feedFrame → 共享内存帧总线
  → 播放（HTTP-FLV / RTMP）与录像（MP4）
```

AAC 序列头（AudioSpecificConfig）取自 SDP fmtp 的 `config` 十六进制值，由 `setAacSequenceFrame` 构造为 FLV 序列头帧，在首个音频帧前下发一次。AU 头字段宽度来自 SDP 的 `sizelength` / `indexlength` / `indexdeltalength`（缺省 13/3/3）。

### 3.2 G.711 转码（设计方案，尚未实现）

> 以下为待实现的转码方案，代码中尚无对应实现。

```text
摄像头 G.711 RTP 包（PT 0=PCMU / PT 8=PCMA）
  → RtspClient 收到交织 RTP → RtspSource 转发给 RtpDepacketizer::feedRtp
  → 按 SDP 映射识别 g711u / g711a
  → G.711 查表反压扩 → 16-bit PCM（8 kHz 单声道）
  → PCM 累积缓冲（每包 160 采样，攒满编码器帧长 1024 采样后编码）
  → FFI 音频编码封装：S16 → FLTP → avcodec_send_frame / avcodec_receive_packet
  → raw AAC 帧（去 ADTS 头）
  → CodecConverter 封装 FLV AudioFrame → RemoteRelayPublisher::feedFrame
  → 共享内存帧总线 → 播放与录像
```

- **G.711 反压扩**：G.711 是 8-bit 对数压缩采样，PHP 侧用 256 项静态查表还原为 16-bit 线性 PCM，不占用 libavcodec 解码器。
- **AAC 编码**：libavcodec 内置 native AAC-LC 编码器（`AV_CODEC_ID_AAC`），通过 C 封装库经 PHP FFI 调用。C 封装暴露 `aacenc_open` / `aacenc_frame_size` / `aacenc_encode_s16_mono` / `aacenc_flush` / `aacenc_close`，内部完成 `AVFrame` 分配、S16 → FLTP 转换与 `AVPacket` 释放。
- **时间戳**：音频 RTP 时间戳按 32 位回绕展开后锚定首帧为 0，换算为毫秒；编码输出按每帧 1024 采样推进。
- **序列头**：编码器输出的 AudioSpecificConfig 封装为 FLV 序列头帧，首次下发一次。

## 4. 执行位置与编码器上下文（设计方案）

- 转码设计在 relay worker 进程内完成，与 RTSP 拉流、RTP 解包、视频直通同一进程。输出直接走 `feedFrame` → 共享内存帧总线，复用注册前暂存、时间戳、GOP 缓存与序列头去重。
- **每路转码流独立一个编码器上下文**（`AVCodecContext` + `AVFrame` + `AVPacket`），因为编码器有 MDCT 重叠缓冲、码率控制等跨帧状态，不能跨流共用，也不能每帧开关。
- FFI 库句柄与 G.711 查表在进程内全局共享一份。
- 不转码的流（AAC 直通、`audioPolicy=ignore`、纯视频）不创建上下文。
- 上下文在流启动确认 G.711 时创建，`stop()` / 断线重连重建时释放。单 worker 内多路按事件循环串行调用各自上下文，无需加锁。
- 扩展靠多开 relay worker（`MP_RELAY_COUNT=N`），每个 worker 独立持有连接与编码器上下文。

## 5. 依赖与构建（设计方案）

截图（`CoverDecoder`）使用位于 `vendor/ffmpeg/lib` 的精简 FFmpeg 库；G.711 转码方案计划与截图共用同一套库并增加 AAC 编码器：

| 库 / 组件 | 用途 | 必需 |
|---|---|---|
| `libavcodec.so.60` | 编解码器实现 | 是 |
| `libavutil.so.58` | 基础工具 | 是 |
| `libswscale.so.7` | 像素格式转换 | 否（截图不调用，可删除） |

精简构建配置：

```bash
./configure --enable-shared --disable-static \
  --disable-everything \
  --disable-hwaccels --disable-vaapi --disable-vdpau --disable-xlib \
  --enable-decoder=h264,hevc \
  --enable-encoder=mjpeg,aac \
  --enable-parser=h264,hevc \
  --disable-programs --disable-doc
```

- `--enable-decoder=h264,hevc` 与 `--enable-encoder=mjpeg` 供封面截图。
- `--enable-encoder=aac` 供 G.711 转码。
- 不需要 `pcm_mulaw` / `pcm_alaw` 解码器（PHP 查表完成），也不需要 `libavformat`、`libswresample`。

平台限制：FFI 与 `.so` 仅 Linux；Windows 开发环境不可用，按 `isAvailable()` 判定。FFI 或 AAC 编码器不可用时按错误上报，不静默丢弃音频。

## 6. 性能与容量（方案估算）

单 relay worker 估算（基准：现有单进程 800 路 H.264+AAC 直通，每路约 0.125% 单核；G.711 转码部分为方案实测的估算值）：

| 项 | 单路开销 |
|---|---|
| 视频直通（基准） | 0.125% 单核 |
| G.711 转 AAC（FFI，8 kHz 每路 7.8 帧/秒 × 0.093 ms/帧） | 0.073% 单核 |
| G.711 查表反压扩 | < 0.01% 单核 |
| G.711 流合计 | 约 0.198% 单核 |

按总 CPU 的 80% 可用（留 20% 给视频帧突发、事件循环抖动）估算：

| G.711 流占比 | 每路平均开销 | 理论满载 | 留 20% 余量 |
|---|---|---|---|
| 0%（全 AAC 直通） | 0.125% | 800 | 640 |
| 10% | 0.132% | 756 | 605 |
| 25% | 0.143% | 699 | 559 |
| 50% | 0.161% | 620 | 496 |
| 100%（全 G.711） | 0.198% | 505 | 约 404 |

- 内存：每路编码器上下文约 1.1 MB（与采样率、声道数基本无关）；400 路转码约 440 MB，500 路约 550 MB。关闭后内存归还。
- 启动开销：`aacenc_open` 约 0.84 ms/路，`aacenc_close` 约 0.1 ms/路，只在流启停时发生。
- 码率建议：8 kHz 单声道配 64 kbps 会触发 FFmpeg 钳制告警，建议配 32 kbps 左右。
- 延迟：G.711 每 20 ms 一包，AAC 每帧 1024 采样，8 kHz 下约 128 ms 才编码一帧，存在固有缓冲延迟。
- 8 kHz AAC 兼容性：部分播放器对 8 kHz AAC-LC 支持有限；如需 48 kHz 输出需引入重采样（`libswresample`），当前不做。

## 7. 测试

- 性能测试：`tests/bench/aac_ffi/bench_aac_ffi.php`，FFI 编码器吞吐测试（默认 30 秒，48 kHz 单声道正弦波）。前置：WSL/Linux、ext-ffi、libavcodec-dev；先执行 `bash tests/bench/aac_ffi/build.sh` 编译 C 封装。
- 已实现的 AAC 直通路径由 `tests/e2e/groups/rtsp.php` 覆盖（假 RTSP 源 → relay 拉流 → 本地流注册与编码识别 → HTTP-FLV 拉流校验，`audioPolicy=use`）。
- 单元测试（规划）：G.711 查表输出、SDP 对 PCMU/PCMA 的识别、PCM 累积与帧长切分、编码输出可被解码器识别。
- 端到端（规划）：带 G.711 音频的 RTSP 源 → 本地流 → HTTP-FLV 拉流，ffprobe 校验 h264+aac、全量解码 0 错误。

## 8. 后续可扩展的音频编码

| 编码 | 常见来源 | 处理方式 |
|---|---|---|
| G.726 | 部分海康/大华 | C 封装增加 `g726` 解码器，解成 PCM 后走现有 AAC 编码路径 |
| MP2（MP2L2） | 海康可选 | C 封装增加 `mp2` 解码器 |
| G.722 | 会议终端、少数摄像头 | C 封装增加 `g722` 解码器 |
| PCM（L16） | 少数设备 | 直接喂编码器 |
| Opus | 门铃/WebRTC 类 | C 封装增加 `opus` 解码器（FFmpeg 6.1 内置 native opus 解码器），解出 48 kHz PCM 后走现有 AAC 编码路径；性能实测见第 9 节 |
| G.722.1（Siren7） | 海康可选 | FFmpeg 无内置解码器，不做 |

## 9. Opus 转 AAC 评估

### 9.1 需要转码的场景

| 场景 | 音频编码 | 是否需转 AAC |
|---|---|---|
| 浏览器 WebRTC / WHIP 推流 | 只能 Opus（+ G.711 回退） | 是（现有 HTTP-FLV / RTMP / MP4 链路不支持 Opus） |
| 硬件 WHIP 推流端 | 理论可协商 AAC，实践多为 Opus | 视客户端 SDP 而定 |
| RTSP 摄像头 | Opus 极少见（门铃/部分新设备） | 遇到时按错误提示，或按本方案扩展 |

WebRTC 标准（RFC 7874）要求所有终端必须支持 Opus，AAC 不是强制编码，浏览器端无法发送 AAC。服务端做 WebRTC → RTMP/HLS/FLV 网关时必须转 AAC。

### 9.2 FFI 方案实测

WSL 环境，系统 `libopus.so.0`（`opus_decode_float`）+ 现有 `libaacenc.so`（AAC 编码），输入为 ffmpeg 生成的 60 秒 Opus 文件（48 kHz 单声道、64 kbps、20 ms 包，3001 个包），探针脚本在 PHP 侧做 float → s16 转换与 PCM 累积：

| 项 | 耗时 | 占比 |
|---|---|---|
| Opus 解码（FFI 调 libopus） | 0.050 s | 11% |
| PHP 循环（float→s16 转换 + AAC 编码） | 0.419 s | 89% |
| 合计 | 0.470 s | 60 秒音频 |

- 实时倍率 **127.7 倍**（处理 60 秒音频耗时 0.47 秒）
- 每路 CPU 约 **0.78% 单核**（按实时消耗）

瓶颈不在 FFI，而在探针的 PHP 循环（每采样一次 PHP 循环 + `array_splice` 数组操作）。正式实现时把 float→s16 转换挪进 C 封装（新增 `aacenc_encode_float_mono`，直接吃 `opus_decode_float` 输出的 `float*` 缓冲区），PHP 循环开销消失，总耗时预计降到约 0.05 s 量级，实时倍率约 1200 倍、每路约 **0.08% 单核**，与 G.711 转码同一量级。

### 9.3 FFI 方案依赖

- 精简构建加 `--enable-decoder=opus`：FFmpeg 6.1 有内置 native opus 解码器，不需要外部 libopus 库；也可直接 FFI 调系统 libopus（`libopus.so.0`）
- C 封装增加 Opus 解码上下文（`avcodec_find_decoder(AV_CODEC_ID_OPUS)` 或 `opus_decoder_create`）与浮点 PCM 编码入口
- 每路一个 Opus 解码上下文 + 一个 AAC 编码上下文，生命周期与 G.711 方案一致（流启动创建、`stop()` 释放）
- Opus 固定 48 kHz 输出，AAC 编码也支持 48 kHz，无需重采样
