# Benchmark Results: multi-process capacity

[简体中文](./RESULTS.md) | English

End-to-end performance benchmarks for media-server (WSL2 + Workerman
native multi-process).

> **Comparison caveat**: numbers from different machines, push methods, or
> measurement scopes are **not directly comparable**.
> Only the final numbers for the current setup are kept:
> - **Push**: Linux ffmpeg `-f tee -use_fifo 1` (multi-threaded connect)
> - **Pull**: srs-bench `sb_rtmp_load` (state-threads coroutines)
>
> Data from the earlier single-process architecture, Windows ffmpeg,
> rtmpstress and sb_rtmp_publish has been removed (conclusions remain in
> "Deprecated benchmark tools").

## 2026-12-30 develop branch re-run (after stream directory capacity increase)

Re-ran the standard push and pull scripts on `develop` (`a7aa584`, shared-memory stream directory capacity made configurable, default 8192 entries).

Environment: WSL2 Ubuntu 24.04, AMD Ryzen 9 9900X (12 physical / 24 logical cores), 31 GB RAM, PHP 8.4.29 + event 4.0.2, sample `tests/bench/samples/1080p30_4m.flv`.
Settings: `MP_CPU_AFFINITY=1`, `MP_SHM_DATAKB=2048`, `MP_COVER_COUNT=0` (cover workers disabled); recording and relay were not exercised.

Push:

