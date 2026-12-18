#!/bin/bash
# 按 PID 精确杀掉 Workerman 进程
ps -eo pid,comm,args | grep 'WorkerMan' | grep -v grep | awk '{print $1}' > /tmp/wm_pids.txt
echo "killing: $(tr '\n' ' ' < /tmp/wm_pids.txt)"
while read -r pid; do
  [ -n "$pid" ] && kill -9 "$pid" 2>/dev/null
done < /tmp/wm_pids.txt
sleep 2
echo "=== remaining ==="
ps -eo pid,args | grep 'WorkerMan' | grep -v grep || echo none
