# 基准测试流程

本文是 media-server 压测的完整操作流程：环境准备 → 执行 → 指标口径 → 常见问题。

> 所有压测都在 **WSL2（Ubuntu 24.04）** 内执行：
> - **推流**：Linux ffmpeg `-f tee -use_fifo 1`（建议每进程 150 路）
> - **拉流**：srs-bench `sb_rtmp_load`（协程，单进程 5000 并发）
>
> 服务端和客户端都在 WSL 内，走 `127.0.0.1`，不受 Windows 命令行
> 长度（32767 字符）和 WSL interop 的影响。

## 一、环境准备

### 1.1 硬件与软件基线

| 项 | 值 |
|---|---|
| CPU | AMD Ryzen 9 9900X（12 物理核 / 24 线程） |
| 内存 | 31 GB（WSL 可用约 30 GB） |
| OS | WSL2 Ubuntu 24.04 |
| PHP | 8.3.6 CLI |
| 扩展 | `event` 3.2.0（PECL 编译）、`sockets`、`shmop` |
| 推流样本 | `tests/bench/samples/1080p30_4m.flv`（1080p30 / 4096 kb/s / 30 秒） |

### 1.2 安装依赖

```bash
# PHP 扩展（Ubuntu 无 php-event 包，需 PECL 编译）
sudo apt-get install -y php8.3-cli php8.3-dev php8.3-sockets php8.3-shmop \
    libevent-dev unzip build-essential ffmpeg
sudo pecl install event      # 编译 event 3.2.0
echo "extension=event.so" | sudo tee /etc/php/8.3/cli/conf.d/20-event.ini

# 验证
php -m | grep -E 'event|sockets|shmop'
```

### 1.3 srs-bench 工具（拉流压测）

工具二进制已放在 `tests/bench/tools/st-load/objs/`：

| 文件 | 用途 |
|---|---|
| `sb_rtmp_load` | 拉流压测（本流程使用） |
| `sb_rtmp_load_fast` | 快速拉流变体 |
| `sb_rtmp_publish` | 推流（**不适用**，见 RESULTS.md「已弃用的压测工具」） |

如需重新编译（老代码在新 gcc 下需两处修补）：

```bash
export http_proxy=http://<host>:<port> https_proxy=http://<host>:<port>
git clone -b master https://github.com/ossrs/srs-bench.git && cd srs-bench
# 1) configure 里给 http-parser 的 Makefile 去掉 -Werror
sed -i '/CFLAGS_FAST =.*CFLAGS_DEBUG/a\        $SED "s/-Werror//g" Makefile &&' configure
find . -type f \( -name "*.sh" -o -name "configure" \) -exec sed -i 's/\r$//' {} \;
./configure && make -j4
# 2) 若 htl_core_log.cpp 报 localtime 未声明，加 #include <ctime>
```

### 1.4 生成测试样本

```bash
# 1080p30 / 4096 kb/s / 30 秒
ffmpeg -f lavfi -i testsrc2=size=1920x1080:rate=30 -f lavfi -i sine=frequency=440 \
    -t 30 -c:v libx264 -preset veryfast -b:v 4096k -c:a aac -b:a 128k \
    tests/bench/samples/1080p30_4m.flv
```

### 1.5 确认测试机没有其他重负载

```bash
uptime          # load average 应接近 0
free -h         # 可用内存充足
ps aux --sort=-%cpu | head -10
```

## 二、执行步骤

### 2.1 推流容量（ingest 进程数扫描）

