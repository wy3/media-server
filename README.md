# PHP Media Server

[简体中文](README_ZH.md) | English

[![CI](https://github.com/wy3/media-server/actions/workflows/ci.yml/badge.svg)](https://github.com/wy3/media-server/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.2-777bb4.svg)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Latest Release](https://img.shields.io/github/v/release/wy3/media-server?color=green)](https://github.com/wy3/media-server/releases)
[![Website](https://img.shields.io/badge/website-wy3.github.io%2Fmedia--server-2563eb)](https://wy3.github.io/media-server/)

> A media server built on [Workerman](https://www.workerman.net), implemented in PHP: RTMP / HTTP-FLV / WS-FLV ingest, RTMP / HTTP-FLV / WS-FLV playback, RTSP / HTTP-FLV / WS-FLV / HLS remote source pull, recording and time-range playback, server-side cover snapshots, plus a built-in admin console.

📺 Project site (screenshots and benchmark data): https://wy3.github.io/media-server/ · [简体中文](https://wy3.github.io/media-server/zh/)

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Quick Start](#quick-start)
- [Screenshots](#screenshots)
- [Configuration](#configuration)
- [Recording and Playback](#recording-and-playback)
- [Admin API](#admin-api)
- [Performance Benchmarks](#performance-benchmarks)
- [Tests](#tests)
- [Project Layout](#project-layout)
- [Known Limitations](#known-limitations)
- [Acknowledgements](#acknowledgements)

## Features

### Live streaming

- Ingest
  - RTMP push to the ingest listener (`rtmp://<host>:1935/<app>/<stream>` by default)
  - HTTP-FLV push via `POST` with chunked FLV body to the ingest HTTP listener (`:18081` by default)
  - WS-FLV push via WebSocket binary frames carrying FLV bytes (`ws://<host>:18081/<app>/<stream>.flv`)
- Playback
  - RTMP: the play listener (`rtmp://<host>:1936/<app>/<stream>` by default)
  - HTTP-FLV: the play HTTP listener (`http://<host>:18080/<app>/<stream>.flv` by default)
  - WS-FLV: `ws://<host>:18080/<app>/<stream>.flv`
  - Playback filters via query string: `disableAudio`, `disableVideo`, `disableGop`
- Supported codecs: H.264 / H.265 (HEVC) video, AAC audio
- H.265 accepts both Enhanced RTMP (`codecId=0` + `hvc1` FourCC) and legacy `codecId=12`; the legacy format works with FFmpeg 6.x.
  - `FourCC`: a four-character code that identifies the video codec in Enhanced RTMP.

### Cover thumbnails

Server-side cover snapshots for live streams, decoded without a browser:

- A dedicated `cover` worker pool decodes the latest keyframe via FFI/libav and writes a JPEG to `public/covers/`
- Each cover worker shards by `crc32(path) % coverCount`, so one stream is always handled by exactly one process
- Streams are discovered from a shared-memory directory, so cover refresh does not depend on the registry process being up
- Refresh interval is configurable (`MP_COVER_REFRESH_INTERVAL`, default 60 s); `MP_COVER_COUNT` sets the worker count
- Covers are served at `/covers/<name>.jpg`
- The admin live table uses a locally drawn image placeholder before a cover exists, instead of the browser's broken-image view
- Thumbnails are re-requested at the cover generation interval (60 seconds by default), with a timestamp query parameter to bypass browser caches
- Click a thumbnail or its placeholder to open an enlarged view; the large image also refreshes automatically and closes with `Esc` or a click outside
- Supported codecs: H.264 and H.265 (HEVC). H.265 decoders buffer reordered frames, so the worker feeds several frames per capture

### Remote source pull (experimental)

The `relay` workers pull remote RTSP, HTTP-FLV, WS-FLV or HLS addresses into local live streams:

- Add, edit, start, stop and remove configs in the Pull configs panel, including protocol, local path, automatic recording and global proxy settings
- RTSP sources support Basic and Digest authentication; Basic is used when the source accepts it
- RTSP audio supports AAC-LC passthrough (RFC 3640 AAC-hbr). `audioPolicy=use` (default) uses the audio track and `ignore` drops it. G.711 (PCMU/PCMA) audio is not converted yet; the transcode design is recorded in [docs/rtsp-audio.md](docs/rtsp-audio.md)
- Local streams reuse playback, recording and cover snapshots; configs and runtime state are stored in SQLite
- Configs can start automatically with the server; status, last error and last connection time are shown in the table
- Automatic recording is disabled by default for pulled streams and can be enabled per config; manual recording switches in the live table still take effect
- Set the worker count with `MP_RELAY_COUNT`
### Recording (experimental)

- Real-time muxing of H.264/AAC and H.265/AAC into fragmented MP4 (`ftyp + moov + moof/mdat`)
- Fragments are cut on keyframe boundaries (`fragmentDurationMs`, default 2000 ms)
- Segment rotation on keyframe boundaries (`segmentDurationMs`, default 60000 ms), one `.mp4` per segment
- Video-only, audio-only and audio+video streams are all supported
- Each segment carries a complete `moov`, so it plays standalone and is readable by `ffprobe` / browsers
- Segment index stored in SQLite (`recordings.db`, WAL mode), queryable per publish path
- The recording page groups segments by publish path and provides per-stream or full cleanup

### Time-range playback (experimental)

Playback runs in a dedicated worker pool on port 18082 by default, separated from the admin console. Slow clients do not affect the admin console or live playback.

- `GET /playback/{publishPath}?start={ms}&end={ms}`
- `start` / `end` are wall-clock timestamps in milliseconds; omitting `end` plays through to the end
- The server slices across segments, re-muxes the selected range into a standard MP4 (`ftyp + moov[complete sample table] + mdat`) and returns `video/mp4`
- `mvhd`, `tkhd` and `mdhd` carry the output duration, so standard players expose a seekable timeline
- The response supports HTTP Range requests with `Accept-Ranges: bytes` and `206 Partial Content`
- Video starts at the nearest keyframe at or before `start`; audio start follows the video keyframe so both tracks stay aligned in duration
- Segment boundaries are stitched on a continuous decode timeline
- `mdat` payloads are streamed in chunks from the source files, so memory usage is independent of playback length
- The admin player uses a native `<video src>` element; no Media Source Extensions setup is required

### Admin console

- Served at `http://<host>:18099/admin/`
- Token-based login (in-process token, default TTL 24 hours, invalidated on restart)
- Panels: dashboard, live streams (bitrate, stream details, cover zoom and automatic updates), recordings (per-stream list, cleanup and time-range playback), pull configs (including RTSP and automatic recording), settings
- All fixed labels come from i18n resources, including pull task statuses, so language switching updates the interface immediately
- Chinese / English UI, switchable from the top-right selector and remembered in browser localStorage

### E2E tests

- Data-driven suite covering push → record → playback → decode verification

## Requirements

- PHP >= 8.2 (tested on PHP 8.3 / 8.4 with Workerman 5.2), extension: `json`
- Composer
- Required for multi-process: `shmop` extension
  - Linux / WSL deployment is supported; `event` is optional and improves throughput
- Cover snapshots additionally require the `ffi` extension plus the trimmed `libavcodec.so.60` / `libavutil.so.58` shipped under `vendor/ffmpeg/lib` (Linux only). Set `MP_COVER_COUNT=0` to run without them.
- Running the E2E tests requires `ffmpeg` / `ffprobe`

## Quick Start

```bash
composer install
php start.php
```

All services run in multi-process mode. Listen addresses/ports and process counts are configured in `start.php` via `MediaServer\ServerConfig`:

| Service | Config fields | Default |
|---|---|---|
| Ingest RTMP | `$ingestRtmpHost` / `$ingestRtmpPort` | `0.0.0.0:1935` |
| Ingest HTTP-FLV | `$ingestHttpHost` / `$ingestHttpPort` | `0.0.0.0:18081` |
| Play RTMP | `$playRtmpHost` / `$playRtmpPort` | `0.0.0.0:1936` |
| Play HTTP-FLV / WS-FLV | `$playHttpHost` / `$playHttpPort` | `0.0.0.0:18080` |
| Admin | `$adminHttpHost` / `$adminHttpPort` | `0.0.0.0:18099` |
| Playback | `$playbackHttpHost` / `$playbackHttpPort` | `0.0.0.0:18082` |
| Remote source pull | `MP_RELAY_COUNT` | `1` |
| Registry | `$registryHost` / `$registryPort` | `0.0.0.0:18090` |

Publish and playback have independent listeners. `$ingestCount` / `$playCount` / `$recordCount` / `$coverCount` / `$relayCount` / `$playbackCount` control worker counts; `MP_INGEST_*_PORT` / `MP_PLAY_*_PORT` / `MP_PLAYBACK_*_PORT` override the listen ports. Cover generation is toggled with `MP_COVER_COUNT` (set `0` to disable).

Playback runs in a dedicated worker pool at `http://<host>:18082/playback/<app>/<stream>?start=<ms>&end=<ms>`; the admin process does not handle playback requests.

### Publish

```bash
ffmpeg -re -stream_loop 1 -i file.mp4 -c:v libx264 -c:a aac -f flv rtmp://127.0.0.1/live/stream
```

### Play

| Protocol | URL |
|---|---|
| RTMP | `rtmp://127.0.0.1/live/stream` |
| HTTP-FLV | `http://127.0.0.1:18080/live/stream.flv` |
| WS-FLV | `ws://127.0.0.1:18080/live/stream.flv` |

For web playback use [mpegts.js](https://github.com/xqq/mpegts.js) or [Aliplayer](http://player.alicdn.com/aliplayer/setting/setting.html); on desktop `vlc` / `ffplay` work out of the box.

### Admin console

Open `http://127.0.0.1:18099/admin/` in a browser. The default account is configured in `start.php`.

## Screenshots

The console ships with Simplified Chinese and English. Use the language selector in the top-right corner to switch; the choice is stored in browser localStorage.

| Login | Dashboard |
|---|---|
| ![Login](docs/screenshots/login-en.png) | ![Dashboard](docs/screenshots/dashboard-en.png) |

| Live streams | Recordings |
|---|---|
| ![Live preview](docs/screenshots/live-en.png) | ![Recordings](docs/screenshots/record-en.png) |

| Playback | Settings |
|---|---|
| ![Playback](docs/screenshots/playback.png) | ![Settings](docs/screenshots/settings-en.png) |

| Pull configs | Cover zoom |
|---|---|
| ![Pull configs](docs/screenshots/relay-en.png) | ![Cover zoom](docs/screenshots/cover-zoom-en.png) |

Simplified Chinese UI:

| 登录 | 仪表盘 |
|---|---|
| ![登录](docs/screenshots/login.png) | ![仪表盘](docs/screenshots/dashboard.png) |

| 直播预览 | 录像列表 |
|---|---|
| ![直播预览](docs/screenshots/live-preview.png) | ![录像管理](docs/screenshots/record.png) |

| 拉流配置 | 封面放大 |
|---|---|
| ![拉流配置](docs/screenshots/relay.png) | ![封面放大](docs/screenshots/cover-zoom.png) |

## Configuration

Edit `start.php`:

```php
// Recording
\MediaServer\Recorder\RecorderManager::$enabled = true;                     // enable recording
\MediaServer\Recorder\RecorderManager::$recordPath = __DIR__ . '/record';   // recording root
\MediaServer\Recorder\RecorderManager::$fragmentDurationMs = 2000;          // fMP4 fragment duration
\MediaServer\Recorder\RecorderManager::$segmentDurationMs = 60000;          // segment file duration

// Admin console
\MediaServer\Admin\AdminAuth::$username = 'admin';
\MediaServer\Admin\AdminAuth::$password = 'admin123';
\MediaServer\Admin\AdminAuth::$tokenTtl = 86400;                            // token TTL in seconds
```

Cover snapshots are configured through environment variables:

| Variable | Default | Description |
|---|---|---|
| `MP_COVER_COUNT` | `1` | Number of cover worker processes; `0` disables cover generation |
| `MP_COVER_REFRESH_INTERVAL` | `60` | Refresh interval in seconds |
| `MP_COVER_TRACE` | unset | Set to `1` to log each worker's shard assignment to `/tmp/cover_trace_<shardId>.log` |

Shared-memory stream directory capacity is configured with `MP_SHM_DIRECTORY_CAPACITY` (default `8192` entries; each concurrent stream takes one entry, so 6400 streams fit in the default). The directory segment is created by the control process, and other processes follow the capacity recorded in its header.

In production, always change the default credentials and put the admin console plus the playback endpoint behind a reverse proxy with access control.

## Recording and Playback

Recording layout:

```
record/
├── recordings.db           # SQLite index (streams + segments)
└── live_stream/            # one directory per publish path ("/" becomes "_")
    ├── xxx.mp4
    └── yyy.mp4
```

- Publish paths are sanitized into directory names, e.g. `/live/stream` → `live_stream`
- `recordings.db` keeps per-segment wall-clock start/end times, duration and codec metadata
- Playback requests are handled by a dedicated playback worker pool and sliced/re-muxed server-side:

```http
GET http://127.0.0.1:18082/playback/live/stream?start=1788165249473&end=1788165554005
```

The response is a standard MP4 file with `Content-Type: video/mp4`, `Accept-Ranges: bytes` and `Content-Length`. It supports HTTP Range requests and can be assigned directly to a `<video src>` element. The `mvhd`, `tkhd` and `mdhd` duration fields are set to the output duration, so the browser exposes a seekable timeline.

## Admin API

All management calls go through one endpoint:

```http
POST /api
Content-Type: application/json
X-Auth-Token: <token>

{"name": "listPushStream", "args": []}
```

Every call except `login` requires a valid token, supplied via `X-Auth-Token`, `Authorization: Bearer <token>`, or a `token` query parameter (401 otherwise).

| name | Description | args |
|---|---|---|
| `login` | Log in, returns `{token, expires}` | `[username, password]` |
| `logout` | Invalidate the current token | `[token]` |
| `getServerStats` | Uptime, publish/play counts, memory usage | `[]` |
| `listPushStream` | Live stream list, optionally filtered by path | `[path?]` |
| `listRecordFiles` | Recording segment list, optionally filtered by path | `[path?]` |
| `listRecordStreams` | Recording list grouped by publish path | `[]` |
| `clearRecordings` | Delete segment files and index entries for one path or all paths | `[path?]` |
| `getPlayStreamCount` | Playback connection count per path | `[path?]` |
| `getSettings` | Current configuration (no secrets) | `[]` |
| `adminRecordSet` | Set the recording switch for a stream | `[{path, enabled}]` |
| `adminRecordList` | List all explicit recording switches | `[]` |
| `listRelaySources` | List remote pull configs and runtime state | `[]` |
| `saveRelaySource` | Add or update a pull config, including `autoRecord` | `[{source}]` |
| `removeRelaySource` | Remove a pull config | `[{id}]` |
| `startRelaySource` / `stopRelaySource` | Start or stop a pull task | `[{id}]` |
| `getProxyUrl` / `setProxyUrl` | Read or set the global HTTP proxy | `[]` / `[{proxyUrl}]` |
| `listCovers` | Cover index (`path` → `{file, generatedAt, source}`) | `[]` |
| `refreshCover` | Ask a cover worker to snapshot a stream immediately | `[{path}]` |

Recording tasks are assigned centrally by control; each path has a single recorder at a time. Tasks carry a session id and epoch, and are reassigned if the owner process fails. Per-stream recording switches are persisted in SQLite and survive restarts. Pull configs have an `autoRecord` option: when enabled, the pulled local stream starts with recording enabled; when disabled, recording stays off unless a manual switch is set.

Cover images are served as static files at `/covers/<name>.jpg`. The filename is derived from the publish path by the same whitelist rule as recording directories, and the route only accepts names matching `^[A-Za-z0-9_\-\.]+$` to prevent path traversal.

`GET /api?name=...&args=[...]` is also supported for read-only calls.

## Performance Benchmarks

The server runs as a set of single-purpose processes (control / ingest / play /
record / admin / playback) and scales horizontally by adding play or ingest
workers. Benchmarks use automatic ramping: submit a batch, wait until the
streams are actually registered, sample CPU over a fixed window, mark
saturated when average worker CPU stays ≥80% for 30 s, then hold 40 s for
stability.

**Test conditions**: AMD Ryzen 9 9900X (12C/24T), WSL2 (Ubuntu 24.04 /
PHP 8.3.6 / event 3.2.0), 1080p30 4096 kb/s, Linux ffmpeg `-c copy` push
(`-f tee -use_fifo 1`), srs-bench `sb_rtmp_load` pull, recording disabled.

### Benchmark data (WSL2)

The server runs as native Workerman multi-process (`php start.php start`
with `$worker->count` + `reusePort`). On Linux, workers can be pinned to
**physical cores** (`MP_CPU_AFFINITY=1`; control→core 0, ingest→core 2,4,...,
clients→remaining cores).

Test stream: **H.264 1920×1080 @ 30fps, 4096 kbps video + AAC 128 kbps audio
(4.151 Mbps per stream, 30 s sample, `-c copy` push)**.

| Direction | Workers | Streams | CPU/worker | Measured throughput | Result |
|---|---|---|---|---|---|
| Push | ingest=8 | **6400** | 60.9% | **26.99 Gbps** | 0 drops / 0 errors |
| Pull | play=8 | **6000** | 21–22% | **25.69 Gbps** | 100% held |

> Throughput is measured from loopback interface byte counters.

> Streams share SysV segments in groups: each segment holds 64 streams
> by default (`MP_SHM_SLOTS_PER_ARENA`), so 6400 streams use about 100 segments.
> The number of streams per segment is adjustable.
>
> Standard push baseline: **150 streams per ffmpeg process**.

> Push command uses `-f tee -use_fifo 1`.

See [tests/bench/RESULTS.md](tests/bench/RESULTS.md) for full benchmark data.
Reproduce with `tests/bench/ramp_push_linux.sh` and `tests/bench/hold_pull.sh`.

### Further reading

| Document | Contents |
|---|---|
| [docs/rtmp-parsing-performance.md](docs/rtmp-parsing-performance.md) | RTMP parsing hot-path analysis |
| [docs/performance-improvements.md](docs/performance-improvements.md) | Performance analysis and improvement plan |
| [docs/rtsp-audio.md](docs/rtsp-audio.md) | RTSP audio: supported codecs, `audioPolicy`, data flow, capacity and test plan |
| [tests/bench/PROCEDURE.md](tests/bench/PROCEDURE.md) | Full test procedure, setup, metric definitions, FAQ |
| [tests/bench/RESULTS.md](tests/bench/RESULTS.md) | Multi-process benchmark data |
| [tests/bench/RESULTS_EN.md](tests/bench/RESULTS_EN.md) | Full data and analysis (English) |
| [tests/bench/README.md](tests/bench/README.md) | Benchmark suite usage |

Reproduce with:

```bash
php tests/smoke.php

# Push benchmark (WSL): 8 ingest workers, 150 streams per Linux ffmpeg
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400

# Pull benchmark (WSL): 8 play workers, fixed 6000 concurrent streams
bash tests/bench/hold_pull.sh 8 6000 60 2
```

## Tests

Two suites are provided.

**Smoke tests** — no running server, no ffmpeg required (this is what CI runs):

```bash
php tests/smoke.php
```

Covers autoloading, MP4 box byte layout, RTMP handshake echo behaviour, AVC SPS parsing, recording path sanitization, SQLite index read/write, and HTTP chunked streaming (split chunks, pipelined bytes after the terminal chunk, chunk-size overflow, cleanup on disconnect).

**Ingest/playback E2E verification** — requires a running server plus `ffmpeg` / `ffprobe`:

```bash
# HTTP-FLV chunked publish + HTTP-FLV playback
ffmpeg -re -f lavfi -i testsrc=size=320x180:rate=15 -c:v libx264 -preset ultrafast -pix_fmt yuv420p -f flv \
  http://127.0.0.1:18081/live/test.flv
curl -N http://127.0.0.1:18080/live/test.flv

# RTMP publish + RTMP playback
ffmpeg -re -f lavfi -i testsrc=size=320x180:rate=15 -c:v libx264 -preset ultrafast -pix_fmt yuv420p -f flv \
  rtmp://127.0.0.1:1935/live/test2
ffprobe rtmp://127.0.0.1:1936/live/test2
```

**Grouped E2E tests** (WSL/Linux; `ffmpeg` / `ffprobe` required; each group uses isolated processes and ports):

```bash
php tests/e2e/run.php              # run all groups
php tests/e2e/run.php push pull    # run selected groups
```

| Group | Coverage |
|---|---|
| `push` | RTMP / HTTP-FLV / WS-FLV publish × H.264 / H.265: registry and ingest sequence headers |
| `pull` | RTMP / HTTP-FLV / WS-FLV playback × H.264 / H.265: ffmpeg/curl/WS clients, ffprobe track validation, full decode |
| `admin` | Admin console: login (401/200/token), stream list, stats, kick |
| `record` | Recording: per-stream switches, single owner across workers, epoch reassignment, playback |
| `cover` | Cover snapshots: H.264/H.265 auto capture, manual refresh, cover index |
| `relay` | Remote pull: RTSP / HTTP-FLV / WS-FLV / HLS config, start/stop, local stream output |

**Playback E2E tests** — requires a running server plus `ffmpeg` / `ffprobe`:

```bash
php tests/playback_e2e.php            # run all cases
php tests/playback_e2e.php aonly      # run cases whose name matches
```

Cases are data-driven — add an entry to `$CASES` in `tests/playback_e2e.php`. Each case cleans old recordings, pushes with ffmpeg, waits for segments to land, issues playback requests, then validates tracks and duration with `ffprobe` and performs a full decode pass with `ffmpeg`.

**Cover snapshot tests** — Linux/WSL only (FFI + libav):

```bash
php tests/cover_decoder_standalone.php   # decode one keyframe to JPEG
php tests/cover_e2e.php                  # control + cover workers end to end
```

`cover_e2e.php` starts a control process and a cover worker, writes an FLV-framed sequence header and keyframe into shared memory, triggers a refresh, then verifies the JPEG lands in `public/covers/` and the index is reported back.

**Recording flow E2E test** — verifies control-assigned record tasks and per-stream switches:

```bash
php tests/record_flow_e2e.php
```

CI runs syntax checks and the smoke suite on PHP 8.2 / 8.3 / 8.4 via GitHub Actions.

## Project Layout

```
src/
├── Admin/        Admin console auth (token based)
├── Flv/          FLV publish/play streams
├── Http/         HTTP server (live, playback, admin, static routing)
├── MediaReader/  FLV tag parsing (AVC/AAC/HEVC packets)
├── Process/      Per-role worker entry points (control/ingest/play/record/cover/relay/admin/playback)
├── PushServer/   Publish/play stream interfaces
├── Recorder/     fMP4 recorder, standard MP4 muxer, playback slicer, MP4 parser, SQLite index
├── RemoteSource/ Remote pull ingest (RTSP / HTTP-FLV / WS-FLV / HLS) and config store
├── Rtmp/         RTMP protocol handling
└── Utils/        Binary/HTTP/WS helpers, shared-memory frame bus and stream directory
public/admin/     Admin console SPA (Vue 3 build output, static files)
public/covers/    Cover snapshots written by the cover workers (git-ignored)
packages/         Vendored SabreAMF
tests/            Playback, recording-flow and cover E2E tests
tests/bench/      Performance benchmark suite (procedure + scripts + results)
docs/screenshots/ Admin console screenshots used by the READMEs
docs/multiprocess/ Multiprocess architecture design (split by topic)
record/           Recording output (git-ignored)
```

## Known Limitations

- Only H.264 / H.265 (HEVC) + AAC streams are supported; other codecs may not work
- Browser playback of H.265 depends on OS-level HEVC decoding: on Windows the "HEVC Video Extensions" package must be installed, macOS / iOS Safari support it natively, and Chrome / Edge use the system decoder. Without it the video silently renders black (no error), so pre-flight with `video.canPlayType('video/mp4; codecs="hvc1.1.6.L93.B0"')`
- H.265 push works with FFmpeg 6.x via legacy FLV codecId=12; FFmpeg 7.x is only needed for the Enhanced RTMP hvc1 variant
- Multi-process deployment: control / ingest / play / record / cover / relay / admin / playback run as separate single-purpose workers; add play workers to scale playback and ingest workers to scale publishing
- Remote source pull and time-range playback are experimental; HLS pull depends on the stability of remote segments
- RTSP authentication support covers Digest and Basic; sources that require other schemes are not supported
- RTSP audio supports AAC-LC only; G.711 (PCMU/PCMA) audio is not converted yet and the transcode plan is pending implementation ([docs/rtsp-audio.md](docs/rtsp-audio.md))
- Recording and time-range playback are experimental (task scheduling, per-stream switches, dedicated playback pool); they are not covered by the capacity benchmarks above, which run with recording disabled
- Cover snapshots are Linux-only (FFI + libav); on other platforms set `MP_COVER_COUNT=0`. H.265 covers need several consecutive frames per capture because the decoder buffers reordered frames
- The latency measurement method is only accurate to ±30 ms — it can detect order-of-magnitude degradation but not fine differences
- Streams that add or drop a track mid-flight are not handled (a mid-stream track switch can corrupt the active segment)
- The sample table for a playback request is built in memory, so very long ranges are best avoided; always bound `end` for long recordings
- Playback output is a standard MP4 that can be downloaded progressively or played by a native `<video src>` element; clients that do not support byte-range requests may need to receive the full response
- Memory exhaustion is possible in specific environments — supervise the process in production

## Acknowledgements

- [Workerman](https://www.workerman.net)
- [Node-Media-Server](https://github.com/illuspas/Node-Media-Server)
- [sabreamf](https://code.google.com/archive/p/sabreamf/)

## License

[MIT](LICENSE)
