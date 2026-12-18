<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use Evenement\EventEmitter;
use MediaServer\RemoteSource\Hls\HlsSource;
use MediaServer\RemoteSource\HttpFlv\HttpFlvSource;
use MediaServer\RemoteSource\Rtsp\RtspSource;
use MediaServer\RemoteSource\WsFlv\WsFlvSource;
use Workerman\Timer;

/**
 * relay 侧拉流配置实例管理：接收 control 指派，启停 HTTP-FLV / HLS 拉流并上报状态。
 */
final class RemoteSourceRegistry extends EventEmitter
{
    private const MAX_RETRY = 8;

    /** @var array<string, array{instance:HttpFlvSource|HlsSource|WsFlvSource,epoch:int,timer:int,retry:int}> */
    private array $tasks = [];

    public function __construct(private readonly int $pid)
    {
    }

    /**
     * @param array<string, mixed> $task
     */
    public function assign(array $task): void
    {
        $id = (string)($task['id'] ?? '');
        $epoch = (int)($task['epoch'] ?? 0);
        $type = (string)($task['type'] ?? '');
        if ($id === '' || $epoch <= 0) {
            $this->ack($id, $epoch, false, 'bad request');
            return;
        }
        if (isset($this->tasks[$id]) && $this->tasks[$id]['epoch'] >= $epoch) {
            $this->ack($id, $epoch, true, '');
            return;
        }
        if (isset($this->tasks[$id])) {
            $old = $this->tasks[$id];
            $this->revoke($id, $old['epoch'], 'REASSIGN');
            if ($old['timer'] > 0) {
                Timer::del($old['timer']);
            }
        }
        $instance = $this->createInstance($type, $task);
        if ($instance === null) {
            $this->ack($id, $epoch, false, 'unsupported type');
            return;
        }
        $this->tasks[$id] = ['instance' => $instance, 'epoch' => $epoch, 'timer' => 0, 'retry' => 0];
        $this->bindInstance($id, $epoch, $instance, $task);
        $this->ack($id, $epoch, true, '');
        $instance->start();
    }

    public function revoke(string $id, int $epoch, string $reason): void
    {
        $task = $this->tasks[$id] ?? null;
        if ($task === null) {
            $this->revokeAck($id, $epoch);
            return;
        }
        if ($task['epoch'] > $epoch) {
            return;
        }
        if ($task['timer'] > 0) {
            Timer::del($task['timer']);
        }
        $task['instance']->stop();
        unset($this->tasks[$id]);
        $this->revokeAck($id, $epoch);
    }

    public function updateStats(): void
    {
        foreach ($this->tasks as $id => $task) {
            $instance = $task['instance'];
            $publisher = $instance->publisher();
            $publisher->updateDataStats();
            if (method_exists($instance, 'tick')) {
                $instance->tick();
            }
            $info = $publisher->statusInfo();
            $status = $publisher->hasStarted() ? 'RUNNING' : 'CONNECTING';
            $this->emit('status', [[
                'id' => $id,
                'epoch' => $task['epoch'],
                'status' => $status,
                'reason' => $status === 'RUNNING' ? '' : 'waiting for media',
                'retryCount' => $task['retry'],
            ] + $info]);
        }
    }

    /**
     * 后台踢流：按本地流路径停止对应拉流配置实例。
     */
    public function kickByPath(string $path): void
    {
        foreach ($this->tasks as $id => $task) {
            $publisher = $task['instance']->publisher();
            if ($publisher->getPublishPath() !== $path) {
                continue;
            }
            $this->revoke($id, $task['epoch'], 'KICK');
            return;
        }
    }

    public function activeCount(): int
    {
        return count($this->tasks);
    }

    /**
     * @param array<string, mixed> $task
     */
    private function createInstance(string $type, array $task): HttpFlvSource|HlsSource|WsFlvSource|RtspSource|null
    {
        if ($type === 'http-flv') {
            return new HttpFlvSource($task);
        }
        if ($type === 'ws-flv') {
            return new WsFlvSource($task);
        }
        if ($type === 'hls') {
            return new HlsSource($task);
        }
        if ($type === 'rtsp') {
            return new RtspSource($task);
        }
        return null;
    }

    /**
     * @param HttpFlvSource|HlsSource|WsFlvSource|RtspSource $instance
     * @param array<string, mixed> $task
     */
    private function bindInstance(string $id, int $epoch, $instance, array $task): void
    {
        $instance->on('status', function (string $status, string $reason, array $info) use ($id, $epoch): void {
            if (($this->tasks[$id]['epoch'] ?? 0) !== $epoch) {
                return;
            }
            $this->emit('status', [[
                'id' => $id,
                'epoch' => $epoch,
                'status' => $status,
                'reason' => $reason,
            ] + $info]);
        });
        $instance->on('error', function (string $reason) use ($id, $epoch, $task): void {
            $current = $this->tasks[$id] ?? null;
            if ($current === null || $current['epoch'] !== $epoch) {
                return;
            }
            $current['retry']++;
            $this->tasks[$id]['retry'] = $current['retry'];
            $this->emit('status', [[
                'id' => $id,
                'epoch' => $epoch,
                'status' => $current['retry'] >= self::MAX_RETRY ? 'ERROR' : 'RETRYING',
                'reason' => $reason,
                'retryCount' => $current['retry'],
            ]]);
            $current['instance']->stop();
            if ($current['retry'] < self::MAX_RETRY) {
                $delay = min(30, 1 << min(4, $current['retry']));
                $this->tasks[$id]['timer'] = Timer::add((float)$delay, function () use ($id, $epoch, $task): void {
                    if (!isset($this->tasks[$id]) || $this->tasks[$id]['epoch'] !== $epoch) {
                        return;
                    }
                    $this->tasks[$id]['timer'] = 0;
                    $instance = $this->createInstance((string)$task['type'], $task);
                    if ($instance === null) {
                        return;
                    }
                    $this->tasks[$id]['instance'] = $instance;
                    $this->bindInstance($id, $epoch, $instance, $task);
                    $instance->start();
                }, [], false);
            }
        });
        $instance->on('close', function () use ($id, $epoch): void {
            $this->emit('closed', [$id, $epoch]);
        });
    }

    private function ack(string $id, int $epoch, bool $ok, string $reason): void
    {
        $this->emit('ack', [$id, $epoch, $ok, $reason]);
    }

    private function revokeAck(string $id, int $epoch): void
    {
        $this->emit('revokeAck', [$id, $epoch]);
    }
}



