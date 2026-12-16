<?php

declare(strict_types=1);

/**
 * 管理后台 E2E 测试组：登录鉴权 + 流列表 + 统计 + 踢出。
 *
 * 验证 admin 进程（HTTP API 代理到 control）：
 *   1. 错误凭据登录被拒（401）；正确凭据登录返回 token；未带 token 被拒（401）
 *   2. 推流期间带 token 获取流列表，包含推流路径
 *   3. 带 token 获取服务器统计
 *   4. 推流期间踢出：返回 ok，流从列表消失
 *
 * 前置：WSL/Linux。
 * 用法（WSL）：php tests/e2e/groups/admin.php
 *             php tests/e2e/run.php admin
 */

require_once __DIR__ . "/../lib/bootstrap.php";
require_once __DIR__ . "/../lib/media.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

e2e_init_work();

// ── 启动服务：control + ingest + admin ──
echo "== 启动服务 ==\n";
e2e_start_proc("control", ["control", (string)E2E_CONTROL_PORT, "127.0.0.1"], [
    "MP_REGISTRY_DB" => E2E_RECORD_DIR . "/registry.db",
]);
e2e_start_proc("ingest", [
    "ingest", (string)E2E_RTMP_PUSH_PORT, (string)E2E_HTTP_PUSH_PORT, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1", "127.0.0.1",
]);
e2e_start_proc("admin", [
    "admin", (string)E2E_ADMIN_PORT, E2E_RECORD_DIR, "127.0.0.1:" . E2E_CONTROL_PORT, "127.0.0.1",
]);

/**
 * admin HTTP API 请求（GET query 形态）。
 *
 * @param string $name API 名称
 * @param array $args 参数
 * @param string $token 管理 token（空 = 不带）
 * @return array{0:int,1:array} [HTTP 状态码, JSON 数据]
 */
function admin_api(string $name, array $args = [], string $token = ""): array
{
    $url = "http://127.0.0.1:" . E2E_ADMIN_PORT . "/api?name=" . urlencode($name);
    if ($args) {
        $url .= "&args=" . urlencode(json_encode($args));
    }
    if ($token !== "") {
        $url .= "&token=" . urlencode($token);
    }
    $ctx = stream_context_create(["http" => ["timeout" => 10, "ignore_errors" => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match("/HTTP\/\S+\s+(\d+)/", $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $data = json_decode((string)$raw, true);
    return [$status, is_array($data) ? $data : []];
}

/**
 * 从流列表回复中提取路径列表。
 *
 * @param array $data listPushStream 回复
 * @return list<string>
 */
function admin_list_paths(array $data): array
{
    return array_map(
        static fn($s) => is_array($s) ? (string)($s["publishStreamPath"] ?? "") : (string)$s,
        (array)($data ?? [])
    );
}

try {
    e2e_wait_port(E2E_CONTROL_PORT);
    e2e_wait_port(E2E_RTMP_PUSH_PORT);
    e2e_wait_port(E2E_ADMIN_PORT);
    echo "  services ready\n";

    $token = "";

    // ── 用例 1：登录鉴权 ──
    echo "== 用例 1: 登录鉴权 ==\n";
    [$status, $data] = admin_api("login", ["username" => "admin", "password" => "wrong"]);
    e2e_check("错误密码登录 401", $status === 401, "status={$status}");

    [$status, $data] = admin_api("login", ["username" => "admin", "password" => "admin123"]);
    e2e_check("正确凭据登录 200", $status === 200, "status={$status}");
    $token = (string)($data["token"] ?? "");
    e2e_check("登录返回 token", $token !== "", json_encode($data));

    [$status, $data] = admin_api("listPushStream");
    e2e_check("未带 token 访问受保护 API 401", $status === 401, "status={$status}");

    // ── 用例 2：推流期间流列表可见 ──
    echo "== 用例 2: 推流期间流列表 ==\n";
    $path = "/live/e2e_admin_list";
    $spec = ["codec" => "h264", "video" => true, "audio" => true, "duration" => 6];
    $p = e2e_push_start($path, $spec, E2E_RTMP_PUSH_PORT, "rtmp");
    try {
        e2e_wait_until(function () use ($path, $token) {
            [$status, $data] = admin_api("listPushStream", [], $token);
            return $status === 200 && in_array($path, admin_list_paths($data), true);
        }, 10, "stream not in list: " . $path);
        e2e_check("流列表包含推流路径", true);

        // ── 用例 3：服务器统计（推流期间） ──
        echo "== 用例 3: 服务器统计 ==\n";
        [$status, $data] = admin_api("getServerStats", [], $token);
        e2e_check("统计接口 200", $status === 200, "status={$status}");
        e2e_check("统计含 publishCount", isset($data["publishCount"]), json_encode($data));
        e2e_check("统计含 workerCount", isset($data["workerCount"]), json_encode($data));

        // ── 用例 4：踢出推流 ──
        echo "== 用例 4: 踢出推流 ==\n";
        [$status, $data] = admin_api("admin.kick", ["path" => $path], $token);
        e2e_check("踢出接口 200", $status === 200, "status={$status}");
        e2e_check("踢出返回 ok", ($data["ok"] ?? false) === true, json_encode($data));

        e2e_wait_until(function () use ($path, $token) {
            [$status, $data] = admin_api("listPushStream", [], $token);
            return !in_array($path, admin_list_paths($data), true);
        }, 10, "stream still present after kick");
        e2e_check("踢出后流从列表消失", true);
    } catch (Throwable $e) {
        e2e_error($e->getMessage());
    } finally {
        e2e_push_wait($p, $spec);
    }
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
