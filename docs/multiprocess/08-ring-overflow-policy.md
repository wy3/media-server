# 08. 共享内存环满策略（实现说明）

> 状态：已实现
> 关联：[02-shared-memory.md](./02-shared-memory.md)、[07-play-scheduling-design.md](./07-play-scheduling-design.md)

## 0. 设计说明

当前 `SharedMemoryFrameBus::write()` 在 GOP 数据区写不下当前帧时会把 `dataWrite` 归零，继续写入。

由于 I 帧固定写在偏移 0，后续帧回绕到环首时会覆盖当前 GOP 的 I 帧。I 帧被覆盖后：

- 新播放端无法从 GOP 缓存起播
- `lastKeySeq` 可能指向一个已经读不到的帧
- 慢连接恢复时失去可靠的恢复点

新的策略是：当当前帧写不进 GOP 数据区时，整帧丢弃，保证已写入的 I 帧不被覆盖。

设计约束：

- 保持现有单环 + 全局 seq
- 音视频继续共用同一个 seq 与同一个数据区
- A/V 同步继续依赖每帧 timestamp
- 慢连接恢复按 07 文档执行：不补发历史帧，等下一个广播关键帧

## 1. `SharedMemoryFrameBus::write()`

将环满回绕逻辑：

```php
if ($dataWrite + $len > $gopSize) {
    $dataWrite = 0;
}
```

改为：

```php
if ($dataWrite + $len > $gopSize) {
    return 0;
}
```

要求：

- `write()` 返回类型仍为 `int`
- I 帧仍从偏移 0 开始写：

```php
$dataWrite = $isKey ? 0 : 当前 dataWrite;
```

- I 帧自身大于 `gopSize` 时保留现有异常
- 环满时：
  - 不写帧索引
  - 不写 payload
  - 不推进 `dataWrite`
  - 不推进 `writeSeq`
  - 不更新 `lastKeySeq`
  - 序列头专用槽不受影响（返回 0 仅表示未占用环形 seq）

返回值：

| 返回值 | 含义 |
|---|---|
| `>0` | 成功写入，值为新 seq |
| `0` | 帧被丢弃（环容量不足） |

## 2. `SharedMemoryFrameBusPublisher`

接收 `write()` 返回值：

```php
$ret = $this->segments[$path]->write(...);
```

新增字段：

```php
/** path => 当前 GOP 已丢帧数 */
private array $droppedFrames = [];

/** path => 上次告警的 GOP 帧数 */
private array $dropWarnedAt = [];
```

当 `$ret === 0` 时：

```php
$this->droppedFrames[$path] = ($this->droppedFrames[$path] ?? 0) + 1;

$gop = $this->gopCount[$path] ?? 0;
if (($this->dropWarnedAt[$path] ?? -1) !== $gop) {
    $this->dropWarnedAt[$path] = $gop;
    logger()->warning(
        'SHM ring full, dropping frames in GOP {gop}: path={path} dropped={n}',
        [
            'gop' => $gop,
            'path' => $path,
            'n' => $this->droppedFrames[$path],
        ]
    );
}
```

I 帧到来、GOP 重置时：

```php
unset($this->droppedFrames[$path]);
```

现有的 `gopCount >= slotLimit - 4` 告警保留。

## 3. 逐帧写入规则

- I 帧：从偏移 0 开始写，并清除 `gopBroken`
- P 帧 / 音频帧：空间不足则丢弃当前帧，并把当前 GOP 标记为 broken
- `gopBroken=1` 时，后续所有非关键帧直接丢弃，不写 SHM、不广播，避免播放端解码破碎 GOP
- 下一个 I 帧恢复写入并清除 `gopBroken`
- meta 帧走独立序列头槽，不受本逻辑影响

## 4. 对消费者的影响

- 环满丢帧发生在写入侧
- `writeSeq` 不推进，消费者读不到被丢弃帧
- 同一路流所有播放端收到相同帧序列
- 音视频继续按 timestamp 同步
- 慢连接恢复按 07 文档执行

## 5. 验收点

- 环容量足够时，写入/读取行为不变
- 环满时 `write()` 返回 0
- 环满时 `writeSeq` 不推进
- 环满不覆盖 I 帧
- 环满后当前 GOP 标记为 broken；后续非关键帧即使空间足够也不写入、不广播，直到下一个 I 帧恢复
- 每个 GOP 最多打一次环满告警
