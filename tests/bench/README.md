# 性能基准测试套件

## 文档

| 文档 | 内容 |
|---|---|
| [PROCEDURE.md](./PROCEDURE.md) | 完整测试流程：环境准备、执行步骤、指标口径、常见问题 |
| [RESULTS.md](./RESULTS.md) | 实测结果与分析（中文） |
| [RESULTS_EN.md](./RESULTS_EN.md) | Results and analysis (English) |

## 场景脚本

全部为 Linux shell 脚本，在 WSL2 内执行。

| 脚本 | 内容 | 主要指标 |
|---|---|---|
| **ramp_push_linux.sh** | **推流爬坡**（Linux ffmpeg `-f tee -use_fifo 1`，建议 150 路/进程；旧 400 路口径会让客户端调度拖低单路码率） | 推流容量、稳态 CPU |
| **hold_pull.sh** | **拉流固定并发**（srs-bench `sb_rtmp_load`） | 保持率、稳态 CPU |
| **quality_s0_s2.sh** | **视频质量 S0/S2**（低并发校准、同路高并发拉流） | 解码错误、fps、帧数、保持率 |
| **quality_s1_s3.sh** | **视频质量 S1/S3**（并发推流抽样、多流多播+慢连接） | 前/中/后路径质量、慢连接隔离 |
| **quality_s4.sh** | **视频质量 S4**（共享内存环满边界） | 环满告警、解码错误 |
| **quality_h265.sh** | **H.265 质量专项**（legacy FLV codecId=12 / h0-h2） | HEVC 编码识别、序列头恢复、解码错误 |
| **run_quality_suite.sh** | **质量测试总入口** | `fast` / `full` 两套预设 |
| **lib/quality_common.sh** | 质量脚本共享函数 | — |
| **lib/proc_stats.sh** | 按角色读取 worker 的 CPU/RSS | — |
| **lib/start_push_server.sh** | 启动纯推流服务端（playCount=0） | — |
| **lib/start_pull_server.sh** | 启动推拉服务端（ingest=1, play=N） | — |

## 快速开始

```bash
cd /mnt/f/work-data/media-server

# 1. 推流：ingest=8，每个 ffmpeg 150 路，爬坡到 6400
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400

# 2. 拉流：play=8，固定 6000 路，2 个客户端进程
bash tests/bench/hold_pull.sh 8 6000 60 2

# 3. 不绑核对照（去掉 MP_CPU_AFFINITY）
bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

## 压测架构

- **服务端**：Workerman 原生多进程（`php start.php start`），
  control / ingest / play / admin 各为单用途进程，`reusePort` 共享端口
- **客户端**：
  - 推流用 Linux ffmpeg，`-use_fifo 1` 让每个输出 slave 独立线程建连，
    `onfail=ignore` 保证单路失败不拖垮整个 tee
  - 拉流用 srs-bench `sb_rtmp_load`（state-threads 协程，单进程 5000 并发）
- **绑核**：`MP_CPU_AFFINITY=1` 时按物理核分配（control→core0，
  ingest→core2,4,...，客户端→剩余核）；进程数超物理核数时循环复用

## 前置准备

### 1. PHP 与扩展

```bash
sudo apt-get install -y php8.3-cli php8.3-dev php8.3-sockets php8.3-shmop \
    libevent-dev unzip build-essential ffmpeg
