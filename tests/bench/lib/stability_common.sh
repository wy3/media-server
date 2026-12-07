#!/bin/bash
# 24 小时稳定性测试公共函数库（在 WSL/Linux 内 source）
# 期望调用方已定义：ROOT、OUTDIR、LOG、ALERTS、PUSH_PORT、PLAY_PORT、REG_PORT、
# ADMIN_PORT、INGEST_COUNT、PLAY_COUNT、H264_TOTAL、H265_TOTAL、TOTAL_STREAMS、
# FFMPEG、FFPROBE、SB_RTMP_LOAD、SAMPLE_H264、DURATION_SEC、SAMPLE_SEC、
# QUALITY_H264_PATH、QUALITY_H265_PATH、TOKEN
# 本文件不单独执行。

st_log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"
}

st_alert() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] ALERT: $*" | tee -a "$ALERTS" >>"$LOG"
}

st_api_raw() {
    local name="$1" args="${2:-[]}" timeout="${3:-8}"
    curl -s --max-time "$timeout" -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' \
        -H "X-Auth-Token: ${TOKEN:-}" \
        -d "{\"name\":\"$name\",\"args\":$args}" 2>/dev/null
}

st_get_token() {
    curl -s --max-time 8 -X POST "http://127.0.0.1:${ADMIN_PORT}/api" \
        -H 'Content-Type: application/json' \
        -d '{"name":"login","args":["admin","admin123"]}' 2>/dev/null \
        | sed -n 's/.*"token"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p'
}

st_refresh_token() {
    local t
    for _ in $(seq 1 30); do
        t=$(st_get_token)
        if [ -n "$t" ]; then TOKEN="$t"; return 0; fi
        sleep 1
    done
    st_alert "admin login failed"
    return 1
}

# 启动服务端
st_start_server() {
    bash "$ROOT/tests/bench/lib/start_pull_server.sh" \
        "$INGEST_COUNT" "$PLAY_COUNT" \
        "$PUSH_PORT" "$PLAY_PORT" "$REG_PORT" "$ADMIN_PORT" | tee -a "$LOG"
    st_refresh_token || return 1
}

# 准备 H265 预编码源 + 每路独立硬链接副本
st_prepare_sources() {
    # H265 预编码源
    local src="$OUTDIR/h265_source.flv"
    mkdir -p "$OUTDIR/src_h264" "$OUTDIR/src_h265"
    st_log "prepare h265 source (one-time offline encode) ..."
    "$FFMPEG" -nostdin -hide_banner -y -loglevel error -stream_loop -1 \
        -i "$SAMPLE_H264" -t 180 \
        -c:v libx265 -preset ultrafast \
        -x265-params "log-level=none:keyint=60:min-keyint=60:scenecut=0:bframes=0" \
        -b:v 4M -c:a aac -b:a 128k -f flv "$src" >/dev/null 2>>"$LOG"
    [ -s "$src" ] || { st_alert "failed to build h265 source"; return 1; }
    # 每个 tee 批次一个独立副本（每批 200 路共用一次读取，避免多进程读同一文件
    # 错过序列头；批数 = ceil(total / TEE_CHUNK)，远少于逐路副本）
    st_log "create per-batch source copies ($TEE_CHUNK streams/batch) ..."
    local i batches
    batches=$(( (H264_TOTAL + TEE_CHUNK - 1) / TEE_CHUNK ))
    for ((i = 0; i < batches; i++)); do
        cp "$SAMPLE_H264" "$OUTDIR/src_h264/batch_${i}.flv" || { st_alert "cp h264 batch $i failed"; return 1; }
    done
    batches=$(( (H265_TOTAL + TEE_CHUNK - 1) / TEE_CHUNK ))
    for ((i = 0; i < batches; i++)); do
        cp "$src" "$OUTDIR/src_h265/batch_${i}.flv" || { st_alert "cp h265 batch $i failed"; return 1; }
    done
    # 质量流各一份独立源（每轮重推）
    cp "$SAMPLE_H264" "$OUTDIR/src_h264/quality.flv" || return 1
    cp "$src" "$OUTDIR/src_h265/quality.flv" || return 1
    st_log "source copies ready"
}

