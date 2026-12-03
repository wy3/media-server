# 07. 刷帧调度与慢连接治理（设计）

> 状态：**设计已确认，尚未实现**（2026-12-03）
> 关联文档：[02-shared-memory.md](./02-shared-memory.md)（数据面）、[06-registry-protocol.md](./06-registry-protocol.md)（刷帧小节）、[08-ring-overflow-policy.md](./08-ring-overflow-policy.md)（写入侧环满策略）

本文定义 play 进程刷帧循环的三项治理：**单轮时间预算**、**多路公平轮转**、
**慢播放连接的状态机治理**。写入侧的环满丢弃策略见 08。

## 1. 要解决的问题

刷帧循环（`SharedMemoryFrameBusConsumer::pollFrames`）当前是「有多少读多少」：

```php
foreach ($this->paths as $key => $path) {
    $this->dispatch($key, $path);   // 内部 while 一直读到 writeSeq
}
```

由此产生三个问题：

| # | 问题 | 后果 |
|---|---|---|
| A | 单轮无工作量上限 | 积压时一轮读几百上千帧，期间 IO / accept / 其他定时器全停 |
| B | 流顺序固定 | 第一路持续有帧时预算被它吃光，后面的流饿死 |
| C | 慢连接无治理 | 发送缓冲满后 `send()` 静默丢数据，且慢连接拖慢同进程所有播放端 |

其中 **C 最致命**：`TcpConnection::send()` 在缓冲区 ≥ `maxSendBufferSize`（默认 1MB）时
直接 `return false` 丢弃数据，不报错。播放端表现为「画面卡住但连接还在」。

## 2. 单轮时间预算

### 参数

| 项 | 值 | 说明 |
|---|---|---|
| 默认预算 | **4ms** | 约为一帧时间（30fps = 33ms）的 12% |
| 配置方式 | 环境变量 `MP_POLL_BUDGET_MS` | 默认 4，低端 ARM 建议 2 |
| 粒度 | 微秒 | 内部换算 `× 1000` |

### 语义

**保证「开始处理下一路流之前」累计耗时 ≤ 预算**，不是整轮硬上限。

```php
$deadline = microtime(true) + self::tickBudgetUs() / 1e6;

for ($i = 0; $i < $total; $i++) {
    if (microtime(true) >= $deadline) break;    // 检查点 1：流级
    // ...
    $sent = $this->dispatch($key, $path, $maxFrames, $deadline);
}
```

`dispatch` 内部**必须再加检查点**，否则单帧扇出到大量连接时会瞬间打穿预算：

```php
while ($this->lastReadSeq[$key] < $writeSeq && $sent < $maxFrames) {
    if (microtime(true) >= $deadline) break;    // 检查点 2：帧级
    // ...
}
```

### 不可控的部分（需明确认知）

| 层 | 是否受预算约束 |
|---|---|
| 流循环 | ✅ 受控 |
| 帧循环 | ✅ 受控（加了检查点 2 后） |
| 单次 `frameSend()` | ❌ 不受控（依赖 TCP 写行为） |
| 整轮事件循环 | ❌ 不受控（还有其他回调） |

**`microtime(true)` 的成本**约 0.1~0.2µs/次。按每帧检查一次、1000 帧计算，
开销约 0.1~0.2ms，占预算的 2.5~5%，可接受。**不要在更细的粒度（每连接）检查。**

## 3. 多路公平轮转

### 规则

1. **每路每轮最多发 1 帧**（`FRAMES_PER_STREAM_PER_TICK = 1`）
2. **起点轮转**：`pollCursor` 记录下一轮从哪一路开始

```php
$start  = $this->pollCursor % $total;
$cursor = $start;

for ($i = 0; $i < $total; $i++) {
    if (microtime(true) >= $deadline) break;
    $key    = $keys[($start + $i) % $total];
    $cursor = ($start + $i + 1) % $total;
    // ...
}

$this->pollCursor = $cursor;   // 下轮从断点继续
```

### 效果

```
轮次 1: 流A(1帧) 流B(1帧) 流C(1帧) … 流N(1帧)
轮次 2: 流A(1帧) 流B(1帧) 流C(1帧) … 流N(1帧)
```

所有流严格交替，**不会出现一路连发多帧、其他路饿死**。
预算只够处理前 3 路时，下一轮从第 4 路开始，后面的流不会被永久跳过。

### 为什么「每路 1 帧」不会拖慢追帧

