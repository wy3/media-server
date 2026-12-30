# RTSP / RTP 接入设计

自动拉流（relay）新增 RTSP 协议接入：拉取 IP 摄像头、NVR 的 RTSP 流，还原为音视频帧后接入现有发布链路，转播为本地直播流并复用录像、回放能力。

本文是 RTSP 接入的详细设计；远端源总体规划见 [remote-source-ingest.md](./remote-source-ingest.md)（其 4.3 节为概要，以本文为准）。

## 1. 目标与边界

| 项 | 结论 |
|---|---|
| 支持协议 | RTSP over TCP，RTP over RTSP 交织模式（interleaved） |
| 视频编码 | H.264 / H.265 |
| 音频编码 | AAC-LC 直通（RFC 3640 AAC-hbr）；G.711（PCMU/PCMA）暂不支持转码，方案见 [rtsp-audio.md](./rtsp-audio.md) |
| 不支持 | UDP 传输、加密流（RTSP over TLS）、条件接收 |
| 转码 | 当前不做转码；G.711 → AAC 为设计方案，尚未实现（见 [rtsp-audio.md](./rtsp-audio.md) 与 [plans/2026-12-22-rtsp-g711-aac-ffi.md](./plans/2026-12-22-rtsp-g711-aac-ffi.md)） |

> 音频能力的完整说明（支持编码、数据流、`audioPolicy`、容量评估与测试计划）见 [rtsp-audio.md](./rtsp-audio.md)。

选择 TCP 交织作为首版传输的原因：

- 单条 TCP 连接承载信令与全部 RTP 包，不需要独立的 RTP socket、丢包检测与乱序重排
- 复用现有 `AsyncTcpConnection`，天然支持现有全局 HTTP 代理（`proxyHttp` CONNECT 隧道）
- 摄像头与 NVR 对 TCP 交织的支持普遍，且穿越防火墙的表现稳定

UDP 传输（RTP over 独立 UDP 端口）不在首版范围：需要按序号重排、丢包隐藏与抖动缓冲，工作量显著高于收益，后续按需扩展。

## 2. 现状与复用基础

已实现的拉流框架（HTTP-FLV / WS-FLV / HLS）提供了完整的数据面与生命周期管理，RTSP 只新增「信令 + RTP 解包」两个环节：

| 现有能力 | 位置 | RTSP 的用法 |
|---|---|---|
| 拉流配置管理（保存/启停/重连/分片调度） | [RelaySourceManager.php](../src/RemoteSource/Common/RelaySourceManager.php) | 配置类型加 `rtsp`，调度与重连逻辑不变 |
| 配置持久化 | [RelaySourceStore.php](../src/RemoteSource/Common/RelaySourceStore.php) | `type` 列已存在，无需改表 |
| relay worker 实例管理 | [RemoteSourceRegistry.php](../src/RemoteSource/Common/RemoteSourceRegistry.php) | `createInstance()` 增加 `RtspSource` 分支 |
| 统一发布链路 | [RemoteRelayPublisher.php](../src/RemoteSource/Common/RemoteRelayPublisher.php) | 直接复用：喂 `MediaFrame` 即接入共享内存帧总线 |
| FLV 帧封装格式 | `MediaReader\VideoFrame` / `AudioFrame` | RTP 载荷转成 FLV tag 体后构造，与 HLS 路径一致 |
| Annex-B → AVCC 转换 | [MpegTsDemuxer.php](../src/RemoteSource/Hls/MpegTsDemuxer.php) 的 `splitAnnexB` / `emitAvcSequence` | 提取为公共类后复用 |
| ADTS → AAC 帧转换 | `MpegTsDemuxer::handleAudio` | 同上提取复用 |
| 异步 TCP 客户端（含代理隧道） | [AsyncHttpClient.php](../src/RemoteSource/Common/AsyncHttpClient.php) 的连接方式 | `AsyncTcpConnection` + `proxyHttp` 直接可用 |
| 管理后台页面与接口 | `web/src/views/RelaySourcesView.vue`、`admin.relay.*` 协议 | 表单加协议选项即可 |

