# 会话剩余问题交接

本文记录 2026-12-21 会话处理 RTSP 稳定性、解码质量、内存泄漏、Workerman status busy、Docker 部署后仍未闭环的事项，以及 2026-12-22 完成的录像页面、自动录像开关、回放边下边播、RTSP 仅 Digest 认证和 control 启动崩溃修复。已解决的问题见对应提交。

## 当前状态

| 项 | 状态 |
|---|---|
| 工作分支 | `develop`（本轮全部修复已提交：`8897d56`、`375b853`、`487d3fc`、`328f80b`） |
| 分支同步 | `develop` 领先 `origin/develop` 1 个提交（`328f80b`）；`origin/develop` 指向 `487d3fc` |
| 运行时 | WorkerMan 全部 8 个 worker 稳定运行（record exit_count=0）；control 数字字符串 id 启动崩溃已修复 |
| 演示 relay | 6 路 STOPPED；测试源 `test_hik_rtsp` RUNNING，可正常播放 |
| Docker 构建 | 已通过 FFmpeg 编译；FFI 扩展缺 libffi-dev 已修复；后续阶段待验证 |

## 已完成事项

### 海康 RTSP 流认证问题

用户提供的测试源 `rtsp://admin:what.wifi@192.168.100.1:2555/PSIA/streaming/channels/501`（Windows SSH 隧道 2554 经 netsh portproxy 转发到 2555，只能通过 WSL 的 `192.168.100.1` 访问）已完成修复，源视频为 H264 / 960x576 / 25fps / 无音频。

`src/RemoteSource/Rtsp/RtspClient.php` 的改动：

1. 同名头合并：摄像头同时返回 Digest 与 Basic 两个 `WWW-Authenticate` 头，不再互相覆盖
2. 认证字段解析：支持 `realm` / `nonce` / `algorithm` / `qop` 任意顺序及引号值
3. 401 后重发被拒绝的原请求（方法和 URI），不再固定重发 DESCRIBE
4. 新增 Digest → Basic 协商：先尝试 Digest；该摄像头的 Digest 即使使用最新 nonce 仍返回 401，自动切换到其同时提供的 Basic 后握手成功
5. 后续每个请求自动注入当前 Authorization；Digest 按 method + URI 实时计算
6. DESCRIBE 的 SDP body 按 `Content-Length` 读取，避免把 SDP 当作后续信令误解析

验证：在 WSL 中直接运行 `RtspClient` 连接真实摄像头，`sdp` 收到 1 路 H264 轨道，`PLAY ready` 回调触发，连续收到 300+ 个交织 RTP 包（约 0.9 MB），握手和收流均正常。

### RTSP 仅 Digest 认证登录失败（已提交 `487d3fc`）

用户反馈海康摄像头关闭 Basic、只启用 Digest 后拉流无法登录。根因是旧实现只支持 RFC 2069 的无 `qop` 摘要，遇到海康常见的 `qop="auth"` 质询会直接放弃；且没有回传 `opaque`、`algorithm`、`qop`、`nc`、`cnonce`，HA2 还把 RTSP 方法错误转成小写。

修复：
- `RtspClient` 解析完整 Digest 质询，支持 `MD5` / `MD5-sess` 与 `qop=auth`，保留无 `qop` 和 Basic 回退
- Authorization 原样回传 `opaque`，按同一 nonce 递增 `nc`，HA2 使用请求行原始方法
- `RtspSource` 从 URL 提取账号密码时做百分号解码
- 验证：`php tests/smoke.php` 229 项通过；反射验证海康式 `qop=auth` 质询可生成正确 Authorization

### control worker 因数字字符串 id 启动崩溃（已提交 `328f80b`）

Docker 日志显示 control worker 以退出码 64000 循环重启：`RelaySourceManager::persist(): Argument #1 ($id) must be of type string, int given`。根因是 SQLite 中 `relay_runtime.source_id = "301"`，PHP 数组键把数字字符串自动转成整数；`strict_types=1` 下传给 `persist(string $id)` 触发 `TypeError`。

