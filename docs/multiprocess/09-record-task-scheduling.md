# 09. 录像任务调度设计

> 状态：设计中，待实现。
> 关联：[01-process-model.md](./01-process-model.md)、[06-registry-protocol.md](./06-registry-protocol.md)

## 1. 设计目标

当前录像 worker 通过 `notify.publish` 广播发现流，并使用 `onAnyFrame()` 消费所有流。多个录像进程同时运行时，每个进程都会录制同一路流，导致重复文件、重复索引和回放列表混乱。

本设计改为：

- control 统一创建录像任务并指派 owner；
- 录像 worker 只消费被指派的流；
- control 按 worker 当前负载分配新任务；
- worker 收到任务后按本地实时负载准入；
- 通过 `taskId + sessionId + epoch` 防止旧 worker 双写；
- 数据面保持共享内存 + Timer 轮询，不引入 eventfd。

## 2. 核心原则

1. **control 是唯一任务指派者**。推流建立时由 control 创建任务，录像 worker 不抢任务。
2. **一路流同一时刻只有一个 owner**。任务带 `taskId`、`sessionId`、`epoch`，所有文件写入前必须校验 epoch。
3. **负载只用于新任务分配**。运行中的任务默认不迁移，避免交接有状态的 fMP4 封装上下文。
4. **worker 有本地准入权**。control 按上报负载初选，worker 收到任务后再按本地实时状态决定是否接受。
5. **故障才重派**。worker 失联、写盘失败、任务失败时，control 递增 epoch 并指派新 worker。
6. **数据面不变**。帧仍然在共享内存中，录像 worker 仍由 `SharedMemoryFrameBusConsumer` 的 Timer 轮询驱动。

## 3. 任务模型

### 3.1 任务 ID

```text
sessionId = 推流会话唯一 ID（毫秒时间戳 + 随机后缀）
taskId = path + '@' + sessionId
```

同一 path 重推会生成新的 `sessionId`，因此是新的录像任务。

### 3.2 epoch

`epoch` 是任务版本号，初始值为 1。每次重派时递增。

文件写入、索引写入、ack 都必须带 epoch。旧 epoch 的 worker 收到 revoke 后必须立即 finalize 并停止写入。

### 3.3 任务状态

```text
CREATED → ASSIGNING → RUNNING → STOPPED
                 ↓         ↓
              REASSIGNING FAILED
```

| 状态 | 含义 |
|---|---|
| `CREATED` | 推流建立，任务已创建 |
| `ASSIGNING` | 已下发 assign，等待 worker ack |
| `RUNNING` | worker 已接受，正在录像 |
| `REASSIGNING` | 原 owner 故障，等待新 owner |
| `FAILED` | 无可用 worker，任务失败 |
| `STOPPED` | 推流结束或任务撤销 |

## 4. control 状态存储

在 `record/registry.db` 中增加两张表。

```sql
CREATE TABLE IF NOT EXISTS record_tasks (
    task_id       TEXT PRIMARY KEY,
    path          TEXT NOT NULL,
    session_id    TEXT NOT NULL,
    owner_worker  TEXT,
    epoch         INTEGER NOT NULL,
    state         TEXT NOT NULL,
    shm_json      TEXT NOT NULL,
    start_seq     INTEGER NOT NULL DEFAULT 0,
    last_seq      INTEGER NOT NULL DEFAULT 0,
    created_at    INTEGER NOT NULL,
    updated_at    INTEGER NOT NULL,
    stopped_at    INTEGER
);

CREATE TABLE IF NOT EXISTS record_workers (
    worker_id      TEXT PRIMARY KEY,
    pid            INTEGER NOT NULL,
    state          TEXT NOT NULL,
    active_tasks   INTEGER NOT NULL DEFAULT 0,
    backlog_frames INTEGER NOT NULL DEFAULT 0,
    write_latency  INTEGER NOT NULL DEFAULT 0,
    loop_lag_ms    INTEGER NOT NULL DEFAULT 0,
    last_report_at INTEGER NOT NULL
);
```

SQLite 仍使用 WAL + `busy_timeout`。worker 负载上报优先保存在 control 内存中，仅状态变化时落盘，避免高频写竞争。

## 5. 协议扩展

所有消息仍是换行分隔 JSON。

### 5.1 record worker → control

```jsonc
{"mid":1,"op":"record.register","workerId":"1234-bootId","pid":1234}
```

```jsonc
{
  "mid":2,
  "op":"record.load",
  "workerId":"1234-bootId",
  "activeTasks":3,
  "backlogFrames":120,
  "writeLatencyMs":8,
  "loopLagMs":3,
  "state":"HEALTHY"
}
```

```jsonc
{
  "mid":3,
  "op":"record.assign.ack",
  "taskId":"/live/a@1723000000000",
  "epoch":1,
  "ok":true,
  "readySeq":1
}
```

拒绝时：

```jsonc
{
  "mid":3,
  "op":"record.assign.ack",
  "taskId":"/live/a@1723000000000",
  "epoch":1,
  "ok":false,
  "reason":"OVERLOADED"
}
```

撤销确认：

```jsonc
{
  "mid":4,
  "op":"record.revoke.ack",
  "taskId":"/live/a@1723000000000",
  "epoch":1,
  "finalized":true
}
```

任务失败：

```jsonc
{
  "mid":5,
  "op":"record.task.failed",
  "taskId":"/live/a@1723000000000",
  "epoch":1,
  "reason":"WRITE_ERROR"
}
```

