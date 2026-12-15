# HLS B 帧 / PTS 顺序遗留问题交接

> 状态：2026-12-15 17:42，河北源 `cn-hebei` 花屏问题**未解决**，东莞 `cn-dongguan` 已解决并提交。
> 当前 HEAD：`64b5bd1`。下一个会话接手请先读本文。

## 1. 现象

- `cn-hebei`（河北卫视）：源是 **4K / 3840x2160 / H264 High@5.1**，带 B 帧。
  - 源直连 ffmpeg 解码：`co located POCs unavailable` = **0**。
  - 系统转出 `/live/cn_hebei.flv`：持续出现 `co located POCs unavailable`，浏览器预览**一直有点花、还跳**。
- `cn-dongguan`（东莞综合）：720p H264 Main，**无 B 帧**，PTS 单调。
  - 已不花屏；分片边界丢帧（80ms 间隔）已修复；偶发 680~840ms 接入抖动，可接受。

## 2. 已确认的事实

### 源本身没问题

```bash
# 源直连解码无警告
ffmpeg -i 'https://event.pull.hebtv.com/live/live101.m3u8' -map 0:v:0 -f null -
# co located POCs unavailable = 0
```

源分片结构实测：

```text
每个 ts: 150 帧，EXTINF=4.000，TARGETDURATION=5
跨分片 PTS 间隔 = 40ms（完美连续）
pict_type 序列含 B 帧：I B B B P ...（解码顺序为 I P B B B）
```

### problem 在我们的喂帧顺序，不是 GOP 空间

排查过：
- `gopKb` 从默认 2048KB → 16384KB → 65536KB：
  - 16MB 时警告 0/37 波动，64MB 时 59/80/89，**反而更多**。
  - 已回退到默认 2048。
- worker 无 `SHM ring full` / `GOP invalidated` 警告。

结论：**不是 shm GOP 空间不足，是帧顺序/PTS 处理破坏 B 帧参考关系。**

### 关键实验（已验证）

临时让 `cn-hebei` 的解出帧**绕过 RelayPacer 直接 `publisher->feedFrame()`**（保持 demuxer 解码顺序）：

```text
河北 POC 警告：3 次连续 0 / 0 / 0
```

临时让河北走 RelayPacer 按 PTS 排序：

```text
河北 POC 警告：多次 15~244
```

结论：**带 B 帧的流不能被 RelayPacer 按 PTS 排序**，否则 B 帧被重排成显示顺序，破坏解码依赖。

## 3. 当前架构（HEAD 64b5bd1）

`src/RemoteSource/Hls/HlsSource.php`：

```text
并发下载 MAX_CONCURRENT=4
  → 每个分片独立 MpegTsDemuxer 边下边解
  → 解出的帧攒在该分片的 frames[]（按解码顺序）
  → flushReadySegments() 按 MEDIA-SEQUENCE 顺序依次消费各分片
  → 对每个分片判断是否有 B 帧（视频 PTS 相对解码顺序回跳 > 100ms）
      - 有 B 帧：直接 feedFrame（保解码顺序）
      - 无 B 帧：RelayPacer::enqueue 按 PTS 匀速
```

`src/RemoteSource/Hls/MpegTsDemuxer.php`：
- 新增 `finish()`：分片结束时 flush 残留 PES，修复分片边界丢最后一帧（东莞 80ms 问题已解决）。

`RelayPacer.php`：
- enqueue 按 PTS 有序插入（给无 B 帧流匀速用）。
- pump 有 CATCHUP_MS=3000 的"前进跳跃/落后重锚定"启发式，对**乱序到达**的帧不友好。

## 4. 河北当前为什么还花

当前代码里 B 帧自动判断：

```php
$hasReorder = false;
$lastVideoPts = null;
foreach ($state['frames'] as $item) {
    if ($item['frame'] instanceof VideoFrame) {
        if ($lastVideoPts !== null && $item['pts'] < $lastVideoPts - 100) {
            $hasReorder = true;
            break;
        }
        $lastVideoPts = $item['pts'];
    }
}
```