修复：
- `RelaySourceManager` 构造加载、`list()`、`dispatchPending()`、`unregisterWorker()` 等遍历配置 id 时统一转回字符串
- 新增 smoke 回归：数字字符串 id 的 runtime 行可正常恢复为 `STOPPED`，列表中 id 保持字符串
- 验证：`php tests/smoke.php` 232 项通过

### 海康 RTSP 关键帧被丢弃导致无法播放

`RtpDepacketizer` 的 `MAX_FU_SIZE` 为 64 KB，而该摄像头 960x576@25fps 的 IDR 经 FU-A 重组后约 76–106 KB，所有关键帧被丢弃，共享内存 `lastKeySeq=0`、`gopBroken=1`，播放端只能拿到空 FLV 头。

修复：
- `MAX_FU_SIZE` 提高到 8 MiB（对齐默认 GOP 环容量），超限时记录 warning 日志
- 验证：`lastKeySeq` 正常递增、`gopBroken=0`；HTTP-FLV 拉流约 2.2 MB/次，连续 5 次成功，ffmpeg 完整解码 0 错误（240 帧），RTMP 播放同样正常，录像分段生成且可完整解码

### record worker 因残留录像任务反复崩溃

control 启动时恢复了一条指向 `/live/test_hik_rtsp` 的残留录像任务并派发，但该流当时没有共享内存段，`RecordProcess::assignTask()` 直接调用 `onFrame()` 抛出 `Missing shm directory entry`，导致 record worker 以退出码 64000 循环重启（476 次）。

修复：
- `RecordProcess::assignTask()` 通过 `ShmStreamDirectory::get()` 判断流段是否存在，不存在时显式拒绝任务（`record.assign.ack ok=false reason=STREAM_NOT_FOUND`），不再抛异常杀死 worker
- `StreamRegistryControl::handleAssignAck()` 收到 `STREAM_NOT_FOUND` 直接标记任务 FAILED，不再每 2 秒无限重派
- 验证：重启后全部 8 个 worker `exit_count=0`，record 稳定运行，`test_hik_rtsp` 录像任务正常执行并持续生成分段

### 录像页面与回放改造（已提交 `8897d56`）

- 录像页面：按推流路径聚合为一条记录（显示分段数/总大小）；修复弹窗关闭按钮换行；新增单流清理与全部清理按钮。
- 清理录像：`RecordIndex::clear()` 按流名前缀删除目录下所有 `.mp4`（含未入索引的旧文件）；新增 `RecordGeneration` 共享内存代次，避免正在写入的分段在清理后“复活”。
- 自动录像开关：拉流配置新增 `autoRecord`，**默认关闭**；开启后拉流发布本地流时自动创建录像任务，关闭则只转播；直播列表手动开关仍可覆盖。
- 回放：改为输出**标准 MP4**（ftyp + moov 完整样本表 + mdat），支持 HTTP Range（206 + Accept-Ranges），先发 ftyp+moov 让播放器初始化，再按样本区间流式发送 mdat；前端回归原生 `<video src>`，任何播放器通用、边下边播。
- 时间轴可拖动（已提交 `375b853`）：标准 MP4 的 mvhd/stts 时长正确但 mdhd/tkhd duration 为 0，导致浏览器 `seekable` 为空；回填这两个字段后实测 `duration=11.081`、`seekableEnd=11.081`，跳到 5 秒正常。
- 验证：`ffmpeg -v error` 解码无错误；curl 完整/Range 请求均正确；浏览器 UI 点击播放约 1 秒出画面；`tests/smoke.php` 222 项通过；`vue-tsc` 与 `vite build` 通过；8 个 worker 稳定。

以上改动均已提交，工作区干净。

## 待处理事项

### 1. Docker 构建验证（进行中）

背景：Dockerfile 已修复多个构建期问题——composer 镜像认证超时（composer.phar）、FFmpeg 归档目录名（`--strip-components=1`）、FFmpeg configure 参数不兼容（去掉 6.1.1 不支持的 `--disable-jack` 等）、FFI 扩展缺 `libffi-dev`。

