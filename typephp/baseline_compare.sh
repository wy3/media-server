#!/bin/bash
# 极基线（极端负载基线）对比：同一时刻同机跑 AOT 与 PHP 轨道。
#
# 用法:
#   bash typephp/baseline_compare.sh [aot|php|both] [rounds]
#
# 每轮：推流爬坡到 6400 后稳态 40s 采样 CPU / 吞吐 / 保持率 / 错误数，
#      结果落盘到 tests/bench/results/，避免 WSL 重启清空 /tmp。
set -u
ROOT="/mnt/f/work-data/media-server"
MODE="${1:-both}"
ROUNDS="${2:-1}"
RESULT_DIR="$ROOT/tests/bench/results"
mkdir -p "$RESULT_DIR"
OUT="$RESULT_DIR/aot_php_baseline_$(date +%Y%m%d_%H%M%S).txt"
cd "$ROOT" || exit 1

echo "=== 极基线对比开始 $(date '+%F %T') mode=$MODE rounds=$ROUNDS ===" | tee "$OUT"
echo "CPU: $(nproc) logical / $(lscpu | awk -F: '/Core\(s\) per socket/{print $2}' | xargs) cores/socket" | tee -a "$OUT"
echo "Kernel: $(uname -r)  WSL: $(grep -o 'WSL2' /proc/version | head -1)" | tee -a "$OUT"

run_push_ramp() {
    local label="$1" script="$2"
    local out="$RESULT_DIR/ramp_${label}_$(date +%Y%m%d_%H%M%S).log"
    echo "" | tee -a "$OUT"
    echo "--- [$label] 推流爬坡 6400 ---" | tee -a "$OUT"
    MP_CPU_AFFINITY=1 bash "$ROOT/$script" 8 150 6400 400 > "$out" 2>&1
    local exit_code=$?
    echo "exit=$exit_code" | tee -a "$OUT"
    grep -E "^RESULT|^  steadyAvgCPU|饱和|停滞" "$out" | tee -a "$OUT"
    # 服务端错误统计
    local core_err=0 fatal_err=0 capacity_err=0
    [ -f /tmp/aot-workerman.log ] && core_err=$(grep -c "E_CORE_ERROR" /tmp/aot-workerman.log 2>/dev/null || echo 0)
    [ -f /tmp/push_server.log ] && fatal_err=$(grep -ciE "Fatal error|Uncaught|Exception" /tmp/push_server.log 2>/dev/null || echo 0)
    [ -f /tmp/push_server.log ] && capacity_err=$(grep -c "capacity exhausted" /tmp/push_server.log 2>/dev/null || echo 0)
    echo "errors: E_CORE_ERROR=$core_err Fatal=$fatal_err capacityExhausted=$capacity_err" | tee -a "$OUT"
    echo "shmSegments=$(ipcs -m 2>/dev/null | grep -c '^0x')" | tee -a "$OUT"
}

for r in $(seq 1 "$ROUNDS"); do
    echo "" | tee -a "$OUT"
    echo "############ ROUND $r ############" | tee -a "$OUT"
    if [ "$MODE" = "aot" ] || [ "$MODE" = "both" ]; then
        run_push_ramp "AOT r$r" "typephp/ramp_push_aot.sh"
    fi
    if [ "$MODE" = "php" ] || [ "$MODE" = "both" ]; then
        run_push_ramp "PHP r$r" "typephp/ramp_push_php.sh"
    fi
done

echo "" | tee -a "$OUT"
echo "=== 结束 $(date '+%F %T') 结果文件: $OUT ===" | tee -a "$OUT"