**怀疑点**：这个判断在每个分片内扫描，但河北的 B 帧 PTS 回跳可能发生在**分片边界**（一片的最后一帧 PTS > 下一片第一帧 PTS），而单片内部 flush 时 frames 按该片解码顺序攒，PTS 回跳检测可能因阈值/分帧时机没命中，导致河北仍走了 pacer → 花屏。

实验数据（当前 HEAD）：

```text
河北: POC 警告 15 / 244，输出只有 57 帧/30秒，间隔 4000ms/3680ms 大跳
东莞: POC 0，帧间隔 40ms×733，偶发 840ms 一次
```

河北输出 57 帧说明它可能被 pacer 卡住（PTS 基准/大间隔重锚定），或者 frames 大量堆积未送出。

## 5. 下一步建议（按优先级）

1. **先加诊断确认河北走的是哪条分支**：
   在 `flushReadySegments()` 的 `$hasReorder` 判断后打印分片的 `sequence`、视频帧数、`$hasReorder`、前 10 帧 PTS，确认河北是否真的命中 `hasReorder=true`。

2. **如果河北没有命中 hasReorder**：
   - 放宽检测：不仅比较同一分片内相邻视频帧，还要比较**上一个已消费分片最后一帧 PTS**与当前分片第一帧 PTS；
   - 或直接按 profile/流特性：High profile + 4K 基本都有 B 帧，但优先用通用 PTS 检测。

3. **如果河北命中了 hasReorder 但仍花**：
   - 说明"直接 feedFrame"路径有其它问题（序列头 enqueueImmediate 仍走 pacer，可能插在帧中间）；
   - 检查 `newSequenceHandler()`：序列头目前走 `RelayPacer::enqueueImmediate`（直接 feedFrame），如果 B 帧流直接 feed 帧，序列头的时机是否被打乱。

4. **注意东莞不能退化**：
   东莞无 B 帧、PTS 单调，必须继续走 pacer 匀速；任何改动后用 ffmpeg 验证东莞：
   - POC = 0
   - 40ms 间隔占绝大多数
   - 没有 80ms 分片边界间隔（`finish()` 保证）

## 6. 验证命令

```bash
# 河北 POC（期望 0）
timeout 15 ffmpeg -hide_banner -loglevel info \
  -i 'http://127.0.0.1:18080/live/cn_hebei.flv' -map 0:v:0 -f null - 2>&1 \
  | grep -icE 'co located|POCs unavailable'

# 河北帧间隔（期望 40ms 为主，无 4000ms 大跳）
timeout 30 ffprobe -v error -select_streams v:0 \
  -show_entries frame=best_effort_timestamp_time -of csv=p=0 \
  'http://127.0.0.1:18080/live/cn_hebei.flv' > /tmp/hb.txt
python3 -c "
from collections import Counter
ts=[float(x.strip().rstrip(',')) for x in open('/tmp/hb.txt') if x.strip()]
gaps=[round((ts[i]-ts[i-1])*1000,1) for i in range(1,len(ts)) if ts[i]>ts[i-1]]
print('frames:',len(ts),'dist:',Counter(gaps).most_common(6))"

# 东莞回归（期望 POC=0，40ms 为主）
timeout 15 ffmpeg -hide_banner -loglevel info \
  -i 'http://127.0.0.1:18080/live/cn_dongguan.flv' -map 0:v:0 -f null - 2>&1 \
  | grep -icE 'co located|POCs unavailable'
```

## 7. 相关历史结论

- 单一 demuxer 按 sequence 解 + pacer 按 PTS 排序：**河北花**。
- 单一 demuxer + 河北绕过 pacer：**河北 POC=0**，但东莞退化（突发）。
- 独立 demuxer 并发解 + pacer：**东莞 OK**，河北花。
- `finish()` 修复分片末尾 PES：**东莞 80ms 消失**（配合按 sequence 消费）。
- GOP 空间加大无效：2048KB / 16MB / 64MB 都测过。

核心矛盾：**带 B 帧的流要保解码顺序，无 B 帧的流要匀速发送**。当前用 PTS 回跳检测分流，但河北没正确命中，是下个会话的修复重点。
