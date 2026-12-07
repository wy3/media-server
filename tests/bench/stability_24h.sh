#!/bin/bash
# 24 小时大规模稳定性测试主编排
#
# 用法:
#   stability_24h.sh dry-run      # 小规模验证（每编码 4 路，2 轮 × 2min，便于调试）
#   stability_24h.sh 12h          # 12 小时（2000 路推流，24 轮 × 30min）
#   stability_24h.sh full         # 全量 24h（2000 路推流，48 轮 × 30min）
#
# 方案见 tests/bench/STABILITY_24H_PLAN.md
set -u

ROOT="/mnt/f/work-data/media-server"
cd "$ROOT" || exit 1

MODE="${1:-dry-run}"

# ── 全量参数（与生产默认端口一致，仅关闭录像）──
PUSH_PORT=1935
PLAY_PORT=1936
REG_PORT=18090
ADMIN_PORT=18099
INGEST_COUNT=8
PLAY_COUNT=8
H264_TOTAL=1000
H265_TOTAL=1000
TEE_CHUNK=200
PUSH_READY_TIMEOUT=900
DURATION_SEC=$((24 * 3600))
ROUND_SEC=1800
SAMPLE_SEC=60
QUALITY_H264_PATH="live/quality_h264"
QUALITY_H265_PATH="live/quality_h265"
FFMPEG=/usr/bin/ffmpeg
FFPROBE=/usr/bin/ffprobe
SB_RTMP_LOAD="$ROOT/tests/bench/tools/st-load/objs/sb_rtmp_load"
SAMPLE_H264="$ROOT/tests/bench/samples/1080p30_4m.flv"

if [ "$MODE" = "12h" ]; then
    DURATION_SEC=$((12 * 3600))
fi

if [ "$MODE" = "dry-run" ]; then
    H264_TOTAL=4
    H265_TOTAL=4
    TEE_CHUNK=4
    DURATION_SEC=300
    ROUND_SEC=60
    SAMPLE_SEC=15
    PUSH_READY_TIMEOUT=120
fi

TOTAL_STREAMS=$((H264_TOTAL + H265_TOTAL))
TOTAL_ROUNDS=$((DURATION_SEC / ROUND_SEC))

OUTDIR="$ROOT/tests/bench/results/stability_24h_${MODE}_$(date +%Y%m%d_%H%M%S)"
mkdir -p "$OUTDIR/rounds"
LOG="$OUTDIR/run.log"
ALERTS="$OUTDIR/alerts.log"
: > "$LOG"
: > "$ALERTS"
: > "$OUTDIR/resources.csv"
: > "$OUTDIR/workers.csv"

cat > "$OUTDIR/config.sh" <<EOF
MODE=$MODE
PUSH_PORT=$PUSH_PORT PLAY_PORT=$PLAY_PORT REG_PORT=$REG_PORT ADMIN_PORT=$ADMIN_PORT
INGEST_COUNT=$INGEST_COUNT PLAY_COUNT=$PLAY_COUNT
H264_TOTAL=$H264_TOTAL H265_TOTAL=$H265_TOTAL TOTAL_STREAMS=$TOTAL_STREAMS
TEE_CHUNK=$TEE_CHUNK DURATION_SEC=$DURATION_SEC ROUND_SEC=$ROUND_SEC SAMPLE_SEC=$SAMPLE_SEC
TOTAL_ROUNDS=$TOTAL_ROUNDS
EOF

# shellcheck disable=SC1091
source "$ROOT/tests/bench/lib/stability_common.sh"

PUSH_PIDS=()
PULL_PIDS=()
QUALITY_PUSH_PIDS=()
QUALITY_REC_PIDS=()
SAMPLE_PIDS=()
TOKEN=""
LAST_RESOURCE_SAMPLE=0

st_cleanup() {
    st_log "cleanup ..."
    st_stop_quality
    st_stop_pulls
    local p
    for p in "${PUSH_PIDS[@]:-}"; do [ -n "$p" ] && kill "$p" 2>/dev/null || true; done
    PUSH_PIDS=()
    pkill -f "sb_rtmp_load" 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
    st_log "cleanup done. results: $OUTDIR"
}
trap st_cleanup EXIT

st_log "=== stability_24h MODE=$MODE streams=$TOTAL_STREAMS rounds=$TOTAL_ROUNDS round_sec=$ROUND_SEC ==="

# 前置检查
for f in "$FFMPEG" "$FFPROBE" "$SB_RTMP_LOAD" "$SAMPLE_H264"; do
    [ -x "$f" ] || [ -f "$f" ] || { st_alert "missing tool/sample: $f"; exit 1; }
done
ulimit -n 65536 2>/dev/null || true

# 1) 启动服务端
st_start_server || exit 1

# 2) 准备源
st_prepare_sources || exit 1

# 3) 推流（推不满只告警、不中止，继续收集数据）
st_start_all_push
st_wait_push_ready || st_alert "push not fully ready, continue test with available streams"

