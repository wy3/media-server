# 基准测试结果：多进程容量

简体中文 | [English](./RESULTS_EN.md)

对 media-server 做的端到端性能基准测试（WSL2 + Workerman 原生多进程）。

> **对比注意**：不同机器、不同推流方式、不同测量口径的数值**不可直接比较**。
> 本文只保留当前方案的最终测试数据：
> - **推流**：Linux ffmpeg `-f tee -use_fifo 1`（多线程建连）
> - **拉流**：srs-bench `sb_rtmp_load`（state-threads 协程）
>
> 早期单进程架构、Windows ffmpeg、rtmpstress、sb_rtmp_publish 等方案的
> 数据已清理（结论保留在「已弃用的压测工具」一节）。

## 2026-12-01 优化后（arena 多流共段 + chunk 解析 + Timer 合并）-latest

在 11-30 基线上做了三项优化后重跑标准 `ramp_push_linux.sh`（ingest=8、
每 ffmpeg 400 路、CPU 绑核、1080p30 4.151 Mbps）：

| 指标 | 优化前（11-30 基线） | 优化后 | 变化 |
|---|---|---|---|
| 容量（饱和路数） | 4000 | **6400** | +60% |
| shm 段数 | 4000（4096 触顶） | **100** | 不再触顶 |
| 稳态平均 CPU | 93.4% | **60.9%** | −35% |
| 实测吞吐 | 17.28 Gbps | **26.99 Gbps** | +56% |
| FLV 理论值 | 16.66 Gbps | 26.65 Gbps | — |
| 达成率 | 104% | **101%** | 口径内 |
| 断连/错误 | — | **0 / 0** | — |

**优化项**：
1. **方案一 arena 多流共段**：`MP_SHM_SLOTS_PER_ARENA=64`，control 集中分配
   `(arena, slot)`，段数从「流数」降到「流数/64」。绕开 `kernel.shmmni=4096`。
2. **方案 2.2 chunk 解析**：迭代化 + basic header 单次解析 + type-3 快路径 +
   修 `BASE_HEADER_SIZES` 语义。128B chunk 微基准 24.2→12.6 µs/帧（−48%）。
   注：ffmpeg 实际会发 `Set Chunk Size 60000`，其 type-3 快路径不触发，
   收益主要来自头解析合并与迭代化。
3. **方案六 Timer 合并**：每连接 2~3 个 Timer → 全局 2 个（统计 5s + ping 1s），
   顺带修正 `bytesReadRate` 为窗口瞬时码率。CPU 收益 <1%，主要是代码清理。

**爬坡曲线（优化后）**：400 路 13.6% → 1600 路 42.3% → 3200 路 53.4% →
6400 路 55.8%（全程未饱和到 80%，因客户端线程调度成为新瓶颈，非服务端）。

正确性验证：`tests/smoke.php`（53 项）、`verify_rtmp_chunk_parse.php`（41 项）、
`verify_shm_arena.php`（18 项）全过；300 路推拉流全量解码 0 错误。

---

## Workerman 原生多进程 + CPU 绑核（WSL，最新）

2026-11-30 新增。服务端从「外部多进程启动器（start_multiprocess.php）」
切换到 **Workerman 原生多进程**（`php start.php start`，一个文件声明所有
Worker，`$worker->count` + `reusePort` 共享端口）。测试环境迁移到 WSL2
（Ubuntu 24.04 / PHP 8.3.6 / event 3.2.0 PECL）。推流压测已迁移到
**WSL 内 Linux ffmpeg**（无 Windows 命令行长度限制），拉流压测用
**srs-bench sb_rtmp_load**。

**关键改动**：
- 各 Process 的静态状态初始化（processRole / registryClient / shm framebus）
  从 fork 前移到 `onWorkerStart`，避免多 Worker 互相覆盖
- 新增物理核感知的绑核：`physical_cpu_cores()` 探测 12 个物理核代表线程
  （0,2,...,22，避开超线程兄弟），control→core 0，ingest→core 2,4,...，
  客户端→剩余核轮转（`MP_CPU_AFFINITY=1` 开启）；进程数超过物理核数时
  循环复用（20 进程 → 每核 1-2 个）
