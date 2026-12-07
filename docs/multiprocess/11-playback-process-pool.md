# 11. Playback 进程池设计

> 状态：设计中，待实现。
> 关联：[10-playback-design.md](./10-playback-design.md)、[01-process-model.md](./01-process-model.md)

## 1. 为什么独立成进程池

当前回放由 admin 进程处理（[AdminHttpServer.php](../../src/Http/AdminHttpServer.php)）。回放是“读磁盘 + 长时间流式发送”，与 admin、play、record 的负载性质都不同：

| 进程 | 主要负载 | 是否适合承载回放 |
|---|---|---|
| admin | 管理 API、静态文件、后台 WebSocket | 否：慢客户端会拖住整个管理后台，且单实例无法扩展 |
| play | 直播刷帧、实时分发 | 否：大文件发送会挤占直播刷帧时间预算 |
| record | 录像写盘、fMP4 封装 | 否：与录像写入抢同一块磁盘，打断任务调度 |
| playback | 只读索引与分段文件、流式发送 | 是：慢客户端隔离，可独立扩展 |

独立 playback 进程池的目标：

1. 慢客户端只影响自己所在的 playback worker。
2. 回放量增长时可单独加进程数。
3. 管理后台保持稳定，不受回放连接影响。
4. 直播分发不受回放磁盘 IO 影响。

## 2. 进程拓扑

```mermaid
flowchart TB
    subgraph ctl["control"]
        C["registry / 任务调度"]
    end
    subgraph ingest["推流池"]
        I["ingest × N"]
    end
    subgraph play["播放池"]
        P["play × N"]
    end
    subgraph rec["录像池"]
        R["record × N"]
    end
    subgraph pb["回放池（新增）"]
        B1["playback #1"]
        B2["playback #2"]
        BN["playback #N"]
    end
    subgraph adm["管理进程"]
        A["admin"]
    end
    FS[("record/<br/>recordings.db + mp4 分段")]

    FS --> B1
    FS --> B2
    FS --> BN
    B1 --> FS
    B2 --> FS
    BN --> FS
    A --> C
    I --> C
    R --> C
```

## 3. 端口与进程数

新增配置：

```php
ServerConfig::$playbackHttpHost = '0.0.0.0';
ServerConfig::$playbackHttpPort = 18082;
ServerConfig::$playbackCount = 2;
```

环境变量覆盖：

```text
MP_PLAYBACK_HTTP_HOST
MP_PLAYBACK_HTTP_PORT
MP_PLAYBACK_COUNT
```

端口独立，不与 `play` 的 18080 共用 reuseport。原因：内核按端口随机分配连接，若共用同一个 reuseport 池，playback worker 会收到直播请求、play worker 会收到回放请求，双方都会返回 404。

## 4. 进程职责

### 4.1 PlaybackProcess

新增 [PlaybackProcess.php](../../src/Process/PlaybackProcess.php)：

- 声明 `Workerman\Worker`，协议 HTTP；
- `onWorkerStart` 中设置：
  - `RecorderManager::$recordPath`；
  - `RecorderManager::$enabled = false`（不参与录像写入）；
  - 禁用直播推流/播放相关状态；
- 收到 `GET /playback/{path}?start=&end=` 后调用 `PlaybackServer::handlePlaybackRequest()`。

`PlaybackProcess` 不连接 control，不需要注册表。回放只读索引文件和 mp4 文件，天然无状态。

### 4.2 新增 PlaybackHttpServer

新增 [PlaybackHttpServer.php](../../src/Http/PlaybackHttpServer.php)：

- 只处理 `/playback/` 路径；
- 其他路径返回 404；
- 不接受 POST；
- 不处理 WebSocket；
- 不加载静态文件。

这样回放进程职责单一，避免误接直播或管理请求。

### 4.3 admin 进程调整

[AdminHttpServer.php](../../src/Http/AdminHttpServer.php) 移除 `/playback/` 分支。

管理后台前端的回放地址改为回放端口：

```text
http://<host>:18082/playback/{path}?start=&end=
```

若前端需要同源访问，可用反向代理将 `/playback/` 转发到 18082。

## 5. 与回放逻辑的关系

[10-playback-design.md](./10-playback-design.md) 定义回放内部逻辑，本文定义它运行在哪个进程：

| 设计文档 | 内容 |
|---|---|
| 10-playback-design.md | 索引字段、样本选择、moov 生成、连接级队列、断连清理、gap 策略 |
| 11-playback-design.md | 进程池、端口、进程职责、路由隔离 |

`PlaybackServer` 保持为纯逻辑类，不绑定具体进程。由 `PlaybackHttpServer` 调用它。

## 6. 启动入口调整

### 6.1 start.php

```php
if (ServerConfig::$playbackCount > 0) {
    $playbackWorker = \MediaServer\Process\PlaybackProcess::run(
        ServerConfig::$playbackHttpPort,
        ServerConfig::$playbackHttpHost,
        __DIR__ . '/record'
    );
    $playbackWorker->count = ServerConfig::$playbackCount;
    $playbackWorker->reusePort = true;
}
```

### 6.2 worker.php

新增角色：

```text
php worker.php playback [port] [host] [recordPath]
```

用于单独启动或调试 playback worker。

### 6.3 README_ZH.md / README.md

更新端口表：

| 服务 | 端口 |
|---|---|
| 回放池 | 18082 |
| 管理后台 | 18099 |

并说明回放地址从 18080/18099 改为 18082。

## 7. 无状态设计的边界

playback worker 不连接 control，也不维护跨请求状态。所有请求所需信息来自：

- `recordings.db`：分段列表、taskId、epoch、gap；
- mp4 分段文件：样本表与媒体数据。

因此：

- 进程重启不影响回放；
- 多 worker 可同时处理不同请求；
- 不存在任务交接问题。

唯一的共享状态是文件本身，必须保证录像 worker 只对 finalize 完成的分段写索引，回放只读已入索引的分段。

## 8. 风险与处理

| 风险 | 处理 |
|---|---|
| 端口变更导致前端 404 | 同步改前端回放地址与文档 |
| 多 worker 同时读同一文件 | 文件只读，安全；但需避免读未完成分段 |
| 回放池和录像池抢磁盘 | 可通过独立部署或限制 count 隔离 |
| 慢客户端占满 playback worker | 连接级队列 + 单 worker 连接上限 |
| 误接直播/管理请求 | 独立端口 + 只处理 /playback/ |
| control 不参与导致索引不一致 | 只依赖已 finalize 并写索引的分段 |

## 9. 实施顺序

1. 新增 `ServerConfig` 的 playback 端口与进程数配置。
2. 新增 `PlaybackHttpServer`，只处理 `/playback/`。
3. 新增 `PlaybackProcess`，绑定 Worker。
4. `start.php` / `worker.php` 接入 playback worker。
5. admin 移除 `/playback/` 分支。
6. 前端回放地址与文档同步。
7. 运行 `php tests/playback_e2e.php` 验证回放仍正常。

## 10. 验收点

- `GET http://127.0.0.1:18082/playback/live/stream?start=&end=` 能正常回放。
- admin 端口不再处理回放。
- play 端口不误接回放。
- 两个 playback worker 同时运行，回放请求可并发处理。
- 慢客户端不影响 admin 与 play。
