#!/bin/bash
cd /tmp
echo "=== pull 8s FLV from each stream & probe ==="
for p in demo_h264 demo_h265 demo_h264_hls demo_h265_hls demo_h264_rtsp demo_h265_rtsp; do
  curl -s -m 10 -o /tmp/${p}.flv "http://127.0.0.1:18080/live/$p.flv"
  size=$(stat -c%s /tmp/${p}.flv 2>/dev/null || echo 0)
  tracks=$(ffprobe -v error -show_entries stream=codec_name -of csv=p=0 /tmp/${p}.flv 2>/dev/null | tr '\n' ',')
  echo "$p: size=$size tracks=[$tracks]"
done

echo ""
echo "=== decode frames (wait for IDR) ==="
for p in demo_h264_hls demo_h265_hls demo_h264_rtsp demo_h265_rtsp; do
  timeout 15 ffmpeg -y -i "http://127.0.0.1:18080/live/$p.flv" -frames:v 1 -q:v 2 /tmp/${p}_f.jpg >/tmp/ffdec_$p.log 2>&1
  if [ -s /tmp/${p}_f.jpg ]; then
    echo "$p: FRAME OK $(stat -c%s /tmp/${p}_f.jpg)B"
  else
    echo "$p: FRAME FAIL"; tail -3 /tmp/ffdec_$p.log
  fi
done