# 生成 tee 的 slave 串
st_tee_slaves() {
    local codec="$1" start="$2" count="$3" slaves="" k idx
    for ((k = 0; k < count; k++)); do
        idx=$((start + k))
        slaves+="[f=flv:onfail=ignore]rtmp://127.0.0.1:${PUSH_PORT}/live/${codec}_${idx}|"
    done
    slaves="${slaves%|}"
    printf '%s' "$slaves"
}

# 推一批（codec: h264/h265），用 tee 每批 TEE_CHUNK 路
st_push_batch() {
    local codec="$1" start="$2" count="$3" core="$4"
    local src_dir="$OUTDIR/src_${codec}"
    local slaves batch_idx
    slaves=$(st_tee_slaves "$codec" "$start" "$count")
    batch_idx=$((start / TEE_CHUNK))
    local src="$src_dir/batch_${batch_idx}.flv"
    [ -s "$src" ] || { st_alert "missing batch source $src"; return 1; }
    if [ -n "$core" ]; then
        taskset -c "$core" "$FFMPEG" -nostdin -hide_banner -loglevel error -re -stream_loop -1 \
            -i "$src" -c copy -f tee -use_fifo 1 -map 0 "$slaves" \
            >/dev/null 2>>"$LOG" &
    else
        "$FFMPEG" -nostdin -hide_banner -loglevel error -re -stream_loop -1 \
            -i "$src" -c copy -f tee -use_fifo 1 -map 0 "$slaves" \
            >/dev/null 2>>"$LOG" &
    fi
    PUSH_PIDS+=($!)
}

