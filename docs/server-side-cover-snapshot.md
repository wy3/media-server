# 封面截图方案

## 1. 目标与结论

从直播流的当前关键帧生成封面图，用于直播列表、信源切换页缩略图、录像时间轴。

结论：**只解码 I 帧（关键帧）**，不需要连续解码、不需要处理参考帧序列、不需要音轨。两条路径按触发场景分工：

| 路径 | 解码位置 | 触发场景 | 依赖 |
|---|---|---|---|
| **浏览器 VideoDecoder** | PC 浏览器 | 浏览器可见的封面（信源切换页缩略图） | 无（WebCodecs 原生） |
| **PHP FFI 调 libav** | 服务端进程 | 无人值守自动封面（直播列表、录像时间轴） | FFmpeg 动态库 + Linux |

浏览器路径零服务端成本；FFI 路径适合没有浏览器参与的场景。两条路径共用共享内存帧总线的取帧接口。

前置事实：当前 PHP 环境没有 GD、Imagick 扩展，也没有原生视频解码能力。[codec-capability-assessment.md](./codec-capability-assessment.md) 记录了 FFI 与浏览器方案的评估过程。

## 2. 术语

| 名称 | 含义 |
|---|---|
| I 帧 | 可独立解码出完整画面的视频帧，不依赖前后帧 |
| 序列头 | H.264 的 `avcC`（含 SPS/PPS）或 H.265 的 `hvcC`（含 VPS/SPS/PPS），解码器初始化必需 |
| NALU | 视频帧的编码数据单元 |
| AVCC | 带长度前缀的 NALU 组织方式，本项目共享内存中使用的格式 |
| WebCodecs | 浏览器原生编解码 API，`VideoDecoder` 可解码单个关键帧 |
| FFI | PHP 调用 C 动态库函数的能力 |

## 3. 数据来源

共享内存帧总线已经提供生成封面所需的全部原料，无需修改写入侧。

```mermaid
flowchart LR
    A["流注册表<br/>发现 stream path"] --> B["arena 段头<br/>校验 magic / path"]
    B --> C["序列头专用槽<br/>readAvcSequence / readHevcSequence"]
    B --> D["lastKeySeq 帧<br/>read(seq) 取关键帧 NALU"]
    C --> E["解码"]
    D --> E
    E --> F["像素数据"]
    F --> G["编码 JPEG / canvas 截图"]
```

### 3.1 从共享内存取关键帧

相关能力已存在于 [SharedMemoryFrameBus.php](../src/Utils/SharedMemoryFrameBus.php)：

| 方法 | 用途 |
|---|---|
| `readAvcSequence()` / `readHevcSequence()` | 读取序列头，专用槽常驻不被覆盖 |
| `lastKeySeq()` | 当前 GOP 的关键帧序号 |
| `read($seq)` | 读取指定帧，返回 `payload`、`isKey`、`frameType`、`crc` 等 |

`read()` 内部已完成长度校验、边界校验和 CRC 校验，读出的 payload 可直接交给解码器。

### 3.2 I 帧选择

取 `lastKeySeq` 指向的帧。该帧标记为关键帧，且属于当前完整 GOP。若解码失败，可等待下一个关键帧重试——共享内存只保留当前一个 GOP，下个 I 帧到来时会覆盖当前内容。

## 4. 路径 A：浏览器 VideoDecoder

### 4.1 两种使用场景

**场景一：播放端直接截图（最简单）**

PC 浏览器播放 WS-FLV 流时，mpegts.js 内部已调用浏览器解码器，画面已解好。直接 `canvas.drawImage(videoElement)` 截图，零额外解码。

```js
const canvas = document.createElement('canvas')
canvas.width = video.videoWidth
canvas.height = video.videoHeight
canvas.getContext('2d').drawImage(video, 0, 0)
const jpeg = canvas.toDataURL('image/jpeg', 0.7)
```

适合：信源切换页缩略图、直播列表封面——人工点一次"设为封面"。

**场景二：VideoDecoder 解码指定关键帧**

需要"服务端指定某一帧"时（如录像时间点、AI 分析结果），把关键帧 + 序列头发给浏览器，用 WebCodecs `VideoDecoder` 解码。

