#!/usr/bin/env bash
# 编译 FFI AAC 编码封装（在 WSL/Linux 下执行）
# 前置：libavcodec-dev libavutil-dev（Ubuntu: sudo apt-get install -y libavcodec-dev libavutil-dev）
set -euo pipefail
cd "$(dirname "$0")"
gcc -O2 -shared -fPIC aacenc.c -o libaacenc.so -lavcodec -lavutil
echo "built: $(pwd)/libaacenc.so"
