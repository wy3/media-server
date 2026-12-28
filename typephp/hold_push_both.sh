#!/bin/bash
# 固定路数推流基准：同一路数下对比 AOT 与 PHP 的单路 CPU / 吞吐 / 错误数。
#
# 用法: bash typephp/hold_push_both.sh <aot|php> <streams> [holdSec] [teeChunk]
# 结果落盘到 tests/bench/results/。
set -u
ROOT="/mnt/f/work-data/media-server"
TRACK="${1:-aot}"
STREAMS="${2:-2000}"
HOLD_SEC="${3:-40}"
TEE_CHUNK="${4:-150}"
WARM_SEC=30
COUNT=8
PUSH_PORT=11935
REG_PORT=12090
FFMPEG=/usr/bin/ffmpeg
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
RESULT_DIR="$ROOT/tests/bench/results"
mkdir -p "$RESULT_DIR"
OUT="$RESULT_DIR/hold_push_${TRACK}_${STREAMS}_$(date +%Y%m%d_%H%M%S).log"
LOG=/tmp/hold_push_ffmpeg.log
> "$LOG"

cd "$ROOT" || exit 1
echo "=== 固定路数推流: track=$TRACK streams=$STREAMS hold=${HOLD_SEC}s warm=${WARM_SEC}s teeChunk=$TEE_CHUNK ===" | tee "$OUT"
ulimit -n 65536

if [ "$TRACK" = "aot" ]; then
    bash "$ROOT/typephp/start_aot_push.sh" "$COUNT" "$PUSH_PORT" "$REG_PORT" | tee -a "$OUT"
else
    bash "$ROOT/typephp/start_php_push.sh" "$COUNT" "$PUSH_PORT" "$REG_PORT" | tee -a "$OUT"
fi

LOG_FILE=/tmp/push_server.log
LOG_BASE=$(grep -c "add publisher" "$LOG_FILE" 2>/dev/null || true)
[ -z "$LOG_BASE" ] && LOG_BASE=0
count_streams() {
    local n
    n=$(grep -c "add publisher" "$LOG_FILE" 2>/dev/null)
    [ -z "$n" ] && n=0
    echo $(( n - LOG_BASE ))
}

mapfile -t PHYS_CORES < <(for d in /sys/devices/system/cpu/cpu[0-9]*; do f="$d/topology/thread_siblings_list"; [ -r "$f" ] || continue; s=$(cat "$f"); if [[ "$s" == *-* ]]; then echo "${s%%-*}"; else echo "${s%%,*}"; fi; done | sort -nu)
CORE_IDX=$((COUNT + 1))

push_pids=()
push_tee() {
    local n="$1" start="$2" slaves="" k core
    for ((k=0;k<n;k++)); do
        slaves+="[f=flv:onfail=ignore]rtmp://127.0.0.1:${PUSH_PORT}/live/h$((start+k))|"
    done
    slaves="${slaves%|}"
    core="${PHYS_CORES[$((CORE_IDX % ${#PHYS_CORES[@]}))]}"
    CORE_IDX=$((CORE_IDX+1))
    taskset -c "$core" "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
        -i "$SAMPLE" -c copy -f tee -use_fifo 1 -map 0 "$slaves" >/dev/null 2>>"$LOG" &
    push_pids+=($!)
}

idx=0
while [ $idx -lt "$STREAMS" ]; do
    chunk=$(( TEE_CHUNK < (STREAMS - idx) ? TEE_CHUNK : (STREAMS - idx) ))
    push_tee $chunk $idx
    idx=$((idx + chunk))
done
echo "  已投递 $STREAMS 路（ffmpeg tee 进程=${#push_pids[@]}）" | tee -a "$OUT"

deadline=$(( $(date +%s) + 300 ))
last=0; stall=0
while true; do
    sleep 10
    a=$(count_streams)
    echo "    +10s: active=$a/$STREAMS" | tee -a "$OUT"
    [ "$a" -ge "$STREAMS" ] && break
    if [ "$a" -eq "$last" ]; then stall=$((stall+1)); else stall=0; fi
    last=$a
    [ $stall -ge 6 ] && { echo "  !! 建连停滞，按 $a 路继续" | tee -a "$OUT"; STREAMS=$a; break; }
    [ $(date +%s) -ge $deadline ] && { echo "  !! 超时，按 $a 路继续" | tee -a "$OUT"; STREAMS=$a; break; }
