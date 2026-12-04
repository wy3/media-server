# 压测发现的瓶颈与改进方案

## 2026-12-03 07/08 实现后回归（标准基线对比）

在 07/08 实现后重跑 WSL2 推流基线时发现：旧的「400 路/ffmpeg」客户端口径会让
admin 单路码率明显偏低（p50 约 3.2 Mbps），但服务端 CPU 未饱和。降低单 ffmpeg
输出数后码率恢复正常，因此最终把推流基线客户端口径改为 **150 路/ffmpeg**。

```bash
cd /mnt/f/work-data/media-server
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
bash tests/bench/hold_pull.sh 8 6000 60 2
```

推流结果：

| 指标 | 2026-12-01 基线（400 路/ffmpeg） | 07/08 实现后（150 路/ffmpeg） | 变化 |
|---|---:|---:|---:|
| 容量 | 6400 | **6400** | 持平 |
| 稳态 CPU | 60.9% | **56.2%** | −4.7pp |
| 实测吞吐 | 26.99 Gbps | **28.80 Gbps** | +1.81 Gbps |
| FLV 理论值 | 26.65 Gbps | 26.65 Gbps | — |
| 达成率 | 101% | **108%** | — |
| admin 单路 p50（稳态） | 3.15–3.36 Mbps | **3.89 Mbps** | 接近 4.16 Mbps 样本值 |

拉流结果：6000 路保持 100%，吞吐 `25.32 Gbps`（旧基线 `25.69 Gbps`），
CPU `24.6–27.2%`（旧基线 `21–22%`）。详见 [tests/bench/RESULTS.md](../tests/bench/RESULTS.md)。

**结论**：400 路/ffmpeg 下的低码率来自 ffmpeg tee 多输出线程调度，不是
PlayPackCache、慢连接状态机、环满丢帧或 ingest 处理不过来。后续推流基线统一按
150 路/ffmpeg 记录。

---

## 并发视频质量测试方案（2026-12-03）

本节记录并发场景下的视频质量测试方案。范围是 RTMP 推流 → ingest → 共享内存 → play → 播放端链路；**录像模块、录像丢帧、录像背压、录像文件质量不在范围内**。服务端为 `-c copy` 路径，质量重点不是转码画质，而是并发下是否保持可解码、帧连续、码率稳定、关键帧可恢复、不同流之间公平。

### 测试目标

现有容量基线已证明 8 ingest 下 6400 路推流可建立、8 play 下 6000 路同流拉流可保持。本方案回答的是：

> 在推流并发、拉流并发、多流 fan-out、慢连接、环满边界下，播放器实际收到的视频是否仍然“可解码、帧连续、码率稳定、关键帧可恢复、不同流之间公平”。

CPU、吞吐、保持率只作为压力是否有效的背景指标，不能替代质量结论。

### 质量指标

| 维度 | 指标 | 采集口径 | 通过标准建议 |
|---|---|---|---|
| 连接保持 | 推流注册数、拉流保持数 | admin API / 服务端日志 | 稳态保持率 100%，至少 ≥99.5% |
| 码率稳定性 | 单路 `bytesReadRate` p10/p50/p90 | `listPushStream` | 稳态 60s 后，p50 ≥3.5 Mbps，p10 ≥2.9 Mbps，p90 ≤5.5 Mbps |
| 帧率 | 抽样流实际收帧 fps | 抽样拉流落盘 + ffprobe | 27~33 fps；明显低于 27 fps 判失败 |
| 帧连续性 | PTS 间隔、丢帧、重复帧、乱序 | 抽样流 framemd5 / PTS 对齐 | 主样本丢帧、重复、乱序目标为 0 |
| 可解码性 | 解码错误数 | ffmpeg/ffprobe decode | 解码错误必须为 0 |
| 关键帧恢复 | 新播放端首帧时间 | 抽样拉流观察 | GOP 为 2s 时，建议 ≤2.5s |
| 音画同步 | 音频/视频 PTS 偏移 | 抽样流统计 | 稳态偏移 ≤100~120ms |
| 公平性 | 前/中/后路径质量差异 | 按 path 分组统计 | 不同路径 fps / 丢帧差异 ≤5% |
| 慢连接隔离 | 慢连接是否拖累正常连接 | 有/无慢连接对照 | 正常连接质量下降 ≤5% |
| 环满质量 | 是否覆盖 I 帧、是否花屏 | 环满专项 | 不覆盖 I 帧；恢复从新关键帧开始 |

### 固定口径

