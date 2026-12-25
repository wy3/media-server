<?php

declare(strict_types=1);

/**
 * record 进程：录像池。
 *
 * 任务由 control 指派：收到 notify.record.assign 后按本地负载准入，
 * 准入通过才消费指定 path 的 shm 帧并喂给 Mp4Recorder；
 * revoke 时 finalize 当前分片/分段并释放该 path 的消费。
 */

namespace MediaServer\Process;

use MediaServer\MediaReader\AudioFrame;
use MediaServer\MediaReader\MediaFrame;
use MediaServer\MediaReader\MetaDataFrame;
use MediaServer\MediaReader\VideoFrame;
use MediaServer\MediaServer;
use MediaServer\Recorder\Mp4Recorder;
use MediaServer\Recorder\RecorderManager;
use MediaServer\Utils\RecordPublisherStub;
use MediaServer\Utils\SharedMemoryFrameBusConsumer;
use MediaServer\Utils\StreamRegistryClient;
use Workerman\Timer;
use Workerman\Worker;

final class RecordProcess
{
    /** 本地最大录像任务数 */
    private const MAX_TASKS = 20;

    /** 本地积压帧上限（超过则拒绝新任务） */
    private const MAX_BACKLOG = 1000;

    public static function run(string $recordPath, string $registryAddr, int $workerId = 0): Worker
    {
        RecorderManager::$enabled = true;
        RecorderManager::$recordPath = $recordPath;
        RecorderManager::$fragmentDurationMs = 2000;
        RecorderManager::$segmentDurationMs = 60000;

        $worker = new Worker('tcp://127.0.0.1:0');   // 无监听端口
        $worker->name = 'record';
        $worker->onWorkerStart = function ($w) use ($registryAddr, $workerId) {
            bind_worker_cpu($w->id ?? 0, 3);

            $client = new StreamRegistryClient($registryAddr, 'record');
            $consumer = new SharedMemoryFrameBusConsumer($client, 0.05, false);
            $consumer->setIgnoreDiscovery(true);
            $consumer->setRegistryRole('record');
            MediaServer::$frameBusConsumer = $consumer;

            /** @var array<string, array{path:string,epoch:int,recorder:Mp4Recorder,stub:RecordPublisherStub,lastSeq:int}> $tasks */
            $tasks = [];

            $client->onNotify(function (array $ev) use ($client, $consumer, &$tasks): void {
                switch ((string)($ev['op'] ?? '')) {
                    case 'notify.record.assign':
                        self::assignTask($ev, $client, $consumer, $tasks);
                        break;
                    case 'notify.record.revoke':
                        self::revokeTask($ev, $client, $consumer, $tasks);
                        break;
                }
            }, 'record');

            $consumer->onAnyFrame(function (
                string $path, string $payload, int $seq, bool $isKey, int $frameType, int $timestamp, int $special
            ) use (&$tasks): void {
                foreach ($tasks as $taskId => $task) {
                    if ($task['path'] !== $path) continue;
                    $frame = match ($frameType) {
                        MediaFrame::VIDEO_FRAME => new VideoFrame($payload, $timestamp),
                        MediaFrame::AUDIO_FRAME => new AudioFrame($payload, $timestamp),
                        MediaFrame::META_FRAME => new MetaDataFrame($payload),
                        default => null,
                    };
                    if ($frame === null) continue;
                    if ($frameType === MediaFrame::VIDEO_FRAME) $task['stub']->markVideo();
                    if ($frameType === MediaFrame::AUDIO_FRAME) $task['stub']->markAudio();
                    $task['recorder']->onFrame($frame);
                    $task['lastSeq'] = max($task['lastSeq'], $seq);
                    $tasks[$taskId] = $task;
                    break;
                }
            });

            $consumer->start();

            $workerIdValue = $workerId > 0 ? (string)$workerId : (getmypid() . '-' . bin2hex(random_bytes(2)));
            $registered = false;
            $doRegister = function (...$args) use ($client, $workerIdValue, &$registered, &$doRegister): void {
                $client->request('record.register', ['workerId' => $workerIdValue, 'pid' => getmypid()], function (?array $reply) use (&$registered, $doRegister): void {
                    if ($reply !== null && ($reply['ok'] ?? false) === true) {
                        $registered = true;
                        return;
                    }
                    logger()->warning('[record] register failed, retry in 2s');
                    Timer::add(2.0, $doRegister, [], false);
                });
            };
            $doRegister();

            Timer::add(2.0, function (...$args) use ($client, &$tasks, $workerIdValue, &$registered, $doRegister): void {
                if (!$registered) {
                    return;
                }
                $client->send('record.load', [
                    'workerId' => $workerIdValue,
                    'activeTasks' => count($tasks),
                    'backlogFrames' => 0,
                    'writeLatencyMs' => 0,
                    'loopLagMs' => 0,
                    'state' => 'HEALTHY',
                ]);
            });
        };
        return $worker;
    }

