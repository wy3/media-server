#!/bin/bash
# PHP 轨道推流压测启动（与 AOT 相同的环境变量：关录像、关截图、error 日志级别、SHM 2048KB）
set -u
COUNT="$1"; PUSH_PORT="$2"; REG_PORT="$3"
ROOT="/mnt/f/work-data/media-server"
cd "$ROOT" || exit 1
ulimit -n 65536 2>/dev/null || true
php start.php stop >/dev/null 2>&1 || true
sleep 1
rm -f /tmp/php_push_reg.db* /tmp/php-workerman.log 2>/dev/null || true
export MP_INGEST_COUNT="$COUNT" MP_PLAY_COUNT=0 MP_RECORD_COUNT=0 MP_COVER_COUNT=0
export MP_RELAY_COUNT=0 MP_PLAYBACK_COUNT=0
export MP_RECORDING_ENABLED=0
export MP_LOG_LEVEL=error
export MP_SHM_DATAKB=2048
export MP_REGISTRY_DB=/tmp/php_push_reg.db
export MP_INGEST_RTMP_PORT="$PUSH_PORT"
export MP_REGISTRY_PORT="$REG_PORT"
export MP_REGISTRY_CLIENT_ADDR="127.0.0.1:$REG_PORT"
export MP_STDOUT_FILE=/tmp/push_server.log
setsid nohup php -d memory_limit=4G "$ROOT/start.php" start > /tmp/push_server.log 2>&1 < /dev/null &
sleep 3
(echo > /dev/tcp/127.0.0.1/$PUSH_PORT) 2>/dev/null && echo "READY" || echo "NOT_READY"
