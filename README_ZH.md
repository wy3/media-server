# PHP Media Server

[English](README.md) | 简体中文

[![CI](https://github.com/wy3/media-server/actions/workflows/ci.yml/badge.svg)](https://github.com/wy3/media-server/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.2-777bb4.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Latest Release](https://img.shields.io/github/v/release/wy3/media-server?color=green)](https://github.com/wy3/media-server/releases)
[![Website](https://img.shields.io/badge/website-wy3.github.io%2Fmedia--server-2563eb)](https://wy3.github.io/media-server/)

> 基于 [Workerman](https://www.workerman.net) 实现的 PHP 流媒体服务器：RTMP / HTTP-FLV / WS-FLV 推流接入，RTMP / HTTP-FLV / WS-FLV 播放，RTSP / HTTP-FLV / WS-FLV / HLS 远端拉流，录像与指定时间回放，服务端封面截图，内置管理后台。

📺 项目主页（含界面预览与压测数据）：https://wy3.github.io/media-server/zh/ · [English](https://wy3.github.io/media-server/)

## 目录

- [功能特性](#功能特性)
- [环境要求](#环境要求)
- [快速开始](#快速开始)
- [界面预览](#界面预览)
- [配置](#配置)
- [录像与回放](#录像与回放)
- [管理 API](#管理-api)
- [性能基准](#性能基准)
- [测试](#测试)
- [目录结构](#目录结构)
- [已知限制](#已知限制)
- [致谢](#致谢)

## 功能特性

### 直播

- 推流接入
  - RTMP：推流监听地址（默认 `rtmp://<host>:1935/<app>/<stream>`）
  - HTTP-FLV：`POST` + chunked FLV 请求体，推流 HTTP 监听地址（默认 `:18081`）
  - WS-FLV：WebSocket 二进制帧承载 FLV 字节流（`ws://<host>:18081/<app>/<stream>.flv`）
- 播放分发
  - RTMP：播放监听地址（默认 `rtmp://<host>:1936/<app>/<stream>`）
  - HTTP-FLV：播放 HTTP 监听地址（默认 `http://<host>:18080/<app>/<stream>.flv`）
  - WS-FLV：`ws://<host>:18080/<app>/<stream>.flv`
  - 支持查询参数过滤：`disableAudio`、`disableVideo`、`disableGop`
- 编解码支持：H.264 / H.265（HEVC）视频、AAC 音频
- H.265 支持 Enhanced RTMP（`codecId=0` + `hvc1` FourCC）与旧版 `codecId=12` 两种封装。FourCC 是 Enhanced RTMP 中标识视频编码的四字符代码。

### 封面截图

服务端为直播流生成封面，无需浏览器参与解码：

- 独立的 `cover` 进程池通过 FFI/libav 解码最新关键帧，写出 JPEG 到 `public/covers/`
- 每个 cover 进程按 `crc32(path) % coverCount` 分片，同一路流始终只由一个进程处理
- 流列表来自共享内存目录，封面刷新不依赖注册表进程在线
- 刷新周期可配（`MP_COVER_REFRESH_INTERVAL`，默认 60 秒），`MP_COVER_COUNT` 设置进程数
- 封面通过 `/covers/<文件名>.jpg` 访问
- 管理后台直播列表展示缩略图；首次打开时显示本地绘制的图片占位画面，不依赖默认图片加载失败样式，封面生成后自动显示
- 页面按封面生成周期（默认 60 秒）重新请求缩略图，请求带时间戳参数以绕开浏览器缓存
- 点击缩略图或占位画面可放大查看，大图也按相同周期自动更新；按 `Esc` 或点击空白处关闭
- 支持 H.264 与 H.265（HEVC）。H.265 解码器有重排序缓冲，每次截图会连续送入多帧

### 远端拉流配置（实验性）

`relay` 进程可将远端 RTSP、HTTP-FLV、WS-FLV 或 HLS 地址拉取为本机直播流：

- 在「拉流配置」页面新增、编辑、启动、停止或删除配置，支持协议、本地流路径、自动录像和全局代理设置
- RTSP 支持 Digest 与 Basic 认证；源端接受 Basic 时会使用 Basic 完成握手
- RTSP 音频支持 AAC-LC 直通（RFC 3640 AAC-hbr）；`audioPolicy=use`（默认）使用音频轨道，`ignore` 忽略音频。G.711（PCMU/PCMA）音频暂未转码，转码设计见 [docs/rtsp-audio.md](docs/rtsp-audio.md)
- 本地流复用现有的播放、录像与封面截图流程；配置与运行状态保存在 SQLite 中
- 服务启动后可自动拉流；状态、最近错误和最近连接时间显示在列表中
- 远端拉流的自动录像默认关闭，可在每条配置中单独开启；直播列表中的手动录像开关仍然生效
- 通过 `MP_RELAY_COUNT` 设置拉流 worker 数

### 录像（实验性）

- H.264/AAC、H.265/AAC 实时封装为 fMP4（`ftyp + moov + moof/mdat`）
- 按关键帧边界切分片（`fragmentDurationMs`，默认 2000 ms）
- 按关键帧边界轮转分段（`segmentDurationMs`，默认 60000 ms），每段一个独立 `.mp4`
- 纯视频流、纯音频流、音视频流均可录制
- 每个分段自带完整 `moov`，可单独播放，也可被 `ffprobe` / 浏览器直接解析
- 分段索引存于 SQLite（`recordings.db`，WAL 模式），支持按推流路径检索
- 录像页按推流路径聚合展示，支持按单路或全部清理录像

### 指定时间回放（实验性）

回放运行在独立的 playback 进程池，默认端口 18082，与管理后台分离。慢客户端不会影响管理后台或直播分发。

- `GET /playback/{publishPath}?start={毫秒}&end={毫秒}`
- `start` / `end` 为毫秒墙钟时间戳；省略 `end` 表示播放到末尾
- 服务端跨分段切片，把所选范围重新封装为标准 MP4（`ftyp + moov[完整样本表] + mdat`），以 `video/mp4` 返回
- `mvhd`、`tkhd` 和 `mdhd` 写入输出时长，标准播放器可获得可拖动的时间轴
- 响应支持 HTTP Range 请求：`Accept-Ranges: bytes`，按需返回 `206 Partial Content`
- 视频从 `start` 之前最近的关键帧起播，音频起点跟随视频关键帧，保证音画时长一致
- 分段边界按解码时间轴连续续接
- `mdat` 数据按块从源分段文件流式发送，内存占用与回放时长无关
- 管理后台播放器使用原生 `<video src>`，无需 Media Source Extensions

### 管理后台

- 入口：`http://<host>:18099/admin/`
- Token 登录鉴权（进程内 token，默认有效期 24 小时，服务重启后失效）
- 面板：仪表盘、直播管理（实时码率、流详情、封面放大与自动更新）、录像管理（按流聚合、清理与指定时间回放）、拉流配置（含 RTSP 与自动录像）、系统设置
- 所有固定文案均由 i18n 资源提供，包括拉流任务状态；中英文切换后界面即时更新
- 中英双语界面，右上角切换语言，选择记录在浏览器 localStorage

### E2E 测试

- 数据驱动用例集，覆盖 推流 → 录像 → 回放 → 解码校验 的完整流程

## 环境要求

- PHP >= 8.2（已在 PHP 8.3 / 8.4 + Workerman 5.2 验证），扩展：`json`
- Composer
- 扩展：`shmop`（多进程共享内存）；支持 Linux / WSL 部署，`event` 可选且可提升吞吐
- 封面截图额外需要 `ffi` 扩展，以及 `vendor/ffmpeg/lib` 下的精简 `libavcodec.so.60` / `libavutil.so.58`（仅 Linux）。不需要封面时设 `MP_COVER_COUNT=0`。
- 运行 E2E 测试需要 `ffmpeg` / `ffprobe`

## 快速开始

```bash
composer install
php start.php
```

所有服务均按多进程模式运行。监听地址/端口和进程数在 `start.php` 中通过 `MediaServer\ServerConfig` 配置：

| 服务 | 配置字段 | 默认值 |
|---|---|---|
| 推流 RTMP | `$ingestRtmpHost` / `$ingestRtmpPort` | `0.0.0.0:1935` |
| 推流 HTTP-FLV | `$ingestHttpHost` / `$ingestHttpPort` | `0.0.0.0:18081` |
| 拉流 RTMP | `$playRtmpHost` / `$playRtmpPort` | `0.0.0.0:1936` |
| 拉流 HTTP-FLV / WS-FLV | `$playHttpHost` / `$playHttpPort` | `0.0.0.0:18080` |
| 管理后台 | `$adminHttpHost` / `$adminHttpPort` | `0.0.0.0:18099` |
| 录像回放 | `$playbackHttpHost` / `$playbackHttpPort` | `0.0.0.0:18082` |
| 远端拉流 | `MP_RELAY_COUNT` | `1` |
| 注册中心 | `$registryHost` / `$registryPort` | `0.0.0.0:18090` |

推流与拉流各自独立监听。`$ingestCount` / `$playCount` / `$recordCount` / `$coverCount` / `$relayCount` / `$playbackCount` 控制 worker 数；环境变量 `MP_INGEST_*_PORT` / `MP_PLAY_*_PORT` / `MP_PLAYBACK_*_PORT` 可覆盖监听端口。封面生成用 `MP_COVER_COUNT` 开关（设 `0` 关闭）。

录像回放运行在独立的 playback 进程池，地址为 `http://<host>:18082/playback/<app>/<stream>?start=<毫秒>&end=<毫秒>`；管理后台不处理回放请求。

### 推流

```bash
ffmpeg -re -stream_loop 1 -i file.mp4 -c:v libx264 -c:a aac -f flv rtmp://127.0.0.1/live/stream
```

### 播放

| 协议 | 地址 |
|---|---|
| RTMP | `rtmp://127.0.0.1/live/stream` |
| HTTP-FLV | `http://127.0.0.1:18080/live/stream.flv` |
| WS-FLV | `ws://127.0.0.1:18080/live/stream.flv` |

Web 播放可配合 [mpegts.js](https://github.com/xqq/mpegts.js)、[Aliplayer](http://player.alicdn.com/aliplayer/setting/setting.html)；桌面端可用 `vlc` / `ffplay`。

### 管理后台

浏览器打开 `http://127.0.0.1:18099/admin/`，默认账号在 `start.php` 中配置。

## 界面预览

管理后台默认简体中文，点击右上角语言下拉框可切换 English，选择会保存在浏览器本地。

| 登录 | 仪表盘 |
|---|---|
| ![登录](docs/screenshots/login.png) | ![仪表盘](docs/screenshots/dashboard.png) |

| 直播管理与预览 | 录像回放 |
|---|---|
| ![直播预览](docs/screenshots/live-preview.png) | ![录像回放](docs/screenshots/playback.png) |

| 录像列表 | 系统设置 |
|---|---|
| ![录像管理](docs/screenshots/record.png) | ![系统设置](docs/screenshots/settings.png) |

英文界面：

| Dashboard | Live streams |
|---|---|
| ![Dashboard](docs/screenshots/dashboard-en.png) | ![Live streams](docs/screenshots/live-en.png) |

| Login | Settings |
|---|---|
| ![Login](docs/screenshots/login-en.png) | ![Settings](docs/screenshots/settings-en.png) |

| 拉流配置（中文） | Pull configs（English） |
|---|---|
| ![拉流配置](docs/screenshots/relay.png) | ![Pull configs](docs/screenshots/relay-en.png) |

| 封面放大（中文） | Cover zoom（English） |
|---|---|
| ![封面放大](docs/screenshots/cover-zoom.png) | ![Cover zoom](docs/screenshots/cover-zoom-en.png) |

## 配置

编辑 `start.php`：

```php
// 录像
\MediaServer\Recorder\RecorderManager::$enabled = true;                     // 录像开关
\MediaServer\Recorder\RecorderManager::$recordPath = __DIR__ . '/record';   // 录像根目录
\MediaServer\Recorder\RecorderManager::$fragmentDurationMs = 2000;          // fMP4 分片时长
\MediaServer\Recorder\RecorderManager::$segmentDurationMs = 60000;          // 单个分段文件时长

// 管理后台
\MediaServer\Admin\AdminAuth::$username = 'admin';
\MediaServer\Admin\AdminAuth::$password = 'admin123';
\MediaServer\Admin\AdminAuth::$tokenTtl = 86400;                            // token 有效期（秒）
```

封面截图通过环境变量配置：

| 变量 | 默认值 | 说明 |
|---|---|---|
| `MP_COVER_COUNT` | `1` | 封面进程数；设为 `0` 关闭封面生成 |
| `MP_COVER_REFRESH_INTERVAL` | `60` | 刷新周期（秒） |
| `MP_COVER_TRACE` | 未设置 | 设为 `1` 时每个进程把分片处理记录写入 `/tmp/cover_trace_<shardId>.log` |

共享内存流目录容量通过 `MP_SHM_DIRECTORY_CAPACITY` 配置（默认 `8192` 条；每路并发流占 1 条，默认容量可容纳 6400 路并发推流）。目录段由 control 进程创建，其它进程以段头记录的容量为准。

生产环境请务必修改默认账号密码，并将管理后台与回放接口置于反向代理的访问控制之后。

## 录像与回放

录像目录结构：

```
record/
├── recordings.db           # SQLite 索引（streams + segments）
└── live_stream/            # 每个推流路径一个目录（"/" 归一为 "_"）
    ├── xxx.mp4
    └── yyy.mp4
```

- 推流路径会安全化为目录名，例如 `/live/stream` → `live_stream`
- `recordings.db` 保存每段的起止墙钟时间、时长与编码元数据
- 回放请求由独立 playback 进程池处理，在服务端完成切片与重封装：

```http
GET http://127.0.0.1:18082/playback/live/stream?start=1788165249473&end=1788165554005
```

响应为标准 MP4 文件，包含 `Content-Type: video/mp4`、`Accept-Ranges: bytes` 和 `Content-Length`。它支持 HTTP Range 请求，可直接赋给 `<video src>`。`mvhd`、`tkhd` 和 `mdhd` 会写入输出时长，浏览器因此可获得可拖动的时间轴。

## 管理 API

所有管理调用统一走一个入口：

```http
POST /api
Content-Type: application/json
X-Auth-Token: <token>

{"name": "listPushStream", "args": []}
```

除 `login` 外的调用都必须携带有效 token（`X-Auth-Token` 头、`Authorization: Bearer <token>`，或 `token` 查询参数），否则返回 401。

| name | 说明 | args |
|---|---|---|
| `login` | 登录，返回 `{token, expires}` | `[username, password]` |
| `logout` | 使当前 token 立即失效 | `[token]` |
| `getServerStats` | 运行时长、推流/播放数、内存占用 | `[]` |
| `listPushStream` | 直播流列表，可按路径过滤 | `[path?]` |
| `listRecordFiles` | 录像分段列表，可按路径过滤 | `[path?]` |
| `listRecordStreams` | 按推流路径聚合的录像列表 | `[]` |
| `clearRecordings` | 删除某路或全部录像的分段文件与索引 | `[path?]` |
| `getPlayStreamCount` | 各路径的播放连接数 | `[path?]` |
| `getSettings` | 当前配置（不含敏感信息） | `[]` |
| `adminRecordSet` | 设置某路流的录像开关 | `[{path, enabled}]` |
| `adminRecordList` | 列出所有显式录像开关 | `[]` |
| `listRelaySources` | 列出远端拉流配置及运行状态 | `[]` |
| `saveRelaySource` | 新增或修改拉流配置，支持 `autoRecord` | `[{source}]` |
| `removeRelaySource` | 删除拉流配置 | `[{id}]` |
| `startRelaySource` / `stopRelaySource` | 启动或停止拉流任务 | `[{id}]` |
| `getProxyUrl` / `setProxyUrl` | 读取或设置全局 HTTP 代理 | `[]` / `[{proxyUrl}]` |
| `listCovers` | 封面索引（`path` → `{file, generatedAt, source}`） | `[]` |
| `refreshCover` | 通知封面进程立即为某路流截图 | `[{path}]` |

录像任务由 control 统一分配，同一路流同一时间只有一个录像执行者；任务带会话标识和版本，执行进程故障时会重新分配。按流录像开关状态持久化在 SQLite，服务重启后保留。拉流配置提供 `autoRecord` 开关：开启后，拉流产生的本地流默认开始录像；关闭后保持不录像，除非在直播列表中手动开启。

封面图片以静态文件形式提供：`/covers/<文件名>.jpg`。文件名由推流路径按与录像目录相同的白名单规则生成，路由只接受 `^[A-Za-z0-9_\-\.]+$` 的文件名，防止路径穿越。

只读调用也支持 `GET /api?name=...&args=[...]`。

## 性能基准

服务按功能拆分为多个单用途进程（control / ingest / play / record / admin / playback），
通过增加 play 或 ingest 进程提升并发能力。

**测试条件**：AMD Ryzen 9 9900X（12C/24T）、WSL2（Ubuntu 24.04 /
PHP 8.3.6 / event 3.2.0）、1080p30 4096 kb/s、Linux ffmpeg `-c copy` 推流
（`-f tee -use_fifo 1`）、srs-bench `sb_rtmp_load` 拉流、录像关闭。

### 性能数据（WSL2）

服务使用 Workerman 原生多进程（`php start.php start`，
`$worker->count` + `reusePort` 共享端口）。Linux 下可将 worker 绑定到
**物理核心**（`MP_CPU_AFFINITY=1`；control→core 0，ingest→core 2,4,...，
客户端→剩余核心）。

测试流规格：**H.264 1920×1080 @ 30fps，视频 4096 kbps + 音频 AAC 128 kbps
（单路 4.151 Mbps，30 秒样本，`-c copy` 推流）**。

| 方向 | 进程数 | 路数 | CPU/进程 | 实测吞吐 | 结果 |
|---|---|---|---|---|---|
| 推流 | ingest=8 | **6400** | 60.9% | **26.99 Gbps** | 0 断连 / 0 错误 |
| 拉流 | play=8 | **6000** | 21–22% | **25.69 Gbps** | 100% 保持 |

> 吞吐由回环接口字节计数统计。

> 共享内存采用多流共段：每段默认 64 路（`MP_SHM_SLOTS_PER_ARENA` 可调整），6400 路约 100 个共享内存段。
>
> 拉流：play=8，6000 路保持率 100%。

推流命令使用 `-f tee -use_fifo 1`。

完整数据见
[tests/bench/RESULTS.md](tests/bench/RESULTS.md)，
用 `tests/bench/ramp_push_linux.sh` 与 `tests/bench/hold_pull.sh` 复现。

### 详细资料

| 文档 | 内容 |
|---|---|
| [docs/rtmp-parsing-performance.md](docs/rtmp-parsing-performance.md) | RTMP 解析热路径剖析 |
| [docs/performance-improvements.md](docs/performance-improvements.md) | 压测瓶颈分析与改进方案（含实测开销拆解与优先级） |
| [docs/rtsp-audio.md](docs/rtsp-audio.md) | RTSP 音频说明：支持编码、`audioPolicy`、数据流、容量与测试计划 |
| [tests/bench/PROCEDURE.md](tests/bench/PROCEDURE.md) | 完整测试流程、环境准备、指标统计方式、常见问题 |
| [tests/bench/RESULTS.md](tests/bench/RESULTS.md) | 最新多进程性能数据与分析 |
| [tests/bench/RESULTS_EN.md](tests/bench/RESULTS_EN.md) | Full data and analysis (English) |
| [tests/bench/README.md](tests/bench/README.md) | 测试套件使用说明 |

复现命令：

```bash
php tests/smoke.php

# 推流压测（WSL）：8 个 ingest 进程，每个 Linux ffmpeg 150 路
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400

# 拉流压测（WSL）：8 个 play 进程，固定 6000 路并发
bash tests/bench/hold_pull.sh 8 6000 60 2
```

## 测试

仓库提供两套测试：

**冒烟测试**（不启动服务、不需要 ffmpeg，适合 CI）：

```bash
php tests/smoke.php
```

覆盖自动加载、MP4 box 字节结构、RTMP 握手回显、AVC SPS 解析、录像路径归一与 SQLite 索引读写，以及 HTTP chunked 流式解析（跨包 chunk、终止块后的 pipelined 字节、chunk 大小溢出、连接关闭清理）。

**E2E 测试**（WSL/Linux，依赖 ffmpeg / ffprobe；每组自包含进程与端口，互不干扰）：

```bash
php tests/e2e/run.php              # 运行全部组
php tests/e2e/run.php push pull    # 只运行指定组
```

| 组 | 覆盖 |
|---|---|
| `push` | RTMP / HTTP-FLV / WS-FLV 推流 × H.264 / H.265：注册表登记、ingest 序列头解析 |
| `pull` | RTMP / HTTP-FLV / WS-FLV 拉流 × H.264 / H.265：ffmpeg/curl/WS 客户端拉流，ffprobe 校验轨道，ffmpeg 全量解码 |
| `admin` | 管理后台：登录鉴权（401/200/token）、流列表、统计、踢出推流 |
| `record` | 录像进程：按流开关、多 worker 单 owner、故障重派 epoch、playback 回放 |
| `cover` | 截图进程：H.264/H.265 推流自动截图、手动刷新、封面索引 |
| `relay` | 远端源拉流：RTSP / HTTP-FLV / WS-FLV / HLS 配置、启动、停止与本地流产出 |

每组用例流程：启动所需进程（control/ingest/play/record/cover）→ ffmpeg 推流 → 拉流或查询 → ffprobe/ffmpeg 校验 → 清理进程。H.265 推流走 legacy codecId=12（ffmpeg 6.x 的 `-flvflags enhanced_rtmp` 不可用，服务端对 legacy 与 Enhanced 均按 HEVC 解析）。

**回放 E2E 测试** （需服务器已启动，且 `ffmpeg` / `ffprobe` 可用）：

```bash
php tests/playback_e2e.php            # 运行全部用例
php tests/playback_e2e.php aonly      # 只运行名称匹配的用例
```

用例为数据驱动，新增场景只需在 `tests/playback_e2e.php` 的 `$CASES` 中加一项。每个用例会清理旧录像、用 ffmpeg 推流、等待分段写入文件、发起回放请求，再用 `ffprobe` 校验轨道与时长、用 `ffmpeg` 做全量解码校验。

**封面截图测试**（仅 Linux/WSL，依赖 FFI + libav）：

```bash
php tests/cover_decoder_standalone.php   # 单帧解码为 JPEG
php tests/cover_e2e.php                  # control + cover 进程端到端
```

`cover_e2e.php` 会启动 control 与 cover 进程，把 FLV 封装的序列头与关键帧写入共享内存，触发刷新后校验 JPEG 落盘到 `public/covers/` 并回报索引。

**录像流程 E2E 测试**（验证 control 任务分配与按流录像开关）：

```bash
php tests/record_flow_e2e.php
```

CI 在 GitHub Actions 上对 PHP 8.2 / 8.3 / 8.4 执行语法检查与冒烟测试。

## 目录结构

```
src/
├── Admin/        管理后台鉴权（token）
├── Flv/          FLV 发布/播放流
├── Http/         HTTP 服务器（直播/回放/后台/静态文件路由）
├── MediaReader/  FLV 标签解析（AVC/AAC/HEVC 包）
├── Process/      各角色 worker 入口（control/ingest/play/record/cover/relay/admin/playback）
├── PushServer/   推流/播放流接口
├── Recorder/     fMP4 录像、标准 MP4 封装、回放切片、MP4 解析、SQLite 索引
├── RemoteSource/ 远端源拉流（RTSP / HTTP-FLV / WS-FLV / HLS）与配置存储
├── Rtmp/         RTMP 协议处理
└── Utils/        二进制/HTTP/WS 工具、共享内存帧总线与流目录
public/admin/     管理后台 SPA（Vue 3 构建产物，静态文件）
public/covers/    封面进程写出的截图（已 git 忽略）
packages/         vendored SabreAMF
tests/            回放、录像流程与封面 E2E 测试
tests/bench/      性能基准测试套件（流程 + 脚本 + 结果）
docs/screenshots/ README 使用的管理后台截图
docs/multiprocess/ 多进程架构设计文档（按主题分册）
record/           录像输出目录（已 git 忽略）
```

## 已知限制

- 仅支持 H.264 / H.265（HEVC）+ AAC 编码流，其它编码可能无法正常工作
- 浏览器播放 H.265 依赖操作系统的 HEVC 解码能力：Windows 需安装「HEVC 视频扩展」，macOS / iOS Safari 原生支持，Chrome / Edge 走系统硬解；未安装时画面会静默黑屏（无报错），建议后台用 `video.canPlayType('video/mp4; codecs="hvc1.1.6.L93.B0"')` 预检
- H.265 推流在 FFmpeg 6.x 下走 legacy FLV `codecId=12` 即可；FFmpeg 7.x 仅在需要 Enhanced RTMP `hvc1` 封装时才必需
- 多进程部署：control / ingest / play / record / cover / relay / admin / playback 各为单用途 worker；增加 play worker 扩展拉流，增加 ingest worker 扩展推流
- 远端源拉流与按时间回放为实验性功能；HLS 拉流依赖远端分片的稳定性
- RTSP 认证支持 Digest 与 Basic；需要其它认证方式的源暂不支持
- RTSP 音频仅支持 AAC-LC 直通；G.711（PCMU/PCMA）音频暂未转码，转码方案待实现（[docs/rtsp-audio.md](docs/rtsp-audio.md)）
- 录像与指定时间回放为实验性功能（任务调度、按流开关、独立回放进程池），不参与上面的容量基准测试（基准测试关闭录像）
- 封面截图仅支持 Linux（依赖 FFI + libav），其它平台请设 `MP_COVER_COUNT=0`。H.265 封面每次截图需要连续送入多帧，因为解码器有重排序缓冲
- 时延测试方法精度有限（±30ms），仅能检测数量级劣化，不能用于精细对比
- 推流过程中增删轨道未做处理（中途切换轨道会损坏当前分段）
- 回放请求的样本表在内存中构建，超长时间范围建议限制 `end`，避免内存与耗时膨胀
- 回放输出为标准 MP4，可边下载边播放，也可由原生 `<video src>` 播放；不支持字节范围请求的客户端可能需要接收完整响应
- 特定环境下可能出现内存溢出，生产环境请配合进程守护与监控

## 致谢

- [Workerman](https://www.workerman.net)
- [Node-Media-Server](https://github.com/illuspas/Node-Media-Server)
- [sabreamf](https://code.google.com/archive/p/sabreamf/)

## License

[MIT](LICENSE)
   
