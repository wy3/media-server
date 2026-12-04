#!/bin/bash
# 并发视频质量测试：H.265 / HEVC 专项（legacy FLV codecId=12）。
# 用法: quality_h265.sh [mode] [streams] [sampleSeconds]
#   mode: h0 | h1 | h2
set -u
ROOT="/mnt/f/work-data/media-server"
MODE="${1:-h0}"
STREAMS="${2:-2}"
SAMPLE_SEC="${3:-30}"
PUSH_PORT=11935
PLAY_PORT=11936
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
FFPROBE=/usr/bin/ffprobe
SB_RTMP_LOAD="$ROOT/tests/bench/tools/st-load/objs/sb_rtmp_load"
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
OUTDIR="$ROOT/tests/bench/results/quality_h265_${MODE}_$(date +%Y%m%d_%H%M%S)"
LOG="$OUTDIR/run.log"
mkdir -p "$OUTDIR"
: > "$LOG"

cd "$ROOT" || exit 1
# shellcheck source=lib/quality_common.sh
source "$ROOT/tests/bench/lib/quality_common.sh"

echo "=== quality h265 $MODE streams=$STREAMS sample=${SAMPLE_SEC}s out=$OUTDIR ===" | tee -a "$LOG"
PUSH_PIDS=()
PULL_PIDS=()
SAMPLE_PIDS=()
TOKEN=""

qual_cleanup_h265() {
    for p in "${PUSH_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${PULL_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    for p in "${SAMPLE_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
    pkill -9 -f sb_rtmp_load 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
}
trap qual_cleanup_h265 EXIT

pkill -9 -f sb_rtmp_load 2>/dev/null || true
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 2
ulimit -n 65536
qual_start_pull_server

# 先离线编码一份 H.265 源，再让每路进程 -c copy 推送。
#
# 为什么不在推流时实时编码：
#  - 单进程 libx265 编码 + tee 多输出时，后续 slave 拿不到 HEVC 序列头（hasVideo=false）；
#  - 每路一个实时 libx265 进程时，20 路 1080p 编码把 CPU 打满，客户端自身产出坏帧，
#    表现为 videoCodecName 为空 —— 这是压测客户端瓶颈，不是服务端质量问题。
# 离线编码 + copy 分发才能让被测对象只剩服务端。
H265_SOURCE="$OUTDIR/h265_source.flv"
qual_build_h265_source() {
    [ -s "$H265_SOURCE" ] && return 0
    "$FFMPEG" -nostdin -hide_banner -y -loglevel error -stream_loop -1 -i "$SAMPLE" -t 180 \
        -c:v libx265 -preset ultrafast \
        -x265-params "log-level=none:keyint=60:min-keyint=60:scenecut=0:bframes=0" \
        -b:v 4M -c:a aac -b:a 128k -f flv "$H265_SOURCE" >/dev/null 2>>"$LOG"
}

qual_push_h265_one() {
    local idx="$1"
    # 每路独立拷贝一份源文件：多个 ffmpeg 同时 -re 读同一文件时，
    # 后启动的进程会 seek 到中段，错过文件开头的 HEVC/AAC 序列头，
    # 服务端因此拿不到 hvcC（hasVideo=false）。独立副本消除该竞争。
    local src="$OUTDIR/src_h$idx.flv"
    [ -s "$src" ] || cp "$H265_SOURCE" "$src"
    "$FFMPEG" -nostdin -hide_banner -loglevel error -re -i "$src" \
        -c copy -f flv "rtmp://127.0.0.1:${PUSH_PORT}/live/h$idx" >/dev/null 2>>"$LOG" &
    PUSH_PIDS+=($!)
}

qual_build_h265_source || { echo "failed to build H265 source" | tee -a "$LOG"; exit 1; }

idx=0
while [ "$idx" -lt "$STREAMS" ]; do
    qual_push_h265_one "$idx"
    idx=$((idx + 1))
    # 错峰建连：-c copy 的 HEVC 序列头只在源文件开头出现一次，
    # 同时启动时 TCP 建连慢的进程会错过它，表现为 hasVideo/hasAudio=false。
    sleep 1
done
sleep 30
peak=$(qual_count_pub_log)
echo "active=$peak/$STREAMS" | tee -a "$LOG"

qual_api listPushStream > "$OUTDIR/push_streams.json"
python3 - "$OUTDIR/push_streams.json" > "$OUTDIR/codec_check.txt" <<'PY'
import json
import sys

with open(sys.argv[1], encoding='utf-8') as f:
    rows = json.load(f)
codecs = sorted({str(r.get('videoCodecName', '')) for r in rows})
profiles = sorted({str(r.get('videoProfileName', '')) for r in rows if r.get('videoProfileName')})
print(f'streams={len(rows)} codecs={codecs} profiles={profiles}')
print('H265_PASS=' + ('yes' if rows and codecs == ['H265'] else 'no'))
PY
cat "$OUTDIR/codec_check.txt" | tee -a "$LOG"

sample_list="$OUTDIR/sample_list.txt"
: > "$sample_list"
if [ "$MODE" = "h0" ]; then
    viewers=1
    qual_start_sample_capture h0 "$SAMPLE_SEC" h0_normal
    echo "$SAMPLE_FILE" >> "$sample_list"
elif [ "$MODE" = "h1" ]; then
    viewers=5
    "$SB_RTMP_LOAD" -c "$viewers" -r "rtmp://127.0.0.1:${PLAY_PORT}/live/h0" -s 0 -d 0 -m 0 \
        >/dev/null 2>>"$LOG" &
    PULL_PIDS+=($!)
    for p in h0 "h$((STREAMS/2))" "h$((STREAMS-1))"; do
        qual_start_sample_capture "$p" "$SAMPLE_SEC" "normal_$p"
        echo "$SAMPLE_FILE" >> "$sample_list"
    done
else
    viewers=2
    qual_start_sample_capture h0 "$((SAMPLE_SEC/2))" h0_first
    echo "$SAMPLE_FILE" >> "$sample_list"
    sleep "$((SAMPLE_SEC/2))"
    qual_start_sample_capture h0 "$((SAMPLE_SEC/2))" h0_late_join
    echo "$SAMPLE_FILE" >> "$sample_list"
fi

sleep "$SAMPLE_SEC"
qual_wait_samples
cp /tmp/pull_server.log "$OUTDIR/server.log" 2>/dev/null || true

qual_analyze_samples "$sample_list" | tee -a "$LOG"
python3 - "$sample_list" "$OUTDIR/quality_report.json" > "$OUTDIR/hevc_check.txt" <<'PY'
import json
import os
import subprocess
import sys

sample_list_path, report_path = sys.argv[1:3]
with open(sample_list_path, encoding='utf-8') as f:
    samples = [line.strip() for line in f if line.strip()]
with open(report_path, encoding='utf-8') as f:
    report = json.load(f)
codecs = []
for path in samples:
    out = subprocess.run(
        ['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries',
         'stream=codec_name', '-of', 'default=nw=1:nk=1', path],
        text=True,
        capture_output=True,
        check=False,
    )
    codecs.append(out.stdout.strip())
print('sample_codecs=' + ','.join(codecs))
print('HEVC_CODEC_PASS=' + ('yes' if codecs and all(c == 'hevc' for c in codecs) else 'no'))
print('QUALITY_PASS=' + ('yes' if all(row['pass'] for row in report) else 'no'))
PY
cat "$OUTDIR/hevc_check.txt" | tee -a "$LOG"
echo "RESULT quality_h265_$MODE out=$OUTDIR" | tee -a "$LOG"