| 项 | 固定值 |
|---|---|
| 环境 | WSL2，PHP 8.3，Workerman 原生多进程 |
| 推流样本 | `tests/bench/samples/1080p30_4m.flv` |
| 视频 | H.264 1920×1080 30fps，4096 kbps；H.265 专项用 H.265 1920×1080 30fps，约 4000 kbps |
| 音频 | AAC 44.1kHz stereo，128 kbps |
| 单路真实码率 | 约 4.151 Mbps |
| 推流方式 | `-c copy`，不转码 |
| 推流客户端 | Linux ffmpeg，`-f tee -use_fifo 1` |
| 每 ffmpeg 输出路数 | **150 路** |
| ingest worker | 8 |
| play worker | 8 |
| CPU 绑核 | 与现有基线一致，`MP_CPU_AFFINITY=1` |
| ulimit | 65536 |
| 录像 | 关闭 |

### 测试矩阵

| 场景 | 目的 | 配置 | 通过标准 |
|---|---|---|---|
| S0 低并发质量校准 | 验证质量采集方法本身正确 | 1 路推流，1~10 路拉流，稳态 60~120s | 源样本与抽样输出解码错误 0，fps 约 30，无丢帧/重复/乱序 |
| S1 并发推流容量下质量 | 验证 5000 路推流压力下单路质量 | 8 ingest，150 路/ffmpeg，爬坡到 5000，稳态 120s，抽样前/中/后路径 | 注册 5000 保持，码率 p50 接近基线 3.9 Mbps，抽样解码错误 0，fps 27~33 |
| S2 同路高并发拉流质量 | 验证 6000 端同流 fan-out 质量 | 1 路推流，8 play，6000 `sb_rtmp_load`，稳态 120s | 保持 6000/6000，抽样解码错误 0，fps 27~33 |
| S3 多流多播 + 慢连接 | 验证 07 刷帧调度公平性与慢连接隔离 | 300~1000 路推流，每路 2~5 播放端，注入 5~10 个慢连接 | 正常连接质量下降 ≤5%，慢连接从关键帧恢复，不花屏 |
| S4 环满边界 | 验证 08 环满策略保护 I 帧 | 长 GOP/高码率/小环触发环满，少量播放端观察 | 不覆盖 I 帧，新播放端能从最新关键帧恢复，解码错误 0 |
| S5 长稳 | 验证慢性质量退化 | S1 或 S2 典型并发点持续 10~30 分钟 | 保持率不下降，质量指标不随时间下降，无新增错误 |

### H.265 / HEVC 专项

H.265 专项使用 **legacy FLV codecId=12** 封装。脚本先用 `libx265` 离线编码一份 H.265 FLV 样本，再由独立 ffmpeg 进程按 `-re -c copy` 推送到各 path；播放端 `-c copy` 抽样落盘。服务端记录 `H265` 编码信息、保存 HEVC 序列头，并在播放端起播时重发 hvcC。

脚本：`tests/bench/quality_h265.sh`。

| 项 | 配置 |
|---|---|
| S6-H0 低并发 H.265 校准 | 1~2 路 H.265 推流，2~5 路拉流，稳态 30~60s |
| S6-H1 并发 H.265 推拉质量 | 8 ingest / 8 play，50~200 路 H.265，按每 ffmpeg 50 路输出分片，播放端按路径抽样 |
| S6-H2 H.265 序列头恢复 | 在播放中途新接入抽样端；慢连接恢复后从关键帧 + hvcC 恢复 |
| 通过标准 | `videoCodecName=H265`；抽样 ffprobe `codec_name=hevc`，解码错误 0，fps 27~33。`videoProfileName` 当前仅作参考（legacy FLV 下 H.265 序列头解析出的 profile 可能为空） |

Enhanced RTMP `hvc1` 场景使用 FFmpeg 7.x 的 `-rtmp_enhanced_codecs hvc1` 参数。

### 2026-12-04 质量测试结果

| 场景 | 配置 | 结果 |
|---|---|---|
| S0 | 1 路推流 / 1 路拉流，60s | 1801 帧，fps 29.97，解码错误 0 |
| S2 | 1 路推流 / 6000 路拉流，120s | 6000/6000 保持，fps 29.79，解码错误 0 |
| S1 | 5000 路推流，8 ingest / 1 play，120s | 5000/5000 建流；4 个抽样路径全部 1801 帧 / 60s，fps 29.97，解码错误 0 |
| S3 | 300 路推流 + 5 慢连接，120s | 正常路径 fps 29.56~29.97，解码错误 0 |
| S4 | 20 路 40Mbps / GOP120，60s | 环满 120 次，GOP 失效策略生效，解码错误 0 |
| H265 h0/h1/h2 | 2 / 20 / 2 路 H.265，30s | `videoCodecName=H265`，抽样均为 `hevc`，fps 29.9~30.0，解码错误 0 |

质量测试目标为 5000 路推流。常规 12Mbps / GOP60 场景无环满告警。

### 采样策略

