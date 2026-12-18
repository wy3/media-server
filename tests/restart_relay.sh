#!/bin/bash
# 重启指定的 relay 源
cd /mnt/f/work-data/media-server
for id in "$@"; do
  printf '{"mid":1,"op":"admin.relay.stop","id":"%s"}\n{"mid":1,"op":"admin.relay.start","id":"%s"}\n' "$id" "$id" > /tmp/relay_cmd.txt
  cat /tmp/relay_cmd.txt | timeout 3 nc 127.0.0.1 18090 2>/dev/null
  echo " <- $id"
done