帧数据路径完全不变：RTP 解出的帧 → `RemoteRelayPublisher::feedFrame()` → `MediaServer::addPublish()` → 共享内存帧总线 → 播放池 / 录像池。

## 3. 模块划分

新增两个类，放在 `src/RemoteSource/Rtsp/`：

```mermaid
flowchart LR
    S["RTSP 摄像头<br/>rtsp://..."] --> C["RtspSource<br/>生命周期 + 状态上报"]
    C --> CL["RtspClient<br/>TCP 信令 + 交织 RTP 收发"]
    CL --> SDP["SDP 解析<br/>轨道 / 编码 / 时钟"]
    CL --> DP["RtpDepacketizer<br/>RTP → NALU / AAC 帧"]
    DP --> CV["CodecConverter<br/>Annex-B→AVCC<br/>ADTS→AAC"]
    CV --> P["RemoteRelayPublisher<br/>（复用）"]
    P --> B["共享内存帧总线<br/>（复用）"]
```

| 类 | 职责 |
|---|---|
| `RtspSource` | 与 `HttpFlvSource` 同级：持有 `RtspClient` 与 `RemoteRelayPublisher`，实现 `start()/stop()/publisher()`，把连接事件映射为 `status` / `error` 事件 |
| `RtspClient` | RTSP 信令状态机：`OPTIONS → DESCRIBE → SETUP → PLAY`，SDP 解析，Digest 认证，交织二进制帧收发，超时与断连 |
| `RtpDepacketizer` | RTP 包解析与帧还原：负载类型识别，FU-A 分片重组，STAP-A 聚合拆分，按访问单元聚合，视频时间戳展开与重排，AAC-hbr 载荷拆分 |
| `CodecConverter` | 从 `MpegTsDemuxer` 提取出的公共转换：Annex-B 起始码切分为 NALU、组装 avcC 序列头、ADTS 头剥离与 AAC 序列头构造 |

`MpegTsDemuxer` 中被提取的逻辑（`splitAnnexB`、`emitAvcSequence`、`handleAudio` 的 ADTS 解析）改为调用 `CodecConverter`，行为保持不变，HLS 路径回归验证后 RTSP 复用同一份实现。

## 4. RTSP 信令流程

```mermaid
sequenceDiagram
    participant S as 摄像头
    participant C as RtspClient
    participant P as RemoteRelayPublisher
    C->>S: OPTIONS * rtsp://...
    S-->>C:  Publications: OPTIONS, DESCRIBE, SETUP, PLAY
    C->>S: DESCRIBE rtsp://... Accept: application/sdp
    S-->>C: 200 + SDP（轨道、编码、端口）
    C->>S: SETUP track1（interleaved TCP，通道 0）
    S-->>C: 200 Session: id timeout
    C->>S: SETUP track2（interleaved TCP，通道 1）
    S-->>C: 200 Session
    C->>S: PLAY Session: id
    S-->>C: 200（随后为交织 RTP 流）
    S-->>C: $ magic + channel + length + RTP 包（持续）
    C->>P: feedFrame（每帧）
```

要点：

- **认证**：`OPTIONS` 或 `DESCRIBE` 返回 `401` 且带 `WWW-Authenticate` 时，按质询计算 Digest 摘要并重发被拒绝的请求。支持 RFC 2069（无 `qop`）与 RFC 2617（`qop=auth`、`MD5` / `MD5-sess`、`opaque`、`nc`、`cnonce`）；Basic 认证同样支持。凭据在 URL 中（`rtsp://user:pass@host/...`），读取时按百分号解码，接口返回与日志按现有 `maskUrl` 脱敏。
- **交织帧格式**：TCP 流上 `$`（0x24）+ 1 字节通道号 + 2 字节长度（大端）+ 载荷。SETUP 时按轨道顺序为每路协商一对通道（第 n 路用 `2n` 收 RTP、`2n+1` 收 RTCP）；部分源站把第二路 RTP 放在通道 1，因此实现不按通道号奇偶预先过滤，所有通道的载荷统一交 RTP 解析：RTCP 包负载类型（PT 200+）不在 SDP 映射内，自然被忽略。解析器必须区分「信令文本行」与「二进制交织块」：以 `$` 开头且后接合法长度即按二进制处理，否则按 RTSP 文本行处理。
- **会话保活**：`PLAY` 后按摄像头 `timeout`（SDP 或 `Session` 头，缺省 60s）的一半周期发送 `GET_PARAMETER`，避免被服务端判定超时踢除。
- **超时**：连接建立 5s 无响应、读静默 15s 无任何数据（信令或 RTP）判定断线，触发上层重连。