全量层每轮采集推流数、拉流数、`bytesReadRate` 分布、`videoFps` / 编码信息、CPU/RSS、回环 rx/tx、错误日志和 `SHM ring full` 日志。抽样层从每个场景选前段、中段、后段路径，覆盖不同 ingest/play worker，并包含正常连接和慢连接恢复连接，离线统计解码错误、帧数、fps、PTS 间隔、丢帧、重复、乱序、关键帧间隔和音画偏移。

### 结果判定

1. **通过**：容量指标达标，抽样质量指标达标，无异常日志。
2. **容量通过，质量不通过**：连接数和吞吐达标，但抽样流出现丢帧、fps 下降、PTS 跳变或解码错误；不能算通过。
3. **客户端口径问题**：400 路/ffmpeg 下码率低，150 路/ffmpeg 下恢复正常；不算服务端质量问题。
4. **服务端数据面问题**：150 路/ffmpeg 下仍出现单路码率骤降、尾部路径质量差、慢连接拖累正常连接、环满覆盖 I 帧；需按 ingest、共享内存、play 调度分段定位。

---

## 2026-12-01 优化后（arena 多流共段 + chunk 解析 + Timer 合并）

**✅ 已于 2026-12-01 落地并验证（方案一 arena + 方案 2.2 chunk 解析 + 方案六 Timer）：**

| 方向 | 路数 | CPU | 实测吞吐 | 说明 |
|---|---|---|---|---|
| 推流（优化前基线） | 4000 | 93.4% | 17.28 Gbps | shmmni=4096 触顶 |
| **推流（优化后）** | **6400** | **60.9%** | **26.99 Gbps** | 100 个 shm 段，达成率 101% |
| 拉流 | 6000 | 21-22% | 25.69 Gbps | 未饱和 |

容量提升 1.6 倍、吞吐提升 56%、CPU 从 93% 降到 61%，`shmmni` 硬上限不再触顶。
详细实测见 [tests/bench/RESULTS.md](../tests/bench/RESULTS.md)。

以下为原始分析（保留推演过程）。

基于 2026-11-30 / 12-01 的压测结果（WSL2，ingest=8 / play=8，1080p30 4.151 Mbps）：

| 方向 | 路数 | CPU | 实测吞吐 | 主要限制 |
|---|---|---|---|---|
| 推流 | 4000 | 93.4% | 17.28 Gbps | ① `kernel.shmmni=4096`；② 每帧 4 次内存拷贝 |
| 拉流 | 6000 | 21-22% | 25.69 Gbps | 均未饱和，余量大 |

推流能力只有拉流的 2/3，而 CPU 却是 4.4 倍。差距几乎全部来自
共享内存写入路径。下面是按「收益 / 成本」排序的改进方案。

---

## 方案一：单段多流（解决 `shmmni=4096` 硬上限）

### 问题

`src/Utils/SharedMemoryFrameBus.php` 每路流调用一次
`shmop_open(keyForPath($path), 'n', ...)` 创建一个独立 SysV 段：

```php
$key = self::keyForPath($path);          // crc32(path)
$this->shm = @shmop_open($key, 'n', 0644, $size);
```

Linux 限制 `kernel.shmmni = 4096`（段总数，WSL 中只读不可调），
因此**最多 4096 路**。实测 4400 路时只分配到 4096 段，剩余 304 路
`shmop_open` 返回 false → 抛异常 → 该路推流失败并重试，拖累整体吞吐
掉到理论值 5%（10.16 Gbps）。

### 方案

改为**一个 arena 段容纳多个流**：按槽位切分，key 只由 arena 序号决定。

```
arena #0: [流0 槽][流1 槽]...[流N 槽]    // 每槽 2.26 MB
arena #1: [流N+1 槽]...
```

- `arenaKey = crc32("arena:{index}")`
- `slotOffset = (streamLocalIndex) * SLOT_SIZE`
- 流注册时由 control 分配 `(arenaIndex, slotIndex)`，写入注册表
- 段数从「流数」降为「`ceil(流数 / 每段槽数)`」，例如每段 64 槽时
  6400 路只需 100 个段

### 改动点

| 文件 | 改动 |
|---|---|
| `SharedMemoryFrameBus` | 构造参数增加 `arenaIndex` / `slotIndex`；所有 `shmop_read/write` 的偏移加 `slotBase`；`keyForPath()` 改为 `keyForArena(int $arenaIndex)` |
| `StreamRegistryControl` | `publish.req` 时分配槽位（首个空槽），释放时回收；注册表 `/live/xxx` 记录 `arena` + `slot` |
| `StreamRegistryClient` / `MediaServer` | `addShmPublishStream` 用 control 下发的 `(arena, slot)` 打开段 |
| `IngestProcess` / `PlayProcess` / `RecordProcess` | 传入 arena 布局参数 |