    /**
     * 处理任务指派。
     *
     * @param array<string, mixed> $ev
     * @param array<string, array{path:string,epoch:int,recorder:Mp4Recorder,stub:RecordPublisherStub,lastSeq:int}> $tasks
     */
    private static function assignTask(
        array $ev,
        StreamRegistryClient $client,
        SharedMemoryFrameBusConsumer $consumer,
        array &$tasks
    ): void {
        $taskId = (string)($ev['taskId'] ?? '');
        $path = (string)($ev['path'] ?? '');
        $epoch = (int)($ev['epoch'] ?? 0);
        $shm = is_array($ev['shm'] ?? null) ? $ev['shm'] : [];
        if ($taskId === '' || $path === '' || $epoch <= 0 || $shm === []) {
            $client->send('record.assign.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'ok' => false, 'reason' => 'BAD_REQUEST']);
            return;
        }

        if (isset($tasks[$taskId])) {
            if ($tasks[$taskId]['epoch'] === $epoch) {
                $client->send('record.assign.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'ok' => true, 'readySeq' => $tasks[$taskId]['lastSeq']]);
                return;
            }
            self::finalizeTask($tasks[$taskId]);
            unset($tasks[$taskId]);
            $consumer->offFrame($path);
        }

        if (count($tasks) >= self::MAX_TASKS) {
            $client->send('record.assign.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'ok' => false, 'reason' => 'OVERLOADED']);
            return;
        }

        // 流已不存在（启动恢复的残留任务 / 流先于任务结束）：流目录里没有该 path 的
        // 共享内存段，无法消费帧。这里显式拒绝，由 control 记录失败原因并收敛；
        // 不能让 onFrame() 抛异常杀死整个 record worker（会连带中断同进程其它录像任务）。
        $dir = \MediaServer\Utils\ShmStreamDirectory::open(false);
        if ($dir?->get($path) === null) {
            logger()->warning('[record] task rejected, stream segment missing path={path} task={taskId}', [
                'path' => $path, 'taskId' => $taskId,
            ]);
            $client->send('record.assign.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'ok' => false, 'reason' => 'STREAM_NOT_FOUND']);
            return;
        }

        MediaServer::setStreamShmLayout($path, $shm);
        $stub = new RecordPublisherStub($path);
        $recorder = new Mp4Recorder($stub);
        $consumer->onFrame($path, function (...$args) {});
        $startSeq = max(1, (int)($ev['startSeq'] ?? 1));
        $consumer->setStartSeq($path, $startSeq);
        $tasks[$taskId] = [
            'path' => $path,
            'epoch' => $epoch,
            'recorder' => $recorder,
            'stub' => $stub,
            'lastSeq' => $startSeq - 1,
        ];
        $client->send('record.assign.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'ok' => true, 'readySeq' => $startSeq]);
        logger()->info('[record] task accepted {taskId} epoch={epoch} startSeq={seq}', ['taskId' => $taskId, 'epoch' => $epoch, 'seq' => $startSeq]);
    }

    /**
     * 处理任务撤销。
     *
     * @param array<string, array{path:string,epoch:int,recorder:Mp4Recorder,stub:RecordPublisherStub,lastSeq:int}> $tasks
     */
    private static function revokeTask(
        array $ev,
        StreamRegistryClient $client,
        SharedMemoryFrameBusConsumer $consumer,
        array &$tasks
    ): void {
        $taskId = (string)($ev['taskId'] ?? '');
        $epoch = (int)($ev['epoch'] ?? 0);
        $task = $tasks[$taskId] ?? null;
        if ($task === null) {
            $client->send('record.revoke.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'finalized' => true]);
            return;
        }
        if ($task['epoch'] > $epoch) {
            return;
        }
        self::finalizeTask($task);
        unset($tasks[$taskId]);
        $consumer->offFrame($task['path']);
        MediaServer::clearStreamShmLayout($task['path']);
        $client->send('record.revoke.ack', ['taskId' => $taskId, 'epoch' => $epoch, 'finalized' => true]);
        logger()->info('[record] task revoked {taskId} epoch={epoch}', ['taskId' => $taskId, 'epoch' => $epoch]);
    }

    /**
     * finalize 单个任务。
     *
     * @param array{path:string,epoch:int,recorder:Mp4Recorder,stub:RecordPublisherStub,lastSeq:int} $task
     */
    private static function finalizeTask(array $task): void
    {
        try {
            $task['recorder']->onClose();
        } catch (\Throwable $e) {
            logger()->error('[record] finalize task fail {path} {msg}', ['path' => $task['path'], 'msg' => $e->getMessage()]);
        }
    }
}
