#!/bin/bash
# 输出 WSL 内 media-server worker 进程的统计（TSV）。
# 用法：
#   proc_stats.sh all                 # 所有 worker：pid role cpusec rss_kb
#   proc_stats.sh role <role>         # 指定角色
# Workerman 子进程标题格式：WorkerMan: worker process  <name> <socket>
# name = control / ingest / play / admin
set -u
CLK_TCK=$(getconf CLK_TCK 2>/dev/null || echo 100)

get_stat() {
    local pid="$1"
    [ -r "/proc/$pid/stat" ] || return 1
    local line
    line=$(cat "/proc/$pid/stat" 2>/dev/null) || return 1
    local rest="${line##*) }"
    local utime stime
    utime=$(echo "$rest" | awk '{print $12}')
    stime=$(echo "$rest" | awk '{print $13}')
    awk -v u="$utime" -v s="$stime" -v h="$CLK_TCK" 'BEGIN{printf "%.4f",(u+s)/h}'
}

list_workers() {
    for d in /proc/[0-9]*; do
        pid="${d##*/}"
        [ "$pid" = "$$" ] && continue
        [ "$pid" = "$PPID" ] && continue
        # cmdline 里 Workerman 写入的是进程标题（空格分隔）
        [ -r "/proc/$pid/cmdline" ] || continue
        cmd=$(cat "/proc/$pid/cmdline" 2>/dev/null | tr '\0' ' ') || continue
        case "$cmd" in
            *"worker process"*) ;;
            *) continue ;;
        esac
        role="other"
        case "$cmd" in
            *" process  control "*) role="control" ;;
            *" process  ingest "*)  role="ingest" ;;
            *" process  play "*)    role="play" ;;
            *" process  admin "*)   role="admin" ;;
            *" process  record "*)  role="record" ;;
        esac
        echo "$pid $role"
    done
}

mode="${1:-all}"
want="${2:-}"
list_workers | while read -r pid role; do
    if [ "$mode" = "role" ] && [ "$role" != "$want" ]; then continue; fi
    cpusec=$(get_stat "$pid") || continue
    rss_kb=0
    [ -r "/proc/$pid/status" ] && rss_kb=$(awk '/^VmRSS:/{print $2}' "/proc/$pid/status" 2>/dev/null)
    [ -z "$rss_kb" ] && rss_kb=0
    echo -e "$pid\t$role\t$cpusec\t$rss_kb"
done
