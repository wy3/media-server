# 会话剩余问题交接

本文记录 2026-12-21 会话处理 RTSP 稳定性、解码质量、内存泄漏、Workerman status busy、Docker 部署后仍未闭环的事项。已解决的问题见对应提交，不在本文重复。

## 当前状态

| 项 | 状态 |
|---|---|
| 工作分支 | `develop`（工作区干净） |
| 分支同步 | `develop` 领先 `master` 1 个提交（`f751847` Docker FFmpeg configure 参数修复） |
| 运行时 | WorkerMan 10 个进程 + 源站进程（MediaMTX / ffmpeg / flv_origin / HTTP 服务）在运行 |
| relay 流 | 全部 STOPPED |
| Docker 构建 | 用户验证中，尚未确认通过 |

## 待处理事项

### 1. Docker 构建验证（进行中，优先级最高）

背景：Dockerfile 已修复三个构建期问题——composer 镜像认证超时（改用 composer.phar）、FFmpeg 归档目录名（`--strip-components=1`）、FFmpeg configure 参数不兼容（去掉 6.1.1 不支持的 `--disable-jack` 等）。最后一个修复提交 `f751847` 尚未验证。

待验证点：

- FFmpeg 精简构建 `make` 阶段能否完成
- composer 能否从 packagist 拉取依赖（国内网络可能慢，必要时配国内镜像源）
- `pecl install event` 在 PHP 8.4 下能否编译通过
- 容器启动后封面 FFI 库是否可用（`CoverDecoder::isAvailable()`）
- 容器内 status 文件位于 `/app`（非 `/mnt`），不触发 start.php 的 WSL 特判，使用默认路径——属预期行为

若构建在 composer 阶段报网络错误，可考虑给 composer 配置国内镜像源；若 FFmpeg 阶段报错，优先检查 configure 参数是否仍与 6.1.1 匹配。

### 2. 分支同步

`develop` 上的 `f751847` 尚未同步到 `master`。需要发布时，将 develop 合并回 master（`git checkout master && git merge --ff-only develop` 或按团队流程发 PR）。

### 3. 演示环境 relay 全部 STOPPED

实测当前 6 路 relay 均处于 STOPPED：

```
demo_h264_flv    STOPPED
demo_h264_hls    STOPPED
demo_h265_flv    STOPPED
demo_h265_hls    STOPPED
```

源站进程（MediaMTX、4 个 ffmpeg、2 个 flv_origin、HTTP 服务）正常，WorkerMan 正常。需要恢复演示时执行：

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
| `61b821f` / `26ddf33` / `0c3bc49` / `f751847` | Docker 部署配置及构建问题修复 |
