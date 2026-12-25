#!/bin/bash
# AOT 推流压测启动（关录像、关截图）
set -u
COUNT="$1"; PUSH_PORT="$2"; REG_PORT="$3"
ROOT="/mnt/f/work-data/media-server"
cd "$ROOT" || exit 1
ulimit -n 65536 2>/dev/null || true
./dist/media-server stop >/dev/null 2>&1 || true
sleep 1
rm -f /tmp/aot_push_reg.db* /tmp/aot-workerman.log 2>/dev/null || true
export MP_INGEST_COUNT="$COUNT" MP_PLAY_COUNT=0 MP_RECORD_COUNT=0 MP_COVER_COUNT=0
export MP_RELAY_COUNT=0 MP_PLAYBACK_COUNT=0
export MP_RECORDING_ENABLED=0
export MP_LOG_LEVEL=error
export MP_SHM_DATAKB=2048
export MP_REGISTRY_DB=/tmp/aot_push_reg.db
export MP_INGEST_RTMP_PORT="$PUSH_PORT"
export MP_REGISTRY_PORT="$REG_PORT"
export MP_REGISTRY_CLIENT_ADDR="127.0.0.1:$REG_PORT"
export MP_STDOUT_FILE=/tmp/push_server.log
export PHPRC="$ROOT/typephp/php.ini"
export LD_LIBRARY_PATH="$ROOT/vendor/swoole/typephp/vendor/swoole/phpx/lib:/usr/lib"
setsid nohup "$ROOT/dist/media-server" start > /tmp/push_server.log 2>&1 < /dev/null &
sleep 3
(echo > /dev/tcp/127.0.0.1/$PUSH_PORT) 2>/dev/null && echo "READY" || echo "NOT_READY"
