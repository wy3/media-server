# 多进程架构文档

本目录记录当前多进程架构、协议与最新客观数据。

## 文档导航

| 文档 | 内容 |
|---|---|
| [01-process-model.md](./01-process-model.md) | 当前进程模型、端口与容量数据 |
| [02-shared-memory.md](./02-shared-memory.md) | 共享内存数据面与段布局 |
| [03-ipc-and-state.md](./03-ipc-and-state.md) | 控制面协议与共享状态 |
| [06-registry-protocol.md](./06-registry-protocol.md) | 流注册表协议 |
| [07-play-scheduling-design.md](./07-play-scheduling-design.md) | 刷帧调度与慢连接治理（**已实现**） |
| [08-ring-overflow-policy.md](./08-ring-overflow-policy.md) | 共享内存环满策略（**已实现**） |

## 启动入口

| 场景 | 命令 | 说明 |
|---|---|---|
| Linux / WSL 正式部署 | `php start.php start` | Workerman 原生多 worker，`$worker->count` + `reusePort` |

生产、开发和测试均使用 Linux / WSL 的 `start.php`。

## 当前架构

| 维度 | 当前实现 |
|---|---|
| 推流池 | 端口 **1935**，`reusePort`，N 个 ingest worker |
| HTTP-FLV 推流 | 端口 **18081** |
| WS-FLV 推流 | 端口 **18081**，WebSocket 二进制帧承载 FLV 字节流 |
| 播放池 | 端口 **18080**，`reusePort`，M 个 play worker |
| RTMP 播放 | 端口 **1936** |
| 录像 | `recordCount` 个独立进程，无监听端口 |
| 回放池 | 端口 **18082**，`playbackCount` 个独立进程，只读索引与分段文件 |
| 封面截图 | `coverCount` 个独立进程，无监听端口；按 `crc32(path) % coverCount` 分片 |
| 注册中心 | 端口 **18090**，单实例 control |
| 管理后台 | 端口 **18099**，admin 进程提供静态页面、管理 API 与录像回放 |
| 帧跨进程 | 共享内存帧总线；play/record 自适应刷帧（有帧 0 间隔 / 无帧退避 10ms），play 由播放端驱动启停 |
| 流发现 | 共享内存流目录（生产者登记 arena/slot 布局），cover 据此自发现，不依赖 control |
| 流注册与统计 | control 注册表；ingest 上报流详情，admin 查询聚合结果 |
| 跨机器扩展 | 不支持 |

## 最新客观数据

数据来源：[tests/bench/RESULTS.md](../../tests/bench/RESULTS.md)。
测试环境：WSL2 + Workerman 原生多进程 + 1080p30 / 4.151 Mbps 样本。

| 方向 | 进程数 | 最新实测 | CPU | 吞吐 | 结果 |
|---|---:|---:|---:|---:|---|
| 推流 | ingest=8 | **6400 路** | 稳态平均 **60.9%** | **26.99 Gbps** | 0 断连 / 0 错误 |
| 拉流 | play=8 | **6000 路** | 21–22% / 进程 | **25.69 Gbps** | 100% 保持 |

推流侧通过 `MP_SHM_SLOTS_PER_ARENA=64` 设置每段容纳 64 路流，多路流共用一个共享内存段。
共享内存流目录容量默认 8192 条（`MP_SHM_DIRECTORY_CAPACITY` 可调整），足够 6400 路并发推流登记。
验证脚本：`tests/smoke.php`（53 项）、`verify_rtmp_chunk_parse.php`（41 项）、`verify_shm_arena.php`（18 项）全部通过；300 路推拉流全量解码 0 错误。

## 依赖

| 类型 | 依赖 |
|---|---|
| PHP | 8.2+ |
| 扩展 | `ext-json` |
| 多进程共享内存 | `ext-shmop` |
| Composer | `workerman/workerman ^5.2` |
| Composer | `evenement/evenement ^3.0` |
| Composer | `apix/log ^1.2` |
| 推流 / E2E | `ffmpeg` / `ffprobe` |
| 后台前端 | 原生 JS，无 Node 构建步骤 |
