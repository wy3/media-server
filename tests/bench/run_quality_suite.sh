#!/bin/bash
# 并发视频质量测试总入口：按顺序执行 S0/S2/S1/S3/S4。
# 用法: run_quality_suite.sh [fast|full]
set -u
ROOT="/mnt/f/work-data/media-server"
MODE="${1:-fast}"
cd "$ROOT" || exit 1

cleanup_all() {
    pkill -9 -f sb_rtmp_load 2>/dev/null || true
    pkill -f "rtmp://127.0.0.1:11935" 2>/dev/null || true
    php start.php stop >/dev/null 2>&1 || true
    sleep 3
}

if [ "$MODE" = "fast" ]; then
    bash tests/bench/quality_s0_s2.sh s0 1 15 1
    bash tests/bench/quality_s0_s2.sh s2 300 30 2
    bash tests/bench/quality_s4.sh 5 20 40 120
else
    cleanup_all
    bash tests/bench/quality_s0_s2.sh s0 1 60 1
    cleanup_all
    bash tests/bench/quality_s0_s2.sh s2 6000 120 2
    cleanup_all
    bash tests/bench/quality_s1_s3.sh s1 5000 150 400 120 60
    cleanup_all
    bash tests/bench/quality_s1_s3.sh s3 300 3 5 120 60
    cleanup_all
    bash tests/bench/quality_s4.sh 20 60 12 60
fi

cleanup_all
bash tests/bench/quality_h265.sh h0 2 30
cleanup_all
bash tests/bench/quality_h265.sh h1 20 30
cleanup_all
bash tests/bench/quality_h265.sh h2 2 30

echo "RESULT quality_suite mode=$MODE finished"