```js
const decoder = new VideoDecoder({
  output: (frame) => {
    ctx.drawImage(frame, 0, 0)
    frame.close()
  },
  error: (e) => console.error(e)
})

decoder.configure({
  codec: 'avc1.42001e',      // 从 avcC 解析 profile/level
  description: avcC,          // 序列头，WebCodecs 要求的正是这个格式
  hardwareAcceleration: 'prefer-hardware'
})

const chunk = new EncodedVideoChunk({
  type: 'key',                // 关键帧标记
  timestamp: 0,
  data: naluData              // AVCC 格式，shm 里已是此格式
})
decoder.decode(chunk)
```

### 4.2 数据格式对接

| WebCodecs 要求 | 来源 | 说明 |
|---|---|---|
| `description` | shm `readAvcSequence()` 的 `avcC` | 格式完全匹配，无需转换 |
| `data` | 关键帧 NALU payload | shm 里已是 AVCC 格式，与 WebCodecs 期望一致 |
| `type: 'key'` | 关键帧自带标记 | 不需要解 P/B 帧 |
| `codec` 字符串 | 从 avcC 解析 profile/level | `avc1.{profile hex}{constraints hex}{level hex}` |

H.265 类似，codec 为 `hvc1.1.6.L93.B0` 格式，从 hvcC 解析。

### 4.3 codec 字符串构造

从 avcC 第一个字节取 profile_idc，第三个字节取 level_idc：

```
avc1.{profile_idc hex 2 位}{constraint_flags hex 2 位}{level_idc hex 2 位}
```

例如 profile=66 (0x42)、level=30 (0x1e) → `avc1.42001e`。codec 字符串必须与 SPS 一致，否则 `decoder.configure()` 失败。

### 4.4 适用场景

| 场景 | 用哪个 |
|---|---|
| 信源切换页缩略图 | 场景一（播放端截图） |
| 直播列表封面 | 场景一 |
| 录像时间轴缩略图 | 场景二（VideoDecoder 指定帧） |
| AI 分析结果可视化 | 场景二 |

## 5. 路径 B：PHP FFI 调 libav（服务端无人值守）

### 5.1 调用链

```mermaid
flowchart LR
    A["avcC / hvcC<br/>设为 extradata"] --> C["AVCodecContext"]
    B["关键帧 NALU<br/>构造 AVPacket"] --> D["avcodec_send_packet"]
    C --> D
    D --> E["avcodec_receive_frame<br/>得到 AVFrame"]
    E --> F["MJPEG 编码<br/>解码帧直喂（格式一致）"]
    F --> G["输出 JPEG"]
```

| 步骤 | 操作 | 说明 |
|---|---|---|
| 1 | `avcodec_find_decoder` | 按 `AV_CODEC_ID_H264`(27) / `AV_CODEC_ID_HEVC`(173) 选择解码器 |
| 2 | `avcodec_alloc_context3` | 创建解码上下文 |
| 3 | 设置 `extradata` | 值为序列头 `avcC` / `hvcC` |
| 4 | `avcodec_open2` | 打开解码器 |
| 5 | 构造 `AVPacket` | payload 为关键帧 NALU，保持 AVCC 格式 |
| 6 | `avcodec_send_packet` → `avcodec_receive_frame` | 得到解码后的 `AVFrame` |
| 7 | MJPEG 编码 | 解码帧直喂编码器（格式一致，无需像素转换） |

**不需要 libswscale：** MJPEG 编码器支持 `yuv444p`，解码帧什么格式就喂什么格式，`sws_scale` 整个去掉。依赖从 3 个库减到 2 个（libavutil + libavcodec）。

### 5.2 零拷贝取帧

`AVPacket.data` 可直接指向共享内存段内帧数据，跳过 `shmop_read` + `FFI::memcpy` 两次拷贝：

```
旧路径（2 次拷贝）：
  shm ──shmop_read──→ PHP string ──FFI::memcpy──→ FFI buffer → 解码

新路径（0 次拷贝）：
  shm ──shmat──→ 指针
  帧索引（40B）仍用 shmop 读（小数据，拷贝可忽略）
  AVPacket.data = 段基址 + gopBase + dataOff  ← 直接指向段内
```

