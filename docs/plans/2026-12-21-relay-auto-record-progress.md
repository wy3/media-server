# 自动拉流自动录像开关进度日志

方案文档：[2026-12-21-relay-auto-record.md](./2026-12-21-relay-auto-record.md)

## 2026-12-21 13:50 需求提出

- 阶段：需求提出
- 做了什么：用户提出“自动拉流的自动录像需要给个开关，默认不开启自动录像”。
- 结论：明确需求范围为拉流配置（HTTP-FLV / WS-FLV / HLS / RTSP）发布本地流后的自动录像行为；普通推流行为保持不变。
- 下一步：输出方案文档并确认。

## 2026-12-21 14:00 方案确认

- 阶段：方案确认
- 做了什么：输出方案文档 `docs/plans/2026-12-21-relay-auto-record.md` 并通过用户确认。
- 结论：确认方案要点：
  - 拉流配置新增 `autoRecord` 字段，默认 `false`，持久化到 `relay_sources.auto_record`
  - 拉流发布本地流时按 `autoRecord` 初始化录像开关，关闭则不创建录像任务
  - 保存配置时若 `autoRecord` 变化则立即同步录像开关（开启补建任务，关闭撤销任务）
  - 直播列表手动开关 `admin.record.set` 仍可覆盖
  - 删除拉流配置时清理该路径录像开关
  - 前端表单默认不勾选、编辑回显、列表展示、中英文文案
- 下一步：按方案实现。

## 2026-12-21 14:10 实现中

- 阶段：实现中
- 做了什么：
  - `RelaySourceStore`：建表与迁移增加 `auto_record` 列，`saveSource` 写入
  - `RelaySourceManager`：`rowToSource` / `list` / `save` 支持 `autoRecord`，新增 `findById`
  - `StreamRegistryControl`：`publish.req` 收到 `role=relay` 时用 `initRelayRecordSwitch` 初始化开关；`admin.relay.save` 比较前后 `autoRecord` 同步开关；`admin.relay.remove` 清理开关
  - 前端：`types.ts`、`RelaySourceFormDialog.vue`、`RelaySourceTable.vue`、`messages.ts`
  - 文档：`docs/remote-source-ingest.md` 配置字段补充 `autoRecord`
- 结论：代码改动完成；PHP 语法检查通过，`tests/smoke.php` 222 项全部通过；前端 `vite build` 成功、`vue-tsc --noEmit` 退出码 0。
- 下一步：重启 WSL 服务实测。

## 2026-12-21 14:32 验证中

- 阶段：验证中
- 做了什么：
  - 重启 WSL 服务，全部 8 个 worker `exit_count=0`
  - 数据库迁移后所有已有拉流配置 `auto_record=0`
  - 默认 `autoRecord=false` 时 `test_hik_rtsp` 拉流 RUNNING，但无新录像任务、无新分段
  - 保存 `autoRecord=true` 后录像开关变为 true，立即生成分段并持续写入（`_0` 到 `_5`）
  - 保存 `autoRecord=false` 后录像开关变为 false，分段停止写入，拉流仍在 RUNNING
  - 手动 `admin.record.set enabled=true` 立即创建任务并写分段；手动关闭后停止写入
  - 重启服务后 `autoRecord=false` 配置保持，不自动录像
  - 关闭自动录像后 HTTP-FLV 拉流仍正常（HTTP 200，H.264 960x576）
  - 后台 HTTP API `listRelaySources` 返回 `autoRecord` 字段
- 结论：功能验证通过。遗留：本次所有改动尚未提交（用户要求先不提交）；Docker 构建验证、分支同步等既有待办不变。
- 下一步：用户确认后提交。
