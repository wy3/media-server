# 10. 录像回放设计

> 状态：设计中，待实现。
> 关联：[09-record-task-scheduling.md](./09-record-task-scheduling.md)、[01-process-model.md](./01-process-model.md)

## 1. 现状

回放入口在 admin 进程：[AdminHttpServer.php](../../src/Http/AdminHttpServer.php) 收到 `/playback/{path}?start=&end=` 后交给 [PlaybackServer.php](../../src/Recorder/PlaybackServer.php)。

当前实现：

1. `RecordIndex::listSegments(path)` 查出与 `[start, end]` 相交的分段；
2. `Mp4Parser::parseSegment()` 解析每个分段的样本表（dts/时长/大小/文件偏移）；
3. 首个分段视频从 `start` 之前最近的关键帧起播，音频起点跟随视频关键帧；
4. 跨分段样本统一时间轴，重新封装为一个 fMP4 响应；
5. `moof` 头与 `mdat` 数据交错发送，`mdat` 按连续区间流式读取；
6. 背压通过 `onBufferFull` / `onBufferDrain` 挂起与续发。

当前链路可用，但存在三类问题：

- **连接级并发**：同连接多个回放请求会覆盖 `onBufferFull` / `onBufferDrain` 与任务状态。
- **资源清理**：客户端断连时不释放文件句柄，也不清理回调。
- **索引缺口**：任务调度引入 epoch、重派、重推后，回放无法区分正常分段与有缺口的分段。

## 2. 设计目标

1. 回放只读 `recordings.db` 与 mp4 分段，不依赖录像 worker 内存状态。
2. 回放必须支持任务调度引入的 `taskId` / `sessionId` / `epoch` / `gap` 字段。
3. 同一连接上的多个回放请求按序串行，互不覆盖。
4. 客户端断连时释放所有文件句柄与回调。
5. 输出 `moov` 只声明实际有选中样本的轨道。
6. 回放请求有明确边界：时间范围、分段数、响应字节数都要设上限。

## 3. 索引扩展

`RecordIndex` 的 `segments` 表增加字段：

```sql
task_id       TEXT NOT NULL DEFAULT ''
session_id    TEXT NOT NULL DEFAULT ''
epoch         INTEGER NOT NULL DEFAULT 0
record_worker TEXT NOT NULL DEFAULT ''
gap           INTEGER NOT NULL DEFAULT 0   -- 1 表示该段之前存在录像缺口
```

文件写入完成、索引追加时由 `Mp4Recorder` / `StreamRecorder` 带上当前任务信息。

回放查询规则：

- 按 `stream_path` 过滤；
- 按 `end >= start AND start <= end` 取相交分段；
- 按 `start ASC` 排序；
- 加 `LIMIT`，避免一次取出全部历史分段。

## 4. 回放请求流程

```mermaid
sequenceDiagram
    participant C as 客户端
    participant H as HTTP handler
    participant I as RecordIndex
    participant P as Mp4Parser
    participant F as mp4 文件

    C->>H: GET /playback/path?start=&end=
    H->>H: 参数校验 / 路径校验 / 时长限制
    H->>I: 查询时间相交 segments
    I-->>H: segment 列表（含 gap / epoch）
    H->>P: 解析候选分段样本表
    P-->>H: video/audio samples
    H->>F: 按连续区间打开并读取 mdat
    H-->>C: fMP4 响应（流式）
```

### 4.1 参数校验

| 参数 | 规则 |
|---|---|
| `path` | 不含 `..` 与反斜杠，按 `RecorderManager::sanitizePath` 归一 |
| `start` | 毫秒墙钟时间戳，必须 >= 0 |
| `end` | 省略表示到末尾；必须 > start |
| 时长 | `end - start <= playbackMaxDurationMs` |
| 分段数 | 命中分段数 <= `playbackMaxSegments` |

校验失败返回 400，不进入解析流程。

### 4.2 分段选择

```text
selected = segments where:
    stream_path = path
    and end >= start
    and start <= end
order by start asc
limit playbackMaxSegments
```

若 `selected` 为空，返回 404。

## 5. 样本选择与时间轴

### 5.1 首段预滚

- 视频：取 `start` 之前最近的关键帧作为解码起点。
- 音频：起播点与视频关键帧的墙钟时间对齐，避免输出末尾只剩视频。
- 纯音频流：从 `start - 200ms` 开始取样本。

### 5.2 跨段续接

