#!/bin/bash
# 并发视频质量测试：S1 并发推流容量下质量 + S3 多流多播 + 慢连接。
# 用法:
#   quality_s1_s3.sh s1 [maxStreams] [chunk] [batch] [steadySeconds] [sampleSeconds]
#   quality_s1_s3.sh s3 [streams] [viewersPerStream] [slowClients] [steadySeconds] [sampleSeconds]
set -u
ROOT="/mnt/f/work-data/media-server"
MODE="${1:-s1}"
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

echo "=== quality $MODE out=$OUTDIR ===" | tee -a "$LOG"
PUSH_PIDS=()
PULL_PIDS=()
SAMPLE_PIDS=()
TOKEN=""

qual_cleanup_default() {
    for p in "${PUSH_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${PULL_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${SAMPLE_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    pkill -9 -f sb_rtmp_load 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
}
trap qual_cleanup_default EXIT

pkill -9 -f sb_rtmp_load 2>/dev/null || true
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 2
ulimit -n 65536
if [ "$MODE" = "s1" ]; then
    # S1 只抽样少量播放端，1 个 play worker 足够，避免 play 进程抢内存
    qual_start_pull_server_with_ingest 8 1
else
    # S3 多流多播需要按流分散到多个 play worker
    qual_start_pull_server_with_ingest 8 8
fi

qual_ramp_push() {
    local max="$1" chunk="$2" batch="$3" count=0 batch_end idx n peak wait_out

    while [ "$count" -lt "$max" ]; do
        batch_end=$((count + batch))
        [ "$batch_end" -gt "$max" ] && batch_end=$max
        idx=$count
        while [ "$idx" -lt "$batch_end" ]; do
            n=$(( chunk < (batch_end - idx) ? chunk : (batch_end - idx) ))
            qual_push_tee "$n" "$idx"
            idx=$((idx + n))
        done
        count=$batch_end
        wait_out=$(qual_wait_pub_log "$count" 600 | tail -1)
        peak=$(printf "%s" "$wait_out" | grep -Eo "[0-9]+" | tail -1)
        peak=$(printf '%s' "$peak" | tr -cd '0-9')
        [ "$peak" -lt "$count" ] && break
    done
    echo "$peak"
}

SAMPLE_LIST="$OUTDIR/sample_list.txt"
: > "$SAMPLE_LIST"

if [ "$MODE" = "s1" ]; then
    MAX="${2:-5000}"
    CHUNK="${3:-150}"
    BATCH="${4:-400}"
    STEADY="${5:-120}"
    SAMPLE_SEC="${6:-60}"
    final_count=$(qual_ramp_push "$MAX" "$CHUNK" "$BATCH")

    echo "稳态 ${STEADY}s，抽样路径..." | tee -a "$LOG"
    for p in p0 p$((final_count/5)) p$((final_count/2)) p$((3*final_count/5)); do
        qual_start_sample_capture "$p" "$SAMPLE_SEC" "$p"
        echo "$SAMPLE_FILE" >> "$SAMPLE_LIST"
    done
    sleep "$STEADY"
    qual_wait_samples
    qual_api listPushStream > "$OUTDIR/push_streams.json"
    qual_api getServerStats > "$OUTDIR/server_stats.json"
    cp /tmp/pull_server.log "$OUTDIR/server.log" 2>/dev/null || true
    peak=$(qual_count_pub_log)
    echo "active=$peak/$final_count" | tee -a "$LOG"
    qual_analyze_samples "$SAMPLE_LIST" | tee -a "$LOG"
else
    STREAMS="${2:-300}"
    VIEWERS="${3:-3}"
    SLOW="${4:-5}"
    STEADY="${5:-120}"
    SAMPLE_SEC="${6:-60}"
    final_streams=$(qual_ramp_push "$STREAMS" 150 150)

    total_viewers=$((STREAMS * VIEWERS))
    per=$((total_viewers / 8))
    for j in $(seq 0 7); do
        n=$per
        [ "$j" -eq 7 ] && n=$((total_viewers - per * 7))
        "$SB_RTMP_LOAD" -c "$n" -r "rtmp://127.0.0.1:${PLAY_PORT}/live/p$((j % STREAMS))" \
            -s 0 -d 0 -m 0 >/dev/null 2>>"$LOG" &
        PULL_PIDS+=($!)
    done

    for p in p0 p$((STREAMS/3)) p$((2*STREAMS/3)) p$((STREAMS-1)); do
        qual_start_sample_capture "$p" "$SAMPLE_SEC" "normal_$p"
        echo "$SAMPLE_FILE" >> "$SAMPLE_LIST"
    done

    echo "注入慢连接数量=$SLOW（低速率拉流模拟）" | tee -a "$LOG"
    for j in $(seq 1 "$SLOW"); do
        "$FFMPEG" -hide_banner -loglevel error -readrate 0.25 \
            -i "rtmp://127.0.0.1:${PLAY_PORT}/live/p0" -c copy -f null - \
            >/dev/null 2>>"$LOG" &
        PULL_PIDS+=($!)
    done

    sleep "$STEADY"
    qual_wait_samples
    qual_api listPushStream > "$OUTDIR/push_streams.json"
    cp /tmp/pull_server.log "$OUTDIR/server.log" 2>/dev/null || true
    echo "active=$final_streams/$STREAMS" | tee -a "$LOG"
    qual_analyze_samples "$SAMPLE_LIST" | tee -a "$LOG"
    echo "注意：慢连接恢复需结合 server.log 中 PAUSED/WAIT_KEYFRAME 日志人工确认" | tee -a "$LOG"
fi

echo "RESULT quality_$MODE out=$OUTDIR" | tee -a "$LOG"
