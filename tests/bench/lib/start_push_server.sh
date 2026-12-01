#!/bin/bash
# 为推流压测启动 WSL 服务端（playCount=0）
# 用法: start_push_server.sh <ingestCount> <pushPort> <registryPort>
set -u
COUNT="$1"; PUSH_PORT="$2"; REG_PORT="$3"
ROOT="/mnt/f/work-data/media-server"
cd "$ROOT" || exit 1
# 高并发推/拉流需要更多 fd（WSL 默认 soft 1024 不够）
ulimit -n 65536 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 1
rm -f /tmp/push_reg.db* 2>/dev/null || true
export MP_INGEST_COUNT="$COUNT" MP_PLAY_COUNT=0 MP_RECORD_COUNT=0
export MP_REGISTRY_DB=/tmp/push_reg.db
export MP_INGEST_RTMP_PORT="$PUSH_PORT"
export MP_REGISTRY_PORT="$REG_PORT"
export MP_REGISTRY_CLIENT_ADDR="127.0.0.1:$REG_PORT"
# arena 多流共段：每段 64 路，shm 段数从「流数」降到「流数/64」，绕开 shmmni=4096
export MP_SHM_SLOTS_PER_ARENA="${MP_SHM_SLOTS_PER_ARENA:-64}"
setsid nohup php -d memory_limit=4G start.php start > /tmp/push_server.log 2>&1 < /dev/null &
sleep 3
# 输出就绪状态
(echo > /dev/tcp/127.0.0.1/$PUSH_PORT) 2>/dev/null && echo "READY" || echo "NOT_READY"
