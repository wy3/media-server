<?php

declare(strict_types=1);

/**
 * E2E 测试入口：依次运行各测试组。
 *
 * 用法（WSL）：
 *   php tests/e2e/run.php              # 运行全部组
 *   php tests/e2e/run.php push pull    # 只运行指定组
 *
 * 每组自包含进程与端口，组间互不干扰；全部通过返回 0。
 */

require_once __DIR__ . "/lib/bootstrap.php";

if (PHP_OS_FAMILY !== "Linux") {
    fwrite(STDERR, "本测试必须在 WSL/Linux 下运行（项目约定：所有操作在 WSL）\n");
    exit(1);
}

$GROUPS = [
    "push" => __DIR__ . "/groups/push.php",
    "pull" => __DIR__ . "/groups/pull.php",
    "admin" => __DIR__ . "/groups/admin.php",
    "record" => __DIR__ . "/groups/record.php",
    "cover" => __DIR__ . "/groups/cover.php",
    "relay" => __DIR__ . "/groups/relay.php",
];

$e2eFilter = array_slice($argv, 1);
$e2eFilter = $e2eFilter === [] ? array_keys($GROUPS) : $e2eFilter;

$e2eExit = 0;
$e2eSummary = [];
foreach ($e2eFilter as $e2eGroup) {
    if (!isset($GROUPS[$e2eGroup])) {
        fwrite(STDERR, "unknown group: {$e2eGroup}\n");
        exit(1);
    }
    echo "\n########## {$e2eGroup} ##########\n";
    $GLOBALS["e2e_failures"] = 0;
    require $GROUPS[$e2eGroup];
    $e2eGroupFailures = $GLOBALS["e2e_failures"];
    $e2eSummary[$e2eGroup] = $e2eGroupFailures;
    if ($e2eGroupFailures > 0) {
        $e2eExit = 1;
    }
}

echo "\n########## SUMMARY ##########\n";
foreach ($e2eSummary as $e2eGroup => $e2eF) {
    echo sprintf("  %-8s %s\n", $e2eGroup, $e2eF === 0 ? "PASS" : "FAIL ({$e2eF})");
}
echo $e2eExit === 0 ? "\nE2E ALL PASSED\n" : "\nE2E HAS FAILURES\n";
exit($e2eExit);
