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

## 2026-12-30 develop 分支复测（流目录扩容后）

在 `develop`（`a7aa584`，共享内存流目录扩容至可配置容量、默认 8192 条）上用标准脚本复测推流与拉流。

环境：WSL2 Ubuntu 24.04，AMD Ryzen 9 9900X（12 物理核 / 24 逻辑核），31 GB 内存，PHP 8.4.29 + event 4.0.2，样本 `tests/bench/samples/1080p30_4m.flv`。
参数：`MP_CPU_AFFINITY=1`、`MP_SHM_DATAKB=2048`、`MP_COVER_COUNT=0`（关闭封面进程），录像与 relay 不参与本次压测。

推流：

```bash
MP_CPU_AFFINITY=1 MP_SHM_DATAKB=2048 MP_COVER_COUNT=0 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

| 指标 | 值 |
|---|---:|
| 容量 | **6400 / 6400**（每批 400 路全部建满） |
| 稳态平均 CPU（ingest=8） | **45.4%** |
| 回环吞吐 | **21.03 Gbps**（FLV 理论 26.65 Gbps，79%） |
| shm 段数 | 101 |
| `add publisher` 计数 | 6400 |
| `registry timeout` / `capacity exhausted` | 0 / 0 |

拉流：

```bash
MP_CPU_AFFINITY=1 MP_SHM_DATAKB=2048 MP_COVER_COUNT=0 bash tests/bench/hold_pull.sh 8 6000 60 2
```

| 指标 | 值 |
|---|---:|
| 保持率 | **6000 / 6000**（+5s 建满，稳态全程保持） |
| play 稳态 CPU（8 worker 平均） | 约 60–68% |
| 回环 Tx | **25.22 Gbps**（FLV 理论 24.90 Gbps，101%） |

说明：

- 复测时机器上同时运行着其他工作负载，推流稳态 CPU 与吞吐低于 2026-12-03 基线（60.9% / 26.99 Gbps），拉流结果与基线一致。
- 首次按默认 `MP_SHM_DATAKB=8192` 运行时，爬坡到 5600 路附近 WSL 内存不足并重启；改用 2048 后 6400 路完整跑通。
- 复测中发现默认开启的 cover 进程在高并发下持续占满约 1 个核，推流建连阶段出现 `registry timeout`；关闭 cover 后无此现象。

## 2026-12-14 共享内存写入优化（同机对照）

`SharedMemoryFrameBus::write()` 改为由生产者本地维护发布进度（`writeSeq` /
`lastKeySeq` / `dataWrite` / `gopBroken`），不再每帧回读段头：

| 指标 | 优化前 | 优化后 |
|---|---:|---:|
| 每帧 shm 读取 | 364 B | **0 B** |
| 每帧 shm 写入 | 364 B | **20 B** |

同机对照（master vs 优化版，`MP_CPU_AFFINITY=1`）：

| 场景 | 路数 | master CPU | 优化后 CPU | master 吞吐 | 优化后吞吐 |
|---|---:|---:|---:|---:|---:|
| 固定路数 | 2000 | 48.9% | **48.8%** | 8.50 Gbps | 8.50 Gbps |
| 爬坡满载 | 6400 | 50.6% | **50.3%** | 23.08 Gbps | 23.29 Gbps |

2000 路各跑 3 轮取均值（master 48.0/48.8/50.0，优化版 48.6/48.8/48.9）。
两个档位均无退化，满载区略优；未饱和区差异在测量噪声内（±1–2pp）。

## 2026-12-03 07/08 实现后回归（标准基线对比）

在 07（刷帧调度 / 慢连接治理）与 08（共享内存环满丢帧）实现后，按同一套 WSL2 标准脚本重跑拉流与推流基线，对比 2026-12-01 优化后基线。

测试命令：

```bash
cd /mnt/f/work-data/media-server
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 400 6400 400
MP_CPU_AFFINITY=1 bash tests/bench/hold_pull.sh 8 6000 60 2
```

> 脚本文件仍然是 CRLF；本次在 WSL 内临时转为 LF 后运行，结束后恢复原文件，未提交脚本改动。

### 推流（ingest=8）

| 指标 | 2026-12-01 优化后基线 | 07/08 实现后 | 变化 |
|---|---:|---:|---:|
| 容量（路数） | 6400 | **6400** | 持平 |
| shm 段数 | 100 | 105 | 接近 |
| 稳态平均 CPU | 60.9% | **60.5%** | −0.4pp |
| 实测吞吐（回环字节口径） | 26.99 Gbps | **25.27 Gbps** | −1.72 Gbps（−6.4%） |
| FLV 理论值 | 26.65 Gbps | 26.65 Gbps | — |
| 达成率 | 101% | **95%** | −6pp |

爬坡阶段每批均建满，6400 路时 `ffmpegAlive=y`，未出现容量退化。吞吐低于基线，但 CPU 基本持平；该差异需结合后续重复跑或日志再判断，本次结果不证明性能提升，只确认功能改造未阻塞 6400 路并发。

### 拉流（play=8）

| 指标 | 2026-11-30 / 12-01 基线 | 07/08 实现后 | 变化 |
|---|---:|---:|---:|
| 拉流路数 | 6000 | **6000** | 持平 |
| 建连保持 | 6000/6000 | **6000/6000** | 持平 |
| 稳态 play CPU/进程 | 21–22% | **24.6–27.2%** | +3–5pp |
| 实测吞吐（回环字节口径） | 25.69 Gbps | **25.32 Gbps** | −0.37 Gbps（−1.4%） |
| 达成率 | 103% | **102%** | −1pp |

拉流路径 6000 路 5 秒内建满并在整个稳态周期保持 6000/6000；吞吐基本持平，CPU 有一定上升，可能与新增的每轮 4ms 预算、播放端状态判断与超时检查有关。

### 补充微基准

`php tests/bench/verify_poll_cost.php`（WSL2 / PHP 8.3.6）：

```text
shmop_read(8)                  24.0–25.4 ns
shmop_write(8)                 41.2–48.6 ns
shmop_read(8) + unpack(J)      50.2–53.0 ns
```

### 补充诊断：降低单个 ffmpeg 的输出路数

为确认 6400 路时 admin 单路码率偏低是否由服务端引起，保持服务端不变，只降低
`ramp_push_linux.sh` 第 2 个参数（每个 ffmpeg tee 进程的输出路数）后重跑：

| 每 ffmpeg 输出路数 | admin 单路平均（采样） | admin p50（采样） | 稳态 CPU | 回环吞吐 |
|---:|---:|---:|---:|---:|
| 400 | 3.26–3.54 Mbps | 3.15–3.36 Mbps | 60.5% | 25.27 Gbps |
| 200 | 3.33–3.75 Mbps | 3.32–3.77 Mbps | 50.8% | 26.96 Gbps |
| 100 | 3.93–4.04 Mbps | 3.90–4.03 Mbps | 60.0% | 32.83 Gbps* |

\* 100 输出/ffmpeg 时回环读数达到理论值的 123%，不作为能力结论；本诊断以 admin
单路码率分布为准。100 输出/ffmpeg 时 p50 已接近样本 FLV 自报码率 4.16 Mbps，
说明 400 输出/ffmpeg 下的低码率主要来自 ffmpeg tee 多输出线程调度，而非 ingest
处理不过来。

### 最终基线重跑：150 输出/ffmpeg

进一步用 150 输出/ffmpeg 做一次性压满重跑：

```bash
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 6400
```

6400 路 30 秒建满，admin 单路码率：

```text
A: avg=3.830Mbps p50=3.92Mbps
B: avg=3.979Mbps p50=3.95Mbps
C: avg=4.074Mbps p50=4.10Mbps
```

bench 结果：容量 6400，稳态 CPU `55.9%`，回环吞吐 `28.73Gbps`，理论 `26.65Gbps`（108%）。

按选定的 150 输出/ffmpeg，再按标准 400 路爬坡重跑一次（最终基线）：

```bash
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