### 收益与风险

- **收益**：上限从 4096 提升到「段数 × 每段槽数」（如 64 槽 → 262K 路），
  且 shm 段数大幅减少、内核元数据开销下降
- **风险**：中高。涉及注册协议变更（需同时升级 control 与各 worker）、
  槽位分配/回收要处理 worker 崩溃后的泄漏（可用 control 侧 pid 存活检测回收）
- **工作量**：约 2-3 天（含测试）

### 替代方案（改动更小）

仅把 `SEQ_SLOT_SIZE` 从 64 KB 降到 16 KB、GOP 环从 2 MB 降到 1 MB，
每段从 2.26 MB 降到 ~1.1 MB。**这不解决段数上限**，只省内存
（4000 路从 8.8 GB 降到 4.3 GB）。可作为过渡。

### ✅ 实施记录（2026-12-01，方案 B：control 集中分配）

实际按上表「改动点」全部落地，注册协议 v5：`publish.req` 回复新增
`shm: {arena, slot, slotsPerArena}`，经 `notify.publish` / `subscribe.req`
回复透传给 play/record。槽位由 control 集中分配与回收，并持久化到 SQLite
`arenas` 表（崩溃恢复）。

**开关**：~~环境变量 `MP_SHM_SLOTS_PER_ARENA=N`（默认 0 = 关闭，走旧单流段）~~
**已改为恒启用 arena，单流段模式与 `keyForPath()` 已彻底移除**；每段槽数由
`MP_SHM_SLOTS_PER_ARENA` 调整（默认 64）。slot 内布局不变，
只是所有 `shmop_*` 偏移加 `slotOffset`。

**两个易踩的坑（已修）**：
1. `hasPublishStream()` 探测段时必须用 `keyForArena`，不能再用 `keyForPath`，
   否则 arena 模式下 play 端永远认为流不存在 → 播放端不 startPlay、拉流无数据。
2. `notify.hello` 快照不能预注册段：arena 布局必须由 `subscribe.req` 下发，
   提前用空布局注册会产生 stale key，同一 path 被两个 key 重复 dispatch。

**验证**：`php tests/bench/verify_shm_arena.php`（18 项：多流 slot 隔离、
validate 防错乱、序列头隔离、GOP 覆盖、v4 回归全过）；标准 ramp_push
6400 路 / 100 段 / 26.99 Gbps / 60.9% CPU / 0 断连。

---

## 方案二：降低每帧处理开销（实测定位）

### 实测数据：shm 写入不是瓶颈

用 `tests/bench/bench_ingest_frame.php` 实测各环节（7 KB/帧，30000 帧）：

| 环节 | 耗时 | 占比 |
|---|---|---|
| `crc32(7KB)` | 0.39 µs/帧 | 41%（占 write 内部） |
| `shmop_write(7KB)` | 0.12 µs/帧 | 12% |
| `shmop_read(8B)` 读段头 | 0.03 µs/帧 | 3% |
| **完整 `write()`** | **0.95 µs/帧** | 100% |

按 4000 路 × 45 帧/s = 180,000 帧/s 计算：

```
180,000 × 0.95 µs = 0.17 核
分摊到 8 个 ingest worker ≈ 每 worker 2.1%
```

**而实测稳态 CPU 是 93.4%**。结论：**共享内存写入（含 crc32）只占约 2%，
不是瓶颈。93.4% 的主体是 RTMP 解析本身。**

### 真实瓶颈：RTMP chunk 重组（已量化验证）

客户端 ffmpeg **未 `setChunkSize`，用默认 128 字节 chunk**，服务端必须
**逐字节读 chunk 头 + 按 128B 切片重组**每个消息。用项目实际代码路径
模拟（130KB payload，3000 次）：

| 实现 | 耗时/帧 | 说明 |
|---|---|---|
| 纯 `substr` 拆分 | 16.3 µs | 只切片，不读头 |
| **逐字节读头 + `substr` 拼接** | **43.1 µs** | **贴近真实解析路径** |
| 开启 JIT（tracing） | 42.3 µs | **仅提升 2%** |
| 开启 JIT（function） | 44.7 µs | 无提升 |

**按 4000 路 × 45 帧/s = 180,000 帧/s × 43.1 µs = 7.8 核**——
**正好匹配实测的 8 worker × 93.4% CPU**。这确认了瓶颈就是
**RTMP chunk 重组**，不是内存拷贝。

### 方案 2.1：客户端改用大 chunk —— ❌ 不可行（已验证）

**ffmpeg 不支持设置发送 chunk size**。查 `ffmpeg -h protocol=rtmp` 全部选项：

