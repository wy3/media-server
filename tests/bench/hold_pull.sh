#!/bin/bash
# play=N 固定并发压测（不做爬坡，直接压指定路数）
# 用法: hold_pull.sh <playCount> <clients> [holdSeconds]
set -u
ROOT="/mnt/f/work-data/media-server"
COUNT="${1:-6}"
CLIENTS="${2:-5939}"
HOLD="${3:-60}"
NUM_PROCS="${4:-2}"
PUSH_PORT=11935
PLAY_PORT=11936
REG_PORT=12090
ADMIN_PORT=18099
FFMPEG="/mnt/d/ffmpeg/ffmpeg.exe"
SB_RTMP_LOAD="$ROOT/tests/bench/tools/st-load/objs/sb_rtmp_load"
PLAYER_URL="rtmp://127.0.0.1:${PLAY_PORT}/live/p0"
SAMPLE='F:\work-data\media-server\tests\bench\samples\1080p30_4m.flv'
LOG=/tmp/hold_pull.log
WSL_IP=$(hostname -I | awk '{print $1}')
> "$LOG"

cd "$ROOT" || exit 1
echo "=== 固定并发: play=$COUNT clients=$CLIENTS hold=${HOLD}s ==="

# 清理
powershell.exe -NoProfile -Command "Get-CimInstance Win32_Process -Filter \"Name='ffmpeg.exe'\" | Where-Object { \$_.CommandLine -match '11935|live/p0' } | ForEach-Object { Stop-Process -Id \$_.ProcessId -Force -ErrorAction SilentlyContinue }" >/dev/null 2>&1 || true
pkill -9 -f sb_rtmp_load 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 2

# 启动服务
bash "$ROOT/tests/bench/lib/start_pull_server.sh" 1 "$COUNT" "$PUSH_PORT" "$PLAY_PORT" "$REG_PORT" "$ADMIN_PORT"

