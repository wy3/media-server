#!/bin/bash
# 一键启动完整演示环境（WSL 内执行）：源站 + 主服务 + 6 路拉流 + 验证。
# 所有组件用标准工具：MediaMTX（RTSP/RTMP 源）、ffmpeg（推流/转 TS-HLS）、
# PHP 内置 HTTP 服务（静态 HLS 分发）、flv_origin（HTTP-FLV 辅助源站）。
set -u
cd /mnt/f/work-data/media-server
SAMPLE=/mnt/f/work-data/media-server/samples
TOOLS=/root/tools

echo "=== [1/6] 清理旧进程（按 PID，避免 pkill -f 误杀自身） ==="
for pat in 'mediamtx' 'ffmpeg' 'flv_origin.php' 'php -S 127.0.0.1:5181' 'WorkerMan'; do
  ps -eo pid,args | grep "$pat" | grep -v grep | awk '{print $1}' | while read -r pid; do
    [ -n "$pid" ] && kill -9 "$pid" 2>/dev/null
  done
done
sleep 2

echo "=== [2/6] 启动 MediaMTX + ffmpeg 推流 ==="
cd "$TOOLS"
nohup ./mediamtx mtx.yml > "$TOOLS/mtx.log" 2>&1 &
sleep 2
nohup ffmpeg -re -stream_loop -1 -i "$SAMPLE/h264.flv" -c copy -rtsp_transport tcp -f rtsp rtsp://127.0.0.1:8554/cam_h264 > "$TOOLS/ff_h264.log" 2>&1 &
nohup ffmpeg -re -stream_loop -1 -i "$SAMPLE/h265.flv" -c copy -rtsp_transport tcp -f rtsp rtsp://127.0.0.1:8554/cam_h265 > "$TOOLS/ff_h265.log" 2>&1 &
sleep 4

echo "=== [3/6] 启动 ffmpeg 生成标准 TS-HLS 分片 ==="
mkdir -p "$TOOLS/hls_h264" "$TOOLS/hls_h265"
nohup ffmpeg -re -stream_loop -1 -i "$SAMPLE/h264.flv" -c copy -f hls \
  -hls_time 2 -hls_list_size 6 -hls_flags delete_segments -hls_segment_type mpegts \
  -hls_segment_filename "$TOOLS/hls_h264/seg%d.ts" "$TOOLS/hls_h264/index.m3u8" > "$TOOLS/hlsgen_h264.log" 2>&1 &
nohup ffmpeg -re -rtsp_transport tcp -i rtsp://127.0.0.1:8554/cam_h265 -c copy -f hls \
  -hls_time 2 -hls_list_size 6 -hls_flags delete_segments -hls_segment_type mpegts \
  -hls_segment_filename "$TOOLS/hls_h265/seg%d.ts" "$TOOLS/hls_h265/index.m3u8" > "$TOOLS/hlsgen_h265.log" 2>&1 &
nohup php -S 127.0.0.1:5181 -t "$TOOLS" > "$TOOLS/hls_http.log" 2>&1 &
sleep 3

echo "=== [4/6] 启动 HTTP-FLV 辅助源站 ==="
cd /mnt/f/work-data/media-server
nohup php tests/e2e/lib/flv_origin.php 28190 samples/h264.flv 8 > "$TOOLS/flv_origin_h264.log" 2>&1 &
nohup php tests/e2e/lib/flv_origin.php 28191 samples/h265.flv 8 > "$TOOLS/flv_origin_h265.log" 2>&1 &
sleep 2

echo "=== [5/6] 启动主服务 ==="
export MP_REGISTRY_DB=/root/ms_data/registry.db
export MP_RECORD_PATH=/root/ms_data/record
export MP_PID_FILE=/root/ms_data/workerman.pid
export MP_STDOUT_FILE=/root/ms_data/server.log
rm -f /root/ms_data/workerman.pid
php start.php start -d > /root/ms_data/start.log 2>&1
sleep 8

echo "=== [6/6] 启动 6 路拉流并验证 ==="
bash tests/restart_relay.sh demo_h264_flv demo_h265_flv demo_h264_hls demo_h265_hls demo_h264_rtsp demo_h265_rtsp
sleep 25
php tests/check_demo.php
echo "--- 源站探测 ---"
timeout 8 ffprobe -v error -show_entries stream=codec_name -of csv=p=0 rtsp://127.0.0.1:8554/cam_h264 2>&1 | head -2 | tr '\n' ','
echo " <- RTSP H264"
timeout 8 ffprobe -v error -show_entries stream=codec_name -of csv=p=0 rtsp://127.0.0.1:8554/cam_h265 2>&1 | head -2 | tr '\n' ','
echo " <- RTSP H265"
echo "--- 中转拉流探测 ---"
bash tests/verify_demo.sh 2>&1 | grep -A8 'relay output'

echo ""
echo "=== 环境就绪，保持会话（源站进程需会话存活） ==="
tail -f /dev/null
echo ""
echo "=== READY ==="
