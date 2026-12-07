# 24 小时大规模稳定性测试方案

## 1. 目标

验证服务端在长期高负载下的稳定性与媒体质量：

- 持续推流：1000 路 H.264 + 1000 路 H.265，24 小时不掉线
- 循环播放：每 30 分钟切换一轮，A/B 交替
  - A 轮：200 路 H.264 + 100 路 H.265
  - B 轮：100 路 H.264 + 200 路 H.265
- 质量采样：每轮额外起 1 路 H.264 + 1 路 H.265，各录 1 分钟分析质量
- 资源监控：全程记录 CPU、内存、网卡、各 worker RSS/CPU

总计 48 轮（24h / 30min）。

## 2. 关键约束

> 这些约束来自现有压测脚本的经验（见 `quality_h265.sh`、`hold_push.sh`），必须在实现前确认。

| 项 | 说明 |
|---|---|
| 共享内存 | 每路约 2.37MB（默认 GOP 环 2MB + 帧索引 200×40B + 段头）；2000 路约 **4.7GB**，需确保可用内存充足 |
| arena 布局 | `slotsPerArena=64`，2000 路需约 32 个 arena 段 |
| 文件句柄 | `ulimit -n 65536`，2000 路连接 + 播放客户端 |
| 客户端 CPU | H.265 必须预编码源 + `-c copy` 分发；实时编码 2000 路会让客户端先成为瓶颈 |
| H.265 序列头 | 多进程同时 `-re` 读同一源文件会错过开头的 hvcC，导致 `hasVideo=false`；每路用独立文件副本（硬链接） |
| 日志膨胀 | 24h 服务端日志可能达数 GB，只保留 error 级别并定时轮转 |

## 3. 总体架构

```mermaid
graph TB
    subgraph 编排层[编排层 stability_24h.sh]
        SCHED[轮次调度<br/>48轮 × 30min]
    end
    subgraph 推流层
        SRC[预编码源<br/>h264_source.flv<br/>h265_source.flv]
        TEE[ffmpeg tee × N<br/>每进程 200 路 -c copy]
        SRC --> TEE
    end
    subgraph 服务端
        SVR[Workerman<br/>8 ingest + 8 play]
    end
    subgraph 播放层
        LOAD[sb_rtmp_load<br/>按 A/B 模式分散到不同流]
    end
    subgraph 采样层
        Q[质量样本<br/>每轮 2 路 × 1min]
        M[资源采样<br/>10s 间隔]
    end
    TEE --> SVR
    LOAD --> SVR
    SVR --> Q
    SCHED --> LOAD
    SCHED --> Q
    M --> SVR
```

## 4. 时间线

```mermaid
gantt
    title 24 小时稳定性测试（每 30 分钟一轮）
    dateFormat HH:mm
    axisFormat %H:%M
    section 推流
    2000 路持续推流           :done, push, 00:00, 24h
    section 播放
    A 轮: 200H264+100H265    :a1, 00:00, 30m
    B 轮: 100H264+200H265    :b1, 30m, 30m
    A 轮                      :a2, 01:00, 30m
    B 轮                      :b2, 01:30, 30m
    section 质量采样
    每轮 2 路 × 1min          :q1, 00:10, 1m
    每轮 2 路 × 1min          :q2, 00:40, 1m
```

每轮内部时序：

| 时刻 | 动作 |
|---|---|
| T+0min | 切换播放负载（A 或 B），停旧客户端、起新一批 `sb_rtmp_load` |
| T+2min | 等播放稳定 |
| T+10min | 起 2 路质量流（同 path 重推），录 1 分钟 |
| T+11min | 质量分析（ffprobe 帧率/解码错误/编码一致性/序列头唯一性） |
| T+11~29min | 持续资源采样，等待下一轮 |
| T+29min | **轮次结束前 admin 接口巡检** |
| 每轮开始/结束 | **admin 接口数据快照（详见 5.6）** |
| 每 10s | 采集整机 CPU/内存/网卡 + 各 worker RSS/CPU |

## 5. 各层详细设计

### 5.1 源准备（测试前一次性）

复用 `quality_h265.sh` 的经验：绝不实时编码 2000 路。

- H264 源：`tests/bench/samples/1080p30_4m.flv`（已存在）
- H265 源：预编码一份 `h265_source.flv`
  ```bash
  ffmpeg -y -stream_loop -1 -i 1080p30_4m.flv -t 180 \
    -c:v libx265 -preset ultrafast \
    -x265-params log-level=none:keyint=60:min-keyint=60:scenecut=0:bframes=0 \
    -b:v 4M -c:a aac -b:a 128k -f flv h265_source.flv
  ```