## 5. RTP 解包

RTP 包按负载类型（PT）分流。PT 是动态协商值：同编号在不同流可代表不同编码（例如 MediaMTX 的 H.264 与 H.265 流都用 PT 96），因此解包器按 SDP 的 `a=rtpmap` 建立「PT → 编码」映射；未映射的 PT（含 RTCP 包）忽略。音频 AAC 的 AU 头字段宽度来自 SDP fmtp 的 `sizelength` / `indexlength` / `indexdeltalength`（缺省 13/3/3）。

| 编码（由 SDP rtpmap 映射） | 负载形态 | 处理 |
|---|---|---|
| H.264 | 单个 NALU / FU-A / STAP-A | 按 NALU 头第 1 字节低 5 位区分 |
| H.265 | 单个 NALU / FU-A / STAP-A | 按 NALU 头前两字节高 6 位区分 |
| AAC | RFC 3640 AU 序列 | 见音频处理 |

常见 PT 取值（96 H.264 / 98 H.265 / 97 AAC）仅作为未提供 SDP 映射时的默认值，不作为分流依据。

H.264 RTP 负载三种形态（RFC 6184）：

- **单个 NALU**（NALU 头后直接是载荷）：整包即一个 NALU
- **FU-A 分片**（NALU 头 0x1C）：`FU Indicator`（含 NALU 类型）+ `FU Header`（S/E 位标记首尾分片），按序号重组为完整 NALU；丢包导致分片不完整时丢弃该帧并等待下一个 IDR
- **STAP-A 聚合**（0x18）：多个 NALU 长度前缀拼接，拆成多个 NALU

H.265 RTP 负载三种形态（RFC 7798）：

- **单个 NALU**（NALU 头后直接是载荷）：整包即一个 NALU
- **FU-A 分片**（NALU 头 0x4C）：`FU Indicator`（含 NALU 类型高 6 位）+ `FU Header`（S/E 位标记首尾分片），按序号重组为完整 NALU；丢包导致分片不完整时丢弃该帧并等待下一个 IDR
- **STAP-A 聚合**（0x48）：多个 NALU 长度前缀拼接，拆成多个 NALU

HEVC NALU 头为 2 字节：forbidden_zero_bit(1) + nal_unit_type(6) + nuh_layer_id(6) + nuh_temporal_id_plus1(3)。类型取 `(b0 >> 1) & 0x3F`，与 H.264 的单字节低 5 位完全不同。FU-A 重组时，`nuh_layer_id` 的高位只取 FU Indicator 首字节的 bit0（`b0 & 0x01`）：首字节 bit1 属于 nal_unit_type，误并入会把重组后的类型改掉（例如 IDR_W_RADL 20 变成 CRA_NUT 21）。

视频按**访问单元（AU）**产帧：同一 RTP 时间戳的多个 NALU 属于同一帧，必须等该 AU 的最后一个包（marker=1 或时间戳变化）再封装为单个 FLV 视频帧；逐包产帧会把一帧拆成多帧并产生重复时间戳。重组出的 NALU 序列交给 `CodecConverter`：

