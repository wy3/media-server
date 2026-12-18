# RTSP 拉流码率长时间运行后归 0 —— 排查交接

生成时间：2026-12-18 10:40（北京时间）

## 一句话现状

RTSP 拉流刚启动 2~3 分钟内完全正常（码率 ~780Kbps / ~285Kbps、25fps、可解码抽帧、ffmpeg 全流检查通过），但运行约 **145~170 秒后码率归 0**，流状态仍显示 RUNNING、fps 仍显示 25。这个问题**没有彻底解决**。

## 已确认的事实（接手人必读）

### 1. 复现条件与时间线

- 每次重启 relay worker 后正常约 145 秒，然后归 0
- 归因**不在源站**：用 1 小时长样本推流（`/root/tools/h264_long.flv`、`h265_long.flv`，MediaMTX 8554），ffmpeg 进程在 294~500 秒后仍存活，`ffprobe rtsp://127.0.0.1:8554/cam_h264` 始终能读到 h264+aac
- `-stream_loop -1` **会正确更新时间戳**——已实测：8 秒样本循环推 20 秒，PTS 单调递增到 19.967s，零回跳。之前"stream_loop 时间戳回绕"的假设是错的，已纠正

### 2. 归 0 时的精确数据（最后一次诊断）

```
t0:    rate=780265  stats=6   samples=7   bytes=1172761  first=0
t+170: rate=0       stats=70  samples=12  bytes=5898118  first=5898118  span=25.1
```

- `updateDataStats` 每 5 秒仍被调用（stats=70）
- `bytesRead` 累计到 5898118 后**不再增长**
- 30 秒窗口的基线 `first.bytes` 等于当前 `bytesRead` → `(bytesRead - first.bytes)=0` → rate=0
- 也就是说：**码率计算逻辑本身没错**，是上游 `feedBytes` 传入的帧字节在某个时刻起变成 0，或帧不再到达

### 3. 已排除的方向

- 码率冷启动窗口：已修（构造时加基线采样点），刚启动能正常显示
- RTCP 包误参与序号检查：已修（先按 SDP PT 过滤再 checkSequenceGap）
- PT 96 硬编码 HEVC=98：已修（按 SDP rtpmap 动态映射）
- H264 NALU 0x41 被误判 HEVC：已修（信任 PMT stream_type）
- HLS 帧率 1：已修（同上 NALU 误判）
- 音频/视频 RTP 序号共用：已修（按 PT 独立跟踪）
- AU 聚合：尝试过又回退了——AU 聚合版本也会在 170 秒归 0，且一度导致 Invalid data，现已回退到"每包产帧"的简单方案
- 空帧假设：已加日志验证，`/tmp/rtsp_empty.log` 为空，**没有空帧**
- ffmpeg 进程死亡：已排除（长样本下进程存活）

### 4. 当前代码状态（干净）

- AU 聚合相关代码已全部回退删除，feedRtp 回到简单路径：

```php
if ($codec === 'h264') {
    $this->handleVideo($payload, $pts, $pts);
} elseif ($codec === 'hevc') {
    $this->handleHevcVideo($payload, $pts, $pts);
} elseif ($codec === 'aac') {
    $this->handleAudio($payload, $pts);
}
```

- 所有临时诊断代码（debug* 字段、file_put_contents 日志）已清理
- `RtspClient::onClose` 改为调用 fail 触发重连（但实测未解决归 0，因为连接并未关闭、timer 也未触发超时）
- 5 个相关源文件 php -l 通过，smoke 201 项全通过

### 5. 最可能的根因（未验证）

`RemoteRelayPublisher::feedFrame()` 内部会调用 `$frame->destroy()` 释放共享内存帧。RtspSource 的 frameHandler 里先 `(string)$frame` 再 `feedFrame()`——如果同一帧对象被多个 handler 收到（sequenceHandler 和 frameHandler），第二次取字符串会是空。但空帧日志为空，说明不是这个。

**更可能**：`RtspClient` 的 `onMessage` 在约 145 秒后不再触发（RTP 停在内核缓冲或连接进入假死），但 `lastActivity` 因某种原因仍在更新，导致读超时 timer 不 fail。下次接手建议：

1. 在 `feedRtp` 里加时间戳日志，确认 RTP 包是否还在到达
2. 在 `RtspClient` 的 `onMessage` 和 timer 里同时记录 `lastActivity` 和 `now-lastActivity`
3. 如果确认 RTP 停了但 timer 不 fail，直接给 timer 加"无帧产出超时"：publisher 的 `bytesRead` 超过 10 秒不增长就强制 `fail('stalled')` 重连

## 环境与验证手段

- 所有操作在 WSL Ubuntu-24.04，项目 `/mnt/f/work-data/media-server`
- 一键重建：`bash tests/demo_all_in_one.sh`（需保持会话，脚本末尾 tail -f）
- 6 路流路径：`http://127.0.0.1:18080/live/{demo_h264,demo_h265,demo_h264_hls,demo_h265_hls,demo_h264_rtsp,demo_h265_rtsp}.flv`
- 查码率：control 端口 18090 发 `{"mid":1,"op":"admin.relay.list"}`，看 `bytesReadRate`
- 长样本在 `/root/tools/h264_long.flv`（370MB）、`h265_long.flv`（155MB），不在 git 里

## 交付状态

- 其他所有类型（HTTP-FLV、HLS 的 H264/H265）完全正常，码率/帧率/播放都验证过
- RTSP 短期完全正常，长期码率归 0 是唯一遗留问题
- 演示环境已关闭，端口已释放