sudo pecl install event
echo "extension=event.so" | sudo tee /etc/php/8.3/cli/conf.d/20-event.ini
php -m | grep -E 'event|sockets|shmop'
```

### 2. srs-bench 工具

二进制已在 `tests/bench/tools/st-load/objs/`（`sb_rtmp_load` 等），
编译方法见 [PROCEDURE.md](./PROCEDURE.md) 1.3。

### 3. 测试样本

`tests/bench/samples/1080p30_4m.flv`（1080p30 / 4096 kb/s / 30 秒）。
生成命令见 [PROCEDURE.md](./PROCEDURE.md) 1.4。

## 目录

```
tests/bench/
├── ramp_push_linux.sh        推流爬坡（Linux ffmpeg + use_fifo）
├── hold_pull.sh              拉流固定并发（sb_rtmp_load）
├── lib/
│   ├── proc_stats.sh         读 worker CPU/RSS
│   ├── start_push_server.sh  启动纯推流服务端
│   └── start_pull_server.sh  启动推拉服务端
├── tools/st-load/objs/       srs-bench 二进制
├── samples/                  测试样本
├── results/                  历史结果（json）
├── PROCEDURE.md              完整测试流程
├── RESULTS.md                结果与分析（中文）
└── RESULTS_EN.md             结果与分析（英文）
```

## 指标定义

### CPU

按**进程自身**计算：读 `/proc/<pid>/stat` 的 utime+stime，固定窗口差分。

- `100%` = 用满 1 个核
- 必须用固定窗口（先读基线 → sleep → 再读），避免等待期污染

### 内存

`/proc/<pid>/status` 的 `VmRSS`，单位 KB。

### 连接保持率

`实际保持数 / 目标数`。推流用服务端日志 `add publisher` 计数，
拉流用 admin API `getPlayStreamCount`。

> 高并发推流时 admin API 可能返回空（notify 广播淹没同步查询），
> 推流计数必须用服务端日志，不能依赖 API。

### 吞吐（核心指标）

**为什么必须测**：注册成功 ≠ 数据流转。曾出现 4800 路注册成功但吞吐
只有理论值 5% 的假象——`shm` 段数触顶后连接还在，数据完全写不进去。

**测量方法**：读回环接口字节计数，按整个稳态周期累计计算。

```bash
# 推流：读 lo 的 rx_bytes（服务端接收）
# 拉流：读 lo 的 tx_bytes（服务端发送）
b0=$(cat /sys/class/net/lo/statistics/rx_bytes); t0=$(date +%s%N)
sleep $STEADY_SEC
b1=$(cat /sys/class/net/lo/statistics/rx_bytes); t1=$(date +%s%N)
# 吞吐 = (b1-b0)*8 / (t1-t0)
```

**必须注意的三个坑**：

| 坑 | 现象 | 正确做法 |
|---|---|---|
| 用 1 秒瞬时采样 | 撞上 GOP 突发，达成率虚高到 118% | 用整段稳态累计平均 |
| 假设 `sleep 1` = 1 秒 | 未校正窗口导致虚高 | 记录真实墙钟（`date +%s%N`） |
| 用文件元数据当理论值 | 低估约 0.3% | 用 ffmpeg 自报的 FLV 输出码率 |

**口径差异（未完全解决）**：回环字节比 ffmpeg 自报 FLV 输出高约 3-5%。
单路 60 秒受控实验：`lo` = 4.3808 Mbps，ffmpeg = 4.1645 Mbps（+5.19%）。

已排除：回环双计（只读单侧）、TCP/IP 头（0.06%）、chunk 头（约 1%，
ffmpeg 推流用默认 128B chunk）、muxing overhead（0.26%）。
**剩余约 4% 未定位**。因此达成率可能略超 100%，应作为口径差异看待，
**用实测 Gbps 绝对值作为能力指标**。

### 时延

PTS 对齐法，精度约 33ms（帧粒度），只适合检测数量级劣化。
详见 [PROCEDURE.md](./PROCEDURE.md) 3.5。

## 已知限制

| 限制 | 说明 |
|---|---|
| 每 ffmpeg 400 路 | 推到 800 路时 FIFO 线程调度成为客户端瓶颈（吞吐降到 67-83%） |
| 推流上限 4000 路 | 受 `kernel.shmmni=4096` 限制（每路一个 2.26 MB 段） |
| 吞吐口径偏高 3-5% | 回环字节 vs FLV 输出码率差异，约 4% 未定位 |
| 需要高 ulimit | 脚本已设 `ulimit -n 65536` |
| 需要足够内存 | 压测服务端 `memory_limit=4G`（高并发接收缓冲） |