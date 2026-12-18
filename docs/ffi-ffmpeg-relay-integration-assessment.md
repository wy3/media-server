# FFI + FFmpeg 拉流接入方案评估

## 1. 背景

relay 进程的拉流接入目前由 PHP 原生实现：HTTP-FLV、HLS、RTSP、WS-FLV 各自的客户端与协议解析（`src/RemoteSource/` 下共约数千行，含 RTP 解包、MPEG-TS 解复用、Annex-B 转 AVCC 等）。协议解析的维护成本较高，因此提出两个用 FFmpeg 替代的候选方案：

- **方案 A**：FFmpeg 负责拉流，把 socket fd 挂到 Workerman 的事件循环（event 扩展）上，由事件循环驱动读写。
- **方案 B**：PHP 负责拉数据，把字节推给 FFI，由 FFmpeg 解复用、解码或转码。

本文记录对两个方案的评估结论，避免重复讨论。

## 2. 现状盘点

| 事实 | 说明 |
|---|---|
| FFI 已在用 | [CoverDecoder.php](../src/Utils/CoverDecoder.php) 通过 FFI 调 libavcodec/libavutil，解码关键帧并编码为 JPEG，用于封面截图 |
| 现有精简库 | `vendor/ffmpeg/lib` 只有 `libavcodec.so.60`、`libavutil.so.58`、`libswscale.so.7`，**没有 libavformat** |
| 平台限制 | FFI + `.so` 仅 Linux；Windows 开发环境无 FFI，`isAvailable()` 返回 false |
| 事件循环 | Workerman 5.2 全局单例 `Worker::getEventLoop()`；ext-event 时为 `Workerman\Events\Event`（包装 libevent 的 EventBase）；`onReadable/onWritable` 接受 PHP stream resource |
| 现有网络层 | `AsyncTcpConnection` 复用该循环，提供非阻塞连接、TLS 握手、HTTP 代理 CONNECT、重定向、超时与重连 |
| 主链路性质 | relay 输出的是编码帧（FLV tag / MediaFrame），播放端零转码；解码只用于旁路功能（封面、流健康检测） |

## 3. 方案 A 评估：FFmpeg 拉流 + fd 挂事件循环

结论：**在 Workerman 架构下不可行，不采用。** 障碍按严重程度排列：

1. **事件循环归属冲突。** Workerman 的 EventBase 是 PHP 对象，FFI 侧拿不到同一个 EventBase；FFI 自建 EventBase 等于进程内出现两个事件循环，无法合并。FFI 侧直接调 libevent 只能自建一套循环，与 Workerman 的定时器、连接管理各跑各的。
2. **fd 与 resource 的桥接。** FFI 的 `socket()` 返回 int fd；Workerman 的 `onReadable` 需要 stream resource。PHP 没有把任意 fd 转成 resource 的公开 API（`socket_import_stream` 只能把已有的 socket stream 转成 Socket 对象，方向相反）。
3. **FFmpeg 的阻塞模型与事件循环冲突。** `avformat_open_input` / `av_read_frame` 是阻塞式 API。avio 的 read 回调在非阻塞 socket 上收到 EAGAIN 时无法表达"稍后再来"：返回 0 会被当成 EOF，返回负数是错误，只能阻塞等待——阻塞的是整个 Workerman 循环，所有 worker 一起卡住。
4. **能力丢失。** TLS 握手、代理 CONNECT、重定向跟随、连接超时与重连都由 `AsyncTcpConnection` 提供；FFmpeg 直连 socket 需要重新实现这些，且错误信息回到 PHP 的路径更长。
5. **依赖缺口。** 解复用需要 libavformat，当前精简库不含，要新增构建与分发。

## 4. 方案 B 评估：PHP 拉数据推给 FFI

方案 B 内部再分两种用法，结论不同。

### 4.1 B1：FFmpeg 做解复用 + 解码（替代手写协议解析）

做法：PHP 用现有客户端拉原始字节，经 `avio_alloc_context` 喂给 avformat，由 FFmpeg 解复用并解码，PHP 取 AVFrame。

| 维度 | 评估 |
|---|---|
| 与现有实现的关系 | HTTP-FLV / HLS / RTSP 解析已完成且工作正常；FFmpeg 解复用只是把同一套逻辑换实现，维护成本没有消失，只是转移 |
| 数据泵模型 | PHP 侧拉数据是事件驱动的，FFmpeg 侧是拉式的（`av_read_frame`）。需要设计"收到 readable → 喂 avio → 驱动 avformat → 数据不足 → 等下一次 readable"的泵模型，avio 回调同样有"数据不足"的表达问题，复杂度不低 |
| 平台与 ABI | 仅 Linux；libavformat 必须与现有 libavcodec.so.60 / libavutil.so.58 同源同版本构建，否则 ABI 不匹配 |
| 结论 | **不推荐作为主路径。** 收益（省掉协议解析）小于代价（新依赖 + 泵模型 + 平台限制 + 与现有可用实现重复） |

### 4.2 B2：FFmpeg 只做解码（扩展 CoverDecoder）

做法：PHP 现有解析链路产出编码帧，FFI 解码为 AVFrame，用于封面截图与流健康检测。

- 该路径已被 CoverDecoder 验证（关键帧 → JPEG），扩展到任意视频帧与音频帧是增量工作。
- 依赖、平台、ABI 约束与现状一致，不引入新库。
- 结论：**可行，推荐用于旁路功能。** 主链路保持零转码，沿用 [codec-capability-assessment.md](./codec-capability-assessment.md) 第 1、6 节的结论。

### 4.3 转码（解码 + 重新编码）

若"转出来"指转码：主链路转码与既有决策（主链路零转码）冲突，只在确有需求且接受成本时按 codec-capability-assessment.md 第 6 节的分层实施评估，不进入本次拉流接入范围。

## 5. 对比结论

| 维度 | 方案 A | 方案 B1 | 方案 B2 |
|---|---|---|---|
| 可行性 | 受事件循环归属与阻塞模型阻碍 | 可行但复杂 | 可行，已有验证 |
| 平台 | Linux | Linux | Linux |
| 新增依赖 | libavformat | libavformat | 无（现有库） |
| 与现有架构冲突 | 高 | 中 | 低 |
| 收益 | 省掉协议解析 | 省掉协议解析 | 扩展旁路解码 |
| 结论 | 不采用 | 不采用 | 采用（仅旁路） |

## 6. 建议

1. relay 拉流继续使用 PHP 原生实现：协议解析已完成且工作正常，FFmpeg 替代的收益不足以抵消平台、依赖与事件循环的代价。
2. FFmpeg FFI 用于旁路解码（封面、流健康检测），按 CoverDecoder 现有模式扩展，不进入主播出路径。
3. 若未来确需引入 libavformat（例如需要支持 PHP 侧暂不实现的协议），前置条件是：与 libavcodec / libavutil 同版本构建、先设计好 avio 喂数据的泵模型、并接受仅 Linux 部署。