### 5.2 control → record worker

```jsonc
{
  "op":"notify.record.assign",
  "taskId":"/live/a@1723000000000",
  "path":"/live/a",
  "sessionId":"1723000000000",
  "epoch":1,
  "startSeq":1,
  "shm": {
    "arena":0,
    "slot":5,
    "slotsPerArena":64,
    "frameSlots":200,
    "gopKb":2048
  }
}
```

```jsonc
{
  "op":"notify.record.revoke",
  "taskId":"/live/a@1723000000000",
  "epoch":1,
  "reason":"UNPUBLISH"
}
```

```jsonc
{
  "op":"notify.record.probe",
  "taskId":"/live/a@1723000000000",
  "epoch":1
}
```

## 6. control 分配逻辑

### 6.1 创建任务

`publish.req` 成功后：

1. 判断录像是否开启；
2. 生成 `sessionId` 和 `taskId`；
3. 写入 `record_tasks`，初始 `epoch=1`；
4. 选择健康 worker；
5. 下发 `notify.record.assign`；
6. 状态改为 `ASSIGNING`。

### 6.2 worker 选择

排除以下 worker：

- 最后上报超时的 worker；
- `OFFLINE` 或 `OVERLOADED` 的 worker；
- 超过本地最大任务上限的 worker；
- 最近发生写盘失败的 worker。

第一版评分公式：

```text
score = activeTasks * 20 + writeLatencyMs * 5 + loopLagMs * 2
```

score 越小越优先。

### 6.3 reject 处理

worker 可因以下原因拒绝：

| reason | 含义 |
|---|---|
| `OVERLOADED` | 本地任务数达到上限 |
| `HIGH_BACKLOG` | 已有任务积压过高 |
| `SLOW_DISK` | 写盘延迟超过阈值 |
| `LOOP_LAG` | 事件循环延迟过高 |

control 收到 reject 后：

1. 临时降低该 worker 权重；
2. 选择下一个 worker；
3. 同一任务连续 reject 达到上限时标记任务 `FAILED` 并告警。

## 7. 录像 worker 内部设计

### 7.1 本地任务表

```text
tasks[taskId] = {
    path,
    epoch,
    recorder,
    publisherStub,
    lastSeq,
    state
}
```

### 7.2 帧消费

录像 worker 只为已接受的任务注册 `onFrame(path, callback)`，不再使用 `onAnyFrame()` 消费所有流。

```text
Timer 轮询
  → 读取已指派 path 的 writeSeq
  → 按 seq 连续读帧
  → 校验 epoch
  → StreamRecorder.onFrame()
  → 更新 lastSeq
```

### 7.3 epoch 校验

写入任何帧、finalize 任何 segment、写索引前，都必须确认本地 epoch 与任务 epoch 一致。

旧 epoch 的任务收到 revoke 后：

1. 停止消费帧；
2. finalize 当前 fragment；
3. finalize 当前 segment；
4. 回复 `record.revoke.ack`。

### 7.4 Recorder 状态机

录像任务使用 `StreamRecorder` 管理单路流生命周期：

```text
WAIT_CONFIG → WAIT_KEYFRAME → RECORDING → TRACK_CHANGE → FINALIZING → STOPPED
```

需要覆盖：

- 纯音频中途加视频；
- 纯视频中途加音频；
- 同 path 重推；
- H.264 → H.265 重推；
- unpublish / revoke 时 finalize；
- worker 退出时 finalize。

## 8. 故障处理

### 8.1 worker 失联

control 发现 worker 上报超时后：

1. 标记 worker `OFFLINE`；
2. 其名下任务改为 `REASSIGNING`；
3. epoch + 1；
4. 选择新 worker 并下发 assign。

新 worker 从 shm 最新可用关键帧开始，创建新 segment。索引记录本次切换，避免回放误认为录像完整。

### 8.2 旧 worker 恢复

worker 重连时上报本地任务。control 按 epoch 对账：

- 本地 epoch 小于 control epoch：下发 revoke；
- 本地 epoch 等于 control epoch：继续；
- 本地 epoch 大于 control epoch：记录异常，等待人工处理。

### 8.3 control 重启

control 重启后：

1. 从 `record_tasks` 恢复未完成的任务；
2. worker 重连后上报本地任务；
3. 按 epoch 对账；
4. 对无 owner 的任务重新下发 assign。

## 9. 风险与边界

| 风险 | 处理 |
|---|---|
| 双写 | `taskId + sessionId + epoch` 贯穿 assign、文件、索引 |
| 漏首帧 | assign 携带 `startSeq`，读不到时显式记录 gap |
| control 强依赖 | control 重启后从 `record_tasks` 恢复并重新对账 |
| 负载指标失真 | 第一版只使用任务数、写盘延迟、循环延迟 |
| 运行中迁移困难 | 第一版只做新任务分配和故障重派 |
| 回放边界变多 | 索引记录任务切换和 gap，回放不静默合并缺口 |
| 协议兼容 | 新 op 独立命名，旧版本忽略并记录 warning |

## 10. 第一版范围

第一版只实现：

1. control 创建任务；
2. control 按简单负载选 worker；
3. worker 接受后开始录像；
4. worker reject 后 control 换人；
5. unpublish 时 revoke；
6. worker 故障时重派；
7. 运行中任务不迁移。

暂不实现：

- 运行中动态迁移；
- 复杂打分算法；
- 多副本录像；
- 自动合并 gap；
- 跨 worker segment 继承。
