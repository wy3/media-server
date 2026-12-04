#!/bin/bash
# 并发视频质量测试：S0 低并发质量校准 + S2 同路高并发拉流质量。
# 用法: quality_s0_s2.sh <mode> [clients] [holdSeconds] [numClientProcs]
#   mode: s0 | s2
set -u
ROOT="/mnt/f/work-data/media-server"
MODE="${1:-s0}"
CLIENTS="${2:-10}"
HOLD="${3:-60}"
NUM_PROCS="${4:-2}"
PUSH_PORT=11935
PLAY_PORT=11936
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
FFPROBE=/usr/bin/ffprobe
SB_RTMP_LOAD="$ROOT/tests/bench/tools/st-load/objs/sb_rtmp_load"
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
OUTDIR="$ROOT/tests/bench/results/quality_${MODE}_$(date +%Y%m%d_%H%M%S)"
LOG="$OUTDIR/run.log"
mkdir -p "$OUTDIR"
: > "$LOG"

cd "$ROOT" || exit 1
# shellcheck source=lib/quality_common.sh
source "$ROOT/tests/bench/lib/quality_common.sh"

echo "=== quality $MODE clients=$CLIENTS hold=${HOLD}s out=$OUTDIR ===" | tee -a "$LOG"
PUSH_PIDS=()
PULL_PIDS=()
SAMPLE_PIDS=()
TOKEN=""

qual_cleanup_default() {
    for p in "${PUSH_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${PULL_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${SAMPLE_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    pkill -9 -f sb_rtmp_load 2>/dev/null || true
    [ -n "${PUSH_PID:-}" ] && kill "$PUSH_PID" 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
}
trap qual_cleanup_default EXIT

pkill -9 -f sb_rtmp_load 2>/dev/null || true
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 2
qual_start_pull_server

WSL_IP=$(hostname -I | awk '{print $1}')
"$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
    -i "$SAMPLE" -c copy -f flv "rtmp://${WSL_IP}:${PUSH_PORT}/live/q0" >/dev/null 2>>"$LOG" &
PUSH_PID=$!
sleep 3
qual_api listPushStream | grep -q q0 && echo "推流就绪" | tee -a "$LOG" || { echo "推流未就绪" | tee -a "$LOG"; exit 1; }

if [ "$MODE" = "s0" ]; then
    CLIENTS=1
else
    PER=$((CLIENTS / NUM_PROCS))
    for j in $(seq 0 $((NUM_PROCS-1))); do
        n=$PER
        [ "$j" -eq $((NUM_PROCS-1)) ] && n=$((CLIENTS - PER * (NUM_PROCS-1)))
        "$SB_RTMP_LOAD" -c "$n" -r "rtmp://127.0.0.1:${PLAY_PORT}/live/q0" -s 0 -d 0 -m 0 \
            >/dev/null 2>>"$LOG" &
        PULL_PIDS+=($!)
    done
fi

SAMPLE_LIST="$OUTDIR/sample_list.txt"
: > "$SAMPLE_LIST"
qual_start_sample_capture q0 "$HOLD" play
echo "$SAMPLE_FILE" >> "$SAMPLE_LIST"

echo "拉流启动，等待建满 $CLIENTS..." | tee -a "$LOG"
for i in $(seq 1 24); do
    sleep 5
    active=$(qual_api getPlayStreamCount | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
    [ -z "$active" ] && active=0
    echo "  +$((i*5))s active=$active/$CLIENTS" | tee -a "$LOG"
    [ "$active" -ge "$CLIENTS" ] && break
done

echo "稳态 ${HOLD}s..." | tee -a "$LOG"
sleep "$HOLD"
final_active=$(qual_api getPlayStreamCount | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
qual_api listPushStream > "$OUTDIR/push_streams.json"
qual_api getServerStats > "$OUTDIR/server_stats.json"
cp /tmp/pull_server.log "$OUTDIR/server.log" 2>/dev/null || true

qual_wait_samples
qual_analyze_samples "$SAMPLE_LIST" | tee -a "$LOG"
echo "active=$final_active/$CLIENTS" | tee -a "$LOG"
echo "RESULT quality_$MODE out=$OUTDIR" | tee -a "$LOG"