```
-rtmp_app / -rtmp_buffer / -rtmp_conn / -rtmp_flashver / -rtmp_flush_interval
-rtmp_enhanced_codecs / -rtmp_live / -rtmp_pageurl / -rtmp_playpath
-rtmp_subscribe / -rtmp_swfhash / -rtmp_swfsize / -rtmp_swfurl
-rtmp_swfverify / -rtmp_tcurl / -rtmp_listen / -listen / -tcp_nodelay / -timeout
```

**没有 chunk size 相关参数**。`-flvflags` 也不包含。

> 补充：`New incoming chunk size = 60000` 只影响 ffmpeg 的**接收**方向
> （服务端发给它的数据），不影响它**发送**时使用的 128B chunk。

**因此只能从服务端侧优化。**

### 方案 2.2：服务端 chunk 解析优化（真正的改进点）

代码位置：`src/Rtmp/RtmpChunkHandlerTrait.php::onChunkData()`
和 `src/Rtmp/RtmpPacketTrait.php::onPacketHandler()`

当前每个 128B chunk 的处理成本：

```php
// RtmpChunkHandlerTrait.php:26-40  — 每个 chunk 都要走一遍状态机
case RtmpChunk::CHUNK_STATE_BEGIN:
    if ($stream->has(1)) {
        $stream->tag();                    // ① 记录位置（用于 rollback）
        $header = $stream->readTinyInt();  // ② 读 1 字节
        $stream->rollBack();               // ③ 回滚
        $chunkHeaderLen = RtmpChunk::BASE_HEADER_SIZES[$header & 0x3f] ?? 1;
        $chunkHeaderLen += RtmpChunk::MSG_HEADER_SIZES[$header >> 6];
        $this->chunkState = ...;
    }
```

**逐 chunk 的成本**（128B chunk → 每个 7KB 帧要走 55 次）：
1. `$stream->has(1)` — 边界检查
2. `tag()` / `rollBack()` — 位置记录与回滚（可以合并，先 peek 再读）
3. `readTinyInt()` — 一次函数调用 + 内部字符串索引
4. 数组查表 `BASE_HEADER_SIZES[...]` / `MSG_HEADER_SIZES[...]`
5. 状态机 switch 跳转

**优化清单**（按收益排序）：

| # | 优化 | 做法 | 预期收益 |
|---|---|---|---|
| 1 | **合并 peek+read** | 去掉 `tag()`/`rollBack()` 对，直接用 `ord($buffer[$pos])` 探测 | 中（每 chunk 省 2 次调用） |
| 2 | **chunk 头一次解析** | 用一次 `@unpack('Cfmt/Ccsid', substr(...))` 替代连续 `readTinyInt()` | 中 |
| 3 | **查表改内联常量** | `match($fmt)` 替代数组查表（PHP 8 的 match 编译为跳转表） | 小 |
| 4 | **类型 3 chunk 快速路径** | 默认 128B chunk 下，绝大多数是 `CHUNK_TYPE_3` 续传（只有 1B 头），单独短路 | **大**（55 个 chunk 里 54 个是这个类型） |
| 5 | **`$stream->has()` 合并判断** | 一次判断 `has(chunkHeaderLen + payloadLen)` 而非多次 | 中 |

**第 4 项是关键**：128B chunk 下，一个 7KB 消息 = 1 个 type-0（12B 头）
+ 54 个 type-3（1B 头）。当前每个 type-3 也要完整走状态机判断，
**而它其实只需跳过 1 字节然后拷 payload**。

```php
// 建议的快速路径（伪代码）
if ($fmt === RtmpChunk::CHUNK_TYPE_3 && $p->bytesRead > 0) {
    // 直接续传，无需重新解析 message header
    $n = min($this->inChunkSize, $p->length - $p->bytesRead);
    $p->payload .= $stream->readRaw($n);
    $p->bytesRead += $n;
    return;   // 跳过整个状态机
}
```

**预期总收益：解析 CPU 降 30-50%**，推流容量可从 4000 提升到
5500-6500 路。**工作量 1-2 天，风险中**（需严格回归测试，RTMP
分片重组正确性直接影响播放）。

### 方案 2.3：关闭 crc32（收益很小）

实测 `crc32(7KB) = 0.39 µs/帧`，相对 43.1 µs 的解析开销只有 **0.9%**。

- **收益**：整机 CPU 降 <1%
- **结论**：**优先级最低**，原估计的 15-25% 已被实测否证

### 关于 JIT：实测收益仅 2%

| 配置 | 耗时/帧 |
|---|---|
| 无 JIT | 43.1 µs |
| JIT tracing | 42.3 µs（**-2%**） |
| JIT function | 44.7 µs（更差） |

历史记录的"JIT 降 9%"在这个 chunk 重组路径上**不成立**。不必开启。

### 关于零拷贝（原方案三）

