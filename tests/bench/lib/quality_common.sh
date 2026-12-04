#!/bin/bash
# 并发视频质量测试脚本的共享函数（在 WSL/Linux 内 source）。
# 期望调用方已定义：ROOT、OUTDIR、LOG、PUSH_PORT、PLAY_PORT、REG_PORT、ADMIN_PORT、SAMPLE、FFMPEG、FFPROBE。
# 本文件不单独执行。

qual_get_token() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' \
        -d '{"name":"login","args":["admin","admin123"]}' 2>/dev/null \
        | sed -n 's/.*"token"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p'
}

qual_api() {
    local name="$1" args="${2:-[]}"
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' -H "X-Auth-Token: ${TOKEN:-}" \
        -d "{\"name\":\"$name\",\"args\":$args}" 2>/dev/null
}

qual_count_pub_log() {
    local n
    n=$(grep -c "add publisher" /tmp/pull_server.log 2>/dev/null || true)
    [ -z "$n" ] && n=0
    echo "$n"
}

qual_wait_pub_log() {
    local target="$1" timeout="${2:-600}" deadline last=0 stall=0 peak=0 a
    deadline=$(( $(date +%s) + timeout ))
    while true; do
        sleep 10
        a=$(qual_count_pub_log)
        [ "$a" -gt "$peak" ] && peak=$a
        echo "  +10s active=$a/$target peak=$peak" | tee -a "$LOG"
        [ "$peak" -ge "$target" ] && break
        [ "$a" -eq "$last" ] && stall=$((stall+1)) || stall=0
        last=$a
        [ "$stall" -ge 6 ] && break
        [ $(date +%s) -ge "$deadline" ] && break
    done
    echo "$peak"
}

qual_start_pull_server_with_ingest() {
    local ingest="$1" play="$2"
    bash "$ROOT/tests/bench/lib/start_pull_server.sh" "$ingest" "$play" \
        "$PUSH_PORT" "$PLAY_PORT" "$REG_PORT" "$ADMIN_PORT" | tee -a "$LOG"
    TOKEN=""
    for i in $(seq 1 30); do
        TOKEN=$(qual_get_token)
        [ -n "$TOKEN" ] && break
        sleep 1
    done
    [ -n "$TOKEN" ] || { echo "admin login failed" | tee -a "$LOG"; return 1; }
}

qual_start_pull_server() {
    qual_start_pull_server_with_ingest 8 8
}


qual_push_tee() {
    local n="$1" start="$2" slaves="" k
    for ((k=0;k<n;k++)); do
        slaves+="[f=flv:onfail=ignore]rtmp://127.0.0.1:${PUSH_PORT}/live/p$((start+k))|"
    done
    slaves="${slaves%|}"
    "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
        -i "$SAMPLE" -c copy -f tee -use_fifo 1 -map 0 "$slaves" >/dev/null 2>>"$LOG" &
    PUSH_PIDS+=($!)
}

qual_start_sample_capture() {
    local path="$1" seconds="$2" outname="$3"
    SAMPLE_FILE="$OUTDIR/$outname.flv"
    rm -f "$SAMPLE_FILE"
    "$FFMPEG" -nostdin -hide_banner -loglevel warning \
        -i "rtmp://127.0.0.1:${PLAY_PORT}/live/$path" \
        -t "$seconds" -c copy -f flv "$SAMPLE_FILE" >/dev/null 2>>"$LOG" &
    SAMPLE_PIDS+=($!)
}

qual_wait_samples() {
    local p
    for p in "${SAMPLE_PIDS[@]:-}"; do
        [ -n "$p" ] || continue
        kill "$p" 2>/dev/null || true
    done
    for p in "${SAMPLE_PIDS[@]:-}"; do
        [ -n "$p" ] || continue
        wait "$p" 2>/dev/null || true
    done
    SAMPLE_PIDS=()
}

qual_analyze_samples() {
    local sample_list="$1"
    python3 - "$sample_list" "$OUTDIR" <<'PY'
import json
import os
import re
import subprocess
import sys

sample_list_path, outdir = sys.argv[1:3]
with open(sample_list_path, encoding='utf-8') as f:
    samples = [line.strip() for line in f if line.strip()]
report = []
for path in samples:
    name = os.path.basename(path).replace('.flv', '')
    probe = subprocess.run(
        ['ffprobe', '-v', 'error', '-count_frames', '-select_streams', 'v:0', '-show_entries',
         'stream=nb_read_frames,r_frame_rate,avg_frame_rate', '-of', 'json', path],
        text=True,
        capture_output=True,
        check=False,
    )
    try:
        data = json.loads(probe.stdout or '{}')
    except json.JSONDecodeError:
        data = {}
    stream = (data.get('streams') or [{}])[0]
    dur = subprocess.run(
        ['ffprobe', '-v', 'error', '-show_entries', 'format=duration',
         '-of', 'default=nw=1:nk=1', path],
        text=True,
        capture_output=True,
        check=False,
    )
    duration = None
    if dur.stdout.strip():
        try:
            duration = float(dur.stdout.strip())
        except ValueError:
            duration = None
    frames = int(stream.get('nb_read_frames') or 0)
    fps = frames / duration if duration and duration > 0 else 0.0
    decode = subprocess.run(
        ['ffmpeg', '-nostdin', '-v', 'error', '-i', path, '-f', 'null', '-'],
        text=True,
        capture_output=True,
        check=False,
    )
    errors = [
        line for line in decode.stderr.splitlines()
        if re.search(
            r'error while decoding|invalid data found|corrupt|concealing errors|missing reference|non-existing PPS|invalid NAL|invalid slice|error splitting the input into NAL units',
            line,
            re.I,
        )
        and not re.search(r'non monotonically increasing dts to muxer', line, re.I)
    ]
    report.append({
        'sample': name,
        'frames': frames,
        'duration': duration,
        'fps': round(fps, 2),
        'decode_errors': len(errors),
        'pass': len(errors) == 0 and 27 <= fps <= 33,
    })
with open(os.path.join(outdir, 'quality_report.json'), 'w', encoding='utf-8') as f:
    json.dump(report, f, ensure_ascii=False, indent=2)
for row in report:
    print(f"{row['sample']}: frames={row['frames']} duration={row['duration']} fps={row['fps']:.2f} "
          f"decode_errors={row['decode_errors']} pass={row['pass']}")
print('QUALITY_PASS=' + ('yes' if report and all(row['pass'] for row in report) else 'no'))
PY
}

qual_cleanup_default() {
    for p in "${PUSH_PIDS[@]:-}"; do kill "$p" 2>/dev/null || true; done
    for p in "${PULL_PIDS[@]:-}"; do kill "$p" 2>/dev/null || true; done
    for p in "${SAMPLE_PIDS[@]:-}"; do kill "$p" 2>/dev/null || true; done
    pkill -9 -f sb_rtmp_load 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
}
