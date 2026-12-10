# 服务端封面截图方案

## 1. 目标与结论

在服务端从直播流的当前关键帧生成 JPEG 封面，不经过浏览器，不改动主播出链路。

结论：**只解码 I 帧（关键帧）**，通过 PHP FFI 调用 FFmpeg 的解码库完成。封面只取一帧静态画面，不需要连续解码、不需要处理参考帧序列、不需要音轨。这是该需求下成本最低的解码方式。

前置事实：当前 PHP 环境没有 GD、Imagick 扩展，也没有原生视频解码能力，因此服务端生成封面必须引入解码依赖。本方案采用 FFI 进程内调用；[codec-capability-assessment.md](./codec-capability-assessment.md) 记录了 FFI 与浏览器方案的评估过程。

## 2. 术语

| 名称 | 含义 |
|---|---|
| I 帧 | 可独立解码出完整画面的视频帧，不依赖前后帧 |
| 序列头 | H.264 的 `avcC`（含 SPS/PPS）或 H.265 的 `hvcC`（含 VPS/SPS/PPS），解码器初始化必需 |
| NALU | 视频帧的编码数据单元 |
| AVCC | 带长度前缀的 NALU 组织方式，本项目共享内存中使用的格式 |
| FFI | PHP 调用 C 动态库函数的能力 |

## 3. 数据链路

共享内存帧总线已经提供生成封面所需的全部原料，无需修改写入侧。

```mermaid
flowchart LR
    A["流注册表<br/>发现 stream path"] --> B["arena 段头<br/>校验 magic / path"]
    B --> C["序列头专用槽<br/>readAvcSequence / readHevcSequence"]
    B --> D["lastKeySeq 帧<br/>read(seq) 取关键帧 NALU"]
    C --> E["FFI 解码"]
    D --> E
    E --> F["像素数据转 RGB"]
    F --> G["编码 JPEG"]
    G --> H["写入封面目录<br/>更新封面索引"]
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

### 3.3 流发现

封面进程不需要独立的发现机制。沿用现有模式：通过 control 的 `subscribe` 角色获取流列表与 arena 槽位布局，与 [RecordProcess.php](../src/Process/RecordProcess.php) 读取录像帧的方式一致。

## 4. FFI 解码调用链

只解 I 帧时的固定步骤：

```mermaid
flowchart LR
    A["avcC / hvcC<br/>设为 extradata"] --> C["AVCodecContext"]
    B["关键帧 NALU<br/>构造 AVPacket"] --> D["avcodec_send_packet"]
    C --> D
    D --> E["avcodec_receive_frame<br/>得到 AVFrame"]
    E --> F["sws_scale 转 RGB24"]
    F --> G["MJPEG 编码输出 JPEG"]
```

| 步骤 | 操作 | 说明 |
|---|---|---|
| 1 | `avcodec_find_decoder` | 按 `AV_CODEC_ID_H264` / `AV_CODEC_ID_HEVC` 选择解码器 |
| 2 | `avcodec_alloc_context3` | 创建解码上下文 |
| 3 | 设置 `extradata` | 值为序列头 `avcC` / `hvcC` |
| 4 | `avcodec_open2` | 打开解码器 |
| 5 | 构造 `AVPacket` | payload 为关键帧 NALU，保持 AVCC 格式 |
| 6 | `avcodec_send_packet` → `avcodec_receive_frame` | 得到解码后的 `AVFrame` |
| 7 | `sws_scale` | 转为 RGB24 |
| 8 | MJPEG 编码 | 用 `AV_CODEC_ID_MJPEG` 编码器输出 JPEG |

因为 `extradata` 使用 `avcC`，解码器期望输入 AVCC 格式的 packet，与共享内存中的格式一致，不需要转换为 Annex-B。

解码上下文按流缓存，首次抓帧时初始化一次，后续复用。不需要维护连续解码循环。

## 5. 模块设计

| 模块 | 职责 |
|---|---|
| 封面进程 | 独立 Worker，发现流、读取共享内存、调度抓帧 |
| 解码封装 | FFI 调用解码库，输入序列头与关键帧，输出 JPEG 字节 |
| 封面存储 | 写入 `public/covers/` 目录，按流路径命名 |
| 封面索引 | 记录封面文件路径、生成时间、来源流 |

### 5.1 触发策略

| 策略 | 说明 |
|---|---|
| 首次开播 | 流注册后抓一次，生成基础封面 |
| 定时刷新 | 按配置间隔（如 60 秒）抓当前关键帧更新封面 |
| 手动触发 | 后台提供"刷新封面"操作，立即抓帧 |

三种策略共用同一条解码链路。默认采用"首次开播 + 定时刷新"。

### 5.2 输出命名

封面文件名由流路径经 [RecorderManager::sanitizePath](../src/Recorder/RecorderManager.php) 的白名单规则生成，与录像目录命名保持一致，避免路径穿越。

## 6. 前置验证

FFI 方案能否落地，取决于解码绑定是否能覆盖第 4 节的调用链。必须先做最小验证：

1. 取一个已有录像分段中的 `avcC` 与关键帧，或以本方案第 3 节的方式从共享内存取帧。
2. 通过 FFI 设置 `extradata` 并打开解码器。
3. 送入关键帧，取得 `AVFrame`。
4. 转 RGB24 并编码为 JPEG。
5. 输出图片文件，确认画面正确。

验证通过则方案成立；若现有 PHP 解码绑定缺少必要接口，改为直接声明 libav 函数，或改用独立解码进程（C/Rust）实现同一调用链。

## 7. 风险与边界

| 风险 | 处理 |
|---|---|
| 平台限制 | FFI 方案运行在 Linux；Windows 开发环境使用 WSL 或容器 |
| 动态库版本 | 锁定 FFmpeg 版本，避免 ABI 不匹配 |
| 关键帧非 IDR | 普通 I 帧可能引用前文，解码失败时等待下一关键帧重试 |
| H.265 序列头不完整 | 缺少 VPS 时无法解码，明确记录失败原因 |
| 内存管理 | FFI 手动管理 `AVPacket` / `AVFrame`，使用后释放 |
| 共享内存只读 | 封面进程只调用读取方法，不执行初始化或写入 |
| 短寿命数据 | 共享内存只保留当前 GOP，读取与解码需在被覆盖前完成 |

不做的事：连续解码视频流、解码 P/B 帧、处理音频、参与主播出路径。这些会引入不必要的成本和风险。

## 8. 实施阶段

| 阶段 | 内容 | 验证方式 |
|---|---|---|
| 1 | FFI 解码最小验证脚本 | 单帧输出正确 JPEG |
| 2 | 封面进程：流发现与共享内存取帧 | 能稳定读到序列头与关键帧 |
| 3 | 解码封装与封面存储 | 直播流自动生成封面图片 |
| 4 | 后台展示与手动刷新 | 直播列表显示封面，手动刷新生效 |
| 5 | 定时刷新策略 | 画面更新后封面按周期刷新 |

阶段 1 是决策点，决定后续采用 FFI 进程内方案还是独立解码进程方案。