`shmop_write` 实测 **78 GB/s**（1.7 µs/帧），完整 `write()` 仅 0.95 µs/帧，
相对 43.1 µs 的解析开销占 **2.2%**。**用 mmap/FFI 做零拷贝收益极小**，
不建议投入。降级为 P4。

---

## 方案四：客户端配置（无需改服务端，立即生效）

### 4.1 每 ffmpeg 进程 400 路（已验证）

同样 3200 路：

| 配置 | 吞吐 | 达成率 |
|---|---|---|
| 4 进程 × 800 路 | 8.8-10.8 Gbps | 67-83% |
| **8 进程 × 400 路** | **12.0-14.6 Gbps** | **90-109%** |

原因：`use_fifo` 为每路创建 FIFO 线程，800 路时线程调度成为瓶颈。
**已固化到 `ramp_push_linux.sh` 默认值。**

### 4.2 提高 `kernel.shmmni`（若能改）

```bash
sudo sysctl -w kernel.shmmni=65536
```

WSL 返回 `Invalid argument`（只读）。**裸 Linux 主机可试**，能直接
把推流上限从 4096 提升到 65536。这是**成本最低的方案**，先验证目标
部署环境是否可调。

### 4.3 `memory_limit` 提到 4G（已做）

高并发时 `TcpConnection` 接收缓冲积压，1G 会 OOM。已固化到
`start_push_server.sh`。

---

## 方案五：降低单路开销（业务侧）

当前每路 4.151 Mbps 是压测样本设定。若实际业务允许：

| 措施 | 效果 |
|---|---|
| 降低分辨率/码率（如 720p 2 Mbps） | 同 CPU 下路数翻倍 |
| 关闭音频（`-an`） | 省约 3% 码率 |
| 增大 GOP（如 2s → 4s） | GOP 环可更小，内存减半；但首帧延迟增加 |

**收益**：与业务强相关，不改进代码即可提升路数。

---

## 方案六：Timer 合并（消除每连接定时器）

### 问题

每个 RTMP 连接创建 **2 个独立 Timer**（`src/Rtmp/RtmpStream.php` 与
`RtmpInvokeHandlerTrait.php`）：

```php
// RtmpStream.php:207 — 每 5 秒统计一次（纯统计，无业务作用）
$this->dataCountTimer = Timer::add(5, function () {
    $avgTime = $this->frameTimeCount / ($this->frameCount ?: 1);
    $avgPack = $this->frameCount / 5;
    $packPs = (1 / ($avgTime ?: 1));
    $this->frameCount = 0;
    $this->frameTimeCount = 0;
    $this->bytesRead = $this->buffer->connection->bytesRead;
    $this->bytesReadRate = $this->bytesRead / (timestamp() - $this->startTimestamp) * 1000;
    // 注意：logger 那行是注释掉的，这个 Timer 目前不产出任何可见结果
});

// RtmpInvokeHandlerTrait.php:96 — 每 60 秒 ping 保活
$this->pingTimer = Timer::add($this->pingTime, function(){
    $this->sendPingRequest();
});
```

**4000 路时的规模**：

| 项 | 数量 |
|---|---|
| dataCountTimer | 4000 个，每 5 s 触发 = **800 次/秒** |
| pingTimer | 4000 个，每 60 s 触发 = **66 次/秒** |
| 合计回调 | **866 次/秒** |

实测单个 Timer 操作成本：`Timer::add = 2.75 µs`，`Timer::del = 0.04 µs`。
8000 个 Timer 的建立是一次性 22 ms（可忽略），但**持续回调**在
event loop 里串行执行，每次都要遍历内部优先队列定位到期 Timer。

### 方案：改为全局单 Timer + 遍历

**6.1 合并 dataCountTimer（纯统计，收益最直接）**

把每连接的 Timer 换成**一个全局 Timer**，遍历所有连接：

```php
// 每个 ingest worker 启动时注册一次，而非每连接一次
Timer::add(5, function () {
    foreach (MediaServer::getPublishStreams() as $stream) {
        $stream->updateDataStats();   // 原 Timer 回调体抽成方法
    }
});
```

- 4000 路 → 从 4000 个 Timer 变 **1 个**
- 每 5 秒一次遍历 4000 个对象（约 4000 × 0.1 µs = 0.4 ms/5s，可忽略）
- **净收益**：从"800 次/秒独立 Timer 回调"降到"1 次/5 秒 + 遍历"

> **更激进的做法**：这个 Timer 目前只算统计量且**没有任何消费者**
> （logger 被注释）。若确认无人读取 `bytesReadRate` / `frameCount`，
> **直接删除**，收益最大、风险最低。

**6.1b 把 pps / 码率改成上报（推荐替代"删除"）**