预算耗尽时本轮已返回 `>0`，下一轮是 **0 间隔**（见
[02-shared-memory.md §3.3](./02-shared-memory.md#33-播放端驱动的自适应轮询现行实现)），
轮次间隔为微秒级。积压时「多路公平」比「单路快速追完」更重要。

## 4. 慢连接状态机

### 状态定义

```php
final class PlaySendState
{
    public const RUNNING       = 0;   // 正常发送全帧
    public const PAUSED        = 1;   // 缓冲满，完全停发
    public const WAIT_KEYFRAME = 2;   // 缓冲已排空，等推流端的下一个 I 帧
}
```

### 流转

```
RUNNING ──onBufferFull──▶ PAUSED ──onBufferDrain──▶ WAIT_KEYFRAME
                                                          │
                                        收到关键帧 ─────────┘──▶ RUNNING
```

| 状态 | 扇出行为 |
|---|---|
| `RUNNING` | 正常发送所有帧 |
| `PAUSED` | **完全跳过**，一帧都不发 |
| `WAIT_KEYFRAME` | 只接受关键帧；非关键帧直接丢弃 |

### 核心决策：不补发，等下一个关键帧

**恢复时不回填任何历史帧。** 慢连接直接从 `WAIT_KEYFRAME` 等到推流端的下一个 I 帧，
从那里重新开始发送。

| 考虑 | 结论 |
|---|---|
| GOP 环被 I 帧重置写指针 | 旧 GOP 数据大概率已被覆盖，连续路径不可靠 |
| `frameSlots` 默认仅 200 | `seq % 200` 会回绕覆盖，长 GOP 下索引也不可靠 |
| 补发会累积延迟 | 直播场景最忌讳，落后越多越追不上 |
| 补发与广播区重叠 | 补发期间新帧仍在写入，会与广播流重复发送同一 seq |
| 实现复杂度 | 任何「补发」方案都需要字节上限、缓冲余量、重叠边界判断 |

**一条规则：`onBufferDrain` 后直接进 `WAIT_KEYFRAME`，等实时流的 I 帧。**

### 恢复算法

```php
// onBufferDrain 回调（在 PlaySendStateTrait 里）
$conn->onBufferDrain = function (): void {
    if ($this->sendState === PlaySendState::PAUSED) {
        $this->sendState = PlaySendState::WAIT_KEYFRAME;
    }
};
```

`WAIT_KEYFRAME` 状态下，扇出时只接受关键帧：

```php
// sendToPlayersByPath
case PlaySendState::WAIT_KEYFRAME:
    if (!$isKey) continue 2;                  // 非关键帧丢弃
    $playStream->sendSequenceHeaders();       // 重发解码配置
    $playStream->setSendState(PlaySendState::RUNNING);
    break;
```

**无需访问 segment，无需字节预算，无需缓冲余量判断。**

### 为什么不需要补发

| 项 | 说明 |
|---|---|
| 播放端本来就卡了 | 已经落后，再跳一段用户感知不明显 |
| 关键帧足够重建解码基准 | 播放器拿到 I 帧 + 序列头即可恢复画面 |
| 最大等待 = 一个 GOP 时长 | 常见配置 1~2 秒，可接受 |
| 与广播流天然同步 | I 帧是广播流的一部分，发完即接上，**无重复帧** |

### 与「补发方案」的对比

| 项 | 补发方案 | 不补发（本方案） |
|---|---|---|
| 恢复后是否重复帧 | 可能与广播区重叠 | **绝不重复** |
| 与正常连接同步 | 需要边界判断才能同步 | **天然同步** |
| 需要字节上限 | 是（防止 `onBufferFull`） | **否** |
| 需要缓冲余量判断 | 是 | **否** |
| 需要连接级 seq | 是 | **否** |
| 恢复延迟 | 立即 | **最多一个 GOP** |
| 代码量 | 约 60 行 | **约 5 行** |

**恢复延迟是唯一代价，但换来的是「零重复、零额外状态、天然同步」。**

### 边界情况

| 情况 | 行为 |
|---|---|
| 环里没有关键帧，推流端也没发 | 一直 `WAIT_KEYFRAME` |
| 等待超过 15 秒 | 触发暂停超时，关闭连接（见 §5） |
| 推流端正常推流 | 下一个 I 帧到来时自动恢复 |
| 推流端 GOP 很长（如 4 秒） | 最多等 4 秒，期间该连接无画面 |

最后一种情况如果不可接受，可以考虑给推流端配置更短的 GOP（如 1~2 秒），
这属于推流侧配置，与播放调度无关。

## 5. 暂停超时剔除

### 语义

**连接在 `PAUSED` 或 `WAIT_KEYFRAME` 状态持续超过阈值** → 判定僵尸连接 → 优雅关闭。

两种状态都要计时：

| 状态 | 计时起点 | 含义 |
|---|---|---|
| `PAUSED` | `onBufferFull` 时刻 | 缓冲满，15 秒没排空 |
| `WAIT_KEYFRAME` | 进入该状态的时刻 | 15 秒内没等到关键帧 |

**`WAIT_KEYFRAME` 也必须计时**：如果推流端长时间不发 I 帧（编码器异常、
GOP 配置极长、推流端卡死），连接会永远挂着收不到任何数据。

### 参数

| 项 | 值 | 依据 |
|---|---|---|
| 阈值 | **15 秒** | 覆盖移动网络切换（3~8s）+ TCP 重传 |
| 下限 | 不建议 < 8 秒 | 否则误杀正常弱网用户 |
| 关闭方式 | `playClose()` | 走 `TcpConnection::close()` 优雅关闭，不用 `destroy()` |

### 判定依据

1MB 缓冲 15 秒发不出去 ⇒ 持续速率 < 68 KB/s，而正常视频 500KB/s+。
此时对端要么断网、要么进程挂了、要么根本没在读。

`WAIT_KEYFRAME` 15 秒 = 至少一个完整 GOP（即使 4 秒的 GOP 也够 3 轮），
等不到说明推流端有问题。

### 检查位置

**在刷帧循环里顺带检查**，不需要额外定时器：

```php
if ($ps->isStalled(self::PAUSE_TIMEOUT)) {
    logger()->warning('[play] closing stalled player {path} state={s} elapsed={t}s', [...]);
    $ps->playClose();
}
```

`isStalled()` 同时覆盖两种状态：

```php
public function isStalled(float $timeout): bool
{
    if ($this->sendState === PlaySendState::RUNNING) {
        return false;
    }
    return microtime(true) - $this->stateSince > $timeout;
}
```

`stateSince` 在进入 `PAUSED` 或 `WAIT_KEYFRAME` 时更新。

### 埋点要求

关闭时必须记录：`path`、`pid`、**所处状态**、停留时长、峰值缓冲大小。
否则线上「用户莫名掉线」无法定位，尤其是无法区分「网络慢」和「推流端不送关键帧」。

## 6. 实现位置

### 6.1 注册 `onBufferFull` / `onBufferDrain`

**位置：`FlvPlayStream` / `RtmpStream` 构造函数**（通过共用 trait）。

选择理由（性能对比）：

| 方案 | 注册次数 | 状态存储 | 扇出时开销 |
|---|---|---|---|
| `MediaServer::addPlayer()` | 1 次/连接 | 需映射表 | `spl_object_id` 查表 ~50ns/次 |
| **构造函数（推荐）** | 1 次/连接 | **`$this` 上** | **无** |
| 扇出时懒注册 | 需判空 | 需映射表 | 同方案 1 |

1000 连接 × 30fps = 30000 次/秒 × 50ns ≈ **1.5ms/秒**，方案 B 省掉这笔开销，
且状态归属更内聚。

```php
trait PlaySendStateTrait
{
    protected int $sendState = PlaySendState::RUNNING;
    protected float $stateSince = 0.0;      // 进入 PAUSED / WAIT_KEYFRAME 的时刻

    /** 在构造函数末尾调用 */
    protected function initSendState(): void
    {
        $conn = $this->input->connection;

        $conn->onBufferFull = function (): void {
            if ($this->sendState === PlaySendState::RUNNING) {
                $this->sendState = PlaySendState::PAUSED;
                $this->stateSince = microtime(true);
            }
        };

        $conn->onBufferDrain = function (): void {
            if ($this->sendState === PlaySendState::PAUSED) {
                // 直接等下一个关键帧，不做任何补发
                $this->sendState = PlaySendState::WAIT_KEYFRAME;
                $this->stateSince = microtime(true);   // 重新计时
            }
        };
    }
}
```

**`onBufferDrain` 完全不需要访问 segment**：它只改状态。
恢复动作发生在扇出路径上（`sendToPlayersByPath` 遇到关键帧时），
这是本方案相对补发方案的关键简化。

### 6.2 改动清单

| 文件 | 改动 |
|---|---|
| `src/Utils/SharedMemoryFrameBusConsumer.php` | 时间预算、轮转、每路 1 帧、暂停超时检查 |
| `src/Utils/PlaySendState.php` | **新增**：状态常量 |
| `src/PushServer/PlaySendStateTrait.php` | **新增**：状态 + 回调注册 |
| `src/PushServer/PlayStreamInterface.php` | 加 `sendState()` / `setSendState()` / `sendSequenceHeaders()` / `isStalled()` |
| `src/Flv/FlvPlayStream.php` | 用 trait；抽 `sendSequenceHeaders()` |
| `src/Rtmp/RtmpStream.php`（`RtmpPlayerTrait`） | 同上 |
| `src/MediaServer.php`（`sendToPlayersByPath`） | 按状态分流：RUNNING 全发 / PAUSED 跳过 / WAIT_KEYFRAME 只发关键帧 |
| `src/ServerConfig.php` | 加 `$pollBudgetMs = 4` + 环境变量映射 |

**不需要**任何连接级帧位置记录（`lastQueuedSeq` / `pendingSeq` / `needsResume`），
也不需要 `tryResume()` —— 恢复完全由扇出路径上的关键帧触发。

### 6.3 扇出分流

```php
static public function sendToPlayersByPath(MediaFrame $frame, string $path): void
{
    $playPackCache = null;
    $isKey = $frame instanceof VideoFrame
        && $frame->frameType === VideoFrame::VIDEO_FRAME_TYPE_KEY_FRAME;

    foreach (self::getPlayStreams($path) as $playStream) {
        if ($playStream->isPlayerIdling()) continue;

        switch ($playStream->sendState()) {
            case PlaySendState::PAUSED:
                continue 2;                      // 停发

            case PlaySendState::WAIT_KEYFRAME:
                if (!$isKey) continue 2;          // 等关键帧
                $playStream->sendSequenceHeaders();   // 重发解码配置
                $playStream->setSendState(PlaySendState::RUNNING);
                break;

            case PlaySendState::RUNNING:
            default:
                break;
        }

        $playPackCache = $playStream->frameSend($frame, $playPackCache);
    }
}
```

**`WAIT_KEYFRAME` 分支就是恢复点**：实时流广播到关键帧时，该连接重发序列头、
置回 `RUNNING`，并从这一帧开始正常接收后续帧。由于它接收的是广播流本身，
**与其他连接完全同步，不存在重复帧**。

### ⚠️ 缓存复用链注意事项

`$playPackCache` 是「首个播放端组包、其余复用」的优化。
引入分流后必须保证：

- **只有 `RUNNING` 路径参与缓存复用**
- `WAIT_KEYFRAME` 路径的 `sendSequenceHeaders()` **不写回** `$playPackCache`
  （序列头与当前帧内容不同）
- `PAUSED` 路径完全不碰缓存

`WAIT_KEYFRAME` → `RUNNING` 的那一帧是关键帧，此时可以把
`$playPackCache` 从 `null` 开始重新建立（该连接此前不参与缓存链）。

否则后续连接会拿到错误数据（序列头被当成视频帧复用）。

## 7. 与「帧序列一致性」的关系

慢连接恢复后收到的帧序列与正常连接**不同**（它跳过了暂停期间的帧）。
这是设计内行为，不是缺陷：

| 项 | 是否要求一致 |
|---|---|
| 帧内容 | ❌ 不需要（各连接独立解码） |
| 关键帧对齐 | ✅ 必须（决定能否解码） |
| 时间戳单调递增 | ✅ 必须（决定播放是否流畅） |

只要满足后两项，FLV/RTMP 播放端就能正常播。协议不要求所有观看者收到相同帧集。

**若强行要求一致**，唯一办法是「慢连接卡住时让所有连接一起等」——
会让一个弱网用户拖垮同流所有观众，不可接受。

### 恢复后与广播流天然同步

本方案（不补发）的一个重要性质：**恢复后的连接从广播流的关键帧接入，
之后收到的每一帧都与同流其他连接完全相同**。

```
广播流：      ... i1, p1-1, p1-2, p1-3 ...
正常连接 A：       ✅   ✅     ✅     ✅
正常连接 B：       ✅   ✅     ✅     ✅
慢连接 C：         ✅   ✅     ✅     ✅   ← 从 i1 接入后完全一致
```

差异**只存在于恢复之前**（C 少了 `i0` 到 `i1` 之间的帧），恢复之后没有差异。
这是本方案相对补发方案的核心优势：**不需要任何边界判断就天然同步**。

## 8. 待确认 / 后续

| 项 | 状态 |
|---|---|
| record 进程收不到帧（`onAnyFrame` 被 `pollFrames` 跳过） | ⚠️ **已知缺陷，暂不修**，需重新设计录像逻辑 |
| 单帧扇出超过预算（大量连接） | 未处理，属独立问题 |
| `MP_POLL_BUDGET_MS` 默认值 4 是否适配低端设备 | 待压测确认 |
| 恢复等待时长 = 一个 GOP，长 GOP（如 4s）时体验较差 | 可通过推流端配置短 GOP 缓解 |
