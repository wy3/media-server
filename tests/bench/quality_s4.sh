#!/bin/bash
# 并发视频质量测试：S4 共享内存环满边界专项。
# 用法: quality_s4.sh [streams] [holdSeconds] [bitrateMb] [gopFrames]
set -u
ROOT="/mnt/f/work-data/media-server"
STREAMS="${1:-20}"
HOLD="${2:-60}"
BITRATE_MB="${3:-20}"
GOP_FRAMES="${4:-120}"
PUSH_PORT=11935
PLAY_PORT=11936
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
OUTDIR="$ROOT/tests/bench/results/quality_s4_$(date +%Y%m%d_%H%M%S)"
LOG="$OUTDIR/run.log"
mkdir -p "$OUTDIR"
: > "$LOG"

cd "$ROOT" || exit 1
# shellcheck source=lib/quality_common.sh
source "$ROOT/tests/bench/lib/quality_common.sh"

echo "=== quality s4 streams=$STREAMS hold=${HOLD}s bitrate=${BITRATE_MB}Mbps gop=$GOP_FRAMES out=$OUTDIR ===" | tee -a "$LOG"
PUSH_PIDS=()
SAMPLE_PIDS=()
TOKEN=""

qual_cleanup_default() {
    for p in "${PUSH_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${SAMPLE_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
}
trap qual_cleanup_default EXIT

pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 2
ulimit -n 65536

S4_SAMPLE="$OUTDIR/high_bitrate.flv"
"$FFMPEG" -hide_banner -y -loglevel error -i "$SAMPLE" -t 30 -an \
    -c:v libx264 -preset ultrafast -x264-params "keyint=$GOP_FRAMES:min-keyint=$GOP_FRAMES:scenecut=0:open-gop=0:bframes=0" \
    -b:v "${BITRATE_MB}M" \
    "$S4_SAMPLE" >/dev/null 2>>"$LOG" || exit 1

bash "$ROOT/tests/bench/lib/start_pull_server.sh" \
    1 8 "$PUSH_PORT" "$PLAY_PORT" "$REG_PORT" "$ADMIN_PORT" | tee -a "$LOG"
TOKEN=$(qual_get_token)
[ -n "$TOKEN" ] || { echo "admin login failed" | tee -a "$LOG"; exit 1; }

slaves=""
for i in $(seq 0 $((STREAMS-1))); do
    slaves+="[f=flv:onfail=ignore]rtmp://127.0.0.1:${PUSH_PORT}/live/p$i|"
done
slaves="${slaves%|}"
"$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
    -i "$S4_SAMPLE" -c copy -f tee -use_fifo 1 -map 0 "$slaves" >/dev/null 2>>"$LOG" &
PUSH_PIDS+=($!)

sleep 20
qual_start_sample_capture p0 "$HOLD" play
sleep "$HOLD"
qual_wait_samples

cp /tmp/pull_server.log "$OUTDIR/server.log" 2>/dev/null || true
qual_api listPushStream > "$OUTDIR/push_streams.json"
grep -c "SHM ring full" "$OUTDIR/server.log" > "$OUTDIR/ring_full_count.txt" 2>/dev/null || echo 0 > "$OUTDIR/ring_full_count.txt"
"$FFMPEG" -nostdin -v error -i "$OUTDIR/play.flv" -f null - > "$OUTDIR/decode.log" 2>&1 || true
DECODE_ERRORS=$(python3 - "$OUTDIR/decode.log" <<'PY'
import re
import sys

lines = open(sys.argv[1], encoding='utf-8', errors='replace').read().splitlines()
errors = [
    line for line in lines
    if re.search(
        r'error while decoding|invalid data found|corrupt|concealing errors|missing reference|non-existing PPS|invalid NAL|invalid slice|error splitting the input into NAL units',
        line,
        re.I,
    )
    and not re.search(r'non monotonically increasing dts to muxer', line, re.I)
]
print(len(errors))
PY
)

echo "ring_full_count=$(cat "$OUTDIR/ring_full_count.txt")" | tee -a "$LOG"
echo "decode_errors=$DECODE_ERRORS" | tee -a "$LOG"
echo "sample=$SAMPLE_FILE" | tee -a "$LOG"
echo "RESULT quality_s4 out=$OUTDIR" | tee -a "$LOG"