done

echo "  预热 ${WARM_SEC}s ..." | tee -a "$OUT"
sleep $WARM_SEC

get_stat_fields() {
    local pid="$1"
    [ -r "/proc/$pid/stat" ] || return 1
    local rest
    rest=$(cat "/proc/$pid/stat" | sed 's/.*) //')
    echo "$rest" | awk '{print $12"\t"$13}'
}

declare -A base=() base_u=() base_s=()
while IFS=$'\t' read -r pid role cpu rss; do
    base[$pid]=$cpu
    read -r u s < <(get_stat_fields "$pid") || continue
    base_u[$pid]=$u; base_s[$pid]=$s
done < <(bash "$ROOT/typephp/proc_stats_aot.sh" role ingest 2>/dev/null)

IFACE=lo
rx0=$(cat "/sys/class/net/$IFACE/statistics/rx_bytes"); t0=$(date +%s%N)
sleep $HOLD_SEC
rx1=$(cat "/sys/class/net/$IFACE/statistics/rx_bytes"); t1=$(date +%s%N)

mapfile -t lines < <(bash "$ROOT/typephp/proc_stats_aot.sh" role ingest 2>/dev/null)
total=0; nproc=0; detail=""; total_u=0; total_s=0
for line in "${lines[@]}"; do
    [ -z "$line" ] && continue
    IFS=$'\t' read -r pid role cpu rss <<< "$line"
    prev="${base[$pid]:-$cpu}"
    pct=$(awk -v c="$cpu" -v p="$prev" -v w="$HOLD_SEC" 'BEGIN{printf "%.1f",(c-p)/w*100}')
    read -r u s < <(get_stat_fields "$pid") || continue
    du=$((u - ${base_u[$pid]:-u}))
    ds=$((s - ${base_s[$pid]:-s}))
    total_u=$((total_u + du)); total_s=$((total_s + ds))
    total=$(awk -v t="$total" -v p="$pct" 'BEGIN{printf "%.1f",t+p}')
    nproc=$((nproc+1))
    detail+=" pid$pid=$pct%"
done
avg=$(awk -v t="$total" -v n="$nproc" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
CLK_TCK=$(getconf CLK_TCK 2>/dev/null || echo 100)
usr_pct=$(awk -v u="$total_u" -v n="$nproc" -v w="$HOLD_SEC" -v h="$CLK_TCK" 'BEGIN{if(n>0) printf "%.1f",u/(w*h*n)*100; else print 0}')
sys_pct=$(awk -v s="$total_s" -v n="$nproc" -v w="$HOLD_SEC" -v h="$CLK_TCK" 'BEGIN{if(n>0) printf "%.1f",s/(w*h*n)*100; else print 0}')
gbps=$(awk -v a="$rx0" -v b="$rx1" -v t1="$t0" -v t2="$t1" \
    'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(b-a)*8/dt/1e9; else print 0}')
final=$(count_streams)
per_stream=$(awk -v t="$avg" -v c="$final" 'BEGIN{if(c>0)printf "%.4f",t/c;else print 0}')
core_err=$(grep -c "E_CORE_ERROR" /tmp/aot-workerman.log 2>/dev/null || true)
[ -z "$core_err" ] && core_err=0
cap_err=$(grep -c "capacity exhausted" "$LOG_FILE" 2>/dev/null || true)
[ -z "$cap_err" ] && cap_err=0

echo "" | tee -a "$OUT"
echo "RESULT hold-push track=$TRACK streams=$final ingest=$COUNT workers" | tee -a "$OUT"
echo "  steadyAvgCPU=$avg% (usr=$usr_pct% sys=$sys_pct%, n=$nproc) measuredRx=${gbps}Gbps cpuPerStream=$per_stream%" | tee -a "$OUT"
echo "  errors: E_CORE_ERROR=$core_err capacityExhausted=$cap_err" | tee -a "$OUT"
echo "  detail:$detail" | tee -a "$OUT"

for p in "${push_pids[@]}"; do kill $p 2>/dev/null || true; done
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
if [ "$TRACK" = "aot" ]; then
    "$ROOT/dist/media-server" stop >/dev/null 2>&1 || true
else
    php "$ROOT/start.php" stop >/dev/null 2>&1 || true
fi
