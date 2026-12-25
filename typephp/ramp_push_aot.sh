#!/bin/bash
# Linux ffmpeg tee 推流爬坡（单进程 2000 路，耐心等待建满）
#   服务：WSL 内 php start.php start（ingest=N, playCount=0）
#   负载：Linux ffmpeg -f tee 单进程推 2000 路（WSL loopback，无命令行长度限制）
#   统计：proc_stats.sh 读 ingest worker CPU；admin API 读实际注册流数
# 用法: ramp_push_linux.sh <ingestCount> [chunk] [max] [teeChunk]
set -u
ROOT="/mnt/f/work-data/media-server"
COUNT="${1:-8}"
CHUNK="${2:-400}"
MAX="${3:-12000}"
BATCH="${4:-400}"
CPU_TARGET=80
HOLD_SEC=30
STEADY_SEC=40
PUSH_PORT=11935
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG=/usr/bin/ffmpeg
SAMPLE="$ROOT/tests/bench/samples/1080p30_4m.flv"
LOG=/tmp/ramp_push_linux.log
> "$LOG"

cd "$ROOT" || exit 1
echo "=== Linux ffmpeg 推流爬坡: ingest=$COUNT chunk=$CHUNK batch=$BATCH max=$MAX ==="
# 单进程 2000 路需要大量 fd（WSL 默认 soft 1024 不够）
ulimit -n 65536
echo "ulimit -n = $(ulimit -n)"

# 启动服务
bash "$ROOT/typephp/start_aot_push.sh" "$COUNT" "$PUSH_PORT" "$REG_PORT"

# admin API
api() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' -H "X-Auth-Token: $TOKEN" \
        -d "{\"name\":\"$1\",\"args\":${2:-[]}}" 2>/dev/null
}
get_token() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' \
        -d '{"name":"login","args":["admin","admin123"]}' 2>/dev/null \
        | sed -n 's/.*"token"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p'
}
TOKEN=""
for i in $(seq 1 30); do TOKEN=$(get_token); [ -n "$TOKEN" ] && break; sleep 1; done
# 服务端日志计数（记录起始 offset，每轮算增量）
LOG_FILE=/tmp/push_server.log
LOG_BASE=$(grep -c "add publisher" "$LOG_FILE" 2>/dev/null || true)
[ -z "$LOG_BASE" ] && LOG_BASE=0
count_streams() {
    local n
    n=$(grep -c "add publisher" /tmp/push_server.log 2>/dev/null)
    [ -z "$n" ] && n=0
    echo $(( n - LOG_BASE ))
}

# 物理核
mapfile -t PHYS_CORES < <(for d in /sys/devices/system/cpu/cpu[0-9]*; do f="$d/topology/thread_siblings_list"; [ -r "$f" ] || continue; s=$(cat "$f"); if [[ "$s" == *-* ]]; then echo "${s%%-*}"; else echo "${s%%,*}"; fi; done | sort -nu)
CORE_IDX=$((COUNT + 1))

push_tee() {
    local n="$1" start="$2" slaves="" k core
    for ((k=0;k<n;k++)); do
        # onfail=ignore：单个 slave 失败不拖垮整个 tee
        slaves+="[f=flv:onfail=ignore]rtmp://127.0.0.1:${PUSH_PORT}/live/p$((start+k))|"
    done
    slaves="${slaves%|}"
    core="${PHYS_CORES[$((CORE_IDX % ${#PHYS_CORES[@]}))]}"
    CORE_IDX=$((CORE_IDX+1))
    taskset -c "$core" "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
        -i "$SAMPLE" -c copy -f tee -use_fifo 1 -map 0 "$slaves" >/dev/null 2>>"$LOG" &
    push_pids+=($!)
}

count=0
push_pids=()
sat_since=0
declare -A last_cpu