FFI 调 libc 的 `shmget` + `shmat` 拿段地址，段布局常量与 `SharedMemoryFrameBus` 一致。验证脚本：[tests/ffi_zerocopy.php](../tests/ffi_zerocopy.php)。

### 5.3 性能实测（WSL Ubuntu 24.04 + PHP 8.3.6 + FFmpeg 6.1.1）

**1080p H.264 单帧解码：**

| 环节 | 耗时 |
|---|---|
| `avcodec_open2` | 0.21ms |
| `avcodec_send_packet` + `receive_frame` | 3.92ms |
| **合计** | **4.13ms** |

**8000 路测算（1080p，60 秒周期）：**

| 方案 | 单路耗时 | 8000 路/轮 | 60s 周期余量 |
|---|---|---|---|
| 无缓存（每路开关上下文） | ~9ms（含编码） | 72s | 略超，需 2 worker |
| LRU 复用上下文 | ~8.8ms | 70s | 略超，需 2 worker |

**结论：单进程单核 33s/轮（纯解码），加编码后 72s 略超 60s 周期，2 worker 分片即可。LRU 不需要——`open2` 仅 0.21ms，缓存收益不抵复杂度。**

### 5.4 多线程与硬件加速

| 方案 | 结果 | 原因 |
|---|---|---|
| slice 多线程解码 | **更慢**（8-slice 比 1-slice 慢 77%） | slice 线程需 `execute` 回调分发工作，FFI 传不了 PHP 回调给 C |
| VAAPI 硬件加速 | WSL 虚拟化 GPU segfault | WSL GPU paravirtualization 不支持 VAAPI 解码路径 |

**FFI 下多线程和硬件加速都不可行。** 单线程 3.92ms 已够快，封面场景 60s 周期余量充足。生产裸机 GPU 可重新评估 VAAPI，但 FFI + VAAPI 的复杂度（hwaccel_context、AVBufferRef、hw→sw 映射）会让代码量翻倍。

### 5.5 HEVC (H.265) 支持

HEVC 解码器 ID = 173，序列头用 `hvcC`（含 VPS/SPS/PPS）。hvcC 构造比 avcC 复杂（numOfArrays + 每数组 numNalus），但解码性能与 H264 相当（CLI 多线程 0.02ms，FFI 单线程预估 5-8ms）。8000 路 HEVC 40-64s/轮，不影响架构决策。

### 5.6 风险

| 风险 | 处理 |
|---|---|
| 平台限制 | 仅 Linux；Windows 开发环境使用 WSL 或容器 |
| 动态库版本 | 锁定 FFmpeg 版本，避免 ABI 不匹配 |
| 生态早期 | PHP FFI 绑定库 star 数极低，缺少生产案例 |
| 内存管理 | FFI 手动管理 `AVPacket` / `AVFrame`，使用后释放 |
| FFI 所有权 | `owned=false` 的 FFI 对象与 C 侧引用计数冲突，退出时 `double free`——测试脚本用 `exit(0)` 规避，正式封装需处理生命周期 |

## 6. 模块设计

| 模块 | 职责 |
|---|---|
| 封面存储 | 写入 `public/covers/` 目录，按流路径命名 |
| 封面索引 | 记录封面文件路径、生成时间、来源流 |
| 触发策略 | 首次开播 / 定时刷新 / 手动触发 |

### 6.1 触发策略

| 策略 | 说明 |
|---|---|
| 定时刷新 | cover 进程自带定时器（默认 60 秒），扫描共享内存流目录，自主发现所有活跃流并抓帧 |
| 手动触发 | 后台"刷新封面"操作，经 control 下发立即抓一张 |

定时刷新不经过 control：cover 直接读共享内存流目录拿段布局，control 挂起或重启不影响封面更新。

### 6.2 输出命名

封面文件名由流路径经 [RecorderManager::sanitizePath](../src/Recorder/RecorderManager.php) 的白名单规则生成，与录像目录命名保持一致，避免路径穿越。

### 6.3 进程架构

封面截图跑在独立 PHP CLI 进程，不进主服务：

