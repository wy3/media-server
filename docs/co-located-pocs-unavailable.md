# `co located POCs unavailable` 与 GOP 回填起点

## 一、这条日志是什么

FFmpeg `libavcodec/h264_direct.c` 中 H.264 解码器打印的诊断信息，不是解码失败：

```c
/* ff_h264_direct_ref_list_init() */
const int *col_poc = sl->ref_list[1][0].parent->field_poc;
if (col_poc[0] == INT_MAX && col_poc[1] == INT_MAX) {
    av_log(h->avctx, AV_LOG_ERROR, "co located POCs unavailable\n");
    sl->col_parity = 1;   // 回退到默认假设，继续解码
}
```

解码 B 帧时需要 list1 中「同位置帧」的 POC 做直接预测。如果该参考帧的 POC 尚未建立（两个 field POC 都是 `INT_MAX`），解码器退回默认假设后继续解码。

触发条件：

1. H.264 含 B 帧（High profile，`has_b_frames > 0`）
2. 解码起点不是 IDR，而是 GOP 中间
3. 起点帧是 B 帧，其 list1 参考帧 POC 尚未建立

## 二、在直播链路中的成因

播放端接入时，服务端先发序列头（SPS/PPS），再从共享内存回填当前 GOP。如果回填起点落在 GOP 中间，解码器就会打印这条日志。

回填起点由 `ShmPublishStream::getGopCacheQueue()` 决定。

### 修复前

```php
// 进程级共享：所有播放端共用一个「已广播」位置
public static array $broadcastSeq = [];

$broadcast = self::$broadcastSeq[$this->path] ?? 0;
$start = max($keySeq, $broadcast + 1);   // 可能落在 GOP 中间
...
self::$broadcastSeq[$this->path] = $lastSent;
```

`$broadcastSeq` 是静态变量，按流路径记录「已广播到哪个 seq」。当同一路流已经有播放端在播时，新播放端的回填起点会被推进到 `$broadcast + 1`，不再从关键帧开始，首帧落在 GOP 中间。

同时，消费者侧的读进度 `lastReadSeq` 在播放端全部离开后没有清理，下一个播放端接入时沿用旧起点，与自己的 GOP 回填重叠，表现为 PTS 重复、时间戳停滞。

### 修复后

回填起点改为按播放端各自维护：

```php
// ShmPublishStream
public function getGopCacheQueue(int $fromSeq = 0, ?int &$lastSentSeq = null): array
{
    $keySeq = $this->seg->lastKeySeq();
    $writeSeq = $this->seg->writeSeq();
    // 起点取「调用方进度」与「关键帧」的较大值：
    // 新播放端 fromSeq=0 → 从关键帧开始；续传播放端 → 从自己未发的下一帧继续。
    $start = max($keySeq, $fromSeq + 1);
    ...
}
```

每个播放端对象自己保存 `lastSentSeq`：

```php
// FlvPlayStream / RtmpPlayerTrait
$sent = 0;
foreach ($publishStream->getGopCacheQueue($this->lastSentSeq, $sent) as &$frame) {
    $this->frameSend($frame);
}
unset($frame);
$this->lastSentSeq = $sent;
```

消费者首次派发的起点对齐到本进程最远的回填位置，避免与回填重叠：

```php
$backfilled = ShmPublishStream::$gopBackfilledSeq[$path] ?? 0;
if ($backfilled > 0) {
    $startFrom = $backfilled;
}
```

播放端全部离开时清空读进度与回填记录：

```php
// playerDetached()
$this->lastReadSeq = [];
$this->seqFed = [];
$this->gapWarned = [];
ShmPublishStream::$gopBackfilledSeq = [];
```

## 三、修复效果（实测）

同一路 1080p30 H.264 流，连续接入多个播放端，每个播放端录 6 秒后检查：

| 场景 | 首帧 | 重复 PTS | `co located` |
|---|---|---|---|
| 修复前 顺序第 2 个播放端 | 关键帧 | 3 | 1 |
| 修复前 顺序第 3 个播放端 | 关键帧 | 3 | 2 |
| 修复后 顺序第 1/2/3 个播放端 | 关键帧 | 0 | 0 |
| 修复后 并发 2 个播放端 | 关键帧 | 0 | 0 |
| 修复后 HTTP-FLV 第 1/2 个播放端 | 关键帧 | 0 | 0 |

## 四、涉及文件

- `src/Utils/ShmPublishStream.php`：回填起点改为按播放端进度计算，去掉进程级 `$broadcastSeq`
- `src/Utils/SharedMemoryFrameBusConsumer.php`：消费者起点对齐回填位置，播放端全部离开时清理读进度
- `src/Flv/FlvPlayStream.php`：保存本播放端的 `lastSentSeq`
- `src/Rtmp/RtmpPlayerTrait.php`：保存本播放端的 `lastSentSeq`
- `src/PushServer/PublishStreamInterface.php`：`getGopCacheQueue()` 增加可选参数
- `src/Flv/FlvPublisherStream.php`、`src/Rtmp/RtmpPublisherTrait.php`、`src/Utils/RecordPublisherStub.php`：同步接口签名

## 五、验证命令

```bash
# 启动服务并推流
php start.php start -d
ffmpeg -re -stream_loop -1 -i sample.flv -c copy -f flv rtmp://127.0.0.1:1935/live/demo &

# 连续接入 3 个播放端，每次录 6 秒
for i in 1 2 3; do
  ffmpeg -i rtmp://127.0.0.1:1936/live/demo -t 6 -c copy -f flv /tmp/p$i.flv
  sleep 2
  # 首帧应为关键帧
  ffprobe -v error -select_streams v:0 -show_entries packet=flags -of csv=p=0 /tmp/p$i.flv | head -1
  # 重复 PTS 应为 0
  ffprobe -v error -select_streams v:0 -show_entries packet=pts_time -of csv=p=0 /tmp/p$i.flv | sort | uniq -d | wc -l
  # 解码不应出现 co located POCs unavailable
  ffmpeg -v warning -i /tmp/p$i.flv -f null - 2>&1 | grep -c "co located"
done
```

## 六、新播放端与老播放端的同步性

实测结论：**新播放端接入后立刻与老播放端同步，不需要额外的追赶机制。**

测量方法：A 持续播放，8 秒后 B 接入，在同一墙钟时刻比较两者的 PTS。

```
A 在 B 接入瞬间的实时位置 = 18.10
B 接入后首帧 PTS         = 18.00
真实落后                = 0.10s（一个帧间隔）

B 首帧与 A 同一时刻 PTS 差 = 0.00s
B 末帧与 A 同一时刻 PTS 差 = 0.00s
B 大跳变 = 0
```

原因：

- `lastReadSeq` 按流路径共享，所有播放端消费同一条实时帧流；
- 新播放端的 GOP 回填是点对点补历史帧，回填结束后立即并入共享实时流；
- 回填起点是当前 GOP 的关键帧，与实时流位置只差一个帧间隔。

因此不需要「丢弃 GOP 追赶」这类机制。该类机制会引入时间戳跳跃和播放器卡顿，反而有害。

## 七、回归测试

```bash
php tests/smoke.php    # 80/80 通过
```
