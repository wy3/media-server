#!/bin/bash
echo "=== origin probes (MediaMTX) ==="
timeout 8 ffprobe -v error -show_entries stream=codec_name -of csv=p=0 rtsp://127.0.0.1:8554/cam_h264 2>&1 | head -2 | tr '\n' ','
echo " <- RTSP H264"
timeout 8 ffprobe -v error -show_entries stream=codec_name -of csv=p=0 rtsp://127.0.0.1:8554/cam_h265 2>&1 | head -2 | tr '\n' ','
echo " <- RTSP H265"
for codec in h264 h265; do
  tracks=$(timeout 8 ffprobe -v error -show_entries stream=codec_name -of csv=p=0 "http://127.0.0.1:8888/cam_$codec/index.m3u8" 2>/dev/null | tr '\n' ',')
  echo "HLS $codec: [$tracks]"
done

echo "=== relay output probes ==="
cd /tmp
for p in demo_h264 demo_h265 demo_h264_hls demo_h265_hls demo_h264_rtsp demo_h265_rtsp; do
  code=$(curl -s -m 6 -o check_$p.flv -w '%{http_code}' http://127.0.0.1:18080/live/$p.flv)
  size=$(stat -c%s check_$p.flv 2>/dev/null || echo 0)
  tracks=$(ffprobe -v error -show_entries stream=codec_name -of csv=p=0 check_$p.flv 2>/dev/null | tr '\n' ',')
  echo "$p: http=$code size=$size tracks=[$tracks]"
done