| 维度 | 独立进程 | 主进程内做 |
|---|---|---|
| 崩溃隔离 | FFI 内存问题只炸自己，不影响推流主服务 | 炸了就是直播事故 |
| 依赖隔离 | 主服务 PHP 完全不加载 FFI/libav | 主进程多一套 C 库依赖 |
| 批量效率 | FFI 加载、结构体定义、解码器初始化只做一次 | 每流重复初始化 |
| 资源控制 | 可绑核、限制内存、按需启停 | 和推流抢 CPU |

8000 路场景：2 worker 进程分片（每核 4000 路），60s 周期余量充足。

## 7. 风险与边界

| 风险 | 处理 |
|---|---|
| 关键帧非 IDR | 普通 I 帧可能引用前文，解码失败时等待下一关键帧重试 |
| H.265 序列头不完整 | 缺少 VPS 时无法解码，明确记录失败原因 |
| 共享内存只读 | 封面进程只调用读取方法，不执行初始化或写入 |
| 短寿命数据 | 共享内存只保留当前 GOP，读取与解码需在被覆盖前完成 |
| codec 字符串不匹配 | 从 avcC/hvcC 精确解析 profile/level，避免 configure 失败 |
| 零拷贝段覆盖 | shmat 直连期间段不能被生产者覆盖，封面场景抓完即走风险窗口极小 |

不做的事：连续解码视频流、解码 P/B 帧、处理音频、参与主播出路径。

## 8. 实施阶段

### 路径 A（浏览器）

| 阶段 | 内容 | 验证方式 |
|---|---|---|
| 1 | 浏览器 VideoDecoder 最小验证：单帧输出正确画面 | 本地 HTML 页面解码一段录像关键帧 |
| 2 | 播放端截图：信源切换页缩略图 | 后台打开预览，点"设为封面"，列表显示 |
| 3 | VideoDecoder 指定帧：录像时间轴缩略图 | 点击时间轴关键点，浏览器解出对应帧 |
| 4 | 后台展示与手动刷新 | 直播列表显示封面，手动刷新生效 |
| 5 | 定时刷新策略 | 画面更新后封面按周期刷新 |

### 路径 B（服务端 FFI）

| 阶段 | 内容 | 验证方式 |
|---|---|---|
| 1 | FFI 解码最小验证 | 单帧输出正确 JPEG（已验证：[tests/ffi_keyframe_snapshot.php](../tests/ffi_keyframe_snapshot.php)） |
| 2 | 零拷贝取帧验证 | shmat 直连 shm 段，AVPacket.data 指向段内（已验证：[tests/ffi_zerocopy.php](../tests/ffi_zerocopy.php)） |
| 3 | 封面进程：流发现与共享内存取帧 | 能稳定读到序列头与关键帧（已验证：[tests/cover_e2e.php](../tests/cover_e2e.php)） |
| 4 | 解码封装与封面存储 | 直播流自动生成封面图片（已验证：cover worker 写 `public/covers/`，control 落盘封面索引） |
| 5 | 后台展示与手动刷新 | 直播列表显示封面，手动刷新生效（已实现：`LiveTable.vue` 封面列 + 刷新按钮） |
| 6 | 定时刷新策略 | 画面更新后封面按周期刷新（已实现：control 定时器 `MP_COVER_REFRESH_INTERVAL`，默认 60s） |

## 10. 实现说明

### 10.1 模块与进程

| 模块 | 位置 | 职责 |
|---|---|---|
| ShmStreamDirectory | [src/Utils/ShmStreamDirectory.php](../src/Utils/ShmStreamDirectory.php) | 共享内存流目录：登记每路流的 arena/slot/尺寸，供任意进程自发现 |
| CoverDecoder | [src/Utils/CoverDecoder.php](../src/Utils/CoverDecoder.php) | FFI 封装：序列头 + 关键帧 → JPEG（H264/H265） |
| CoverProcess | [src/Process/CoverProcess.php](../src/Process/CoverProcess.php) | 封面 worker：自带定时器扫描流目录、取帧、解码、写文件 |
| StreamRegistryControl | [src/Utils/StreamRegistryControl.php](../src/Utils/StreamRegistryControl.php) | 封面索引（SQLite `covers` 表）、手动刷新下发 |
| AdminHttpServer | [src/Http/AdminHttpServer.php](../src/Http/AdminHttpServer.php) | `/covers/<文件名>` 静态文件 |
| LiveTable | [web/src/components/LiveTable.vue](../web/src/components/LiveTable.vue) | 直播列表封面缩略图 + 手动刷新按钮 |

