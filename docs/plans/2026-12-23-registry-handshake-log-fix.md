# 修复注册中心客户端握手日志误判与日志噪音

## 方案确认状态

已确认（2026-12-23 09:16），按本方案实现。

## 目标

消除注册中心客户端（`StreamRegistryClient`）把 `mid=0` 的业务回复误判为握手成功的问题，让 `handshake ok` 日志只在真实握手时出现；同时降低每 2 秒一次的 `admin.list` INFO 日志噪音，并让握手日志带上客户端角色便于排查。

## 背景

线上日志中 `[registry-client] handshake ok, flush outbox n=0` 每 60 秒集中出现 9 条，看起来像 9 个注册中心客户端每分钟整体重连一次。排查结论：

- 实际没有重连。`CoverProcess` 每 60 秒为 9 路流各写一次封面，并调用 `send('admin.cover.set', ...)`；`send()` 发出的消息 `mid` 固定为 0。
- control 收到 `admin.cover.set` 后回复 `{"mid":0,"ok":true}`（`StreamRegistryControl::handleCoverSet` 之后的无条件回复）。
- 客户端 `handleMessage()` 判断 hello 回复的条件只检查 `mid === 0` 且不含 `op`/`paths`，与 `admin.cover.set` 的回复形状完全相同，于是每收到一条就再次进入“握手成功”分支并打日志、清空 outbox。该条件还不检查 `ok === true` 和当前是否已握手，因此同类 `mid=0`、无 `op` 的回复都会被误判。
- 排查确认还有 3 处同类回复：`record.load` 的 `not registered` 分支、`default` 未知 op、`bad request`，它们都可能以 `mid=0` 回复且不带 `op`。其中 `record.load` 在 control 重启后（`recordWorkers` 不恢复）会被 record worker 每 2 秒触发一次。
- 时间戳一一对应：1872 条 `cover written` 对应 1872 条 `handshake ok`，每轮首条握手日志与最后一条封面日志相差 0–1ms；`streams=9` 全程未变，也没有 `unpublish`/`stale sweep`。

日志行首的时间（如 `05:10:21.686`）来自容器日志收集器，方括号内 `[2026-12-22 21:10:21]` 是应用 logger 使用 PHP 默认 UTC 时区输出的时间，两者相差 8 小时是时区差异，不是时钟异常。本次不修改时区配置。

## 改动范围

- `src/Utils/StreamRegistryClient.php`
  - 握手回复判断增加 `!$this->handshaken` 与 `ok === true` 条件，只在尚未握手时接受 `mid=0` 且 `ok=true` 的回复。
  - 握手成功日志补充 `role` 字段，便于区分是哪个进程的客户端。
- `src/Utils/StreamRegistryControl.php`
  - `admin.cover.set` 的回复改为带 `op` 字段：`{"mid":0,"ok":true,"op":"admin.cover.set"}`，使客户端 `handleMessage()` 的握手分支（要求 `!isset($msg['op'])`）不再把它当成 hello 回复。
  - 其余 3 处 `mid=0` 回复统一补 `op` 字段：`record.load` 的 `not registered` 回复带 `op: "record.load"`；`default` 未知 op 回复带 `op: $op`；`bad request` 仅在 `mid > 0` 时回复。
  - `admin.list` 的日志级别由 `info` 降为 `debug`。
- `tests/smoke.php`
  - 增加针对 `StreamRegistryClient::handleMessage` 的断言：未握手时 `mid=0`、`ok=true` 且无 `op` 的回复触发握手并清空 outbox；带 `op` 的回复（如 `admin.cover.set`）或 `ok=false` 不触发握手、不清空 outbox；已握手后收到 `{"mid":0,"ok":true}` 不再进入握手分支。
- `docs/multiprocess/06-registry-protocol.md`
  - 补充 `admin.cover.set` 回复带 `op` 字段的说明，避免与 hello 握手回复混淆。

## 实现步骤

1. 修改 `StreamRegistryClient::handleMessage()` 的握手分支：条件改为 `!$this->handshaken && ($msg['mid'] ?? -1) === 0 && ($msg['ok'] ?? false) === true && !isset($msg['op']) && !isset($msg['paths'])`，日志 context 增加 `role`。
2. 修改 `StreamRegistryControl` 的 `admin.cover.set` 分支：回复改为 `json_encode(['mid' => $mid, 'ok' => true, 'op' => 'admin.cover.set'])`。
3. 修改 `StreamRegistryControl` 的 `record.load`（`not registered`）、`default`、`bad request` 三处回复，补充 `op` 字段或仅在 `mid > 0` 时回复。
4. 修改 `StreamRegistryControl` 的 `admin.list` 分支：`logger()->info` 改为 `logger()->debug`。
5. 在 `tests/smoke.php` 末尾增加上述握手判定断言。
6. 更新 `docs/multiprocess/06-registry-protocol.md` 中 `admin.cover.set` 的回复语义说明。

## 数据流与状态流转

```text
CoverProcess 定时器（60s）
  → 写封面文件
  → client.send('admin.cover.set', {...})        mid=0
  → control 处理并落封面索引
  → 回复 {"mid":0,"ok":true,"op":"admin.cover.set"}
  → 客户端因回复带 op，不进入握手分支，忽略该回复

其它 mid=0 回复（同类问题）：
  record.load not registered → {"mid":0,"ok":false,"reason":"not registered","op":"record.load"}
  default 未知 op            → {"mid":0,"ok":false,"reason":"unknown op: ...","op":"<op>"}
  bad request                → 仅 mid>0 时回复，不再产生 mid=0 回复

真实建连：
  → conn() 发送 hello (mid=0)
  → control 回复 {"mid":0,"ok":true}
  → handshaken=false 且 ok=true 且无 op → 置 true、flush outbox、记录带 role 的 handshake ok 日志
  → 后续任何 mid=0 的回复不再进入握手分支
```

## 验证方式

- 执行 `php -l src/Utils/StreamRegistryClient.php`、`php -l src/Utils/StreamRegistryControl.php`、`php -l tests/smoke.php`。
- 执行 `php tests/smoke.php`，确认新增断言通过且原有断言全部通过。
- 按团队流程不主动执行构建；如需上线验证，重启服务后观察日志：`handshake ok` 仅在启动建连时出现，不再每 60 秒出现；`admin.list` 不再刷 INFO。

## 风险与影响

- 握手判断增加 `!$this->handshaken` 与 `ok === true` 后，若 control 重启导致连接重建，`onClose` 已把 `handshaken` 置为 false，新连接的 hello 回复仍能正常触发握手，行为不变。
- `admin.cover.set` 回复带 `op` 字段后，客户端不会再误判为握手回复；`mid>0` 的调用仍通过 `pending` 按 mid 匹配正常返回。若后续希望减少无意义回包，可改为 `mid=0` 时不回复，与 `record.load`、`relay.load` 一致。
- `record.load`、`default` 的回复补 `op` 后仍保持原有 `mid`/`ok` 字段，任何按 `mid` 匹配的调用方不受影响；`bad request` 只在 `mid>0` 时回复，`mid=0` 的非法报文不再收到回包（客户端本身也不等待）。
- `record.load` 在 control 重启后持续返回 `not registered` 是 record worker 未重新注册的既有问题，本次只消除它触发的误判握手日志，不改变注册流程。
- `admin.list` 降为 DEBUG 后默认日志不再输出该行，排查管理后台轮询时需开启 DEBUG 级别或 `MP_DEBUG`。
- 不改变任何注册表状态、推送逻辑和媒体链路。