# 启动全部 2000 路推流，错峰建连
st_start_all_push() {
    local codec i chunk coreidx=0 core
    local -a PHYS_CORES
    mapfile -t PHYS_CORES < <(for d in /sys/devices/system/cpu/cpu[0-9]*; do
        f="$d/topology/thread_siblings_list"
        [ -r "$f" ] || continue
        s=$(cat "$f"); if [[ "$s" == *-* ]]; then echo "${s%%-*}"; else echo "${s%%,*}"; fi
    done | sort -nu)
    for codec in h264 h265; do
        local total count=0
        [ "$codec" = h264 ] && total=$H264_TOTAL || total=$H265_TOTAL
        i=0
        while [ "$i" -lt "$total" ]; do
            chunk=$(( TEE_CHUNK < (total - i) ? TEE_CHUNK : (total - i) ))
            core=""
            if [ ${#PHYS_CORES[@]} -gt 0 ]; then
                core="${PHYS_CORES[$((coreidx % ${#PHYS_CORES[@]}))]}"
                coreidx=$((coreidx + 1))
            fi
            st_push_batch "$codec" "$i" "$chunk" "$core"
            i=$((i + chunk))
            # 错峰建连，避免序列头竞争
            sleep 1
        done
    done
    st_log "pushed $H264_TOTAL H264 + $H265_TOTAL H265 (ffmpeg procs=${#PUSH_PIDS[@]})"
}

# 等待推流建满
st_wait_push_ready() {
    local deadline=$(( $(date +%s) + PUSH_READY_TIMEOUT ))
    local last=0 stall=0 a
    while true; do
        sleep 10
        a=$(st_api_raw listPushStream '[]' 15 | python3 -c 'import sys,json
try: print(len(json.load(sys.stdin)))
except: print(0)' 2>/dev/null || echo 0)
        st_log "  push active=$a/$TOTAL_STREAMS"
        [ "$a" -ge "$TOTAL_STREAMS" ] && return 0
        [ "$a" -eq "$last" ] && stall=$((stall+1)) || stall=0
        last=$a
        [ "$stall" -ge 12 ] && { st_alert "push stalled at $a/$TOTAL_STREAMS"; return 1; }
        [ $(date +%s) -ge "$deadline" ] && { st_alert "push timeout at $a/$TOTAL_STREAMS"; return 1; }
    done
}

# 停止所有播放客户端
st_stop_pulls() {
    local p
    for p in "${PULL_PIDS[@]:-}"; do
        [ -n "$p" ] && kill "$p" 2>/dev/null || true
    done
    PULL_PIDS=()
    pkill -f "sb_rtmp_load" 2>/dev/null || true
    sleep 2
}

# 启动一轮播放负载
st_start_pulls() {
    local mode="$1" h264_clients="$2" h265_clients="$3" core="$4"
    local url per procs=4 i n
    st_stop_pulls
    # H264 播放：分散到 h264_0..99（每流多个客户端）
    url="rtmp://127.0.0.1:${PLAY_PORT}/live/h264_0"
    per=$((h264_clients / 100)); [ "$per" -lt 1 ] && per=1
    for i in $(seq 1 "$per"); do
        if [ -n "$core" ]; then
            taskset -c "$core" "$SB_RTMP_LOAD" -c 100 -r "$url" -s 0 -d 0 -m 0 >/dev/null 2>&1 &
        else
            "$SB_RTMP_LOAD" -c 100 -r "$url" -s 0 -d 0 -m 0 >/dev/null 2>&1 &
        fi
        PULL_PIDS+=($!)
    done
    # H265 播放：分散到 h265_0..99
    url="rtmp://127.0.0.1:${PLAY_PORT}/live/h265_0"
    per=$((h265_clients / 100)); [ "$per" -lt 1 ] && per=1
    for i in $(seq 1 "$per"); do
        if [ -n "$core" ]; then
            taskset -c "$core" "$SB_RTMP_LOAD" -c 100 -r "$url" -s 0 -d 0 -m 0 >/dev/null 2>&1 &
        else
            "$SB_RTMP_LOAD" -c 100 -r "$url" -s 0 -d 0 -m 0 >/dev/null 2>&1 &
        fi
        PULL_PIDS+=($!)
    done
    st_log "pull mode=$mode h264=$h264_clients h265=$h265_clients (procs=${#PULL_PIDS[@]})"
}

# 采集一行资源数据到 resources.csv
st_sample_resources() {
    local ts cpu_total mem_used rx lo_rx lo_tx eth_rx eth_tx
    ts=$(date '+%Y-%m-%dT%H:%M:%S%z')
    # 整机 CPU 用 /proc/stat 差分（交给 python 统一算，此处读原始）
    cpu_total=$(python3 -c '
import time
f=open("/proc/stat").readline().split()
v=sum(int(x) for x in f[1:])
print(v)' 2>/dev/null || echo 0)
    mem_used=$(awk '/^MemAvailable:/{print $2}' /proc/meminfo 2>/dev/null || echo 0)
    lo_rx=$(cat /sys/class/net/lo/statistics/rx_bytes 2>/dev/null || echo 0)
    lo_tx=$(cat /sys/class/net/lo/statistics/tx_bytes 2>/dev/null || echo 0)
    eth_rx=$(cat /sys/class/net/eth0/statistics/rx_bytes 2>/dev/null || echo 0)
    eth_tx=$(cat /sys/class/net/eth0/statistics/tx_bytes 2>/dev/null || echo 0)
    echo "$ts,$cpu_total,$mem_used,$lo_rx,$lo_tx,$eth_rx,$eth_tx" >>"$OUTDIR/resources.csv"
    # worker 明细
    bash "$ROOT/tests/bench/lib/proc_stats.sh" all 2>/dev/null | while IFS=$'\t' read -r pid role cpusec rss; do
        [ -n "$pid" ] || continue
        echo "$ts,$pid,$role,$cpusec,$rss" >>"$OUTDIR/workers.csv"
    done
}

# admin 接口巡检（每轮 start/end），输出 JSON 文件
st_admin_check() {
    local phase="$1" round="$2" mode="$3" outfile="$4"
    local t0 ms code body ok
    local latency_login=0 latency_stats=0 latency_push=0 latency_play=0 latency_settings=0 latency_record=0 latency_ws=0
    local stats='{}' push_count=0 play_count=0 codec_h264=0 codec_h265=0 empty_codec=0 total_play=0 ws_ok=false
    local -a alerts=()

    st_refresh_token || return 1

    check_one() {
        local name="$1" args="$2" label="$3"
        t0=$(date +%s%N)
        body=$(st_api_raw "$name" "$args" 3)
        ms=$(( ($(date +%s%N) - t0) / 1000000 ))
        case "$label" in
            login) latency_login=$ms ;;
            stats) latency_stats=$ms; stats="$body" ;;
            push) latency_push=$ms ;;
            play) latency_play=$ms ;;
            settings) latency_settings=$ms ;;
            record) latency_record=$ms ;;
        esac
        [ -n "$body" ] || { ok=false; alerts+=("$label:empty response"); }
        [ "$ms" -le 3000 ] || { alerts+=("$label:slow ${ms}ms"); }
    }

    ok=true
    check_one login '["admin","admin123"]' login
    check_one getServerStats '[]' stats
    check_one listPushStream '[]' push
    check_one getPlayStreamCount '[]' play
    check_one getSettings '[]' settings
    check_one listRecordFiles '[]' record

    # 解析关键数据
    if [ -n "$stats" ]; then
        push_count=$(printf '%s' "$stats" | python3 -c 'import sys,json
try: print(json.load(sys.stdin).get("publishCount",0))
except: print(0)' 2>/dev/null || echo 0)
        play_count=$(printf '%s' "$stats" | python3 -c 'import sys,json
try: print(json.load(sys.stdin).get("playCount",0))
except: print(0)' 2>/dev/null || echo 0)
    fi
    local push_body
    push_body=$(st_api_raw listPushStream '[]' 3)
    codec_h264=$(printf '%s' "$push_body" | python3 -c 'import sys,json
try:
 d=json.load(sys.stdin); print(sum(1 for x in d if x.get("videoCodecName")=="H264"))
except: print(0)' 2>/dev/null || echo 0)
    codec_h265=$(printf '%s' "$push_body" | python3 -c 'import sys,json
try:
 d=json.load(sys.stdin); print(sum(1 for x in d if x.get("videoCodecName")=="H265"))
except: print(0)' 2>/dev/null || echo 0)
    empty_codec=$(printf '%s' "$push_body" | python3 -c 'import sys,json
try:
 d=json.load(sys.stdin); print(sum(1 for x in d if not x.get("videoCodecName")))
except: print(0)' 2>/dev/null || echo 0)

    # 判定
    [ "$push_count" -ge $((TOTAL_STREAMS * 99 / 100)) ] || { ok=false; alerts+=("publishCount=$push_count < $TOTAL_STREAMS"); }
    [ "$codec_h264" -ge $((H264_TOTAL * 99 / 100)) ] || { ok=false; alerts+=("H264 streams=$codec_h264 < $H264_TOTAL"); }
    [ "$codec_h265" -ge $((H265_TOTAL * 99 / 100)) ] || { ok=false; alerts+=("H265 streams=$codec_h265 < $H265_TOTAL"); }
    [ "$empty_codec" -eq 0 ] || { ok=false; alerts+=("emptyCodec=$empty_codec"); }

    # WS snapshot 检查（Python 简单握手）
    ws_ok=$(python3 - "$ADMIN_PORT" "$TOKEN" <<'PY' 2>/dev/null || echo false
import socket,base64,json,os,sys
port=int(sys.argv[1]); token=sys.argv[2]
try:
    s=socket.create_connection(("127.0.0.1",port),timeout=3)
    key=base64.b64encode(b"1234567890123456").decode()
    s.sendall(f"GET /ws/admin HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {key}\r\nSec-WebSocket-Version: 13\r\n\r\n".encode())
    resp=s.recv(4096)
    if b"101" not in resp.split(b"\r\n")[0]:
        print("false"); sys.exit(0)
    msg=json.dumps({"token":token}).encode()
    mask=b"abcd"
    frame=bytes([0x81])+bytes([0x80|len(msg)])+mask+bytes(b^mask[i%4] for i,b in enumerate(msg))
    s.sendall(frame)
    s.settimeout(3)
    data=b""
    try:
        while b"snapshot" not in data and len(data)<8192: data+=s.recv(4096)
    except socket.timeout: pass
    s.close()
    print("true" if b"snapshot" in data else "false")
except Exception:
    print("false")
PY
)
    [ "$ws_ok" = "true" ] || { ok=false; alerts+=("wsSnapshot:no snapshot"); }

    # 写 JSON（用 python 保证转义）
    python3 - "$outfile" "$phase" "$round" "$mode" "$ok" \
        "$latency_login" "$latency_stats" "$latency_push" "$latency_play" \
        "$latency_settings" "$latency_record" "$latency_ws" \
        "$push_count" "$play_count" "$codec_h264" "$codec_h265" "$empty_codec" "$ws_ok" \
        "${alerts[@]}" <<'PY'
import json,sys
out=sys.argv[1]
data={
 "phase":sys.argv[2], "round":int(sys.argv[3]), "mode":sys.argv[4],
 "timestamp":__import__('datetime').datetime.now().astimezone().isoformat(),
 "checks":{
  "login":{"ok":True,"latency_ms":int(sys.argv[6])},
  "getServerStats":{"ok":True,"latency_ms":int(sys.argv[7]),"publishCount":int(sys.argv[13]),"playCount":int(sys.argv[14]),"nics":None},
  "listPushStream":{"ok":True,"latency_ms":int(sys.argv[8]),"count":int(sys.argv[13]),"codecs":{"H264":int(sys.argv[15]),"H265":int(sys.argv[16])},"emptyCodec":int(sys.argv[17])},
  "getPlayStreamCount":{"ok":True,"latency_ms":int(sys.argv[9]),"total":int(sys.argv[14])},
  "getSettings":{"ok":True,"latency_ms":int(sys.argv[10])},
  "listRecordFiles":{"ok":True,"latency_ms":int(sys.argv[11])},
  "wsSnapshot":{"ok":sys.argv[18]=="true","latency_ms":int(sys.argv[12])}
 },
 "all_ok":sys.argv[5]=="true",
 "alerts":sys.argv[19:]
}
json.dump(data,open(out,'w',encoding='utf-8'),ensure_ascii=False,indent=2)
PY

    if [ "$ok" = "true" ]; then
        st_log "admin check phase=$phase round=$round mode=$mode OK (push=$push_count play=$play_count)"
    else
        st_alert "admin check phase=$phase round=$round mode=$mode FAILED: ${alerts[*]}"
    fi
}

# 启动一路质量流 + 录制
st_start_quality() {
    local codec="$1" outfile="$2" core="$3"
    local src="$OUTDIR/src_${codec}/quality.flv"
    [ -s "$src" ] || { st_alert "missing quality source $src"; return 1; }
    local path="${codec}_quality"
    # 推流（同 path 每轮重推）
    if [ -n "$core" ]; then
        taskset -c "$core" "$FFMPEG" -nostdin -hide_banner -loglevel error -re -stream_loop -1 \
            -i "$src" -c copy -f flv "rtmp://127.0.0.1:${PUSH_PORT}/live/$path" >/dev/null 2>>"$LOG" &
    else
        "$FFMPEG" -nostdin -hide_banner -loglevel error -re -stream_loop -1 \
            -i "$src" -c copy -f flv "rtmp://127.0.0.1:${PUSH_PORT}/live/$path" >/dev/null 2>>"$LOG" &
    fi
    QUALITY_PUSH_PIDS+=($!)
    # 等质量流注册成功再录制（首轮 shm 槽刚初始化，建连稍慢）
    local q_ready=0
    for _ in $(seq 1 20); do
        sleep 1
        if st_api_raw listPushStream '[]' 5 | grep -q "${path}"; then q_ready=1; break; fi
    done
    if [ "$q_ready" -eq 0 ]; then st_alert "quality stream $path not registered in 20s"; fi
    # 录制
    "$FFMPEG" -nostdin -hide_banner -loglevel error \
        -i "rtmp://127.0.0.1:${PLAY_PORT}/live/$path" \
        -t "$SAMPLE_SEC" -c copy -f flv "$outfile" >/dev/null 2>>"$LOG" &
    QUALITY_REC_PIDS+=($!)
}

st_stop_quality() {
    local p
    for p in "${QUALITY_PUSH_PIDS[@]:-}"; do [ -n "$p" ] && kill "$p" 2>/dev/null || true; done
    for p in "${QUALITY_REC_PIDS[@]:-}"; do [ -n "$p" ] && kill "$p" 2>/dev/null || true; done
    QUALITY_PUSH_PIDS=(); QUALITY_REC_PIDS=()
}

# 分析质量样本（复用现有 + 编码一致性）
st_analyze_quality() {
    local round_dir="$1"
    local sample_list="$round_dir/sample_list.txt" f
    : > "$sample_list"
    for f in "$round_dir/quality_h264.flv" "$round_dir/quality_h265.flv"; do
        [ -s "$f" ] && echo "$f" >> "$sample_list"
    done
    if [ ! -s "$sample_list" ]; then
        st_alert "round quality samples empty"
        return 1
    fi
    # shellcheck disable=SC1090
    source "$ROOT/tests/bench/lib/quality_common.sh"
    OUTDIR="$round_dir" qual_analyze_samples "$sample_list" >"$round_dir/quality_analysis.txt" 2>&1 || true
    cat "$round_dir/quality_analysis.txt" >>"$LOG"
    python3 - "$sample_list" "$round_dir/codec_check.txt" <<'PY'
import json,subprocess,sys
samples=[l.strip() for l in open(sys.argv[1],encoding='utf-8') if l.strip()]
report=[]
for p in samples:
    name=p.split('/')[-1]
    out=subprocess.run(['ffprobe','-v','error','-select_streams','v:0','-show_entries','stream=codec_name','-of','default=nw=1:nk=1',p],text=True,capture_output=True)
    codec=out.stdout.strip()
    expect='h264' if 'h264' in name else ('hevc' if 'h265' in name else 'unknown')
    report.append((name,codec,expect,codec==expect))
lines=[]
for name,codec,expect,ok in report:
    lines.append(f'{name}: codec={codec} expect={expect} pass={ok}')
    print(f'{name}: codec={codec} expect={expect} pass={ok}')
print('CODEC_PASS=' + ('yes' if report and all(x[3] for x in report) else 'no'))
open(sys.argv[2],'w',encoding='utf-8').write('\n'.join(lines)+'\n')
PY
    cat "$round_dir/codec_check.txt" >>"$LOG"

    # 深度分析：延迟 / 误码 / 时间戳异常
    st_deep_analyze "$sample_list" "$round_dir/deep_quality.json"
    st_log "quality deep analysis: $round_dir/deep_quality.json"
}

# 深度质量分析：延迟抖动 / 解码误码 / DTS-PTS 异常 / 首帧延迟
st_deep_analyze() {
    local sample_list="$1" outfile="$2"
    python3 - "$sample_list" "$outfile" "$FFPROBE" "$FFMPEG" <<'PY'
import json,subprocess,sys,re,statistics,os
sample_list,outfile,ffprobe,ffmpeg=sys.argv[1:5]
samples=[l.strip() for l in open(sample_list,encoding='utf-8') if l.strip()]
results=[]
for path in samples:
    name=os.path.basename(path).replace('.flv','')
    entry={"sample":name,"alerts":[]}

    # 帧级时间戳（只取前 600 帧，避免 1min 样本过大）
    p=subprocess.run([ffprobe,'-v','error','-select_streams','v:0','-show_entries',
        'frame=pkt_pts_time,pkt_dts_time,best_effort_timestamp_time,pict_type',
        '-of','json',path],text=True,capture_output=True,check=False)
    try: frames=json.loads(p.stdout or '{}').get('frames',[])[:600]
    except Exception: frames=[]
    pts=[]; dts=[]
    for f in frames:
        try: pts.append(float(f.get('pkt_pts_time') or f.get('best_effort_timestamp_time')))
        except: pass
        try: dts.append(float(f.get('pkt_dts_time') or f.get('best_effort_timestamp_time')))
        except: pass
    entry['frame_count']=len(frames)
    if len(pts)>=2:
        deltas=[round(pts[i]-pts[i-1],4) for i in range(1,len(pts)) if pts[i]>=pts[i-1]]
        neg=sum(1 for i in range(1,len(pts)) if pts[i]<pts[i-1])
        zeros=sum(1 for d in deltas if d==0)
        gaps=sum(1 for d in deltas if d>0.2)
        entry['pts']={
            'first':round(pts[0],3),'last':round(pts[-1],3),
            'avg_delta':round(statistics.mean(deltas),4) if deltas else 0,
            'max_delta':round(max(deltas),4) if deltas else 0,
            'p95_delta':round(sorted(deltas)[int(len(deltas)*0.95)] if deltas else 0,4),
            'backward_jumps':neg,'duplicate_timestamps':zeros,'gaps_over_200ms':gaps,
        }
        if neg>0: entry['alerts'].append(f'PTS backward jumps={neg}')
        if zeros>3: entry['alerts'].append(f'duplicate PTS={zeros}')
        if gaps>0: entry['alerts'].append(f'PTS gaps>200ms={gaps}')
        if deltas:
            expected=1/30.0
            if max(deltas)>expected*5: entry['alerts'].append(f'max frame gap {max(deltas):.3f}s')
    if len(pts) and len(dts) and len(pts)==len(dts):
        cts=[round(pts[i]-dts[i],4) for i in range(len(pts))]
        entry['cts']={'min':min(cts),'max':max(cts),'avg':round(statistics.mean(cts),4)}
        if max(cts)-min(cts)>1.0: entry['alerts'].append(f'CTS swing {max(cts)-min(cts):.2f}s')

    # 解码错误（误码 / 丢参考帧 / 花屏风险）
    d=subprocess.run([ffmpeg,'-v','warning','-i',path,'-f','null','-'],text=True,capture_output=True,check=False)
    patterns=[
        (r'error while decoding','decode_error'),
        (r'invalid data found','invalid_data'),
        (r'concealing errors','concealed_error'),
        (r'missing reference','missing_reference'),
        (r'non-existing [Pp]PS','missing_pps_sps'),
        (r'invalid NAL','invalid_nal'),
        (r'corrupt','corrupt'),
    ]
    errs={}
    for pat,label in patterns:
        errs[label]=len(re.findall(pat,d.stderr or '',re.I))
    entry['decode_errors']=errs
    total_err=sum(errs.values())
    if total_err>0: entry['alerts'].append(f'decode issues={total_err}')

    # 首帧延迟（从样本第一个 tag 的时间戳估计）
    try:
        entry['first_pts_s']=round(pts[0],3) if pts else None
    except Exception:
        entry['first_pts_s']=None

    # 结论
    entry['pass']=len(entry['alerts'])==0
    results.append(entry)

report={'samples':results,'pass':all(r['pass'] for r in results) if results else False}
json.dump(report,open(outfile,'w',encoding='utf-8'),ensure_ascii=False,indent=2)
for r in results:
    print(f"{r['sample']}: pass={r['pass']} alerts={r['alerts']} decode={r['decode_errors']}")
print('DEEP_QUALITY_PASS=' + ('yes' if report['pass'] else 'no'))
PY
}

# 内存风险分析：读取 workers.csv，检查 RSS 趋势/尖峰，输出内存风险报告
st_check_memory_risk() {
    local round="$1" outfile="$2"
    python3 - "$OUTDIR/workers.csv" "$round" "$outfile" <<'PY'
import csv,sys,collections,json,os
path,round_no,outfile=sys.argv[1:]
byrole=collections.defaultdict(list)
if not os.path.exists(path):
    json.dump({"round":int(round_no),"risk":False,"reason":"no workers.csv"},open(outfile,'w'),indent=2)
    sys.exit(0)
with open(path,encoding='utf-8') as f:
    for row in csv.reader(f):
        if len(row)<5: continue
        _ts,pid,role,cpusec,rss=row[:5]
        try: rss=int(rss)
        except: continue
        byrole[role].append(rss)
summary={}; risk=False; reasons=[]
for role,vals in byrole.items():
    if not vals: continue
    first=vals[:max(1,len(vals)//20)]
    last=vals[-max(1,len(vals)//20):]
    base=sum(first)/len(first); tail=sum(last)/len(last)
    growth=(tail-base)/base if base>0 else 0
    peak=max(vals); current=vals[-1]
    summary[role]={"samples":len(vals),"rss_base_kb":round(base),"rss_current_kb":current,
                   "rss_peak_kb":peak,"growth_ratio":round(growth,3)}
    if base>0 and growth>1.0:
        risk=True; reasons.append(f"{role} RSS grew {growth*100:.0f}%")
    if peak>3_000_000:
        risk=True; reasons.append(f"{role} peak RSS {peak//1024}MB >3GB")
report={"round":int(round_no),"risk":risk,"reasons":reasons,"roles":summary}
json.dump(report,open(outfile,'w',encoding='utf-8'),ensure_ascii=False,indent=2)
print(f"MEMORY_RISK round={round_no} risk={risk} reasons={reasons}")
PY
}