- 每个分段内部 dts 自 0 起，回放必须换算到统一时间轴。
- 跨段不按墙钟重锚定，而是用上一分段已选样本的 dts 跨度 + 末样本帧间隔续接。
- 视频末样本帧间隔沿用前一个真实帧间隔；音频按 1024 采样计算标称时长。

### 5.3 gap 处理

任务重派、worker 故障、重推会产生录像缺口。索引段用 `gap=1` 标记其前面存在缺口。

回放遇到 `gap=1`：

- 默认继续输出，但记录 warning；
- 不把 gap 两侧的样本合并成“连续录像”的假象；
- 如果配置要求严格连续，可返回 409 或截断到 gap 前一段末尾。

第一版采用“继续输出 + warning”，不阻断回放。

## 6. moov 生成

输出 `moov` 只声明实际选中样本的轨道：

```text
moov.video = videoSelected 非空 ? videoCfg : null
moov.audio = audioSelected 非空 ? audioCfg : null
```

避免首段缺轨时声明空 `trak`，导致视频轨 `duration=0` 或时间轴空洞。

编解码配置从第一个包含该轨道的分段中解析：

- 视频：`avcC` 或 `hvcC`；
- 音频：`esds`。

## 7. 连接级发送队列

当前 `sendParts()` 直接在连接上挂 `onBufferFull` / `onBufferDrain`，同连接并发请求会互相覆盖。

改为连接级队列：

```text
connection.__playbackQueue = []
connection.__playbackSending = false
connection.__playbackTask = null
```

请求处理流程：

1. 构建响应计划（head + parts）；
2. 入队；
3. 若当前没有正在发送的任务，启动队列；
4. 每个请求完整发送完毕后才处理下一个。

响应头也作为首个 part 入队，避免管道化请求时 head 插进上一个 body 中间。

### 7.1 发送状态机

```text
idle → sending → drain → sending → done
```

- `onBufferFull`：标记 `bufferFull=true`，停止读取文件。
- `onBufferDrain`：标记 `bufferFull=false`，从断点继续。
- 单个 part 内按连续区间读取，区间已切分到块预算内。

### 7.2 onClose 链式清理

Workerman 的 `onClose` 是单槽位回调，直播 FLV 与回放都会安装。必须改为链式注册，不能覆盖。

断连时：

1. 关闭当前文件句柄；
2. 清空队列；
3. 清除 `onBufferFull` / `onBufferDrain`；
4. 调用原有 `onClose` 链。

## 8. 文件系统与对象存储的边界

回放只依赖“分段文件可读”，不关心文件在哪里。

为了让后续归档到对象存储，索引增加：

```sql
storage_type TEXT NOT NULL DEFAULT 'local'   -- local / object
storage_key  TEXT NOT NULL DEFAULT ''        -- 本地相对路径或对象存储 key
```

回放时：

- `storage_type=local`：直接 `fopen` + `fseek` + `fread`；
- `storage_type=object`：先下载到本地临时目录，或改用 Range GET 流式读取。

第一版只实现 `local`，但索引字段先预留，避免后续改表。

## 9. 配置项

| 配置 | 含义 |
|---|---|
| `playbackMaxDurationMs` | 单次回放最大时长 |
| `playbackMaxSegments` | 单次回放最大分段数 |
| `playbackMaxResponseBytes` | 单次回放最大响应字节数 |
| `playbackGapPolicy` | `continue` / `strict` |

## 10. 风险与处理

| 风险 | 处理 |
|---|---|
| 同连接并发请求互相覆盖 | 连接级队列，head/body 一起入队 |
| 客户端断连导致 FD 泄漏 | 链式 onClose 清理 |
| 跨段时间轴不连续 | 统一 dts 游标 + 末样本时长续接 |
| 首段缺轨导致空 trak | moov 按实际选中样本声明轨道 |
| gap 被误认为完整录像 | 索引记录 gap，回放打 warning 或严格拒绝 |
| 单次回放过大 | 时长、分段数、字节数三重限制 |
| 文件读取失败 | 返回 500，不静默输出零填充数据 |

## 11. 实施顺序

1. 扩展索引字段，回放查询携带 taskId/sessionId/epoch/gap。
2. 回放参数校验与请求上限。
3. moov 按实际样本声明轨道。
4. 连接级发送队列与响应头入队。
5. 链式 onClose 与断连清理。
6. gap 处理策略。
7. 预留 storage_type/storage_key，后续接对象存储归档层。

验收：`php tests/playback_e2e.php` 全绿，新增同连接连续回放、断连清理、gap 分段三项用例。