```bash
cd /mnt/f/work-data/media-server

# ingest=8，每个 ffmpeg 150 路，爬坡到 6400
# 说明：150 路/ffmpeg 是 2026-12-03 重新校准后的客户端口径；
#       400 路/ffmpeg 会把 admin 单路码率拖低到约 3.2Mbps（p50），
#       150 路时稳态 p50 接近样本理论码率 4.16Mbps。
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

脚本流程：投递一批 → 等实际注册数达标 → 固定 5s 窗口采样 CPU →
平均 CPU 连续 ≥80% 维持 30s 判定饱和 → 停止加压 → 稳态 40s（同时测吞吐）。

**关键**：每个 ffmpeg 进程建议 **150 路**。1600 路时每进程 400 路会让
admin 单路 p50 掉到约 3.2Mbps；降到 150 路时稳态 p50 接近 3.9Mbps，
更接近样本理论码率。800 路/进程更差（吞吐只有 67-83%）。

### 2.2 拉流容量（play 进程数扫描）

```bash
# play=8，固定 6000 路，2 个 sb_rtmp_load 进程
bash tests/bench/hold_pull.sh 8 6000 60 2
```

脚本流程：启动服务 → 1 路 ffmpeg 推流作源 → N 个 `sb_rtmp_load` 拉流 →
等建满 → 稳态每 10s 采样 CPU 与连接保持率。

### 2.3 不绑核对照

去掉 `MP_CPU_AFFINITY=1` 即为不绑核（由 OS 调度）。用于对比绑核收益，
或进程数超过物理核数时的场景。

### 2.4 超载判定（重要）

**CPU 到 100% 只是容量边界，不等于超载。** 真正超载看延迟与保持率：

- 连接保持率掉出 100%
- 新连接首帧延迟劣化（如 8ms → 1000ms）
- 出现 `Connection reset by peer` / PHP 内存不足

## 三、指标口径

### 3.1 CPU：进程自身，不是系统

```bash
# proc_stats.sh 读 /proc/<pid>/stat 的 utime+stime
cpu_seconds=$(awk '{print ($14+$15)/100}' /proc/<pid>/stat)
# 差分：Δcpu_seconds / Δwall * 100
```

- `100%` = 用满 **1 个核**
- **只统计该进程**，与机器上其他程序无关
- 必须用**固定窗口差分**（先读基线 → sleep 固定时长 → 再读），
  否则中间插入的等待时间会污染计算（曾出现 3685% 的虚高）

**为什么按进程算**：单线程事件循环只用一个核；用「系统总占用」时，
24 核机器上 100% 会被稀释成 4%，看不出问题。

### 3.2 内存：RSS

读 `/proc/<pid>/status` 的 `VmRSS`，单位 KB。用绝对值而非百分比。

### 3.3 连接保持率

`实际保持数 / 目标数`，目标 100%。

- 推流：服务端日志 `grep -c "add publisher"`
- 拉流：admin API `getPlayStreamCount`

> 高并发推流时 admin API 可能返回空（notify 广播淹没同步查询），
> 推流计数改用服务端日志更可靠。

### 3.4 吞吐（核心指标）

**为什么必须测**：注册成功 ≠ 数据流转。曾出现"4800 路注册成功但吞吐只有
理论值 5%"的假象——`shm` 段数触顶后连接还在，数据完全写不进去。

**测量方法**：读回环接口的字节计数，按整个稳态周期的累计值计算：

```bash
# 推流：读 lo 的 rx_bytes（服务端接收）
# 拉流：读 lo 的 tx_bytes（服务端发送）
b0=$(cat /sys/class/net/lo/statistics/rx_bytes); t0=$(date +%s%N)
sleep $STEADY_SEC
b1=$(cat /sys/class/net/lo/statistics/rx_bytes); t1=$(date +%s%N)
# 吞吐 = (b1-b0)*8 / (t1-t0)，单位 bps
```

**关键**：
- 必须用**累计平均**，不能用 1 秒瞬时采样——会撞上 GOP 突发导致
  达成率虚高到 118%
- 必须记录**真实墙钟耗时**（`date +%s%N`），不能假设 `sleep 1` 正好 1 秒
- **口径差异（未完全解决）**：回环字节数比 ffmpeg 自报的 FLV 输出码率
  高约 3-5%。单路 60 秒受控实验：

  | 口径 | 值 |
  |---|---|
  | 回环 `lo` 字节 | 4.3808 Mbps |
  | ffmpeg 自报 FLV 输出 | 4.1645 Mbps |
  | 差 | +5.19% |

  已排除回环双计（只读 `rx_bytes` 单侧）、TCP/IP 头（MSS 65KB，约 0.06%）、
  chunk 头（ffmpeg 推流用默认 128B chunk，约 1%）、muxing overhead（0.26%）。
  **剩余约 4% 尚未定位**。因此测出的"达成率"可能略超 100%，
  应把它当作口径差异，用**实测 Gbps 绝对值**作为能力指标。

### 3.5 时延：PTS 对齐（⚠️ 精度不足）

推流端与拉流端各输出「帧 PTS + 当时墙钟」，对同一 PTS 取墙钟差。

**关键参数（容易搞反，加错 PTS 会归零）**：

| 端 | 参数 | 说明 |
|---|---|---|
| 推流 | `-progress <file>`，**不加** `-copyts` | `out_time_us` 才是原始 PTS |
| 拉流 | `-vf showinfo`，**必须加** `-copyts` | `pts_time` 才是原始 PTS |

`-progress` 与 `showinfo` 对 `-copyts` 的反应**相反**。踩过的坑：
不加对参数，拉流端 PTS 从 0 开始，与推流端永远对不上，
算出的"延迟"是推流已运行的时长（实测 30 秒）。

**⚠️ 精度限制**：

| 限制 | 影响 |
|---|---|
| PTS 帧粒度 33ms | 小于 1 帧的差异测不出 |
| `-progress` 粒度 20ms | 推流端时间戳有 ±10ms 抖动 |
| 两端各自起进程采样 | 采集时刻不同步 |
| 出现负值 | 物理不可能，说明噪声已覆盖真实值 |

**因此这组数据只能用于检测数量级劣化**（如 8ms → 1023ms 的排队现象），
**不能用于对比细微差异**。

## 四、数据采集与校验

### 4.1 必须校验的三件事

1. **连接确实建满**：推流数 vs 目标数、拉流保持率
2. **CPU 计算窗口干净**：采样窗口内不能夹等待
3. **服务端无异常**：`grep -iE "error|warn|fatal"` 服务端日志

### 4.2 结果落盘

`tests/bench/results/*.json`（历史结果），新结果直接记录进 RESULTS.md。

## 五、常见问题

### 5.1 建连慢（几路/秒）

ffmpeg tee 默认单线程串行建连。加 `-use_fifo 1`（已内置在脚本）。

### 5.2 某个 slave 失败拖垮整个 tee

加 `onfail=ignore`（已内置）：`[f=flv:onfail=ignore]rtmp://...`。

### 5.3 PHP 内存不足

高并发推流时 `TcpConnection` 接收缓冲积压，1G 限制会爆。
压测启动脚本已设为 4G。

### 5.4 文件描述符不足

WSL 默认 `ulimit -n 1024`。压测脚本启动前已 `ulimit -n 65536`。

### 5.5 CPU 数据虚高（如 3685%）

采样基线与读值之间夹了等待（建连等待），却除以固定窗口长度。
修复方法：采样前重置基线，只算固定窗口内的增量。

### 5.6 绑核在进程数超过物理核时不生效

`physical_cpu_cores()` 只有 12 个物理核代表线程。已修复为
`index %= count($cores)` 循环复用（20 进程 → 每核 1-2 个）。

## 六、快速复现清单

```bash
# 0. 前置检查
php -m | grep -E 'event|sockets|shmop'

# 1. 推流（ingest=8，每 ffmpeg 150 路；旧 400 路口径仅作历史参考）
cd /mnt/f/work-data/media-server
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400

# 2. 拉流（play=8，固定 6000 路）
bash tests/bench/hold_pull.sh 8 6000 60 2

# 3. 不绑核对照（去掉 MP_CPU_AFFINITY）
bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```