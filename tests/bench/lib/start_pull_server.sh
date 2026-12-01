#!/bin/bash
# 为拉流压测启动 WSL 服务端（ingest + play，record=0）
# 用法: start_pull_server.sh <ingestCount> <playCount> <pushPort> <playPort> <registryPort> <adminPort>
set -u
COUNT_I="$1"; COUNT_P="$2"; PUSH_PORT="$3"; PLAY_PORT="$4"; REG_PORT="$5"; ADMIN_PORT="$6"
ROOT="/mnt/f/work-data/media-server"
cd "$ROOT" || exit 1
# 高并发推/拉流需要更多 fd（WSL 默认 soft 1024 不够）
ulimit -n 65536 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 1
rm -f /tmp/pull_reg.db* 2>/dev/null || true
export MP_INGEST_COUNT="$COUNT_I" MP_PLAY_COUNT="$COUNT_P" MP_RECORD_COUNT=0
export MP_REGISTRY_DB=/tmp/pull_reg.db
export MP_INGEST_RTMP_PORT="$PUSH_PORT"
export MP_PLAY_RTMP_PORT="$PLAY_PORT"
export MP_REGISTRY_PORT="$REG_PORT"
export MP_REGISTRY_CLIENT_ADDR="127.0.0.1:$REG_PORT"
export MP_ADMIN_HTTP_PORT="$ADMIN_PORT"
setsid nohup php -d memory_limit=1G start.php start > /tmp/pull_server.log 2>&1 < /dev/null &
sleep 3
up=0
(echo > /dev/tcp/127.0.0.1/$PUSH_PORT) 2>/dev/null && up=1
(echo > /dev/tcp/127.0.0.1/$PLAY_PORT) 2>/dev/null && up=$((up+1))
if [ "$up" -eq 2 ]; then echo "READY"; else echo "NOT_READY($up/2)"; fi