- 为每路推流进程创建独立源文件副本（硬链接 `ln`，避免重复占磁盘）

### 5.2 推流（2000 路）

用 `ffmpeg tee` 分发，每进程 200 路，共 10 个进程：

```bash
ffmpeg -re -stream_loop -1 -i src.flv -c copy \
  -f tee -use_fifo 1 -map 0 \
  "[f=flv:onfail=ignore]rtmp://127.0.0.1:11935/live/h264_0|...|rtmp://.../h264_199" &
```

- 路径：`live/h264_0..999`、`live/h265_0..999`
- 错峰建连：每路间隔 1s（避免序列头竞争）
- 用 `taskset` 把 ffmpeg 绑到不同物理核，避免客户端抢占服务端 CPU
- 建满判定：admin API `listPushStream` 达到 2000 路

### 5.3 播放（A/B 交替，300 路）

用 `sb_rtmp_load`：

| 模式 | H264 播放 | H265 播放 | 分散策略 |
|---|---|---|---|
| A | 200 路 | 100 路 | H264 分散到 `h264_0..99`（每流 2 个），H265 分散到 `h265_0..99`（每流 1 个） |
| B | 100 路 | 200 路 | H264 每流 1 个，H265 每流 2 个 |

不能 200 个客户端全播同一路——要分散到不同流，覆盖更多 shm 段和 worker。

### 5.4 质量采样（每轮 2 路 × 1min）

每轮起 2 路额外质量流：

- 路径固定 `live/quality_h264`、`live/quality_h265`（**故意同 path 重推**，覆盖"重推清槽"逻辑）
- 录制：`ffmpeg -i rtmp://127.0.0.1:11936/live/quality_h264 -t 60 -c copy -f flv sample.flv`
- 分析：复用 `qual_analyze_samples`，补充：
  - 编码一致性：H264 流必须 `h264`，H265 流必须 `hevc`，不串轨
  - 序列头唯一性：首 10 个 tag 内序列头恰好 1 个
  - 首帧延迟：从连接到第一个 I 帧的时间

### 5.5 资源监控（10s 采样）

每 10 秒写入 `$OUTDIR/resources.csv`：

| 指标 | 来源 |
|---|---|
| 整机 CPU% | `/proc/stat` 差分 |
| 整机内存 used/free/buffers | `/proc/meminfo` |
| 各 worker RSS/CPU | `tests/bench/lib/proc_stats.sh` |
| 网卡 in/out（lo + eth0） | `/proc/net/dev` 差分 |
| 活跃推流/播放数 | admin API（每分钟） |

每分钟聚合成摘要（avg/p95/max），24h 共 1440 条摘要 + 8640 条原始采样。

### 5.6 Admin 接口巡检（每轮前后）

每轮**开始时**和**结束时**各做一次完整 API 健康检查，确认管理接口在持续高负载下依然可用、数据正确。

检查项与判定：

| API | 检查内容 | 判定 |
|---|---|---|
| `login` | 能拿到 token | 非空 token |
| `getServerStats` | 返回字段完整、数值合理 | `publishCount`/`playCount`/`memory`/`cpuPercent`/`nics` 存在；`publishCount≈2000`；`playCount` 与本轮模式一致 |
| `listPushStream` | 路数正确、编码分布正确 | 返回 2000 条；H264=1000、H265=1000；无 `videoCodecName` 为空 |
| `getPlayStreamCount` | 播放数正确 | 总数≈本轮目标（A=300、B=300）；编码分布符合 A/B 模式 |
| `getSettings` | 配置可读 | 返回 recorder / admin 配置 |
| `listRecordFiles` | 录像索引可读 | 返回数组（record=0 时为空也正常） |
| WS `/ws/admin` | 握手 + 首帧 snapshot | 101 且收到 `type=snapshot` |

采集内容写入 `$OUTDIR/rounds/round_NNN_{mode}/admin_check_start.json` / `admin_check_end.json`：

