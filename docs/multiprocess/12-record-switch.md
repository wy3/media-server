# 12. 按流录像开关设计

> 状态：设计中，待实现。
> 关联：[09-record-task-scheduling.md](./09-record-task-scheduling.md)、[06-registry-protocol.md](./06-registry-protocol.md)

## 1. 需求

运营人员希望在管理后台对某一路正在推的流开启或关闭录像，而不是只能全局开关。

- 开启：control 立即为该流创建录像任务并指派 worker。
- 关闭：control 撤销该流正在运行的任务，worker finalize 当前分段并停止录像。
- 已关闭的流即使重新推流，也不自动创建录像任务。
- 开关状态在 control 内存中维护，并持久化到 SQLite。

## 2. 状态模型

control 维护 `record_switches` 表：

```sql
CREATE TABLE IF NOT EXISTS record_switches (
    path       TEXT PRIMARY KEY,
    enabled    INTEGER NOT NULL DEFAULT 1,
    updated_at INTEGER NOT NULL
);
```

默认策略：

- 没有记录的 path 视为 `enabled=1`（默认开启录像），保持现有行为。
- 显式设为 `enabled=0` 的 path 不创建录像任务。

## 3. 协议扩展

### 3.1 admin → control

```jsonc
{"mid":1,"op":"admin.record.set","path":"/live/a","enabled":false}
```

回复：

```jsonc
{"mid":1,"ok":true,"path":"/live/a","enabled":false,"taskState":"STOPPED"}
```

查询：

```jsonc
{"mid":2,"op":"admin.record.list"}
```

回复：

```jsonc
{"mid":2,"ok":true,"switches":[{"/live/a":false}, ...]}
```

### 3.2 control 内部动作

开启：

1. 写入 `record_switches(path, enabled=1)`。
2. 如果该流正在推流且没有活跃的录像任务，创建任务并指派 worker（复用 `createRecordTask()`）。

关闭：

1. 写入 `record_switches(path, enabled=0)`。
2. 找到该 path 处于 `CREATED/ASSIGNING/RUNNING/REASSIGNING` 的任务。
3. 向 owner worker 下发 `notify.record.revoke {reason: "ADMIN_DISABLE"}`。
4. 任务状态改为 `STOPPED`。
5. worker finalize 后回复 `record.revoke.ack`。

## 4. 与推流生命周期的关系

| 事件 | 行为 |
|---|---|
| `publish.req` 成功 | 检查 path 开关：enabled 才创建任务 |
| `publish.end` / 崩溃 | 停止任务，但保留开关状态 |
| 同 path 重推 | 按当前开关决定是否创建新任务 |
| control 重启 | 从 `record_switches` 恢复开关状态 |

## 5. admin API

新增 API：

| 名称 | 参数 | 说明 |
|---|---|---|
| `adminRecordSet` | `path: string, enabled: bool` | 设置某路流录像开关 |
| `adminRecordList` | 无 | 列出所有显式开关 |

前端调用：

```ts
await api('adminRecordSet', { path: '/live/a', enabled: false })
```

`AdminApiProxy::syncQuery()` 映射到 `admin.record.set` / `admin.record.list`。

## 6. 前端

在录像管理页增加开关列：

- 每行显示当前流的录像状态（开启/关闭）。
- 点击开关调用 `adminRecordSet`。
- 状态变化时刷新列表。

对于没有推流的 path，也允许预设开关，推流时自动生效。

## 7. 风险与处理

| 风险 | 处理 |
|---|---|
| 关闭时 worker 正在 finalize | revoke 带 epoch，worker 按 epoch 判断；finalize 完成后 ack |
| control 重启后开关丢失 | 持久化到 `record_switches` |
| 关闭后立即重推 | 推流时检查开关，不创建任务 |
| 开关与实际任务状态不一致 | 查询 API 返回任务状态，前端以 control 为准 |
| 误操作关闭全部流 | 开关是 per-path，不影响全局配置 |

## 8. 实施顺序

1. control 增加 `record_switches` 表与内存状态。
2. `publish.req` 创建任务前检查开关。
3. 新增 `admin.record.set` / `admin.record.list`。
4. `AdminApiProxy` 映射新 API。
5. 前端录像管理页增加开关列。
6. 验证：关闭后不录像、开启后自动录像、control 重启后状态保留。
