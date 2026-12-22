# 修复 RTSP 仅 Digest 认证登录失败

## 方案确认状态

已确认（2026-12-22 10:37），按本方案实现。

## 目标

修复海康等 RTSP 源在关闭 Basic、只启用 Digest 认证时无法完成握手的问题。现有实现只支持 RFC 2069 风格的 Digest（无 `qop`），遇到海康常见的 `qop="auth"` 挑战会直接放弃，同时没有回传 `opaque`、`algorithm`、`qop`、`nc`、`cnonce`，且摘要计算把 RTSP 方法转成了小写。

## 改动范围

- `src/RemoteSource/Rtsp/RtspClient.php`
  - 完整解析 `WWW-Authenticate` 的 Digest 参数：`realm`、`nonce`、`algorithm`、`qop`、`opaque`、`stale`
  - 支持 `MD5` 与 `MD5-sess` 算法（未提供算法时按 RFC 默认 `MD5`）
  - 支持 `qop=auth` 的 RFC 2617 计算与应用头字段
  - 保留 RFC 2069 无 `qop` 兼容路径
  - 保留 Digest → Basic 协商，Digest 不可用时仍可退回 Basic
  - 修正 HA2 中 RTSP 方法大小写
  - 对同一 nonce 维护 `nc` 计数，每次请求递增
- `src/RemoteSource/Rtsp/RtspSource.php`
  - 从 RTSP URL 提取账号密码时做百分号解码，避免密码含 `@` `#` `/` 等字符时被错误编码参与摘要
- `tests/smoke.php`
  - 增加 RFC 2617 `qop=auth` 固定向量
  - 增加 RFC 2069、MD5-sess、opaque 回传、方法大小写相关断言
- `docs/rtsp-ingest-design.md`
  - 更新认证能力说明，明确支持 Digest 的 RFC 2069 与 RFC 2617 `qop=auth`

## 实现步骤

1. 扩展 Digest 质询缓存结构，保存 `username`、`algorithm`、`qop`、`opaque`、`stale` 以及 `MD5-sess` 所需的会话 HA1。
2. 解析挑战中的 `qop` 列表，优先选择 `auth`；不支持 `auth-int` 或其它算法时跳过该 Digest 挑战，若同时提供 Basic 则退回 Basic。
3. `digestAuthorization` 改为接收完整挑战上下文，按三种路径生成 Authorization：
   - 无 `qop`：`response = md5(HA1:nonce:HA2)`
   - `qop=auth`：`response = md5(HA1:nonce:nc:cnonce:auth:HA2)`
   - `MD5-sess`：先按 RFC 2617 生成会话 HA1，再参与上述两种 response 计算
4. Authorization 头回传规则：
   - `username`、`realm`、`nonce`、`uri`、`response`、`cnonce`、`opaque` 使用引号
   - `algorithm`、`qop`、`nc` 使用裸 token，不加引号
   - `opaque` 即使为空字符串，只要挑战提供就原样回传
5. 发送每个请求前按当前方法和 URI 计算 Digest；同一 nonce 的 `nc` 从 `00000001` 起递增，跨连接或新 nonce 重置。认证方案在连接内锁定，以避免服务端对后续请求重复返回 401 时误切到 Basic。
6. 修正 HA2 方法大小写：使用 RTSP 请求行原始方法（如 `DESCRIBE`），不转小写。
7. URL 凭据解析使用 `rawurldecode()`，与代理账号密码的处理保持一致。
8. 更新测试与文档，运行 `php tests/smoke.php` 验证。

## 数据流与认证流程

```mermaid
sequenceDiagram
    participant C as RtspClient
    participant S as RTSP 源

    C->>S: OPTIONS rtsp://host/path
    S-->>C: 401 + WWW-Authenticate: Digest realm/nonce/qop/opaque/algorithm
    C->>C: 解析挑战，生成 cnonce，nc=00000001
    C->>S: OPTIONS + Authorization: Digest ...
    S-->>C: 200 OK
    C->>S: DESCRIBE + Authorization（同一 nonce，nc=00000002，按 DESCRIBE/URI 重算）
    S-->>C: 200 + SDP
    C->>S: SETUP / PLAY + Authorization（nc 继续递增）
    S-->>C: 200 + 交织 RTP 数据
```

凭据处理流程：

1. `RelaySourceManager` 保存含账号密码的 RTSP URL。
2. `RtspSource` 从 URL 提取并百分号解码 `user:pass`，构造不含凭据的 URL 后再传给 `RtspClient`。
3. `RtspClient` 收到 401/407 后解析质询，选择 Digest 或 Basic。
4. 后续每个请求根据 `method + uri + nonce + nc + cnonce` 实时计算 Authorization，避免复用上一个请求的摘要。

## 验证方式

- 运行 `php tests/smoke.php`
  - RFC 2617 官方固定向量：`qop=auth`、`nc=00000001`、`cnonce=0a4f113b` 的 response 必须匹配
  - RFC 2069 旧式固定向量仍保持兼容
  - `MD5-sess` 会话 HA1 计算正确
  - `opaque=""` 原样回传
  - 方法大小写保持 `DESCRIBE`
- 使用本地 RTSP 源做认证回归
  - 仅返回 Digest + `qop=auth` 时能完成 OPTIONS → DESCRIBE → SETUP → PLAY
  - 仅返回 Digest + 无 `qop` 时仍能完成握手
  - 同时返回 Digest 与 Basic 时仍按 Digest → Basic 协商

## 风险与影响

- 部分设备对 `qop` 支持不符合标准；修复后仍保留无 `qop` 路径，Digest 失败时继续保留 Basic 回退。
- `nc` 计数在同一 nonce 内递增；若设备严格要求每个请求唯一，重连后使用新 nonce 会重置计数。
- URL 中百分号编码的账号密码现在按标准解码；未编码凭据的行为不变。
- 本次改动只涉及 RTSP 拉流认证，不影响 RTMP、HTTP-FLV、WS-FLV、HLS 和录像链路。