# 物理核：control=核0, ingest=核2, play=核4..(2+COUNT*2)
# 客户端用剩余物理核及其超线程兄弟（8 个逻辑核），互不冲突
mapfile -t PHYS_CORES < <(for d in /sys/devices/system/cpu/cpu[0-9]*; do f="$d/topology/thread_siblings_list"; [ -r "$f" ] || continue; s=$(cat "$f"); if [[ "$s" == *-* ]]; then echo "${s%%-*}"; else echo "${s%%,*}"; fi; done | sort -nu)
CLIENT_IDX=$((COUNT + 2))
PUSH_CORE=${PHYS_CORES[$((CLIENT_IDX % ${#PHYS_CORES[@]}))]}
# 客户端核：从 CLIENT_IDX+1 起的物理核 + 各自超线程兄弟（+1）
CLIENT_CORES=()
for ((i=CLIENT_IDX+1; i<${#PHYS_CORES[@]}; i++)); do
    c=${PHYS_CORES[$i]}
    CLIENT_CORES+=("$c" "$((c+1))")
done
echo "推流核=$PUSH_CORE 客户端核=${CLIENT_CORES[*]} (共 ${#CLIENT_CORES[@]} 个)"
NUM_CLIENTS=${#CLIENT_CORES[@]}

# admin token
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

# 推流
# 推流（MP_CPU_AFFINITY=1 时绑核）
if [ "${MP_CPU_AFFINITY:-0}" = "1" ]; then
    taskset -c "$PUSH_CORE" "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
        -i "$SAMPLE" -c copy -f flv "rtmp://${WSL_IP}:${PUSH_PORT}/live/p0" >/dev/null 2>>"$LOG" &
else
    "$FFMPEG" -hide_banner -loglevel error -re -stream_loop -1 \
        -i "$SAMPLE" -c copy -f flv "rtmp://${WSL_IP}:${PUSH_PORT}/live/p0" >/dev/null 2>>"$LOG" &
fi
PUSH_PID=$!
sleep 3
st=$(api listPushStream); echo "$st" | grep -q p0 && echo "推流就绪" || echo "推流未就绪"

# 拉流：NUM_PROCS 个 sb_rtmp_load，均分 CLIENTS
# MP_CPU_AFFINITY=1 时绑不同逻辑核（不足则轮转），否则由 OS 调度
PER=$((CLIENTS / NUM_PROCS))
PULL_PIDS=()
for j in $(seq 0 $((NUM_PROCS-1))); do
    n=$PER
    [ $j -eq $((NUM_PROCS-1)) ] && n=$((CLIENTS - PER * (NUM_PROCS-1)))
    if [ "${MP_CPU_AFFINITY:-0}" = "1" ] && [ ${#CLIENT_CORES[@]} -gt 0 ]; then
        core=${CLIENT_CORES[$((j % ${#CLIENT_CORES[@]}))]}
        taskset -c "$core" "$SB_RTMP_LOAD" -c "$n" -r "$PLAYER_URL" -s 0 -d 0 -m 0 \
            >/dev/null 2>>"$LOG" &
        echo "拉流进程$j pid=$! core=$core clients=$n"
    else
        "$SB_RTMP_LOAD" -c "$n" -r "$PLAYER_URL" -s 0 -d 0 -m 0 \
            >/dev/null 2>>"$LOG" &
        echo "拉流进程$j pid=$! (不绑核) clients=$n"
    fi
    PULL_PIDS+=($!)
done
echo "拉流启动, 目标=$CLIENTS 路 (${NUM_PROCS}进程), 等待建连..."
# 等待建满（最多 120s，观察 active 是否达标）
TOKEN_TMP=$(get_token)
for i in $(seq 1 24); do
    sleep 5
    a=$(curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" -H 'Content-Type: application/json' \
        -H "X-Auth-Token: $TOKEN_TMP" -d '{"name":"getPlayStreamCount","args":[]}' 2>/dev/null \
        | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
    [ -z "$a" ] && a=0
    echo "  建连中 +$((i*5))s: active=$a/$CLIENTS"
    [ "$a" -ge "$CLIENTS" ] && break
done

# 稳态采样：每 10s 读数（CPU + 实测吞吐）
declare -A base=()
read_cpu() {
    bash "$ROOT/tests/bench/lib/proc_stats.sh" role play 2>/dev/null | awk -F'\t' '{print $1"\t"$3}'
}
IFACE=$(ip route get 127.0.0.1 2>/dev/null | sed -n 's/.* dev \([^ ]*\).*/\1/p' | head -1)
[ -z "$IFACE" ] && IFACE=lo
rx_bytes() { cat "/sys/class/net/$IFACE/statistics/tx_bytes" 2>/dev/null || echo 0; }

while IFS=$'\t' read -r pid cpu; do base[$pid]=$cpu; done < <(read_cpu)
t0=$(date +%s)
# 吞吐：按整个稳态周期的总字节 / 总时长计算，避免 1 秒窗口撞上 GOP 突发
TH_BYTES0=$(rx_bytes)
TH_T0=$(date +%s%N)
for i in $(seq 1 $((HOLD/10))); do
    sleep 10
    active=$(api getPlayStreamCount | sed -n 's/.*"count"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p')
    total=0; n=0
    while IFS=$'\t' read -r pid cpu; do
        p=${base[$pid]:-$cpu}
        total=$(awk -v t="$total" -v c="$cpu" -v p="$p" 'BEGIN{printf "%.1f",t+(c-p)/10*100}')
        n=$((n+1))
        base[$pid]=$cpu
    done < <(read_cpu)
    avg=$(awk -v t="$total" -v n="$n" 'BEGIN{if(n>0)printf "%.1f",t/n;else print 0}')
    # 累计平均吞吐（从稳态开始到现在）
    b=$(rx_bytes); tn=$(date +%s%N)
    gbps=$(awk -v a="$TH_BYTES0" -v c="$b" -v t1="$TH_T0" -v t2="$tn" \
        'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(c-a)*8/dt/1e9; else print 0}')
    echo "  [+$(( $(date +%s) - t0 ))s] active=$active/$CLIENTS playCPU=$avg% (n=$n) avgTx=${gbps}Gbps"
done

echo ""
theo=$(awk -v c="$CLIENTS" 'BEGIN{printf "%.2f",c*4150778/1e9}')
final_bytes=$(rx_bytes); final_t=$(date +%s%N)
final_gbps=$(awk -v a="$TH_BYTES0" -v c="$final_bytes" -v t1="$TH_T0" -v t2="$final_t" \
    'BEGIN{dt=(t2-t1)/1e9; if(dt>0) printf "%.2f",(c-a)*8/dt/1e9; else print 0}')
ratio=$(awk -v g="$final_gbps" -v t="$theo" 'BEGIN{if(t>0) printf "%.0f",g/t*100; else print 0}')
echo "RESULT pull: clients=$CLIENTS play=$COUNT workers, avgTx=${final_gbps}Gbps, theoretical=${theo}Gbps (${ratio}%)"

for p in "${PULL_PIDS[@]}"; do kill $p 2>/dev/null || true; done
kill $PUSH_PID 2>/dev/null || true
pkill -9 -f sb_rtmp_load 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
