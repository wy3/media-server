#!/bin/bash
# 拉流固定并发（与 AOT/PHP 同口径）：1 路推流源 + N 路 sb_rtmp_load 拉流，
# 统计 play worker CPU、回环 tx 吞吐、保持率与错误数。
#
# 用法: bash typephp/hold_pull_both.sh <aot|php> <playCount> <clients> [holdSec] [numProcs]
set -u
ROOT="/mnt/f/work-data/media-server"
TRACK="${1:-aot}"
COUNT="${2:-8}"
CLIENTS="${3:-6000}"
HOLD="${4:-60}"
NUM_PROCS="${5:-2}"
PUSH_PORT=11935
PLAY_PORT=11936
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
SB_RTMP_LOAD="$ROOT/tests/bench/tools/st-load/objs/sb_rtmp_load"
PLAYER_URL="rtmp://127.0.0.1:${PLAY_PORT}/live/p0"
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
RESULT_DIR="$ROOT/tests/bench/results"
mkdir -p "$RESULT_DIR"
OUT="$RESULT_DIR/hold_pull_${TRACK}_${CLIENTS}_$(date +%Y%m%d_%H%M%S).log"
LOG=/tmp/hold_pull_clients.log
> "$LOG"

cd "$ROOT" || exit 1
echo "=== 固定拉流: track=$TRACK play=$COUNT clients=$CLIENTS hold=${HOLD}s procs=$NUM_PROCS ===" | tee "$OUT"
ulimit -n 65536

pkill -9 -f sb_rtmp_load 2>/dev/null || true
pkill -9 ffmpeg 2>/dev/null || true
if [ "$TRACK" = "aot" ]; then
    "$ROOT/dist/media-server" stop >/dev/null 2>&1 || true
    sleep 1
    pkill -9 -f "dist/media-server" 2>/dev/null || true
else
    php "$ROOT/start.php" stop >/dev/null 2>&1 || true
    sleep 1
    pkill -9 -f "WorkerMan:" 2>/dev/null || true
fi
sleep 1

# 启动服务端：ingest=1, play=COUNT；关录像、关截图、error 日志
rm -f /tmp/pull_reg.db* /tmp/pull_server.log /tmp/aot-workerman.log 2>/dev/null || true
export MP_INGEST_COUNT=1 MP_PLAY_COUNT="$COUNT" MP_RECORD_COUNT=0 MP_COVER_COUNT=0
export MP_RELAY_COUNT=0 MP_PLAYBACK_COUNT=0 MP_RECORDING_ENABLED=0
export MP_LOG_LEVEL=error MP_SHM_DATAKB=2048
export MP_REGISTRY_DB=/tmp/pull_reg.db
export MP_INGEST_RTMP_PORT="$PUSH_PORT" MP_PLAY_RTMP_PORT="$PLAY_PORT"
export MP_REGISTRY_PORT="$REG_PORT" MP_REGISTRY_CLIENT_ADDR="127.0.0.1:$REG_PORT"
export MP_ADMIN_HTTP_PORT="$ADMIN_PORT"
export MP_STDOUT_FILE=/tmp/pull_server.log
export MP_CPU_AFFINITY=1
if [ "$TRACK" = "aot" ]; then
    export PHPRC="$ROOT/typephp/php.ini"
    export LD_LIBRARY_PATH="$ROOT/vendor/swoole/typephp/vendor/swoole/phpx/lib:/usr/lib"
    setsid nohup "$ROOT/dist/media-server" start > /tmp/pull_server.log 2>&1 < /dev/null &
else
    setsid nohup php -d memory_limit=4G "$ROOT/start.php" start > /tmp/pull_server.log 2>&1 < /dev/null &
fi
sleep 4