1. H.264：遇到 SPS（类型 7）/ PPS（类型 8）时缓存；两者齐备且本会话未发过序列头时，构造 avcC 并作为 `AVC_PACKET_TYPE_SEQUENCE_HEADER` 视频帧下发（与 `MpegTsDemuxer::emitAvcSequence` 一致）
2. H.265：遇到 VPS（类型 32）/ SPS（类型 33）/ PPS（类型 34）时缓存；三者齐备且本会话未发过序列头时，构造 hvcC 并作为 Enhanced RTMP 的 `HEVC_PACKET_TYPE_SEQUENCE_START` 视频帧下发
3. 参数集与 VCL NALU 在同一 AU 时，先登记参数集并下发序列头，再输出该 AU 的 VCL 帧；纯参数集 AU（无 VCL）只登记、不产帧
4. 其余 NALU 按 AVCC / HEVC 长度前缀拼接为帧；H.264 中类型 5（IDR）、H.265 中类型 19/20/21（IDR/CRA）标记关键帧

RTP 头 timestamp 是 90kHz 的显示时间戳（PTS）且为 32 位计数，先按 32 位回绕展开，再锚定到首帧从 0 起算：

- 若 PTS 单调（无 B 帧）：DTS = PTS，CTS = 0
- 若发现 PTS 回跳（带 B 帧，解码顺序到达但显示顺序回跳）：先攒一个观察窗口估算帧间隔与解码延迟，之后按「输出序号 × 帧间隔」生成严格递增的 DTS，并把 PTS - DTS 作为正数 CTS 写入 FLV；不足一个窗口时由定时 tick 推进，流结束时强制输出剩余帧

音频（RFC 3640，AAC-hbr，sdp fmtp `mode=AAC-hbr`）：一个 RTP 包可携带多个访问单元（AU）。载荷前 2 字节是 AU 头总位数（单位 bit），随后是按位域打包的 AU 头：首 AU 为 `AU-size(sizelength 位) + AU-Index(indexlength 位)`，后续 AU 为 `AU-size + AU-Index-Delta(indexdeltalength 位)`；AU 数据区按各 AU 头声明的 size 依次切分，每段为一个 raw AAC 帧。时间戳以包 RTP timestamp 为基准（32 位回绕展开后锚定到首帧），包内第 k 个 AU 的显示时间递增 1024 个采样。首个 AU 构造 AAC 序列头（`AudioSpecificConfig`），与 `MpegTsDemuxer::handleAudio` 相同处理。

G.711（PCMU=0 / PCMA=8）：现有录像与浏览器播放链路只支持 AAC。当前版本只识别 AAC-hbr 音频轨道，G.711 尚未实现转码；设计方案为在 relay worker 内把 G.711 查表反压扩为 16-bit PCM，经 FFI 调用 libavcodec 的 native AAC 编码器输出 raw AAC 帧接入现有 FLV 发布链路（详见 [rtsp-audio.md](./rtsp-audio.md) 与 [plans/2026-12-22-rtsp-g711-aac-ffi.md](./plans/2026-12-22-rtsp-g711-aac-ffi.md)）。`audioPolicy=ignore` 时只取视频轨道。

## 6. 与拉流框架的集成点

### 6.1 control 侧配置

`RelaySourceManager::save()` 的类型白名单加 `rtsp`；URL 校验加 `rtsp` scheme。配置字段沿用现有表结构：

| 字段 | RTSP 取值 |
|---|---|
| `type` | `rtsp` |
| `url` | `rtsp://[user:pass@]host[:port]/path`，缺省端口 554 |
| `audioPolicy` | `use` / `ignore`，语义不变 |
| `useProxy` | 沿用全局代理（`AsyncTcpConnection::proxyHttp` CONNECT 隧道） |

传输模式（interleaved TCP）固定，不作为配置项，避免后台出现无效选项。

### 6.2 relay worker 侧

`RemoteSourceRegistry::createInstance()` 增加分支：

```php
if ($type === 'rtsp') {
    return new RtspSource($task);
}
```

`RtspSource` 与 `HttpFlvSource` 同构：`start()` 里先 `publisher->register()`（向 control 申请 shm 布局并 `addPublish`），连接建立后收到首个媒体帧前数据按 `isRegistered()` 门控暂存（与 HLS 的暂存策略一致），注册完成后逐帧 `feedFrame`。

### 6.3 管理后台