封面进程由 `start.php` 按 `ServerConfig::$coverCount` 声明（`MP_COVER_COUNT` 环境变量覆盖），无监听端口。

多进程分片：每个 cover 进程按 `crc32(path) % coverCount` 只负责自己那一批流，自动刷新与手动刷新都遵循同一分片规则，避免多进程重复截同一路流。分片键用 path 哈希而非下标，保证同一路流始终落在同一进程。

调试：`MP_COVER_TRACE=1` 时每个进程把「pid → 处理的 path」写入 `/tmp/cover_trace_<shardId>.log`，用于验证分片无重复。

### 10.1.1 共享内存流目录

段布局的唯一权威来源是共享内存里的流目录段，不依赖 control 下发：

| 项 | 说明 |
|---|---|
| 段 key | `crc32('msfr:directory')` |
| 段大小 | 64B 段头 + 256 条目 × 320B |
| 条目字段 | state / arena / slot / frameSlots / gopBlocks / slotsPerArena / pid / updatedAt / slotSize / path[256] |
| 写入顺序 | 先置 state=0 → 一次写完整字段区 → 再置 state=1（读者只接受 state=1） |
| 生命周期 | 生产者建 slot 时登记，`notifyStreamEnd` 时注销；崩溃残留靠 pid 存活检查过滤 |

生产者（ingest）在 `SharedMemoryFrameBusPublisher` 创建 slot 后登记；消费者（cover）扫描目录自发现。

### 10.2 数据流

封面自动刷新不经过 control：

```mermaid
flowchart LR
    A["ingest 建 slot"] --> B["登记到<br/>共享内存流目录"]
    B --> C["cover 自带定时器<br/>60s 扫描目录"]
    C --> D["shm 取序列头 + 关键帧"]
    D --> E["CoverDecoder<br/>FFI 解码 → JPEG"]
    E --> F["public/covers/<流名>.jpg"]
    F --> G["后台直播列表<br/>直接按文件名取图"]
```

手动刷新仍走 control（立即截一张，不等定时器）：

```mermaid
flowchart LR
    A["后台点刷新封面"] --> B["admin.cover.refresh"]
    B --> C["control<br/>pushToRoleAll cover"]
    C --> D["notify.cover.refresh<br/>携带 shm 布局"]
    D --> E["cover 立即抓帧"]
    E --> F["写文件 + admin.cover.set<br/>回报索引"]
```

播放（play）路径保持现状：播放端仍向 control 发 `subscribe.req`，由 control 返回共享内存布局。共享内存流目录目前只服务于封面。

### 10.3 关键实现约束