- 压测脚本：`ramp_push_linux.sh`（推流，Linux ffmpeg 800 路/进程）、
  `hold_pull.sh`（拉流，sb_rtmp_load 固定并发）；均按"投递 → 等建满 →
  固定窗口采样 CPU → 饱和判定 30s → 稳态 40s"流程

### 推流容量（ingest=8，Linux ffmpeg tee + use_fifo）

**测试条件**：

| 项 | 值 |
|---|---|
| 样本 | `tests/bench/samples/1080p30_4m.flv` |
| 视频 | H.264 1920×1080 @ 30fps，4096 kbps |
| 音频 | AAC 44.1kHz stereo，128 kbps |
| 单路真实码率 | **4.151 Mbps**（15.6 MB ÷ 30.067 s） |
| 推流方式 | `-c copy`（不转码，纯 RTMP 封装） |
| 客户端 | WSL 内 Linux ffmpeg，**每进程 400 路**，`-use_fifo 1` |
| 服务端 | **8 个 ingest worker**，`-re` 实时速率 |

**爬坡曲线**（每批 +400 路）：

| 路数 | 平均 CPU | shm 段 | 状态 |
|---|---|---|---|
| 400 | 14.2% | 400 | 健康 |
| 800 | 24.9% | 800 | 健康 |
| 1200 | 34.3% | 1200 | 健康 |
| 1600 | 43.0% | 1600 | 健康 |
| 2000 | 53.0% | 2000 | 健康 |
| 2400 | 58.6% | 2400 | 健康 |
| 2800 | 66.4% | 2800 | 健康 |
| 3200 | 73.6% | 3200 | 健康 |
| 3600 | 81.4% | 3600 | 接近饱和 |
| **4000** | **92.2%** | **4000** | **饱和（上限）** |
| 4400 | 98.1% | **4096 触顶** | ❌ 过载 |

**上限数据（4000 路）**：

| 指标 | 值 |
|---|---|
| 注册路数 | **4000** |
| shm 段数 | **4000**（未触顶） |
| 稳态平均 CPU | **93.4%** |
| **实测吞吐（回环字节口径）** | **17.28 Gbps** |
| FLV 输出理论值 | 16.66 Gbps（4000 × 4164.5 kbps，ffmpeg 自报） |
| 比值 | **104%** |

> ⚠️ **测量口径说明（未完全解决）**
>
> `实测吞吐` 读的是回环接口字节数（`/sys/class/net/lo/statistics/rx_bytes`），
> 比 ffmpeg 自报的 FLV 输出码率**高约 5%**。单路受控实验（60 秒）：
>
> | 口径 | 值 |
> |---|---|
> | 回环字节 | 4.3808 Mbps |
> | ffmpeg 自报 FLV 输出 | 4.1645 Mbps |
> | 差 | **+5.19%** |
>
> 已排除的因素：
> - **不是回环双计**：`lo` 的 tx/rx 计数在同一连接上一致，
>   且只读 `rx_bytes` 单侧
> - **不是 TCP/IP 头**：MSS 约 65 KB，每段 40 B 头，占比约 0.06%
> - **不是 chunk header 主要贡献**：ffmpeg 推流方向用默认 128 B chunk
>   （未 setChunkSize），头开销约 0.8-1.0%
> - **不是 muxing overhead**：ffmpeg 自报仅 0.26%
>
> 剩余约 4% 差额**尚未定位**（可能与 RTMP 握手、控制消息、
> `-re` 时间戳对齐的补帧、或 lo 统计包含的额外路径有关）。
>
> **因此 104% 的比值不应被解读为"超过理论性能"**，而是两个口径的
> 系统性差异。真实服务端处理能力应以 `实测吞吐 17.28 Gbps` 为准，
> 它包含全部线上开销。**拉流侧同样存在该差异（103%）**。

**两个关键限制**：

1. **`kernel.shmmni = 4096`（硬上限）**
   服务端每路流分配一个 SysV 共享内存段（2.26 MB）。WSL 中该参数只读
   （`sysctl -w` 返回 `Invalid argument`）。**4400 路时 shm 只分配到
   4096 段**，剩余 304 路无法写入，实测吞吐掉到 10.16 Gbps（56%），
   且 CPU 因失败重试反而升高到 98%。

