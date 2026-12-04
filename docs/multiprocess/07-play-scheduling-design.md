# 07. 刷帧调度与慢连接治理（实现说明）

> 状态：已实现
> 关联：[02-shared-memory.md](./02-shared-memory.md)、[08-ring-overflow-policy.md](./08-ring-overflow-policy.md)

## 0. 设计说明

当前刷帧循环存在三个问题：

| 问题 | 设计上的处理 |
|---|---|
| 单轮读取无上限，积压时会长时间占用事件循环 | 每轮使用 4ms 时间预算，预算到了就停止本轮刷帧 |
| 流顺序固定，前面的流可能持续占用本轮预算 | `pollCursor` 记录起点，每轮从上一轮断点继续 |
| 慢播放端缓冲满后 `send()` 会静默丢数据，并拖慢同进程其他连接 | 给播放端增加 `PAUSED` / `WAIT_KEYFRAME` 状态，慢连接暂停后从广播关键帧恢复 |

设计目标：

- 无播放端时完全不启动刷帧循环
- 有帧时低延迟，没帧时退避，不空转
- 多路流之间公平推进
- 慢连接不影响同进程其他连接
- 慢连接恢复后从广播流的关键帧接入，继续与同流其他连接同步

慢连接恢复采用「不补发历史帧」策略：

- 暂停期间的历史帧可能已被新 GOP 覆盖
- 补发会引入重复帧和延迟累积
- 关键帧足以让播放器重建解码基准
- 从广播流关键帧接入，恢复后自然与同流其他连接同步

## 1. 时间预算配置

新增配置：

```php
ServerConfig::$pollBudgetMs = 4.0;
```

环境变量：

```text
MP_POLL_BUDGET_MS
```

默认 4，单位毫秒。

4ms 的语义是「开始处理下一路流之前」的时间上限，不是整轮硬上限。

## 2. `pollFrames()` 改造

`SharedMemoryFrameBusConsumer::pollFrames()` 需要：

1. 计算本轮 deadline：

```php
$deadline = microtime(true) + ServerConfig::$pollBudgetMs / 1000;
```

2. 使用 `pollCursor` 轮转所有流：

```php
$keys = array_keys($this->paths);
$total = count($keys);
$start = $this->pollCursor % $total;
```

3. 每处理一路流前检查 deadline：

```php
if (microtime(true) >= $deadline) break;
```

4. 每路流只调用一次 `dispatch()`，`dispatch()` 每轮最多处理 1 帧。

5. 更新轮转游标：

```php
$this->pollCursor = ($start + $i) % $total;
```

## 3. `dispatch()` 改造

`dispatch()` 签名需要传入 `deadline` 和帧数上限：

```php
private function dispatch(int $key, string $path, float $deadline, int $maxFrames = 1): int
```

帧循环中：

```php
if (microtime(true) >= $deadline) break;
if ($sent >= $maxFrames) break;
```

返回值仍为本轮实际发送出去的帧数。

## 4. 播放端发送状态

新增文件：

```text
src/Utils/PlaySendState.php
```

内容：

```php
final class PlaySendState
{
    public const RUNNING = 0;
    public const PAUSED = 1;
    public const WAIT_KEYFRAME = 2;
}
```

状态语义：

| 状态 | 含义 |
|---|---|
| `RUNNING` | 正常广播帧 |
| `PAUSED` | 发送缓冲满，暂停向该连接发送 |
| `WAIT_KEYFRAME` | 缓冲已排空，等待广播流中的关键帧恢复 |

新增 trait：

```text
src/PushServer/PlaySendStateTrait.php
```

字段：

```php
protected int $sendState = PlaySendState::RUNNING;
protected float $stateSince = 0.0;
```

注册回调：

```php
$conn->onBufferFull = function (): void {
    if ($this->sendState === PlaySendState::RUNNING) {
        $this->sendState = PlaySendState::PAUSED;
        $this->stateSince = microtime(true);
    }
};

$conn->onBufferDrain = function (): void {
    if ($this->sendState === PlaySendState::PAUSED) {
        $this->sendState = PlaySendState::WAIT_KEYFRAME;
        $this->stateSince = microtime(true);
    }
};
```

提供：

```php
public function isStalled(float $timeout): bool
{
    if ($this->sendState === PlaySendState::RUNNING) {
        return false;
    }
    return microtime(true) - $this->stateSince > $timeout;
}
```

## 5. `PlayStreamInterface` 新增方法

```php
public function sendState(): int;
public function setSendState(int $state): void;
public function isStalled(float $timeout): bool;
public function sendSequenceHeaders(): void;
```

## 6. `FlvPlayStream` / `RtmpPlayerTrait`

使用 `PlaySendStateTrait`。

构造函数末尾初始化发送状态。

实现 `sendSequenceHeaders()`：

- meta
- AVC sequence
- HEVC sequence
- AAC sequence

FLV 文件头只在首次起播发送，恢复路径只发解码配置。

## 7. `MediaServer::sendToPlayersByPath()`

按状态分流：

```php
$isKey = $frame instanceof VideoFrame
    && $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME;

foreach (self::getPlayStreams($path) as $playStream) {
    if ($playStream->isPlayerIdling()) continue;

    switch ($playStream->sendState()) {
        case PlaySendState::PAUSED:
            continue 2;

        case PlaySendState::WAIT_KEYFRAME:
            if (!$isKey) continue 2;
            $playStream->sendSequenceHeaders();
            $playStream->setSendState(PlaySendState::RUNNING);
            break;

        case PlaySendState::RUNNING:
        default:
            break;
    }

    $playPackCache = $playStream->frameSend($frame, $playPackCache);
}
```

缓存复用规则：

- `RUNNING` 路径参与 `$playPackCache`
- `WAIT_KEYFRAME` 路径的 `sendSequenceHeaders()` 独立处理
- 恢复后的关键帧从 `$playPackCache = null` 开始重新建立缓存链

## 8. 超时剔除

在 `pollFrames()` 中检查播放端：

```php
if ($ps->isStalled(15.0)) {
    $ps->playClose();
}
```

日志字段：

- path
- pid
- 当前状态
- 停留时长
- 峰值缓冲大小（如可取）

## 9. 验收点

- `MP_POLL_BUDGET_MS` 可配置并生效
- 每路每轮最多 1 帧
- 起点随轮次轮转
- 缓冲满的连接进入 `PAUSED`
- 缓冲排空后进入 `WAIT_KEYFRAME`
- 关键帧到来时重发序列头并恢复 `RUNNING`
- 恢复后与同流其他连接从同一广播关键帧继续
- `PAUSED` / `WAIT_KEYFRAME` 超过 15 秒会关闭连接
- 正常连接仍复用 `$playPackCache`