- **FFI 内存所有权**：`extradata` 由 PHP 侧 `FFI::new` 分配，`avcodec_free_context` 前必须将 `ctx->extradata` 置空、`extradata_size` 置 0，否则 C 侧会误 free PHP 管理的内存（`munmap_chunk(): invalid pointer`）。
- **载荷封装剥离**：共享内存里存的是 `MediaFrame::__toString()`，即 FLV 视频标签体，不是裸编码数据。序列头为 `frameType+codecId` + `packetType(1B)` + `CTS(3B)` + avcC/hvcC，关键帧为同样的头 + AVCC 长度前缀 NALU 区。解码器需要的是裸 avcC/hvcC 与 NALU 区，因此 `CoverProcess::unwrapVideoPayload()` 用项目已有的 `VideoFrame`/`AVCPacket`/`HEVCPacket` 解析并剥掉封装层。Enhanced RTMP（HEVC）的首字节布局不同，`packetType` 在首字节低 4 位，且 FourCC 已由 `VideoFrame` 构造函数读走。
- **编码类型判定**：段头的 `avcSeq`/`hevcSeq` 字段由 `SharedMemoryFrameBus::write()` 在写序列头时同步更新（取当前 `writeSeq + 1`，保证非 0）。H264 流 `avcSeq > 0 && hevcSeq == 0`，HEVC 流反之。此前这两个字段从未写入（恒为 0），导致 HEVC 流被当作 H264 处理。
- **H.265 解码延迟**：H.265 解码器有重排序缓冲，只送关键帧一帧 `avcodec_receive_frame` 必然返回 `EAGAIN(-11)`。实测需连续送 4 帧才输出画面，因此 `CoverProcess` 从关键帧起最多收集 8 帧（`DECODE_LOOKAHEAD`）一起交给 `CoverDecoder::decodeToJpeg()`，由其循环送帧直到解出画面。H.264 通常第一帧即可，循环同样适用。
- **封面命名**：`RecorderManager::sanitizePath` 白名单规则，与录像目录一致，防路径穿越。
- **封面静态文件**：`/covers/` 路由仅放行 `^[A-Za-z0-9_\-\.]+$` 文件名。
- **手动刷新去重**：同一 path 在请求下发后 1.5 个周期内不重复派发；流结束（unpublish）时清除标记。自动刷新不再经过 control，因此不受该去重影响。
- **共享内存批量读写**：段头（0..363）、流目录条目区等连续区域都用单次 `pack` + 单次 `shmop_write` 写入，读取时一次 `shmop_read` 取整块再在内存里 `unpack`，避免逐字段跨 FFI 边界，也避免读到只更新一半的中间态。
- **按需读取范围**：热路径不读整个 364B 段头。`seqState()` 只读 272..363 这 92 字节（发布进度 + 序列头类型），比解析完整段头快约 70%；`validate()` 只读 0..263（magic/version/path 连续区）。`header()` 保留给需要完整字段的回写场景。
- **段头读取不做跨调用缓存**：消费者每轮轮询都要最新 `writeSeq`，`header()` 每次调用重新读 364 字节。
- **平台限制**：FFI 路径仅 Linux（Windows 开发环境无 FFI/.so）；`CoverDecoder::isAvailable()` 返回 false 时 cover worker 记录告警并跳过。

## 9. FFmpeg 依赖精简

### 9.1 默认依赖链

系统包 libavcodec.so.60 默认拉 97 个依赖（libvpx、libaom、libdav1d、libcairo、libfreetype、libglib 等），大部分是编码器和图像处理库，封面场景用不到。

### 9.2 精简构建

只保留 H264/H265 解码 + MJPEG 编码，依赖从 97 降到 8：

| 保留 | 去掉 |
|---|---|
| libavcodec + libavutil | libvpx、libaom、libdav1d（AV1/VP8/VP9 编码器） |
| libc + libm + libz | libcairo、libfreetype、libfontconfig（字幕渲染） |
| libpthread + libdl + librt | librsvg、libglib、libgobject（GUI 依赖） |

### 9.3 构建命令

```bash
./configure --enable-shared --disable-static \
  --disable-everything \
  --enable-decoder=h264,hevc \
  --enable-encoder=mjpeg \
  --enable-parser=h264,hevc,mjpeg \
  --enable-protocol=file \
  --disable-vaapi --disable-vdpau --disable-xlib \
  --disable-alsa --disable-jack --disable-libpulse \
  --disable-sdl2 --disable-ffprobe --disable-ffplay \
  --disable-doc --disable-htmlpages --disable-manpages \
  --disable-podpages --disable-txtpages \
  --extra-cflags="-I/usr/include/x86_64-linux-gnu" \
  --extra-ldflags="-L/usr/lib/x86_64-linux-gnu"
make -j$(nproc)
make install
```

### 9.4 部署

精简构建产出 `libavcodec.so.60` + `libavutil.so.58`，部署时只需 8 个核心库（libavcodec、libavutil、libc、libm、libz、libpthread、libdl、librt），无编码器/字幕/GUI 依赖链。

FFI 不支持静态库（`FFI::cdef` 只能加载 `.so`），静态库需写 PHP 扩展，代码量翻倍，不推荐。

### 9.5 构建记录（WSL Ubuntu 24.04，2026-12-11）