2. **每个 ffmpeg 进程 400 路最佳**
   同样 3200 路：4 进程 × 800 路只有 8.8-10.8 Gbps（67-83%），
   8 进程 × 400 路可达 12.0-14.6 Gbps（90-109%）。单个 ffmpeg 的
   `use_fifo` 会为每路创建 FIFO 线程，800 路时线程调度成为客户端瓶颈。

**内存开销（4000 路）**：shm 4000 × 2.26 MB ≈ 8.8 GB，
8 个 worker 的 RSS 合计约 3.9 GB。

### 拉流容量（play=8，srs-bench sb_rtmp_load）

**测试条件**：源流为一路 1080p30 / 4.151 Mbps 推流，6000 个客户端并发拉
同一路流；play 端 `-c copy` 直接转发，不做转码。

| 指标 | 值 |
|---|---|
| 拉流路数 | **6000** |
| 客户端 | 2 × `sb_rtmp_load`（每进程 3000） |
| 稳态 play CPU/进程 | **21-22%** |
| **实测吞吐（回环字节口径）** | **25.69 Gbps** |
| FLV 输出理论值 | 24.99 Gbps（6000 × 4164.5 kbps） |
| 比值 | **103%** |

> 与推流侧相同的口径差异（约 3-5%），原因分析见推流章节的
> 「测量口径说明」。**不应解读为超过理论性能。**

**保持率 100%**（6000 路全程存活）。

**与推流的对比**：

| 方向 | 路数 | CPU | 吞吐 | 瓶颈 |
|---|---|---|---|---|
| 推流 ingest=8 | 4000 | 93.4% | 17.28 Gbps | CPU + `shmmni=4096` |
| 拉流 play=8 | 6000 | 21-22% | 25.69 Gbps | 均未饱和，余量大 |

拉流路径显著更轻：play 只从共享内存读帧后转发（`-c copy`），
不做写入与 CRC 校验，所以 CPU 占用约为推流的 1/4，容量高 50%。

### 本轮压测中发现并修复的真实 bug

均为高并发下才暴露的服务端缺陷：

1. **control Worker 缺 Text 协议**（`src/Process/ControlProcess.php`）：
   registry 用行分隔 JSON，control 未设 `\Workerman\Protocols\Text`，
   并发请求粘在一个 TCP 包里时只解析第一条，其余请求超时。修复后 5 路
   并发 publish 从 1 路成功变为 5 路全部成功。
2. **StreamRegistryClient 发送缺换行**（`src/Utils/StreamRegistryClient.php`）：
   hello / request / send / outbox flush 共 4 处 `json_encode()` 后补 `\n`。
3. **订阅幂等**（`SharedMemoryFrameBusConsumer` + `MediaServer::addPlayer()`）：
   同一路流的每个播放端都发 `subscribe.req`，任一请求超时会关掉该 path
   下**所有**播放端，导致连接整批归零。改为 path 级只订阅一次，失败时
   仅在无活跃播放端才关闭。修复后 200 路拉流 0 断连。
4. **`ulimit -n` 默认 1024**：压测启动脚本启动服务前设 `ulimit -n 65536`，
   避免高并发时 fd 不足。
5. **绑核超出物理核数时不再放弃绑定**（`src/functions.php`）：
   `index %= count($cores)` 循环复用，20 进程时均匀分布到 12 个物理核
   （每核 1-2 个），而非后半部分不绑核导致 CPU 统计失真。

### 已弃用的压测工具（结论）

| 工具 | 结论 |
|---|---|
| `rtmpstress.exe`（Windows） | 每连接一个 Win32 线程，~2900 路到客户端上限，且 10 秒后整批断开。已弃用 |
| srs-bench `sb_rtmp_publish` | 单线程协程共享解析状态；100 路仅 74% 成功，500 路进程崩溃（Trace 的 `localtime` 非线程安全）。服务端日志证明服务端响应完整（connect 0.02ms、所有 write 返回 true、零 ERROR）。**不适用于持续推流压测** |
| Monibuca stress | 建连快（5000 路 30 秒建满），但每路加载完整媒体文件到内存（15MB 样本 5000 路 OOM 20GB），且推完文件不持续推流。仅适合验证注册能力 |
| livepeer stream-tester | `-rtmp-infinite-push` 硬编码单路（忽略 `-sim`）；多路模式强制拉回 HLS 校验，不适用 |

