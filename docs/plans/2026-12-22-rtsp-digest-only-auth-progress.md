# RTSP 仅 Digest 认证登录失败修复进度

## 2026-12-22 需求提出

- 阶段：需求提出
- 做了什么：用户反馈 RTSP 拉流时，如果摄像头只开启 Digest 认证则无法正常登录；设备为海康，RTSP URL 已包含 `user:pass`。
- 结论：现有修复依赖 Digest → Basic 协商，海康关闭 Basic 后失去兜底，问题集中在 Digest 实现本身。
- 下一步：核对 RFC 与海康常见挑战形态，确定修复范围并输出方案。

## 2026-12-22 方案确认

- 阶段：方案确认
- 做了什么：查证 RFC 2617 / RFC 7616 / RFC 2326 与 gortsplib 源码；确认当前实现拒绝 `qop=auth`，不回传 `opaque/algorithm/qop/nc/cnonce`，且 HA2 方法被错误转成小写；整理海康常见的 `qop="auth"` 挑战样本。
- 结论：方案文档已写入 [2026-12-22-rtsp-digest-only-auth.md](./2026-12-22-rtsp-digest-only-auth.md)，用户已确认。

## 2026-12-22 实现中

- 阶段：实现中
- 做了什么：用户确认方案，开始修改代码。
- 结论：实现中。

## 2026-12-22 开发完成

- 阶段：开发完成
- 做了什么：
  - `RtspClient` 扩展 Digest 质询解析与缓存，支持 `MD5` / `MD5-sess`、`qop=auth`、`opaque`、`nc`、`cnonce`，保留无 `qop` 与 Basic 回退
  - 修正 HA2 方法大小写，按当前方法和 URI 实时计算 Authorization，并对同一 nonce 递增 `nc`
  - 认证方案改为连接内锁定，避免后续请求偶发 401 时误切到 Basic
  - `RtspSource` 从 URL 提取凭据时做百分号解码
  - 更新 `tests/smoke.php` 与 `docs/rtsp-ingest-design.md`
- 结论：代码已完成，语法检查和单元测试通过。
- 下一步：按团队流程不主动构建，等待用户检查；如需验证真实设备，使用仅 Digest 的海康源实际拉流确认。

## 2026-12-22 验证中

- 阶段：验证中
- 做了什么：
  - 执行 `php -l src/RemoteSource/Rtsp/RtspClient.php`
  - 执行 `php -l src/RemoteSource/Rtsp/RtspSource.php`
  - 执行 `php -l tests/smoke.php`
  - 执行 `php tests/smoke.php`
- 结论：三个文件语法检查通过；smoke 测试 `ALL 229 CHECK(S) PASSED`。
- 下一步：补充针对海康式质询头的解析验证，并等待用户检查实际拉流结果；未执行构建验证。

## 2026-12-22 验证完成

- 阶段：已完成
- 做了什么：
  - 通过反射调用认证质询解析路径，验证 `qop=auth` + `opaque` + `algorithm="MD5"` 的海康式挑战能正确解析，生成的 Authorization 包含 `qop=auth`、`nc=00000001`、`cnonce`、`opaque` 与裸 token `algorithm=MD5`
  - 执行 `git diff --check`，无空白错误
  - 用户确认实际拉流正常，修复已提交 `487d3fc`
- 结论：仅 Digest 认证场景修复闭环；未执行生产构建。
- 下一步：无。