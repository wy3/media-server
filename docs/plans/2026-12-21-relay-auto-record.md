# 自动拉流自动录像开关方案

- 日期：2026-12-21
- 状态：已确认（2026-12-21）

## 目标

为“自动拉流”（拉流配置）产生的本地流增加自动录像开关 `autoRecord`，每个拉流配置独立设置，默认关闭。拉流成功并发布本地流后，只有该开关开启才自动创建录像任务；关闭时只转播不录像。

手动在直播列表开启录像（`admin.record.set`）仍然有效，不受 `autoRecord` 默认值限制。普通推流（RTMP / HTTP-FLV 推流）保持原有的默认自动录像行为不变。

## 改动范围

| 文件 | 改动 |
|---|---|
| `src/RemoteSource/Common/RelaySourceStore.php` | `relay_sources` 表新增 `auto_record INTEGER NOT NULL DEFAULT 0` 列（启动时检查并 `ALTER TABLE` 迁移）；`saveSource()` 写入该字段 |
| `src/RemoteSource/Common/RelaySourceManager.php` | `rowToSource()` / `list()` / `save()` 支持 `autoRecord`；新增 `sourceByLocalPath()` 或复用已有 `sourceByLocalPath()` 供控制面读取配置 |
| `src/Utils/StreamRegistryControl.php` | `publish.req` 收到 `role=relay` 时按拉流配置初始化该路径的录像开关默认值；`admin.relay.save` 在 `autoRecord` 变化时立即同步录像开关；`admin.relay.remove` 清理该路径开关 |
| `web/src/types.ts` | `RelaySource` 增加 `autoRecord: boolean` |
| `web/src/components/relay/RelaySourceFormDialog.vue` | 新建表单默认 `autoRecord: false`；增加“自动录像”复选框 |
| `web/src/components/relay/RelaySourceTable.vue` | 列表增加“自动录像”列，显示开启/关闭 |
| `web/src/i18n/messages.ts` | 中英文文案 |
| `docs/remote-source-ingest.md` | 配置字段表补充 `autoRecord` |
| `public/admin/` | 重新执行前端构建生成产物 |

## 数据流与状态流转

### 保存拉流配置

1. 后台表单提交 `autoRecord` 等字段 → `admin.relay.save` → `RelaySourceManager::save()` → `RelaySourceStore::saveSource()` 持久化到 `relay_sources.auto_record`。
2. 控制面比较保存前后的 `autoRecord`：
   - 发生变化时调用 `setRecordSwitch($localPath, $autoRecord)`：开启则写入开关为开，若该路正在推流且无活跃任务则立即创建录像任务；关闭则写入开关为关，并撤销该路活跃录像任务。
   - 未变化时不动当前开关，保留用户手动开启或关闭的状态。

### 拉流发布本地流

1. relay worker 拉流成功 → `publish.req`（带 `role=relay`、`path`）→ control 注册本地流。
2. 若该 `path` 尚无显式录像开关记录，则按对应拉流配置的 `autoRecord` 初始化开关（配置不存在或关闭时初始化为关闭），再调用 `createRecordTask()`。
3. `createRecordTask()` 检查开关为关闭则跳过，不创建录像任务；为开启则按原有流程指派 record worker。
4. 用户随后在直播列表手动开启/关闭录像，`admin.record.set` 显式写入并持久化开关，覆盖 `autoRecord` 默认值。

### 删除拉流配置

1. `admin.relay.remove` 成功 → 移除本地流 → 清理该 `path` 的录像开关记录，后续同路径新配置按新的 `autoRecord` 初始化。

## 实现步骤

1. 持久化层：`RelaySourceStore` 建表与迁移增加 `auto_record` 字段，读写映射补齐。
2. 配置管理器：`RelaySourceManager` 输出、保存、读取单条配置支持 `autoRecord`。
3. 控制面：`StreamRegistryControl` 在 `publish.req`、`admin.relay.save`、`admin.relay.remove` 接入上述逻辑。
4. 前端：类型、表单默认值与复选框、列表展示、中英文文案。
5. 文档：更新配置字段说明。
6. 构建前端并重启 WSL 服务验证。

## 验证方式

- `php -l` 检查改动 PHP 文件；`php tests/smoke.php` 全部通过。
- 前端 `npm run build` 通过，检查 `public/admin` 产物更新。
- WSL 重启服务后：
  - 默认 `autoRecord=false` 的 `test_hik_rtsp` 拉流 RUNNING，但不创建新的录像任务、不产生新分段文件。
  - 在配置中开启 `autoRecord` 保存后，正在运行的流立即出现录像任务并生成可解码分段。
  - 在直播列表手动开启/关闭录像仍然生效。
  - 关闭 `autoRecord` 保存后，活跃录像任务停止，不再产生新分段。
  - 服务重启后配置与开关状态保持。
- 页面检查：新增拉流配置时“自动录像”默认不勾选；编辑已有配置能正确回显。

## 风险与影响

- 已有拉流配置迁移后 `auto_record` 默认 0，升级后这些源不再自动录像，符合“默认不开启自动录像”的要求；需要录像时可在配置中开启或直播列表手动开启。
- 普通推流（ingest 角色）不经过该逻辑，默认自动录像行为不变。
- `recordSwitches` 中已持久化的手动开关优先于 `autoRecord` 默认值；删除拉流配置时会清理对应路径开关。
- 历史遗留的录像任务记录不受影响。
