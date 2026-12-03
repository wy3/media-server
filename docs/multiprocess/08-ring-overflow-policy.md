# 08. 共享内存环满策略（设计）

> 状态：**设计已确认，尚未实现**（2026-12-03）
> 关联文档：[02-shared-memory.md](./02-shared-memory.md)（数据面布局）、[07-play-scheduling-design.md](./07-play-scheduling-design.md)（刷帧调度与慢连接治理）

本文定义 `SharedMemoryFrameBus` 在 **GOP 数据区写满**时的策略。

## 1. 结论

**保持现有单环 + 全局 seq，不引入分环、链表或多共享内存块。**

当本帧写不进当前 GOP 数据区时：

```php
if ($dataWrite + $len > $gopSize) {
    return 0;   // 整帧丢弃，不回绕，不写索引，不推进 writeSeq
}
```

即：

| 项 | 环满时行为 |
| --- | --- |
| 帧索引 | ❌ 不写 |
| payload | ❌ 不写 |
| `dataWrite` | ❌ 不推进 |
| `writeSeq` | ❌ 不推进 |
| `lastKeySeq` | ❌ 不更新 |
| 对消费者 | **完全不可见** |

## 2. 为什么要改

### 当前行为

```php
if ($dataWrite + $len > $gopSize) {
    $dataWrite = 0;   // 回绕到环首
}
```

I 帧固定写在偏移 0：

```php
$dataWrite = $isKey ? 0 : ...;
```

所以环满回绕时，**第一个被覆盖的就是当前 GOP 的 I 帧**。

实测（环 512KB，GOP 40 帧 × 20KB，I 帧在 seq=1）：

```
I 帧 (seq=1): ❌ 已丢失
lastKeySeq 指向的帧: ❌ 读不到
```

这会造成两个严重后果：

1. 新播放端拿不到关键帧，无法起播
2. `lastKeySeq` 指向一个读不到的帧，读端跳帧逻辑失效

### 业界对照：SRS

SRS 的 GOP cache 使用单个 `std::vector<SrsMediaPacket*>`：

- 音视频帧按到达顺序混存
- I 帧到来时主动 `clear()`，从新 GOP 开始
- 超过 `gop_cache_max_frames` 时清空并等待下一个关键帧
- **从不被动回绕覆盖**

核心是：**按 GOP 边界主动丢弃**，而不是让旧数据被静默覆盖。

## 3. 新策略

### 3.1 I 帧

I 帧仍然从偏移 0 开始写：

```php
$dataWrite = $isKey ? 0 : 当前 dataWrite;
```

语义：

- 新 I 帧 = 新 GOP 开始
- 旧 GOP 在逻辑上失效（即使部分物理数据还没被覆盖）
- `lastKeySeq` 更新为新 I 帧 seq

如果 I 帧本身大于 `gopSize`，保留当前 `RuntimeException`（配置错误，快速失败）。

### 3.2 非 I 帧（P 帧 / 音频帧）

当前帧写不进时直接丢弃：

```php
if ($dataWrite + $len > $gopSize) {
    return 0;
}
```

| 帧类型 | 是否允许丢 |
| --- | --- |
| 视频 I 帧 | 不允许（`len > gopSize` 直接抛错） |
| 视频 P 帧 | ✅ 允许丢弃 |
| 音频帧 | ✅ 允许丢弃（与 SRS 超限清空的语义一致） |
| meta 帧 | 走独立序列头槽，不受本逻辑影响 |

### 3.3 后续帧如何处理

规则是**逐帧判断**，不是「一旦溢出就锁死到下一个 I 帧」：

```
P 帧太大写不进 → 丢弃
后续较小的音频帧如果剩余空间够 → 仍可写入
再来的 P 帧如果不够 → 继续丢弃
```

好处：尽量保留体积小的音频帧。
代价：实现上仅依赖当前 `dataWrite + len`，无额外状态。

## 4. 对消费者的影响

### 4.1 所有播放端一致

环满丢帧发生在**写入侧**：

```php
writeSeq 不推进 → 消费者读不到该帧 → 广播流不包含该帧
```

因此这是**流级事实**，同一路流的所有播放端收到完全相同的帧序列。

与慢连接丢帧的区别：

| 来源 | 粒度 | 是否影响所有连接 |
| --- | --- | --- |
| 环满丢弃 | 流级 | ✅ 所有连接一致 |
| 慢连接 PAUSED 跳过 | 连接级 | ❌ 只影响该连接 |

