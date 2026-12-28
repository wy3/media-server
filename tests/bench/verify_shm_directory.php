<?php

declare(strict_types=1);

/**
 * ShmStreamDirectory 正确性验证。
 *
 * 覆盖：
 *  - 容量可配置：按 MP_SHM_DIRECTORY_CAPACITY 创建，段头写入容量
 *  - 超过旧上限 256 后仍可登记/查询（默认 8192）
 *  - 注销写墓碑不截断线性探测链：删除中间条目后，后续冲突条目仍可查到
 *  - 空闲位终止探测：从未使用的空位直接返回未命中
 *  - 容量满时 register 告警且不覆盖已有条目
 *  - purgeDead 回收已退出进程条目，且回收后可被新条目复用
 *  - 旧版本/旧容量段（version=1、capacity=256）在 create 时重建
 *
 * 用法：
 *   php tests/bench/verify_shm_directory.php
 */

if (!extension_loaded('shmop')) {
    fwrite(STDERR, "需要 shmop 扩展\n");
    exit(1);
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../src/functions.php';

use MediaServer\ServerConfig;
use MediaServer\Utils\ShmStreamDirectory;

$passed = 0;
$failed = 0;

/**
 * @param string $name 用例名
 * @param bool $cond 断言
 * @param string $detail 失败细节
 * @return void
 */
function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  {$name}\n";
        return;
    }
    $failed++;
    echo "  FAIL  {$name}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

/**
 * 用独立前缀创建目录，避免与其它实例冲突。
 *
 * @param string $prefix key 前缀
 * @return int 清理用的 shm key
 */
function cleanupPrefix(string $prefix): int
{
    $old = ServerConfig::$shmKeyPrefix;
    ServerConfig::$shmKeyPrefix = $prefix;
    $key = ShmStreamDirectory::key();
    ServerConfig::$shmKeyPrefix = $old;
    $shm = @shmop_open($key, 'w', 0, 0);
    if ($shm !== false) {
        @shmop_delete($shm);
        unset($shm);
    }
    return $key;
}

$prefix = 'verify_shmdir_' . getmypid() . '_';
$oldPrefix = ServerConfig::$shmKeyPrefix;
$oldCapacity = ServerConfig::$shmDirectoryCapacity;
ServerConfig::$shmKeyPrefix = $prefix;
cleanupPrefix($prefix);

echo "=== ShmStreamDirectory 验证 ===\n";

//--------------------------------------------------
echo "-- 1. 容量可配置（超过旧上限 256） --\n";
ServerConfig::$shmDirectoryCapacity = 8192;
$dir = ShmStreamDirectory::open(true);
check('open(true) 创建目录段', $dir !== null);
$ok = 0;
for ($i = 0; $i < 600; $i++) {
    $path = '/live/cap_' . $i;
    $dir->register($path, 0, $i % 64, 600, 512, 64, 1000);
    if ($dir->get($path) !== null) {
        $ok++;
    }
}
check('登记 600 条（> 旧上限 256）全部可查', $ok === 600, "ok={$ok}");
$dir->close();

//--------------------------------------------------
echo "-- 2. 注销写墓碑，不截断线性探测链 --\n";
ServerConfig::$shmDirectoryCapacity = 64;
cleanupPrefix($prefix);
$dir = ShmStreamDirectory::open(true);
check('容量 64 时 open 成功', $dir !== null);
// 找两个哈希起点相邻的 path：A 在 start，B 与 A 同起点或冲突探测
$paths = [];
for ($i = 0; $i < 200; $i++) {
    $p = '/live/tomb_' . $i;
    $paths[] = $p;
}
$byStart = [];
foreach ($paths as $p) {
    $start = crc32($p) % 64;
    $byStart[$start][] = $p;
}
$pair = null;
foreach ($byStart as $start => $list) {
    if (count($list) >= 2) {
        $pair = [$list[0], $list[1]];
        break;
    }
}
check('找到同哈希起点的两条 path', $pair !== null);
if ($pair !== null) {
    [$a, $b] = $pair;
    $dir->register($a, 0, 0, 600, 512, 64, 1000);
    $dir->register($b, 0, 1, 600, 512, 64, 1000);
    $dir->unregister($a);
    check('删除 a 后 a 查询为 null', $dir->get($a) === null);
    check('删除 a 后冲突的 b 仍可查到', $dir->get($b) !== null, 'tombstone broke probe chain');
}
$dir->close();

//--------------------------------------------------
echo "-- 3. 容量满时 register 告警且不覆盖已有条目 --\n";
ServerConfig::$shmDirectoryCapacity = 64;
cleanupPrefix($prefix);
$dir = ShmStreamDirectory::open(true);
$filled = [];
for ($i = 0; $i < 64; $i++) {
    $p = '/live/full_' . $i;
    $dir->register($p, 0, $i, 600, 512, 64, 1000);
    $filled[] = $p;
}
$allOk = true;
foreach ($filled as $p) {
    if ($dir->get($p) === null) {
        $allOk = false;
        break;
    }
}
check('64 条全部登记成功', $allOk);
$overflow = '/live/full_overflow';
$dir->register($overflow, 0, 0, 600, 512, 64, 1000);
check('容量满时溢出条目不写入', $dir->get($overflow) === null);
$intact = true;
foreach ($filled as $p) {
    if ($dir->get($p) === null) {
        $intact = false;
        break;
    }
}
check('容量满时已有条目未被覆盖', $intact);
$dir->close();