```bash
MP_CPU_AFFINITY=1 MP_SHM_DATAKB=2048 MP_COVER_COUNT=0 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

| Metric | Value |
|---|---:|
| Capacity | **6400 / 6400** (every 400-stream batch fully registered) |
| Steady average CPU (ingest=8) | **45.4%** |
| Loopback throughput | **21.03 Gbps** (FLV theoretical 26.65 Gbps, 79%) |
| shm segments | 101 |
| `add publisher` count | 6400 |
| `registry timeout` / `capacity exhausted` | 0 / 0 |

Pull:

```bash
MP_CPU_AFFINITY=1 MP_SHM_DATAKB=2048 MP_COVER_COUNT=0 bash tests/bench/hold_pull.sh 8 6000 60 2
```

| Metric | Value |
|---|---:|
| Retention | **6000 / 6000** (full at +5s, held through the steady window) |
| Steady play CPU (average of 8 workers) | about 60–68% |
| Loopback Tx | **25.22 Gbps** (FLV theoretical 24.90 Gbps, 101%) |

Notes:

- Other workloads were running on the machine during the re-run, so push steady CPU and throughput are lower than the 2026-12-03 baseline (60.9% / 26.99 Gbps); pull matches the baseline.
- With the default `MP_SHM_DATAKB=8192`, WSL ran out of memory and restarted near 5600 streams; with 2048 the full 6400-stream run completed.
- With the default cover worker enabled, it kept about one core busy at high concurrency and `registry timeout` appeared during push connection setup; disabling cover removed the issue.

## 2026-12-14 shared-memory write optimization (same-machine A/B)

`SharedMemoryFrameBus::write()` now maintains publish progress (`writeSeq` /
`lastKeySeq` / `dataWrite` / `gopBroken`) locally in the producer instead of
re-reading the segment header on every frame:

| Metric | Before | After |
|---|---:|---:|
| shm read per frame | 364 B | **0 B** |
| shm write per frame | 364 B | **20 B** |

Same-machine A/B (master vs optimized, `MP_CPU_AFFINITY=1`):

| Scenario | Streams | master CPU | optimized CPU | master throughput | optimized throughput |
|---|---:|---:|---:|---:|---:|
| Fixed load | 2000 | 48.9% | **48.8%** | 8.50 Gbps | 8.50 Gbps |
| Ramp to saturation | 6400 | 50.6% | **50.3%** | 23.08 Gbps | 23.29 Gbps |

The 2000-stream figure is the mean of 3 runs (master 48.0/48.8/50.0,
optimized 48.6/48.8/48.9). Neither tier regressed; the saturated tier is
marginally better. Below saturation the difference is within measurement
noise (±1–2pp).

## 2026-12-03 07/08 implementation regression (calibrated client)

The earlier push command using **400 streams per ffmpeg** produced low per-stream
bitrate in admin (p50 about 3.2 Mbps) while the server was not CPU saturated.
After reducing the tee fanout, per-stream bitrate recovered, so the push baseline
client setting is now calibrated to **150 streams per ffmpeg**.

```bash
cd /mnt/f/work-data/media-server
MP_CPU_AFFINITY=1 bash tests/bench/ramp_push_linux.sh 8 150 6400 400
```

Result: 6400 streams, steady CPU 56.2%, measured loopback throughput 28.80 Gbps,
FLV theoretical 26.65 Gbps (108%). Pull regression remains 6000 streams,
25.32 Gbps, 100% retention. See [RESULTS.md](./RESULTS.md) for details.

---

## Workerman native multi-process + CPU pinning (WSL, latest)

2026-11-30. The server switched from the external launcher
(`start_multiprocess.php`) to **Workerman's native multi-process mode**
(`php start.php start`: one file declares all Workers, `$worker->count` +
`reusePort` shares the port). Testing moved to WSL2 (Ubuntu 24.04 / PHP 8.3.6 /
event 3.2.0 PECL). Push benchmarks now use **Linux ffmpeg inside WSL** (no
Windows command-line limit); pull benchmarks use **srs-bench sb_rtmp_load**.

**Key changes**:
- Per-Process static state (processRole / registryClient / shm framebus) moved
  from pre-fork into `onWorkerStart`, so multiple Workers no longer overwrite
  each other's role.
- Physical-core-aware CPU pinning: `physical_cpu_cores()` detects 12 physical
  core representatives (0,2,...,22, avoids SMT siblings); control→core 0,
  ingest→core 2,4,..., clients→remaining cores round-robin
  (`MP_CPU_AFFINITY=1`); wraps around when workers exceed physical cores
  (20 workers → 1-2 per core).
- Benchmark scripts: `ramp_push_linux.sh` (push, 800 streams per Linux ffmpeg)
  and `hold_pull.sh` (pull, sb_rtmp_load fixed concurrency). Both follow
  "submit → wait until connected → fixed-window CPU sampling → 30 s saturation
  → 40 s steady state".

### Push capacity (ingest=8, Linux ffmpeg tee + use_fifo)

**Test conditions**:

| Item | Value |
|---|---|
| Sample | `tests/bench/samples/1080p30_4m.flv` |
| Video | H.264 1920×1080 @ 30fps, 4096 kbps |
| Audio | AAC 44.1 kHz stereo, 128 kbps |
| Real bitrate | **4.151 Mbps** (15.6 MB ÷ 30.067 s) |
| Push mode | `-c copy` (no transcode, pure RTMP remux) |
| Client | Linux ffmpeg in WSL, **150 streams per process** (recalibrated 2026-12-03), `-use_fifo 1` |
| Server | **8 ingest workers**, `-re` real-time pacing |

**Ramp curve** (+400 streams per batch):

| Streams | Avg CPU | shm segments | State |
|---|---|---|---|
| 400 | 14.2% | 400 | healthy |
| 800 | 24.9% | 800 | healthy |
| 1200 | 34.3% | 1200 | healthy |
| 1600 | 43.0% | 1600 | healthy |
| 2000 | 53.0% | 2000 | healthy |
| 2400 | 58.6% | 2400 | healthy |
| 2800 | 66.4% | 2800 | healthy |
| 3200 | 73.6% | 3200 | healthy |
| 3600 | 81.4% | 3600 | near saturation |
| **4000** | **92.2%** | **4000** | **saturated (ceiling)** |
| 4400 | 98.1% | **4096 capped** | ❌ overload |

**Ceiling data (4000 streams)**:

| Metric | Value |
|---|---|
| Registered streams | **4000** |
| shm segments | **4000** (not capped) |
| Steady avg CPU | **93.4%** |
| **Measured throughput (loopback bytes)** | **17.28 Gbps** |
| FLV output theoretical | 16.66 Gbps (4000 × 4164.5 kbps, as reported by ffmpeg) |
| Ratio | **104%** |

> ⚠️ **Measurement caveat (not fully resolved)**
>
> `Measured throughput` reads loopback interface bytes
> (`/sys/class/net/lo/statistics/rx_bytes`), which runs about **5% higher**
> than the FLV output bitrate ffmpeg reports. Controlled single-stream test
> over 60 s:
>
> | Scope | Value |
> |---|---|
> | Loopback bytes | 4.3808 Mbps |
> | ffmpeg-reported FLV output | 4.1645 Mbps |
> | Difference | **+5.19%** |
>
> Ruled out:
> - **Not loopback double counting** — `lo` tx/rx agree on the same
>   connection, and only `rx_bytes` is read
> - **Not TCP/IP headers** — MSS ~65 KB, 40 B header per segment ≈ 0.06%
> - **Not primarily chunk headers** — ffmpeg pushes with the default 128 B
>   chunk (no setChunkSize), header cost ≈ 0.8-1.0%
> - **Not muxing overhead** — ffmpeg reports only 0.26%
>
> The remaining ~4% is **not yet identified** (possibly RTMP handshake,
> control messages, `-re` timestamp padding, or extra paths included in the
> `lo` counters).
>
> **The 104% ratio therefore must not be read as "exceeding theoretical
> performance"** — it is a systematic gap between two scopes. The real
> server capability is the **measured 17.28 Gbps**, which includes all
> on-the-wire overhead. **The pull side shows the same gap (103%).**

**Two hard limits**:

1. **`kernel.shmmni = 4096`** — the server allocates one SysV shm segment
   (2.26 MB) per stream. In WSL this is read-only (`sysctl -w` returns
   `Invalid argument`). **At 4400 streams only 4096 segments are allocated**,
   the remaining 304 cannot write, throughput collapses to 10.16 Gbps (56%),
   and CPU rises to 98% from retry churn.

2. **400 streams per ffmpeg process is optimal** — for the same 3200
   streams, 4 procs × 800 only reached 8.8-10.8 Gbps (67-83%) while
   8 procs × 400 reached 12.0-14.6 Gbps (90-109%). A single ffmpeg's
   `use_fifo` spawns one FIFO thread per slave, so 800 streams makes thread
   scheduling the client bottleneck.

**Memory (4000 streams)**: shm 4000 × 2.26 MB ≈ 8.8 GB, plus 8 workers'
RSS ≈ 3.9 GB.

### Pull capacity (play=8, srs-bench sb_rtmp_load)

**Test conditions**: one 1080p30 / 4.151 Mbps source stream, 6000 concurrent
clients pulling it; play side forwards with `-c copy` (no transcode).

| Metric | Value |
|---|---|
| Pull streams | **6000** |
| Client | 2 × `sb_rtmp_load` (3000 each) |
| Steady play CPU/worker | **21-22%** |
| **Measured throughput (loopback bytes)** | **25.69 Gbps** |
| FLV output theoretical | 24.99 Gbps (6000 × 4164.5 kbps) |
| Ratio | **103%** |

> Same measurement caveat as the push side (~3-5%); see the push section's
> "Measurement caveat". **Do not read this as exceeding theoretical
> performance.**

**Retention 100%** (all 6000 alive for the whole run).

**Push vs pull**:

| Direction | Streams | CPU | Throughput | Bottleneck |
|---|---|---|---|---|
| Push ingest=8 | 4000 | 93.4% | 17.28 Gbps | CPU + `shmmni=4096` |
| Pull play=8 | 6000 | 21-22% | 25.69 Gbps | neither saturated |

Pull is much lighter: play reads frames from shared memory and forwards them
(`-c copy`) without writing or CRC checks, so it uses about 1/4 the CPU and
carries 50% more streams.

### Real bugs found and fixed during this round

All only visible under high concurrency:

1. **control Worker missing Text protocol** (`src/Process/ControlProcess.php`):
   the registry uses newline-delimited JSON but control had no
   `\Workerman\Protocols\Text`, so batched requests in one TCP packet were
   parsed only once and the rest timed out. After the fix, 5 concurrent
   publish requests all succeed (previously only 1).
2. **StreamRegistryClient missing newlines** (`src/Utils/StreamRegistryClient.php`):
   added `\n` after `json_encode()` in hello / request / send / outbox flush.
3. **Subscription idempotency** (`SharedMemoryFrameBusConsumer` +
   `MediaServer::addPlayer()`): every player on the same path called
   `subscribe.req`, and any single timeout closed **all** players on that
   path. Now subscriptions are path-level idempotent and failures only close
   players when none are active. After the fix, 200 concurrent pull streams
   had 0 disconnects.
4. **`ulimit -n` default 1024**: launchers now set `ulimit -n 65536`.
5. **Pinning no longer gives up past the physical-core count**
   (`src/functions.php`): `index %= count($cores)` wraps around, so 20
   workers spread evenly over 12 physical cores (1-2 each) instead of half of
   them being unpinned and skewing CPU stats.

### Deprecated benchmark tools (conclusions)

| Tool | Conclusion |
|---|---|
| `rtmpstress.exe` (Windows) | One Win32 thread per connection; client caps at ~2900 streams and drops all connections after ~10 s. Deprecated |
| srs-bench `sb_rtmp_publish` | Single-threaded coroutines sharing parser state; 100 streams → only 74% succeed, 500 streams → process crash (Trace's non-thread-safe `localtime`). Server logs prove the server is healthy (connect 0.02 ms, all writes return true, zero ERROR). **Not suitable for continuous push benchmarking** |
| Monibuca stress | Fast connect (5000 streams in 30 s) but loads the whole media file per stream (15 MB sample × 5000 → 20 GB OOM) and stops after the file ends. Only good for validating registration capacity |
| livepeer stream-tester | `-rtmp-infinite-push` is hardcoded to a single stream (ignores `-sim`); multi-stream mode requires pulling back HLS for validation. Not applicable |