这两者不冲突，分别见 [07-play-scheduling-design.md](./07-play-scheduling-design.md)。

### 4.2 A/V 同步

音频帧可以丢，不影响 A/V 同步：

- 音视频使用同一全局 seq 保持写入顺序
- 每帧独立携带 timestamp
- 播放器按 timestamp 对齐，不需要「N 个视频帧 + M 个音频帧」配对

### 4.3 慢连接恢复

与 [07](./07-play-scheduling-design.md) 的「不补发」方案一致：

- 新 I 帧写入后，旧 GOP 在逻辑上失效
- 慢连接恢复时只等下一个 I 帧，不补发历史帧
- 因此不会尝试发送已失效的 P 帧或音频帧

## 5. 告警设计

环满丢帧必须可观测，避免静默降级。

### 5.1 写入侧返回值

`SharedMemoryFrameBus::write()` 保持 `int` 返回类型：

| 返回值 | 含义 |
| --- | --- |
| `>0` | 成功写入，值为新 seq |
| `0` | 帧被丢弃（环容量不足） |

当前 `SharedMemoryFrameBusPublisher` 忽略返回值，需要改为检查。

### 5.2 告警去重

按 GOP 去重，避免每帧刷屏：

```php
/** path => 上次告警时的 GOP 帧数 */
private array $dropWarnedAt = [];

if ($ret === 0) {
    $this->droppedFrames[$path] = ($this->droppedFrames[$path] ?? 0) + 1;

    $gop = $this->gopCount[$path] ?? 0;
    if (($this->dropWarnedAt[$path] ?? -1) !== $gop) {
        $this->dropWarnedAt[$path] = $gop;
        logger()->warning(
            'SHM ring full, dropping frames in GOP {gop}: path={path} dropped={n} gopBytes={bytes} cap={cap}',
            [...]
        );
    }
}
```

### 5.3 现有帧数告警保留

现有告警：

```php
if ($count >= $slotLimit - 4) {
    logger()->warning("GOP exceeds shm slots ...");
}
```

它检测的是**索引槽不足**（`frameSlots`），与本次的**字节环容量不足**（`dataKb`）是两个独立问题，二者都保留。

## 6. 明确不做的事

| 不做 | 原因 |
| --- | --- |
| 不分环 | SRS 也是单容器混存；分环不能解决 GOP 太大，只增加内存 |
| 不做链表 / next 指针 | 增加写端开销；当前 seq 已能定位 |
| 不向 control 申请多块 | control 只管槽位索引；多块会破坏 1:1 映射 |
| 不改变 consumer | 丢弃在写入侧，对消费者透明 |
| 不改变 A/V 同步机制 | 继续靠每帧 timestamp |

## 7. 仍然存在的风险

| 风险 | 状态 |
| --- | --- |
| `frameSlots` 小于一个 GOP 的总帧数（含音频） | ⚠️ 索引仍会回绕，需单独处理 |
| I 帧自身大于 `gopSize` | 抛异常（配置错误） |
| 环满导致当前 GOP 后半段无视频 | 设计内降级，等下一个 I 帧 |
| 音频帧在环满时也会被丢 | 设计内允许 |

## 8. 实施清单

| 文件 | 改动 |
| --- | --- |
| `src/Utils/SharedMemoryFrameBus.php` | `write()` 环满时 `return 0`，不再回绕 |
| `src/Utils/SharedMemoryFrameBusPublisher.php` | 检查返回值，按 GOP 去重告警 |
| 测试 | 新增环满不覆盖 I 帧的验证脚本 |

## 9. 与 07 设计的关系

本设计与 [07-play-scheduling-design.md](./07-play-scheduling-design.md) 不冲突，且互相补强：

| 07 的设计 | 本设计的影响 |
| --- | --- |
| 慢连接不补发，等下一个 I 帧 | 本设计保证 I 帧不会被 P/音频回绕覆盖，恢复点有效 |
| 恢复后从广播流关键帧接入，天然同步 | 环满丢帧是流级事实，所有连接一致 |
| 单轮 4ms 时间预算 | 写入侧丢弃的帧不会进入 `writeSeq`，consumer 工作量反而下降 |
| 多路公平轮转 | 无影响，仍按流级 seq 推进 |

唯一的文档修正点：[02-shared-memory.md](./02-shared-memory.md) §2.3 原表述「唯一丢帧来源是环覆盖」需要改为
「写满时主动丢帧；索引回绕仍可能导致读失败」。