# 看门狗：只在「服务进程全部消失」或「长时间无任何数据输出」时中止测试。
# 其它非致命异常（API 抖动、质量失败、内存告警、推流掉线）只记 alert，继续收集数据。
st_watchdog() {
    local last_log_size=0 stable_ticks=0 size start=$SECONDS
    while true; do
        sleep 60
        # 启动 5 分钟宽限后才开始判定（避免建连期误判）
        if [ $((SECONDS - start)) -lt 300 ]; then continue; fi
        # 服务端 master 检查：/workerman.start.php.pid 存在且进程存活
        local pidfile="$ROOT/workerman.start.php.pid" master_pid
        if [ -f "$pidfile" ]; then
            master_pid=$(cat "$pidfile" 2>/dev/null | tr -dc '0-9')
            if [ -n "$master_pid" ] && [ ! -d "/proc/$master_pid" ]; then
                st_alert "WATCHDOG: master process $master_pid dead, aborting"
                echo "ABORT" > "$OUTDIR/.watchdog_abort"
                return 1
            fi
        fi
        # 输出停滞检查（连续 10 分钟 resources.csv 不增长视为卡死）
        size=$(stat -c %s "$OUTDIR/resources.csv" 2>/dev/null || echo 0)
        if [ "$size" -le "$last_log_size" ]; then
            stable_ticks=$((stable_ticks + 1))
        else
            stable_ticks=0
            last_log_size=$size
        fi
        if [ "$stable_ticks" -ge 10 ]; then
            st_alert "WATCHDOG: no output for 10min, aborting"
            echo "ABORT" > "$OUTDIR/.watchdog_abort"
            return 1
        fi
    done
}

# 资源采样后台循环（每 10s），带看门狗
(
    while true; do
        st_sample_resources
        sleep 10
    done
) &
RESOURCE_PID=$!

# 看门狗后台循环
(
    st_watchdog
) &
WATCHDOG_PID=$!

START_TS=$(date +%s)
ROUND=0

while true; do
    # 看门狗中止信号（服务死亡 / 长时间无输出）
    if [ -f "$OUTDIR/.watchdog_abort" ]; then
        st_log "watchdog abort signal detected, stop test"
        break
    fi

    ROUND=$((ROUND + 1))
    ROUND_START=$(date +%s)
    ELAPSED=$((ROUND_START - START_TS))

    if [ "$ELAPSED" -ge "$DURATION_SEC" ]; then
        st_log "duration reached ($ELAPSED >= $DURATION_SEC), stop"
        break
    fi

    # A/B 交替
    if [ $((ROUND % 2)) -eq 1 ]; then
        MODE_LABEL="A"; H264_CLIENTS=200; H265_CLIENTS=100
    else
        MODE_LABEL="B"; H264_CLIENTS=100; H265_CLIENTS=200
    fi
    # dry-run 缩小播放规模
    if [ "$MODE" = "dry-run" ]; then
        H264_CLIENTS=2; H265_CLIENTS=1
    fi

    ROUND_DIR="$OUTDIR/rounds/round_$(printf '%03d' "$ROUND")_$MODE_LABEL"
    mkdir -p "$ROUND_DIR"

    st_log "--- round $ROUND mode=$MODE_LABEL start (elapsed=${ELAPSED}s) ---"

    # 轮次开始 admin 巡检
    st_admin_check start "$ROUND" "$MODE_LABEL" "$ROUND_DIR/admin_check_start.json"

    # 启动播放
    st_start_pulls "$MODE_LABEL" "$H264_CLIENTS" "$H265_CLIENTS" ""

    # 等播放稳定
    sleep $((ROUND_SEC / 20))

    # 质量采样：起 2 路，录 SAMPLE_SEC
    st_log "quality sampling start (${SAMPLE_SEC}s)"
    st_start_quality h264 "$ROUND_DIR/quality_h264.flv" ""
    st_start_quality h265 "$ROUND_DIR/quality_h265.flv" ""
    sleep $((SAMPLE_SEC + 5))
    st_stop_quality

    # 质量分析
    st_analyze_quality "$ROUND_DIR"

    # 轮次结束 admin 巡检
    st_admin_check end "$ROUND" "$MODE_LABEL" "$ROUND_DIR/admin_check_end.json"

    # 内存风险分析
    st_check_memory_risk "$ROUND" "$ROUND_DIR/memory_risk.json"

    # 轮次元数据
    python3 - "$ROUND_DIR/round_meta.json" "$ROUND" "$MODE_LABEL" "$H264_CLIENTS" "$H265_CLIENTS" <<'PY'
import json,sys,datetime
out,round_no,mode,h264,h265=sys.argv[1:6]
json.dump({"round":int(round_no),"mode":mode,"h264_clients":int(h264),"h265_clients":int(h265),
           "timestamp":datetime.datetime.now().astimezone().isoformat()},
          open(out,'w',encoding='utf-8'),ensure_ascii=False,indent=2)
PY

    # 等本轮结束
    ROUND_ELAPSED=$(($(date +%s) - ROUND_START))
    REMAIN=$((ROUND_SEC - ROUND_ELAPSED))
    if [ "$REMAIN" -gt 0 ]; then sleep "$REMAIN"; fi

    st_log "--- round $ROUND mode=$MODE_LABEL end ---"

    # dry-run 只跑 2 轮
    if [ "$MODE" = "dry-run" ] && [ "$ROUND" -ge 2 ]; then
        st_log "dry-run: 2 rounds done, stop"
        break
    fi
done

kill "$RESOURCE_PID" 2>/dev/null || true
kill "$WATCHDOG_PID" 2>/dev/null || true

# 生成汇总报告（占位，脚本结束后人工/后续补充）
st_log "=== DONE, results in $OUTDIR ==="
