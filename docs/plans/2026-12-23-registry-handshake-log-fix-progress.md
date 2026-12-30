# 注册中心客户端握手日志误判修复进度

## 2026-12-23 需求提出 / 排查

- 阶段：需求提出
- 做了什么：用户提供约 3.5 小时的服务端日志（10004 行），要求排查其中问题。
- 结论：
  - 日志只有 DEBUG/INFO，无 ERROR/WARNING。
  - `[registry-client] handshake ok, flush outbox n=0` 共 1874 条，每 60 秒在 `:21` 秒集中出现 9 条，疑似客户端整体重连。
  - 结合源码定位：`CoverProcess` 每 60 秒为 9 路流写封面并 `send('admin.cover.set')`（`mid=0`），control 回复 `{"mid":0,"ok":true}`，被 `StreamRegistryClient::handleMessage()` 误判为 hello 回复，重复进入握手成功分支并打日志。1872 条 `cover written` 与 1872 条误判握手日志一一对应，时间差 0–1ms；无真实断线。
  - 次要问题：`admin.list` 每 2 秒一条 INFO 噪音；日志行首为容器收集器本地时间、方括号内为应用 UTC 时间（时区差异，非故障）。
- 下一步：输出修复方案文档，等待用户确认后实施。

## 2026-12-23 方案编写

- 阶段：方案确认中
- 做了什么：编写 [2026-12-23-registry-handshake-log-fix.md](./2026-12-23-registry-handshake-log-fix.md)，范围包括客户端握手判定、control 回复条件、`admin.list` 日志级别、smoke 断言与协议文档说明。
- 结论：方案待用户确认，尚未修改业务代码。
## 2026-12-23 方案修订

- 阶段：方案确认中
- 做了什么：用户提出可以让 control 换一种回复，而不是让 `admin.cover.set` 不回复。已更新方案：control 对 `admin.cover.set` 回复 `{"mid":0,"ok":true,"op":"admin.cover.set"}`，客户端握手分支因 `!isset($msg['op'])` 不再误判；客户端 `!$this->handshaken` 防御与 `admin.list` 降级、smoke 断言保持不变。
- 结论：方案待用户确认，尚未修改业务代码。
- 下一步：用户确认后按步骤实现。

## 2026-12-23 方案补充（同类问题）

- 阶段：方案确认中
- 做了什么：用户追问是否还有同类型问题。排查发现客户端握手判定未检查 `ok === true` 与 `handshaken` 状态，且 control 还有 3 处 `mid=0` 且不带 `op` 的回复（`record.load` 的 `not registered`、`default` 未知 op、`bad request`），都会命中同一误判分支。已将这些纳入方案。
- 结论：方案文档已更新，待用户确认。
- 下一步：用户确认后实现。

## 2026-12-23 方案确认 / 开始实现

- 阶段：实现中
- 做了什么：用户回复“先看看继续改前面的问题”，确认按更新后的方案实施。
- 结论：开始修改代码。
## 2026-12-23 开发完成

- 阶段：开发完成
- 做了什么：
  - `StreamRegistryClient::handleMessage()` 握手分支增加 `!$this->handshaken` 与 `($msg['ok'] ?? false) === true` 条件，握手日志补充 `role`。
  - `StreamRegistryControl`：`admin.cover.set` 回复改为带 `op: "admin.cover.set"`；`record.load` 的 `not registered` 回复带 `op: "record.load"`；`default` 未知 op 回复带 `op: $op`；`bad request` 仅在 `mid > 0` 时回复；`admin.list` 日志由 INFO 降为 DEBUG。
  - `tests/smoke.php` 末尾增加 9 条握手判定断言；`docs/multiprocess/06-registry-protocol.md` 的 admin 表补充 `admin.cover.set` 行。
- 结论：代码与文档修改完成。
- 下一步：语法检查与 smoke 测试验证。

## 2026-12-23 验证完成

- 阶段：已完成
- 做了什么：
  - `php -l src/Utils/StreamRegistryClient.php`、`php -l src/Utils/StreamRegistryControl.php`、`php -l tests/smoke.php` 均无语法错误。
  - `php tests/smoke.php` 输出 `ALL 244 CHECK(S) PASSED`，包含新增的 9 条握手判定断言。
  - `git diff --check` 无空白错误（`workerman.log` 为仓库原有未提交改动，未触碰）。
- 结论：修复完成，未执行构建（按团队流程不主动构建）；待用户上线观察日志：`handshake ok` 不再每 60 秒出现，`admin.list` 不再刷 INFO。
- 下一步：等待用户确认是否提交及上线验证。
