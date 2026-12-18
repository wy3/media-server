#!/bin/bash
cd /tmp
echo "=== decode frames from saved FLV files ==="
for p in demo_h264 demo_h265 demo_h264_hls demo_h265_hls demo_h264_rtsp demo_h265_rtsp; do
  ffprobe -v error -select_streams v:0 -show_entries frame=key_frame,pkt_pts_time,pkt_dts_time -of csv=p=0 /tmp/${p}.flv 2>/dev/null | grep '^1,' | head -2 > /tmp/key_$p.txt
  keyframes=$(wc -l < /tmp/key_$p.txt)
  timeout 10 ffmpeg -y -i /tmp/${p}.flv -frames:v 1 -q:v 2 /tmp/${p}_saved.jpg >/tmp/ffsaved_$p.log 2>&1
  if [ -s /tmp/${p}_saved.jpg ]; then
    echo "$p: FRAME OK $(stat -c%s /tmp/${p}_saved.jpg)B keyframes=$(cat /tmp/key_$p.txt | tr '\n' ' ')"
  else
    echo "$p: FRAME FAIL keyframes=$keyframes"; tail -4 /tmp/ffsaved_$p.log
  fi
done