**环境准备：**

```bash
sudo apt-get install -y nasm yasm libavcodec-dev libavutil-dev libswscale-dev
```

**源码下载（GitHub 镜像，ffmpeg.org 直连超时）：**

```bash
cd vendor/ffmpeg
curl -sL -o ffmpeg-sources.tar.xz https://github.com/FFmpeg/FFmpeg/archive/refs/tags/n6.1.1.tar.gz
tar xzf ffmpeg-sources.tar.xz && mv FFmpeg-n6.1.1 ffmpeg-6.1.1
```

**配置（精简构建，仅 H264/H265 解码 + MJPEG 编码）：**

```bash
cd ffmpeg-6.1.1
./configure --enable-shared --disable-static \
  --disable-everything \
  --enable-decoder=h264,hevc \
  --enable-encoder=mjpeg \
  --enable-parser=h264,hevc,mjpeg \
  --enable-protocol=file \
  --disable-vaapi --disable-vdpau --disable-xlib \
  --disable-alsa --disable-libpulse --disable-sdl2 \
  --disable-ffprobe --disable-ffplay \
  --disable-doc --disable-htmlpages --disable-manpages \
  --disable-podpages --disable-txtpages
```

**编译安装：**

```bash
make -j$(nproc)
```

**产物（复制到 vendor/ffmpeg/lib/）：**

| 文件 | 大小 | 依赖数 |
|---|---|---|
| libavcodec.so.60 | 14MB | 24（系统包 97） |
| libavutil.so.58 | 3.3MB | 4（系统包 23） |
| libswscale.so.7 | 2.6MB | — |

**验证：** FFI 加载精简 libavcodec.so.60 成功（`avcodec_find_decoder(H264)` 返回非空），FFI 链路可用。

**注意：** 精简库与系统 ffmpeg CLI 不兼容（精简库缺系统 ffmpeg 需要的编码器），测试脚本生成帧用系统 ffmpeg，FFI 解码用精简库——两者分开加载即可。

### 9.6 精简构建能力清单

| 能力 | 状态 | 说明 |
|---|---|---|
| H264 解码 | ✅ | `avcodec_find_decoder(27)` |
| H265 解码 | ✅ | `avcodec_find_decoder(173)` |
| MJPEG 编码 | ✅ | `avcodec_find_encoder(7)`，在 libavcodec 内 |
| H264 编码 | ❌ | 精简构建未包含，不能转码 |
| H265 编码 | ❌ | 同上 |
| VP8/VP9/AV1 编码 | ❌ | 同上 |
| 像素转换（swscale） | ✅ | libswscale.so.7 已构建，封面场景不需要 |

**封面场景不需要转码**——解码 H264/H265 → 编码 MJPEG 是"解码 + 编码"，不是"转码"（转码 = 解码 A → 编码 B 同格式）。文档 [codec-capability-assessment.md](./codec-capability-assessment.md) 结论也是"主链路保持零转码"。

**如需加转码能力**（如 H265 直播流转 H264 播出），重新构建加编码器：

```bash
./configure ... --enable-encoder=h264,h265,mjpeg \
  --enable-libx264 --enable-libx265  # 需要 libx264-dev / libx265-dev
```

### 5.7 统一测试脚本

[tests/ffi_keyframe_snapshot.php](../tests/ffi_keyframe_snapshot.php) 统一支持 H264 + H265，零拷贝取帧：

```
=== H264 1080p ===
open2=13.65ms decode=3.41ms encode=6.45ms total=23.50ms jpeg=53KB ✅

=== H265 1080p ===
open2=4.17ms decode=4.40ms encode=4.21ms total=12.78ms jpeg=32KB ✅
```

**零拷贝路径：** shmat 直连 shm 段 → AVPacket.data 指向段内帧数据 → 解码 → MJPEG 编码 → JPEG 输出。`shmdt` 和 `bus->close` 在解码+编码完成后才调用（提前调用会导致 shm 段解除映射，packet.data 指向的内存失效）。

**参考文件：** [tests/ffi_zerocopy_ref.php](../tests/ffi_zerocopy_ref.php)——独立零拷贝验证（320×240 H264），供调试参考。