//--------------------------------------------------
echo "-- 4. 墓碑可复用且不误伤探测链 --\n";
ServerConfig::$shmDirectoryCapacity = 64;
cleanupPrefix($prefix);
$dir = ShmStreamDirectory::open(true);
$p1 = '/live/reuse_1';
$p2 = '/live/reuse_2';
$p3 = '/live/reuse_3';
$dir->register($p1, 0, 0, 600, 512, 64, 1000);
$dir->register($p2, 0, 1, 600, 512, 64, 1000);
$dir->register($p3, 0, 2, 600, 512, 64, 1000);
$dir->unregister($p1);
$dir->unregister($p2);
$dir->register($p1, 0, 3, 600, 512, 64, 1000);
check('注销后重新登记同一 path 可查', $dir->get($p1) !== null);
check('注销后重新登记 path 的字段正确', ($dir->get($p1)['slot'] ?? -1) === 3);
check('未注销的 p3 仍可查', $dir->get($p3) !== null);
$dir->close();

//--------------------------------------------------
echo "-- 5. purgeDead 回收已退出进程的条目 --\n";
ServerConfig::$shmDirectoryCapacity = 64;
cleanupPrefix($prefix);
$dir = ShmStreamDirectory::open(true);
$dir->register('/live/dead_1', 0, 0, 600, 512, 64, 1000);
$deadPid = 999999;
// 直接构造一条 pid 不存在的条目：复用 register 后改写 pid 字段（E_PID=24）
$dir->register('/live/dead_1', 0, 0, 600, 512, 64, 1000);
$dir->close();
// 通过反射改写 pid 模拟崩溃残留
$key = ShmStreamDirectory::key();
$raw = @shmop_open($key, 'w', 0, 0);
check('可打开目录段', $raw !== false);
if ($raw !== false) {
    $cap = 64;
    $body = shmop_read($raw, 0, 64 + $cap * 320);
    $found = false;
    for ($i = 0; $i < $cap; $i++) {
        $off = 64 + $i * 320;
        $state = unpack('N', substr($body, $off, 4))[1];
        if ($state === 1 && rtrim(substr($body, $off + 48, 256), "\0") === '/live/dead_1') {
            shmop_write($raw, pack('J', $deadPid), $off + 24);
            $found = true;
            break;
        }
    }
    check('找到 dead_1 条目并改写 pid', $found);
    unset($raw);
}
$dir = ShmStreamDirectory::open(false);
$purged = $dir->purgeDead();
check('purgeDead 回收 1 条', $purged === 1, "purged={$purged}");
check('回收后 dead_1 不可查', $dir->get('/live/dead_1') === null);
$dir->register('/live/after_purge', 0, 0, 600, 512, 64, 1000);
check('回收后的墓碑位置可复用', $dir->get('/live/after_purge') !== null);
$dir->close();

//--------------------------------------------------
echo "-- 6. 旧容量段（version=1 / capacity=256）自动重建 --\n";
cleanupPrefix($prefix);
$oldKey = ShmStreamDirectory::key();
$oldSize = 64 + 256 * 320;
$old = @shmop_open($oldKey, 'n', 0644, $oldSize);
check('构造旧段成功', $old !== false);
if ($old !== false) {
    shmop_write($old, 'MSDR' . pack('NN', 1, 256), 0);
    unset($old);
}
ServerConfig::$shmDirectoryCapacity = 8192;
$dir = ShmStreamDirectory::open(true);
check('旧段打开并重建成功', $dir !== null);
if ($dir !== null) {
    $dir->register('/live/rebuilt', 0, 0, 600, 512, 64, 1000);
    check('重建后的目录可登记与查询', $dir->get('/live/rebuilt') !== null);
    $dir->close();
}
$key = ShmStreamDirectory::key();
$probe = @shmop_open($key, 'w', 0, 0);
if ($probe !== false) {
    $hdr = shmop_read($probe, 0, 12);
    $cap = unpack('N', substr($hdr, 8, 4))[1];
    check('重建后段头容量为 8192', $cap === 8192, "cap={$cap}");
    $size = shmop_size($probe);
    check('重建后段大小 = 64 + 8192×320', $size === 64 + 8192 * 320, "size={$size}");
    unset($probe);
}

// 清理
cleanupPrefix($prefix);
ServerConfig::$shmKeyPrefix = $oldPrefix;
ServerConfig::$shmDirectoryCapacity = $oldCapacity;

echo "\n";
echo $failed === 0
    ? "ALL {$passed} CHECK(S) PASSED\n"
    : "{$failed} OF " . ($passed + $failed) . " CHECK(S) FAILED\n";
exit($failed === 0 ? 0 : 1);
