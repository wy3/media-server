<?php

declare(strict_types=1);

/**
 * control 进程：流注册表 + 事件通知中心。
 */

namespace MediaServer\Process;

use MediaServer\Recorder\RecorderManager;
use MediaServer\Utils\StreamRegistryControl;

final class ControlProcess
{
    public static function run(int $registryPort, string $registryHost, string $dbFile): \Workerman\Worker
    {
        RecorderManager::$enabled = false;
        StreamRegistryControl::setDbFile($dbFile);

        $registry = new \Workerman\Worker("tcp://$registryHost:$registryPort");
        $registry->name = 'control';
        $registry->protocol = '\Workerman\Protocols\Text';  // 行分隔 JSON，多条请求粘包时按 \n 拆分
        StreamRegistryControl::bind($registry);
        // 绑核测试：control 固定绑第一个物理核心（offset=0）
        $registry->onWorkerStart = function ($w) {
            bind_worker_cpu($w->id ?? 0, 0);
            StreamRegistryControl::initRelayManager();
        };
        return $registry;
    }
}
