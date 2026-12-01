<?php

declare(strict_types=1);


use Apix\Log\Logger\Stream;

if (!function_exists('physical_cpu_cores')) {
    /**
     * 探测物理核心的逻辑 CPU 编号（每个物理核取一个代表线程）。
     * 返回 [0, 2, 4, ...] 这样的列表，避免绑到同一物理核的超线程兄弟。
     */
    function physical_cpu_cores(): array
    {
        static $cores = null;
        if ($cores !== null) return $cores;
        $cores = [];
        $seen = [];
        foreach (glob('/sys/devices/system/cpu/cpu[0-9]*') ?: [] as $dir) {
            $f = "$dir/topology/thread_siblings_list";
            if (!is_readable($f)) continue;
            $siblings = trim(file_get_contents($f));
            // 格式可能是 "0-1" 或 "0,2" 或单个 "3"
            if (str_contains($siblings, '-')) {
                [$start] = explode('-', $siblings, 2);
            } else {
                [$start] = explode(',', $siblings, 2);
            }
            $start = (int)$start;
            if (!isset($seen[$start])) {
                $seen[$start] = true;
                $cores[] = $start;
            }
        }
        sort($cores);
        if (empty($cores)) {
            // 回退：假设偶数编号为物理核代表
            $n = (int)shell_exec('nproc 2>/dev/null');
            for ($i = 0; $i < $n; $i += 2) { $cores[] = $i; }
        }
        return $cores;
    }
}

if (!function_exists('bind_worker_cpu')) {
    /**
     * 将当前 worker 进程绑定到固定物理核心（Linux taskset）。
     *
     * 环境变量：
     *   MP_CPU_AFFINITY=1        开启绑核
     *   MP_CPU_AFFINITY_BASE=0   从第几个物理核心开始（默认 0）
     *   MP_CPU_AFFINITY_STEP=1   同类型 worker 的核心步长（默认 1）
     *   MP_CPU_AFFINITY_OFFSET=0 不同类型 Worker 的物理核心偏移
     *
     * 核心 = 物理核心列表[BASE + OFFSET + workerId * STEP]
     */
    function bind_worker_cpu(int $workerId, int $offset = 0): void
    {
        if (getenv('MP_CPU_AFFINITY') !== '1') return;
        if (PHP_OS_FAMILY === 'Windows') return;
        if (!function_exists('shell_exec')) return;

        $cores = physical_cpu_cores();
        if (empty($cores)) return;

        $base = (int)(getenv('MP_CPU_AFFINITY_BASE') ?: 0);
        $step = (int)(getenv('MP_CPU_AFFINITY_STEP') ?: 1);
        $typeOffset = (int)(getenv('MP_CPU_AFFINITY_OFFSET') ?: 0) + $offset;
        $index = $base + $typeOffset + $workerId * $step;
        // 进程数超过物理核数时循环复用（允许重叠：20 进程 / 12 核 → 每核 1-2 个）
        $index %= count($cores);
        $core = $cores[$index];

        $pid = getmypid();
        $out = shell_exec("taskset -cp {$core} {$pid} 2>&1");
        logger()->debug('worker cpu affinity', ['pid' => $pid, 'core' => $core, 'index' => $index, 'result' => trim((string)$out)]);
    }
}

if (!function_exists('logger')) {
    /**
     * @return Stream
     */
    function logger(): Stream
    {
        static $logger;
        if (is_null($logger)) $logger = new Apix\Log\Logger\Stream();
        return $logger;
    }
}

if (!function_exists('echo_now_init')) {
    /**
     * @return void
     */
    function echo_now_init(): void
    {
        global $beginTime;
        $beginTime = timestamp();
    }
}

if (!function_exists('echo_now')) {
    /**
     * @return void
     */
    function echo_now(): void
    {
        global $beginTime;
        logger()->info("[echo now] " . (timestamp() - $beginTime));
    }
}

if (!function_exists('make_random_str')) {
    function make_random_str(int $length = 32): string|false
    {
        static $char = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        if (!is_int($length) || $length < 0) {
            return false;
        }
        $string = pack("@$length");
        for ($i = 0, $clen = strlen($char); $i < $length; $i++) {
            $string[$i] = $char[mt_rand(0, $clen - 1)];
        }
        return $string;
    }
}


if (!function_exists('generateNewSessionID')) {
    function generateNewSessionID(int $length = 8): string|false
    {
        static $char = 'ABCDEFGHIJKLMNOPQRSTUVWKYZ0123456789';
        if (!is_int($length) || $length < 0) {
            return false;
        }
        $string = pack("@$length");
        for ($i = 0, $clen = strlen($char); $i < $length; $i++) {
            $string[$i] = $char[mt_rand(0, $clen - 1)];
        }
        return $string;
    }
}


if (!function_exists('timestamp')) {
    /**
     * 返回毫秒级时间戳（整数，供强类型属性直接赋值）
     * @return int
     */
    function timestamp(): int
    {
        return (int)floor(microtime(true) * 1000);
    }
}

if (!function_exists('is_assoc')) {
    function is_assoc(array $arr): bool
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }
}
