#!/bin/bash
# 推流固定路数对比：同一路数下测 ingest worker 的稳态 CPU 与吞吐。
#
# 目的：对比「chunk 解析优化」前后的单路开销。爬坡到饱和的绝对值会受
# 客户端线程调度影响，固定路数的 CPU 差更能反映解析侧收益。
#
# 用法: hold_push.sh <ingestCount> <streams> [holdSec] [teeChunk]
set -u
ROOT="/mnt/f/work-data/media-server"
COUNT="${1:-8}"
STREAMS="${2:-1200}"
HOLD_SEC="${3:-40}"
TEE_CHUNK="${4:-400}"
WARM_SEC=45
PUSH_PORT=11935
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
LOG=/tmp/hold_push.log
> "$LOG"

cd "$ROOT" || exit 1
echo "=== 推流固定路数: ingest=$COUNT streams=$STREAMS hold=${HOLD_SEC}s ==="
ulimit -n 65536

bash "$ROOT/tests/bench/lib/start_push_server.sh" "$COUNT" "$PUSH_PORT" "$REG_PORT"

LOG_FILE=/tmp/push_server.log
count_streams() {
    local n
    n=$(grep -c "add publisher" "$LOG_FILE" 2>/dev/null)
    [ -z "$n" ] && n=0
    echo "$n"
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
echo "  已投递 $STREAMS 路（ffmpeg 进程=${#push_pids[@]}）"

# 等建满
deadline=$(( $(date +%s) + 300 ))
last=0; stall=0
while true; do
    sleep 10
    a=$(count_streams)
    echo "    +10s: active=$a/$STREAMS"
    [ "$a" -ge "$STREAMS" ] && break
    if [ "$a" -eq "$last" ]; then stall=$((stall+1)); else stall=0; fi
    last=$a
    [ $stall -ge 6 ] && { echo "  !! 建连停滞，按 $a 路继续"; STREAMS=$a; break; }
    [ $(date +%s) -ge $deadline ] && { echo "  !! 超时，按 $a 路继续"; STREAMS=$a; break; }
done

# 预热：让 GOP 缓存/背压稳定
echo "  预热 ${WARM_SEC}s ..."
sleep $WARM_SEC

# 固定窗口 CPU 差分
declare -A base=()
while IFS=$'\t' read -r pid role cpu rss; do base[$pid]=$cpu; done \
    < <(bash "$ROOT/tests/bench/lib/proc_stats.sh" role ingest 2>/dev/null)

IFACE=lo
rx0=$(cat "/sys/class/net/$IFACE/statistics/rx_bytes"); t0=$(date +%s%N)
sleep $HOLD_SEC
rx1=$(cat "/sys/class/net/$IFACE/statistics/rx_bytes"); t1=$(date +%s%N)

mapfile -t lines < <(bash "$ROOT/tests/bench/lib/proc_stats.sh" role ingest 2>/dev/null)
total=0; nproc=0; detail=""
for line in "${lines[@]}"; do
    [ -z "$line" ] && continue
    IFS=$'\t' read -r pid role cpu rss <<< "$line"
    prev="${base[$pid]:-$cpu}"
    pct=$(awk -v c="$cpu" -v p="$prev" -v w="$HOLD_SEC" 'BEGIN{printf "%.1f",(c-p)/w*100}')
    total=$(awk -v t="$total" -v p="$pct" 'BEGIN{printf "%.1f",t+p}')
    nproc=$((nproc+1))
    detail+=" pid$pid=$pct%"
done
avg=$(awk -v t="$total" -v n="$nproc" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
gbps=$(awk -v a="$rx0" -v b="$rx1" -v t1="$t0" -v t2="$t1" \
    'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(b-a)*8/dt/1e9; else print 0}')
final=$(count_streams)
per_stream=$(awk -v t="$avg" -v c="$final" 'BEGIN{if(c>0)printf "%.3f",t/c;else print 0}')

echo ""
echo "RESULT hold-push: streams=$final ingest=$COUNT workers"
echo "  steadyAvgCPU=$avg% (n=$nproc) measuredRx=${gbps}Gbps"
echo "  cpuPerStream=$per_stream%  (即每 1% 总 CPU 能承载的路数 = $(awk -v p="$per_stream" 'BEGIN{if(p>0)printf "%.1f",1/p;else print 0}'))"
echo "  detail:$detail"

for p in "${push_pids[@]}"; do kill $p 2>/dev/null || true; done
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