- `web/src/types.ts`：`RelaySource.type` 联合类型加 `'rtsp'`
- `RelaySourceFormDialog.vue`：协议下拉加 `RTSP` 选项
- `web/src/i18n/messages.ts`：中英文加 `relay` 相关文案
- 列表页、状态徽标、启停按钮全部复用，无需改动

## 7. 实施阶段

| 阶段 | 内容 | 验证方式 |
|---|---|---|
| 1 | `CodecConverter` 提取（从 `MpegTsDemuxer` 抽出 Annex-B/ADTS 转换，HLS 回归） | `php tests/smoke.php` 全绿；HLS E2E 复跑 |
| 2 | `RtpDepacketizer`（FU-A / STAP-A / 单 NALU / AAC） | 合成 RTP 包单元测试加入 `tests/smoke.php` |
| 3 | `RtspClient`（信令状态机 + SDP + Digest + 交织解析） | 合成 RTSP 会话单元测试 |
| 4 | `RtspSource` + control/worker/前端接线 | 端到端：假 RTSP 源 → 本地流 → 拉流校验 |
| 5 | 保活与断线重连回归 | 断连后自动恢复，状态机正确 |

阶段 1–3 为纯逻辑，可完全单元测试；阶段 4 起需要进程级端到端验证。

## 8. 验证方式

单元测试（`tests/smoke.php`，纯逻辑不依赖网络）：

- FU-A 分片重组：正常重组、丢中间分片丢弃、首分片缺失丢弃
- STAP-A 拆分：多 NALU 正确拆分
- 序列头构造：SPS+PPS → avcC，字段与 `MpegTsDemuxer` 输出一致
- ADTS 剥离：AAC 帧长度与 AudioSpecificConfig 构造
- 交织帧解析：`$` 头 + 通道 + 长度，信令文本与二进制混合粘包
- Digest 认证摘要计算（固定向量）

端到端（`tests/e2e/groups/`，新增 `rtsp.php` 组，WSL/Linux）：

- 新增 `tests/e2e/lib/rtsp_origin.php`：最小 RTSP 服务端，响应 OPTIONS/DESCRIBE/SETUP/PLAY，按实时节奏发送交织 RTP（H.264 FU-A + AAC），样本由 ffmpeg 生成（与 `flv_origin.php` 同模式）
- 用例：保存 `rtsp` 配置 → 启动 → 本地流注册 → 状态 RUNNING 且识别 H264/AAC → 从 play 端口拉 HTTP-FLV，ffprobe 校验 h264+aac、全量解码 0 错误 → 停止后流注销
- 断连用例：源端主动断开会话，验证 relay 按重连策略恢复

## 9. 风险与边界

| 风险 | 处理方式 |
|---|---|
| 摄像头仅支持 UDP 传输 | 明确报错提示，不静默降级；UDP 传输后续按需扩展 |
| 音频为 G.711 且策略为 use | 当前未实现转码，仅识别 AAC-hbr 音频轨道；转码设计方案（relay worker 内 PHP 查表反压扩 + FFI libavcodec native AAC 编码）见 [rtsp-audio.md](./rtsp-audio.md) |
| RTP 时间戳跳变 / 源端时间戳不连续 | 32 位回绕按有符号差展开；首帧锚定到 0；带 B 帧的 PTS 回跳按观察窗口推导严格递增的 DTS 与非负 CTS，不直接透传 RTP 时间戳 |
| 交织解析与信令文本混流 | 以 `$` 前缀 + 长度合法性判定二进制；解析失败即断线重连 |
| 序列头只发一次 | 与 HLS 一致：会话内只发一次，重复 SPS/PPS/VPS 不重复下发 |
| 代理环境 | TCP 交织走 `proxyHttp` CONNECT；代理不支持时按连接失败重连处理 |
| 凭据泄露 | 沿用 `maskUrl` / `maskHeaders`，接口与日志脱敏 |

不在本设计范围：UDP 传输、RTSP over TLS、RTCP 接收报告的处理（交织帧统一交 RTP 解析，RTCP 包因 PT 未映射被忽略）、多机调度与源切换。