**已验证进展**：FFmpeg 精简构建（configure + make，约 217 秒）已通过；卡点推进到 PHP 扩展阶段，`libffi-dev` 修复已提交但尚未重新构建验证。

待验证点：

- `docker-php-ext-install ffi` 在装上 libffi-dev 后能否通过
- `pecl install event` 在 PHP 8.4 下能否编译通过
- composer 能否从 packagist 拉取依赖（国内网络可能慢，必要时配国内镜像源）
- 容器启动后封面 FFI 库是否可用（`CoverDecoder::isAvailable()`）
- 容器内 status 文件位于 `/app`（非 `/mnt`），不触发 start.php 的 WSL 特判，使用默认路径——属预期行为

### 2. 分支同步

本轮修复已提交到 `develop`：

- `8897d56`：RTSP 认证/关键帧、录像自动开关、标准 MP4 回放与清理
- `375b853`：回填 mdhd/tkhd duration 使回放时间轴可拖动
- `487d3fc`：RTSP 仅 Digest 认证支持（RFC 2617 `qop=auth`）
- `328f80b`：修复数字字符串 id 导致 control worker 启动崩溃

`develop` 当前领先 `origin/develop` 1 个提交（`328f80b`）。需要发布时，按团队流程推送并把 develop 合并回 master。

### 3. 演示环境 relay 状态

6 路演示 relay 全部 STOPPED；另新增测试源 `test_hik_rtsp`（见上）。恢复演示命令：

```bash
bash tests/restart_relay.sh \
  demo_h264_flv demo_h265_flv demo_h264_hls demo_h265_hls \
  demo_h264_rtsp demo_h265_rtsp
```

### 4. 历史残留 FAILED 录像任务

`record/registry.db` 中仍有 4 个历史 FAILED 任务：

```
/live/demo_h264@1797815231096_a5909e
/live/demo_h264_hls@1797815231099_f631b8
/live/demo_h265@1797815231102_87f810
/live/demo_h265_hls@1797815231104_04f1d1
```

这些是启动竞态修复前被错误标记 FAILED 的遗留记录。修复（`fc7f639`）只保证之后启动时不再误判，不会复活已 FAILED 的历史任务。对应录像开关已关闭，不影响使用。可忽略，或按需从 `record_tasks` 表清理。

### 5. status busy 修复的适用范围

`start.php` 的修复只在 Linux + 项目路径位于 `/mnt/`（WSL2 drvfs）时把 status 文件重定向到 `/tmp`，规避 drvfs 多进程并发追加写互相覆盖的问题。该修复已实测：9 个 worker 全部恢复 `[idle]`。

真实 Linux 服务器或 Docker 容器（路径 `/app`）不触发该分支，使用 Workerman 默认 status 路径，属预期行为。

## 相关提交

| 提交 | 内容 |
|---|---|
| `a19ea19` | RTSP 保活、帧暂存、解包与时间线、HEVC 掩码、封面内存泄漏 |
| `d118663` | WSL2 status busy 修复 |
| `fc7f639` | 启动录像任务误判 FAILED 修复 |
| `61b821f` / `26ddf33` / `0c3bc49` / `f751847` / `0e82ff1` | Docker 部署配置及构建问题修复（最后一个是 libffi-dev） |
| `631c6c3` | 本交接文档初版 |
| `4b538da` | record worker revoke 崩溃修复（shm 目录缺失 + shmop_close 弃用） |
| `8897d56` | RTSP 认证/关键帧、自动录像开关、标准 MP4 回放与清理、录像页面修复 |
| `375b853` | 回填 mdhd/tkhd duration 使回放时间轴可拖动 |
| `487d3fc` | RTSP 仅 Digest 认证：RFC 2617 `qop=auth`、MD5-sess、opaque/nc/cnonce、URL 凭据解码 |
| `328f80b` | 修复数字字符串 id 导致 control worker 启动崩溃 |

## 工作区改动

`workerman.log` 有运行产生的未提交改动，不属于代码修复。其余本轮改动已提交到 `develop`。
