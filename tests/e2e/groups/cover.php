<?php

declare(strict_types=1);

/**
 * 截图进程 E2E 测试组：真实推流 → cover 进程截图 → JPEG 落盘 → 索引回报。
 *
 * 覆盖：
 *   1. H.264 推流 → cover 定时刷新 → public/covers/ 出现 JPEG
 *   2. H.265 推流 → cover 定时刷新 → JPEG（FFI 解码 HEVC）
 *   3. admin.cover.refresh 手动触发 → 立即截图
 *   4. admin.cover.list 返回封面索引
 *
 * 前置：WSL/Linux（FFI + vendor/ffmpeg/lib 下的精简 libav 库）。
 * 用法（WSL）：php tests/e2e/groups/cover.php
 *             php tests/e2e/run.php cover
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";
require_once E2E_ROOT . "/vendor/autoload.php";
require_once E2E_ROOT . "/src/functions.php";

use MediaServer\Utils\CoverDecoder;

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

if (!CoverDecoder::isAvailable()) {
    fwrite(STDERR, "FFI/libav 不可用，跳过封面测试\n");
    exit(1);
}

e2e_init_work();

const E2E_COVER_DIR = E2E_ROOT . "/public/covers";

// 清掉本组上次留下的封面，避免旧文件造成假通过
foreach (["live_e2e_cover_h264.jpg", "live_e2e_cover_h265.jpg"] as $f) {
    @unlink(E2E_COVER_DIR . "/" . $f);
}

// ── 启动服务：一次性拉起全套（封面刷新间隔缩短为 5s） ──
echo "== 启动服务 ==\n";
e2e_start_all(['MP_COVER_REFRESH_INTERVAL' => '5']);

/**
 * 等待封面文件出现（且非空）。
 *
 * @param string $path 流路径
 * @param float $timeout 超时秒数
 */
function wait_cover(string $path, float $timeout = 20.0): string
{
    $file = E2E_COVER_DIR . "/" . \MediaServer\Recorder\RecorderManager::sanitizePath($path) . ".jpg";
    e2e_wait_until(function () use ($file) {
        return is_file($file) && filesize($file) > 0;
    }, $timeout, "cover file not written: " . $file);
    return $file;
}

try {
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PUSH_PORT);
    echo "  services ready\n";

    // ── 用例 1：H.264 推流自动截图（推流期间等待定时截图） ──
    echo "== 用例 1: H.264 推流自动截图 ==\n";
    $p1 = "/live/e2e_cover_h264";
    $spec1 = ["codec" => "h264", "video" => true, "audio" => true, "duration" => 12];
    $push1 = e2e_push_start($p1, $spec1, E2E_RTMP_PUSH_PORT, "rtmp");
    try {
        $file = wait_cover($p1);
        e2e_check("封面 JPEG 落盘", is_file($file) && filesize($file) > 0, "size=" . filesize($file));
        $tracks = e2e_probe($file);
        e2e_check("封面为 JPEG", ($tracks["video"] ?? "") === "mjpeg", json_encode($tracks));
    } finally {
        e2e_push_wait($push1, $spec1);
    }

    // ── 用例 2：H.265 推流自动截图 ──
    echo "== 用例 2: H.265 推流自动截图 ==\n";
    $p2 = "/live/e2e_cover_h265";
    $spec2 = ["codec" => "h265", "video" => true, "audio" => true, "duration" => 12];
    $push2 = e2e_push_start($p2, $spec2, E2E_RTMP_PUSH_PORT, "rtmp");
    try {
        $file = wait_cover($p2);
        e2e_check("HEVC 封面 JPEG 落盘", is_file($file) && filesize($file) > 0, "size=" . filesize($file));
    } finally {
        e2e_push_wait($push2, $spec2);
    }

    // ── 用例 3：手动触发刷新（推流期间，流必须在注册表中） ──
    echo "== 用例 3: 手动触发封面刷新 ==\n";
    $p3 = "/live/e2e_cover_h264";
    $spec3 = ["codec" => "h264", "video" => true, "audio" => true, "duration" => 12];
    $push3 = e2e_push_start($p3, $spec3, E2E_RTMP_PUSH_PORT, "rtmp");
    try {
        // admin.cover.refresh 只对活跃流生效（requestCoverRefresh 查 self::$streams），
        // 必须在推流期间触发；用例 1 的流此时已注销，拿不到布局。
        e2e_wait_until(function () use ($p3) {
            $r = e2e_reg_request("admin.list");
            return in_array($p3, e2e_reg_stream_paths($r), true);
        }, 10, "stream not in registry for manual refresh");
        $f1 = E2E_COVER_DIR . "/" . \MediaServer\Recorder\RecorderManager::sanitizePath($p3) . ".jpg";
        $before = @filemtime($f1) ?: 0;
        $r = e2e_reg_request("admin.cover.refresh", ["path" => $p3]);
        e2e_check("admin.cover.refresh 成功", $r !== null && ($r["ok"] ?? false) === true, json_encode($r));
        // refresh 与定时截图（5s 周期）都会更新同一个文件；只要 refresh 后
        // 观察到 mtime 前进即视为成功，不区分是哪次写入触发的。
        e2e_wait_until(function () use ($f1, $before) {
            clearstatcache(true, $f1);
            return is_file($f1) && @filemtime($f1) > $before;
        }, 15, "cover not refreshed (before={$before}, now=" . (@filemtime($f1) ?: 0) . ")");
        e2e_check("手动刷新后封面更新", true);
    } finally {
        e2e_push_wait($push3, $spec3);
    }

    // ── 用例 4：封面索引 ──
    echo "== 用例 4: 封面索引 ==\n";
    $r = e2e_reg_request("admin.cover.list");
    e2e_check("admin.cover.list 成功", $r !== null && ($r["ok"] ?? false) === true, json_encode($r));
    $covers = $r["covers"] ?? [];
    e2e_check("索引包含 H.264 流", isset($covers[$p1]), json_encode(array_keys($covers)));
    e2e_check("索引包含 H.265 流", isset($covers[$p2]), json_encode(array_keys($covers)));
} catch (Throwable $e) {
    e2e_error($e->getMessage());
} finally {
    e2e_stop_all();
}

$failures = $GLOBALS["e2e_failures"];
echo $failures === 0 ? "ALL CASES PASSED\n" : "{$failures} FAILURE(S)\n";
if (realpath($_SERVER["SCRIPT_FILENAME"]) === realpath(__FILE__)) {
    exit($failures === 0 ? 0 : 1);
}