while [ $count -lt $MAX ]; do
    batch_end=$((count + BATCH))
    [ $batch_end -gt $MAX ] && batch_end=$MAX
    idx=$count
    while [ $idx -lt $batch_end ]; do
        chunk=$(( CHUNK < (batch_end - idx) ? CHUNK : (batch_end - idx) ))
        push_tee $chunk $idx
        idx=$((idx + chunk))
    done
    count=$batch_end
    echo "  投递=$count 路 (ffmpeg tee 进程=$((${#push_pids[@]})))"

    # 耐心等待建满：每 10s 读一次实际注册数，只要还在增长就继续等
    echo "  等待建满 (目标 $count 路)..."
    deadline=$(( $(date +%s) + 600 ))
    last=0; stall=0; peak=0
    while true; do
        sleep 10
        a=$(count_streams)
        [ -z "$a" ] && a=0
        [ "$a" -gt "$peak" ] && peak=$a
        alive=$(kill -0 ${push_pids[0]} 2>/dev/null && echo y || echo n)
        echo "    +10s: active=$a/$count peak=$peak ffmpegAlive=$alive"
        [ "$peak" -ge "$count" ] && break
        if [ "$a" -eq "$last" ]; then stall=$((stall+1)); else stall=0; fi
        last=$a
        # 连续 6 次（60s）不涨且 ffmpeg 进程死了 → 停止
        if [ $stall -ge 6 ] && [ "$alive" = "n" ]; then break; fi
        # 硬上限 600s 防止无限等
        [ $(date +%s) -ge $deadline ] && break
    done

    # CPU 采样：建满后先重置基线，再 sleep 5s 做差分（不含建连等待时间）
    declare -A base=()
    while IFS=$'\t' read -r pid role cpu rss; do base[$pid]=$cpu; done \
        < <(bash "$ROOT/typephp/proc_stats_aot.sh" role ingest 2>/dev/null)
    sleep 5
    mapfile -t lines < <(bash "$ROOT/typephp/proc_stats_aot.sh" role ingest 2>/dev/null)
    total=0; nproc=0; detail=""
    for line in "${lines[@]}"; do
        [ -z "$line" ] && continue
        IFS=$'\t' read -r pid role cpu rss <<< "$line"
        prev="${base[$pid]:-$cpu}"
        pct=$(awk -v c="$cpu" -v p="$prev" -v w=5 'BEGIN{printf "%.1f",(c-p)/w*100}')
        last_cpu[$pid]=$cpu
        total=$(awk -v t="$total" -v p="$pct" 'BEGIN{printf "%.1f",t+p}')
        nproc=$((nproc+1))
        detail+=" pid$pid=$pct%"
    done
    avg=$(awk -v t="$total" -v n="$nproc" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
    echo "  ramp=$count avgCPU=$avg% (n=$nproc) active=$peak/$count$detail"

    now=$(date +%s)
    if awk -v a="$avg" -v t="$CPU_TARGET" 'BEGIN{exit !(a>=t)}'; then
        [ $sat_since -eq 0 ] && sat_since=$now
        held=$((now - sat_since))
        if [ $held -ge $HOLD_SEC ]; then
            echo "  ingest 饱和 ≥${HOLD_SEC}s，停止加压"
            break
        fi
    else
        sat_since=0
    fi

    # 建不满（客户端到极限）也停止
    if [ "$peak" -lt "$count" ] && [ "$alive" = "n" ]; then
        echo "  建连停滞在 $peak/$count 且客户端已退出，停止加压"
        count=$peak
        break
    fi
done

echo "  稳态 ${STEADY_SEC}s（同时测吞吐）..."
# 稳态期间按整段时长计算平均吞吐（读 lo 的 rx_bytes = 服务端接收量）
IFACE=$(ip route get 127.0.0.1 2>/dev/null | sed -n 's/.* dev \([^ ]*\).*/\1/p' | head -1)
[ -z "$IFACE" ] && IFACE=lo
rx_now() { cat "/sys/class/net/$IFACE/statistics/rx_bytes" 2>/dev/null || echo 0; }
STEADY_BYTES0=$(rx_now); STEADY_T0=$(date +%s%N)
sleep $STEADY_SEC
STEADY_BYTES1=$(rx_now); STEADY_T1=$(date +%s%N)
mapfile -t lines < <(bash "$ROOT/typephp/proc_stats_aot.sh" role ingest 2>/dev/null)
total=0; nproc=0
for line in "${lines[@]}"; do
    [ -z "$line" ] && continue
    IFS=$'\t' read -r pid role cpu rss <<< "$line"
    prev="${last_cpu[$pid]:-$cpu}"
    total=$(awk -v t="$total" -v c="$cpu" -v p="$prev" -v w="$STEADY_SEC" 'BEGIN{printf "%.1f",t+(c-p)/w*100}')
    nproc=$((nproc+1))
done
steady=$(awk -v t="$total" -v n="$nproc" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
final=$(count_streams)
gbps=$(awk -v a="$STEADY_BYTES0" -v b="$STEADY_BYTES1" -v t1="$STEADY_T0" -v t2="$STEADY_T1" \
    'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(b-a)*8/dt/1e9; else print 0}')
theo=$(awk -v c="$final" 'BEGIN{printf "%.2f",c*4164500/1e9}')
ratio=$(awk -v g="$gbps" -v t="$theo" 'BEGIN{if(t>0) printf "%.0f",g/t*100; else print 0}')
shm=$(ipcs -m 2>/dev/null | grep -c "^0x")

echo ""
echo "RESULT push-linux: capacity=$final streams (target=$count), ingest=$COUNT workers, shmSegments=$shm"
echo "  steadyAvgCPU=$steady% measuredTx=${gbps}Gbps flvPayloadTheoretical=${theo}Gbps (${ratio}%)"
echo "  note: measuredTx 为回环字节数（含 TCP/IP + RTMP 协议开销），"
echo "        比 ffmpeg 自报的 FLV 输出码率（4164.5 kbps/路）高约 5%，差额未完全定位。"

for p in "${push_pids[@]}"; do kill $p 2>/dev/null || true; done
pkill -f "rtmp://127.0.0.1:${PUSH_PORT}" 2>/dev/null || true
LD_LIBRARY_PATH="$ROOT/vendor/swoole/typephp/vendor/swoole/phpx/lib:/usr/lib" "$ROOT/dist/media-server" stop >/dev/null 2>&1 || true