```json
{
  "phase": "start",
  "round": 1,
  "mode": "A",
  "timestamp": "2026-12-04T23:40:00+08:00",
  "checks": {
    "login": { "ok": true, "latency_ms": 12 },
    "getServerStats": { "ok": true, "latency_ms": 8, "publishCount": 2000, "playCount": 300,
                        "cpuPercent": 45, "memory": 12345678, "nics": 2 },
    "listPushStream": { "ok": true, "latency_ms": 35, "count": 2000,
                        "codecs": { "H264": 1000, "H265": 1000 }, "emptyCodec": 0 },
    "getPlayStreamCount": { "ok": true, "latency_ms": 10, "total": 300 },
    "getSettings": { "ok": true, "latency_ms": 5 },
    "listRecordFiles": { "ok": true, "latency_ms": 6, "count": 0 },
    "wsSnapshot": { "ok": true, "latency_ms": 20, "type": "snapshot" }
  },
  "all_ok": true,
  "alerts": []
}
```

异常判定：

- 任一 API 超时（>3s）、HTTP 非 200、JSON 解析失败、字段缺失 → `all_ok=false`，写入 `alerts.log`
- `publishCount` 明显偏离 2000（阈值 ±1%）→ 告警
- `playCount` 与本轮目标偏离 >10% → 告警
- `listPushStream` 编码分布不符（H264/H265 不是 1000/1000）→ 告警
- API 延迟趋势：记录每次 `latency_ms`，若某 API 的 max 超过首轮基线 3 倍 → 告警（可能 admin 进程阻塞或 control 积压）

这 96 份快照（48 轮 × start/end）能区分：
- 是服务端整体负载升高导致 API 变慢
- 还是某轮特定的流状态异常导致数据不对
- 还是 admin/control 进程本身出现泄漏/卡死

## 6. 目录结构

```
tests/bench/results/stability_24h_YYYYMMDD_HHMMSS/
├── config.sh                 # 本次参数
├── run.log                   # 编排日志
├── resources.csv             # 10s 原始采样
├── resources_summary.csv     # 1min 聚合
├── rounds/
│   ├── round_001_A/
│   │   ├── admin_check_start.json   # 轮次开始 API 巡检
│   │   ├── admin_check_end.json     # 轮次结束 API 巡检
│   │   ├── quality_h264.flv
│   │   ├── quality_h265.flv
│   │   ├── quality_report.json
│   │   └── round_meta.json
│   ├── round_002_B/ ...
├── server.log                # 服务端日志（轮转）
├── alerts.log                # 异常事件
└── final_report.md           # 汇总报告
```

## 7. 异常判定与阈值

| 异常 | 阈值 | 动作 |
|---|---|---|
| 推流掉线 | `listPushStream` < 2000 | 记 alerts.log，不中断 |
| 质量失败 | decode_errors>0 或 fps 偏离±20% 或编码不符 | 记 alerts.log，保留样本 |
| 内存泄漏 | 进程 RSS 24h 内持续增长 > 2x | 告警（每轮对比首轮基线） |
| CPU 饱和 | 整机 CPU > 90% 持续 5min | 告警 |
| 服务端崩溃 | worker 进程消失 | 立即中止，保留现场 |
| Admin 接口异常 | 任一 API 超时/非200/字段缺失/数据偏离 | 记 alerts.log，写入该轮 admin_check_*.json |
| Admin 延迟劣化 | 某 API max 延迟 > 首轮基线 3 倍 | 告警 |

## 8. 实现文件规划

| 文件 | 职责 |
|---|---|
| `tests/bench/stability_24h.sh` | 主编排：48 轮调度、A/B 播放切换、trap 清理 |
| `tests/bench/lib/stability_common.sh` | 源准备、2000 路推流、质量流启停、资源采样、**admin API 巡检**函数 |
| `tests/bench/lib/quality_common.sh` | 复用现有（质量分析） |
| `tests/bench/lib/proc_stats.sh` | 复用现有（进程统计） |
| `tests/bench/RESULTS_STABILITY.md` | 最终报告模板 |

## 9. 前置条件与风险

1. **内存**：2000 路 shm ≈ 4.7GB，机器至少 8GB 可用内存
2. **文件句柄**：`ulimit -n 65536`
3. **客户端 CPU**：ffmpeg tee 和 sb_rtmp_load 必须绑核
4. **H265 序列头**：预编码 + 独立文件副本（硬链接）
5. **日志膨胀**：只保留 error 级别并轮转
6. **路径重推**：质量流用固定 path 每轮重推，依赖刚修复的槽位清理逻辑

## 10. 待确认的实现细节

- 质量流语义：按"每轮额外起 2 路（第 1001/1002 路），录 1 分钟后停掉，下轮同 path 重推"实现
- 播放客户端：`sb_rtmp_load` 做负载，ffmpeg 只做质量样本
- A→B 切换：先停旧客户端再起新客户端，有 1~2s 空窗（不要求无缝）