统计逻辑本身有价值（能定位单路异常、判断推流质量），
**更好的做法是把它接到现有的 `stats.report` 链路**，让数据真正可用。

**现有上报链路**（`src/Process/IngestProcess.php:44-57`，每 5 秒）：

```php
\Workerman\Timer::add(5, function () {
    $client = MediaServer::$registryClient;
    $stats = MediaServer::getServerStats();
    $client->send('stats.report', [
        'role' => 'ingest',
        'pid' => getmypid(),
        'data' => [
            'publishCount' => $stats['publishCount'],
            'memory' => $stats['memory'],
        ],
    ]);
    // ...
});
```

**改动点**：

1. **`RtmpStream` 按窗口算真实值**（当前公式有 bug：`bytesReadRate`
   用的是**累计**字节除**累计**时长，不是瞬时速率）：

```php
// 窗口起始基线
private int $windowBaseBytes = 0;
private float $windowBaseTime = 0.0;
public int $windowPackets = 0;
public float $packetsPerSec = 0.0;
public int $bitrateBps = 0;

// Timer 回调
$this->dataCountTimer = Timer::add(5, function () {
    $now = microtime(true);
    $elapsed = $now - $this->windowBaseTime;
    if ($elapsed <= 0) return;

    $curBytes = $this->buffer->connection->bytesRead;
    $this->packetsPerSec = $this->windowPackets / $elapsed;
    $this->bitrateBps = (int)(($curBytes - $this->windowBaseBytes) * 8 / $elapsed);

    $this->windowPackets = 0;
    $this->windowBaseBytes = $curBytes;
    $this->windowBaseTime = $now;
});
```

2. **`MediaServer::listPushStream()` 带上统计**（或新增方法）：

```php
static public function listPushStreamStats(): array
{
    return array_map(fn($s) => [
        'path' => $s->getPublishPath(),
        'pps' => round($s->packetsPerSec, 1),
        'bitrateBps' => $s->bitrateBps,
    ], array_values(self::$publishStream));
}
```

3. **`IngestProcess` 上报时带上逐流统计**：

```php
'data' => [
    'publishCount' => $stats['publishCount'],
    'memory' => $stats['memory'],
    'totalBitrateBps' => array_sum(array_column($streams, 'bitrateBps')),
    'streams' => $streams,   // 逐流 pps / 码率
],
```

4. **消费侧**：`AdminApiProxy::syncQuery()` 已能聚合 `$reply['stats']`，
   增加 `totalBitrateBps` 与 `streams` 的透出即可（admin API
   `getServerStats` 返回）。

**收益**：

| 项 | 值 |
|---|---|
| 从"算了没人用"变成**可观测指标** | 可发现单路卡顿、码率异常、客户端限速 |
| 可替代压测时的外部吞吐测量 | 服务端自报数据，不依赖回环字节口径 |
| CPU 成本 | 与现在**相同**（公式更简单，反而略降） |

**注意事项**：

- 上报体积：4000 路 × 约 60 字节 = **240 KB / 5 秒 / worker**，
  8 worker 约 384 KB/5s。若嫌大，可只报聚合值 + Top-N 异常流
- 需同步更新 `docs/` 里的 admin API 文档
- 与 6.1 的「全局单 Timer」不冲突：可先做全局 Timer，再在其中结算并上报

**6.2 合并 pingTimer**

ping 保活可以按需分级：

| 做法 | 说明 |
|---|---|
| **A. 全局 Timer 扫描** | 1 个 Timer 每秒检查"哪些连接超过 60s 未 ping"，只给这些发 | 
| **B. 加随机偏移** | `Timer::add(60 + rand(0,10), ...)` 打散 4000 个 Timer 的唤醒时刻 |
| **C. 提高间隔** | 60s → 120s，回调次数减半（需确认对端超时容忍度） |

推荐 **A**：4000 个 Timer → 1 个，且能精确控制何时发、发多少。

```php
Timer::add(1, function () {
    $now = time();
    foreach (MediaServer::getPublishStreams() as $stream) {
        if ($now - $stream->lastPingAt >= 60) {
            $stream->sendPingRequest();
            $stream->lastPingAt = $now;
        }
    }
});
```

### 收益评估（诚实）

| 项 | 实测/估算 |
|---|---|
| Timer 单次回调（含浮点运算） | ~1-3 µs |
| 866 次/秒 × 2 µs | **~1.7 ms/秒 = 0.17% 单核** |
| 分摊到 8 worker | **可忽略** |

**结论：Timer 合并对 CPU 的直接收益很小（<1%）**，因为 866 次/秒的
回调量相对 180,000 帧/秒的解析量微不足道。

**但它仍有价值**，理由不是 CPU：

1. **减少 event loop 中的 Timer 数量**（8000 → 2/worker），
   降低优先队列操作开销，让帧处理更少被打断