# 物理核分配：control=0，ingest=2，play=4..，客户端=剩余物理核+超线程兄弟
mapfile -t PHYS_CORES < <(for d in /sys/devices/system/cpu/cpu[0-9]*; do f="$d/topology/thread_siblings_list"; [ -r "$f" ] || continue; s=$(cat "$f"); if [[ "$s" == *-* ]]; then echo "${s%%-*}"; else echo "${s%%,*}"; fi; done | sort -nu)
CLIENT_IDX=$((COUNT + 2))
PUSH_CORE=${PHYS_CORES[$((CLIENT_IDX % ${#PHYS_CORES[@]}))]}
CLIENT_CORES=()
for ((i=CLIENT_IDX+1; i<${#PHYS_CORES[@]}; i++)); do
    c=${PHYS_CORES[$i]}
    CLIENT_CORES+=("$c" "$((c+1))")
done
echo "推流核=$PUSH_CORE 客户端核=${CLIENT_CORES[*]}" | tee -a "$OUT"

get_token() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" -H 'Content-Type: application/json' \
        -d '{"name":"login","args":["admin","admin123"]}' 2>/dev/null \
        | sed -n 's/.*"token"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p'
}
api() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" -H 'Content-Type: application/json' \
        -H "X-Auth-Token: $TOKEN" -d "{\"name\":\"$1\",\"args\":${2:-[]}}" 2>/dev/null
}
TOKEN=""
for i in $(seq 1 30); do TOKEN=$(get_token); [ -n "$TOKEN" ] && break; sleep 1; done

# 推一路流
taskset -c "$PUSH_CORE" "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
    -i "$SAMPLE" -c copy -f flv "rtmp://127.0.0.1:${PUSH_PORT}/live/p0" >/dev/null 2>>"$LOG" &
PUSH_PID=$!
sleep 4
echo "推流就绪: $(api listPushStream | grep -c p0)" | tee -a "$OUT"

# 拉流客户端：按物理核+兄弟线程轮转
PER=$((CLIENTS / NUM_PROCS))
PULL_PIDS=()
for j in $(seq 0 $((NUM_PROCS-1))); do
    n=$PER
    [ $j -eq $((NUM_PROCS-1)) ] && n=$((CLIENTS - PER * (NUM_PROCS-1)))
    core=${CLIENT_CORES[$((j % ${#CLIENT_CORES[@]}))]}
    taskset -c "$core" "$SB_RTMP_LOAD" -c "$n" -r "$PLAYER_URL" -s 0 -d 0 -m 0 \
        >/dev/null 2>>"$LOG" &
    PULL_PIDS+=($!)
done
echo "拉流已投递 $CLIENTS 路 ($NUM_PROCS 进程)" | tee -a "$OUT"

# 等建满（最多 150s）
TOKEN_TMP=$(get_token)
for i in $(seq 1 30); do
    sleep 5
    a=$(curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" -H 'Content-Type: application/json' \
        -H "X-Auth-Token: $TOKEN_TMP" -d '{"name":"getPlayStreamCount","args":[]}' 2>/dev/null \
        | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
    [ -z "$a" ] && a=0
    [ $((i % 4)) -eq 0 ] && echo "  建连中 +$((i*5))s: active=$a/$CLIENTS" | tee -a "$OUT"
    [ "$a" -ge "$CLIENTS" ] && break
done

# 稳态：每 10s 采样 play CPU，累计采样 tx 吞吐
read_cpu() {
    bash "$ROOT/typephp/proc_stats_aot.sh" role play 2>/dev/null | awk -F'\t' '{print $1"\t"$3}'
}
IFACE=lo
tx_bytes() { cat "/sys/class/net/$IFACE/statistics/tx_bytes" 2>/dev/null || echo 0; }
declare -A base=()
while IFS=$'\t' read -r pid cpu; do base[$pid]=$cpu; done < <(read_cpu)
TH_BYTES0=$(tx_bytes); TH_T0=$(date +%s%N)
for i in $(seq 1 $((HOLD/10))); do
    sleep 10
    total=0
    while IFS=$'\t' read -r pid cpu; do
        p=${base[$pid]:-$cpu}
        total=$(awk -v t="$total" -v c="$cpu" -v p="$p" 'BEGIN{printf "%.1f",t+(c-p)/10*100}')
        base[$pid]=$cpu
    done < <(read_cpu)
    avg=$(awk -v t="$total" -v n="$COUNT" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
    b=$(tx_bytes); tn=$(date +%s%N)
    gbps=$(awk -v a="$TH_BYTES0" -v c="$b" -v t1="$TH_T0" -v t2="$tn" \
        'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(c-a)*8/dt/1e9; else print 0}')
    echo "  [+$((i*10))s] playCPU=$avg% avgTx=${gbps}Gbps" | tee -a "$OUT"
done

final_bytes=$(tx_bytes); final_t=$(date +%s%N)
final_gbps=$(awk -v a="$TH_BYTES0" -v c="$final_bytes" -v t1="$TH_T0" -v t2="$final_t" \
    'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(c-a)*8/dt/1e9; else print 0}')
theo=$(awk -v c="$CLIENTS" 'BEGIN{printf "%.2f",c*4150778/1e9}')
ratio=$(awk -v g="$final_gbps" -v t="$theo" 'BEGIN{if(t>0) printf "%.0f",g/t*100; else print 0}')
active_final=$(api getPlayStreamCount | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
core_err=$(grep -c "E_CORE_ERROR" /tmp/aot-workerman.log 2>/dev/null || true)
[ -z "$core_err" ] && core_err=0
fatal_err=$(grep -ciE "Fatal error|Uncaught|Exception" /tmp/pull_server.log 2>/dev/null || true)
[ -z "$fatal_err" ] && fatal_err=0

echo "" | tee -a "$OUT"
echo "RESULT hold-pull track=$TRACK clients=$active_final/$CLIENTS play=$COUNT workers" | tee -a "$OUT"
echo "  avgTx=${final_gbps}Gbps theoretical=${theo}Gbps (${ratio}%) playCPU=$avg%" | tee -a "$OUT"
echo "  errors: E_CORE_ERROR=$core_err Fatal=$fatal_err" | tee -a "$OUT"

for p in "${PULL_PIDS[@]}"; do kill $p 2>/dev/null || true; done
kill $PUSH_PID 2>/dev/null || true
pkill -9 -f sb_rtmp_load 2>/dev/null || true
pkill -9 ffmpeg 2>/dev/null || true
if [ "$TRACK" = "aot" ]; then
    "$ROOT/dist/media-server" stop >/dev/null 2>&1 || true
    sleep 1
    pkill -9 -f "dist/media-server" 2>/dev/null || true
else
    php "$ROOT/start.php" stop >/dev/null 2>&1 || true
    sleep 1
    pkill -9 -f "WorkerMan:" 2>/dev/null || true
fi