6400 路时 admin 单路码率：

```text
A: avg=3.384Mbps p10=2.10Mbps p50=3.05Mbps p90=5.22Mbps
B: avg=3.767Mbps p10=2.51Mbps p50=3.83Mbps p90=4.80Mbps
C: avg=3.934Mbps p10=3.05Mbps p50=3.89Mbps p90=4.86Mbps
```

bench 结果：容量 6400，稳态 CPU `56.2%`，回环吞吐 `28.80Gbps`，理论 `26.65Gbps`（108%）。

结论：150 输出/ffmpeg 下，回环吞吐稳定高于 400 输出的旧基线，CPU 也低约 4pp；
但 admin 单路 p50 在爬坡刚到位时仍有波动，稳态后接近 3.9Mbps。标准基线应改用
150 输出/ffmpeg 作为客户端口径继续跟踪。

---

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
| 客户端 | WSL 内 Linux ffmpeg，**每进程 150 路**（2026-12-03 重新校准），`-use_fifo 1` |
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

2. **每个 ffmpeg 进程路数会影响客户端调度**
   2026-12-03 校准前，400 路/ffmpeg 会让 admin 单路 p50 掉到约 3.2Mbps；
   150 路/ffmpeg 时稳态 p50 接近 3.9Mbps。800 路/进程更差（吞吐只有
   67-83%）。`use_fifo` 会为每路创建 FIFO 线程，线程调度成为客户端瓶颈。
   当前推流基线统一采用 150 路/ffmpeg。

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