2. **消除统计 Timer 的纯浪费**（当前它算了却没人用）
3. **代码更简单**：连接的生命周期管理少一个 Timer 开关

**建议**：作为**低风险清理**顺手做（P2），不要指望它显著提升容量。
优先级排在 type-3 chunk 快速路径之后。

---



| 优先级 | 方案 | 收益 | 工作量 | 风险 |
|---|---|---|---|---|
| **P0** | 4.2 验证 `shmmni` 可否调高 | 上限 4096→65536 | 0.1 天 | 无 |
| **P0** | 4.1 / 4.3 客户端配置（已固化） | 吞吐 +20-30% | 已完成 | 无 |
| **P1** | 2.2-④ type-3 chunk 快速路径 | **解析 CPU 降 30-50%** | 1 天 | 中 |
| **P1** | 2.2-①~③ chunk 头解析合并 | 额外降 10-15% | 1 天 | 中 |
| **P2** | 一 单段多流 | 绕开 4096 上限 | 2-3 天 | 中高 |
| **P2** | 六 Timer 合并（含删无用统计 Timer） | **CPU <1%，但代码更简单** | 0.5 天 | 低 |
| **P2** | 六 6.1b pps/码率改成上报 | 数据可用（可观测性） | 0.5 天 | 低 |
| **P2** | 五 业务侧降码率 | 路数翻倍 | 业务决策 | 无 |
| **P3** | 2.3 关闭 crc32 | CPU 降 <1% | 0.5 天 | 低 |
| **P4** | 零拷贝（mmap/FFI） | 极小（write 仅占 2%） | 1-2 周 | 高 |
| — | ~~2.1 客户端大 chunk~~ | **不可行**（ffmpeg 不支持） | — | — |
| — | ~~JIT~~ | **仅 2%**（实测，原以为 9%） | — | — |

**建议路径**：

1. **P0**（0.1 天）：确认目标环境 `kernel.shmmni` 能否调高。
   若能，直接解决 4000 路上限，比任何代码改动都划算。
2. **P1**（2 天）：实现 type-3 chunk 快速路径。这是**唯一能显著降低
   推流 CPU** 的手段（解析占 93.4% CPU 的绝大部分）。
3. **P2**：若业务需 >4000 路且 shmmni 不可调，做单段多流。
4. **P2**：顺手做 Timer 合并——不指望提升容量，但能减少 8000 个
   Timer、删掉无用的统计逻辑，属低风险清理。
   **更推荐 6.1b**：把 pps/码率接到 `stats.report` 上报链路，
   让统计真正可用（可观测性），同时修正现有公式 bug
   （`bytesReadRate` 用的是累计值除累计时长，不是瞬时速率）。
5. **不做**：零拷贝、JIT、关 CRC —— 实测收益都 <3%。

---

## 附：当前架构数据流与实测开销分布

```
ffmpeg ──RTMP(128B chunk)──> ingest worker
                    │
                    ├─ chunk 状态机（每帧 55 次，43.1 µs）★ 瓶颈，占 ~95%
                    │    ├─ type-0：解析 message header（每帧 1 次）
                    │    └─ type-3：仅 1B 头续传（每帧 54 次）← 优化重点
                    ├─ AMF0 / FLV tag 解析
                    ├─ 构造 VideoFrame/AudioFrame
                    ├─ crc32(7KB) = 0.39 µs/帧            ← 仅 0.9%
                    ├─ pack(header)
                    └─ shmop_write(7KB) = 0.12 µs/帧      ← 仅 0.3%
                              │
                    ┌─────────┴──────────┐
                    ▼                    ▼
              play worker (读 shm)   record worker
                    │
                    ├─ shmop_read（78 GB/s，极快）
                    └─ 组 chunk → socket send
```

### 关键量化结论

| 环节 | 每帧耗时 | 占 43.1 µs 的比例 |
|---|---|---|
| **chunk 重组（状态机）** | **~41 µs** | **~95%** |
| crc32 | 0.39 µs | 0.9% |
| shmop_write | 0.12 µs | 0.3% |
| shmop_read（读段头） | 0.03 µs | 0.07% |

按 4000 路 × 45 帧/s = 180,000 帧/s：

```
180,000 × 43.1 µs = 7.76 核
实测 8 worker × 93.4% = 7.47 核  ✓ 吻合
```

**这解释了为什么推流 CPU 是拉流的 4.4 倍**：play 侧只做 shm 读 + 转发
（不解析任何协议），ingest 侧要完整解 RTMP chunk。

**也否证了"内存拷贝是瓶颈"的初始假设**：拷贝相关（crc32 + shmop）
合计仅占 1.2%，真正的瓶颈是 PHP 用户态的 chunk 状态机。


