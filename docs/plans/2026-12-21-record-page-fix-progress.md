# 录像页面修复进度日志

方案文档：[2026-12-21-record-page-fix.md](./2026-12-21-record-page-fix.md)

## 2026-12-21 14:42 需求提出

- 阶段：需求提出
- 做了什么：用户提出录像页面三个问题：弹窗关闭按钮换行、一个流分别显示多条录像记录、需要清理录像按钮。
- 结论：需求明确为页面展示与清理能力，不改变回放与录像写入逻辑。
- 下一步：直接实现（单页面相关改动，沿用现有 API 与样式体系）。

## 2026-12-21 14:50 实现中

- 阶段：实现中
- 做了什么：
  - 后端：`RecordIndex::listStreams()` 按流聚合；`RecordIndex::clear()` 清理分段文件与索引；`RecorderManager` 包装；`MediaServer::callApi()` 与 `AdminHttpServer::isLocalApi()` 接入。
  - 前端：`RecordView.vue` 改用 `listRecordStreams`，按流展示；弹窗头部用 `flex + gap + flex:0 0 auto` 固定关闭按钮；新增每条记录的“清理”按钮与工具栏“清理全部录像”按钮。
  - 文案：中英文新增 `table.size` / `table.segments` / `action.clean` / `record.cleanAll` / `record.cleanConfirm` / `record.cleanFailed`。
  - 构建：重新生成 `public/admin`。
- 结论：代码改动完成。
- 下一步：验证。

## 2026-12-21 15:20 回放与清理补修

- 阶段：验证中（发现问题后补修）
- 做了什么：
  - 用户反馈“播放器暂不可用，请手动点击播放”。定位为回放 URL 用 `encodeURIComponent` 把 `/live/xxx` 编码成 `%2Flive%2Fxxx`，回放服务返回 404 `no record`，导致 `video.play()` 失败。修复：去掉斜杠编码，回放路径只去掉前导 `/` 后原样拼接。
  - 浏览器实测发现更深层原因：回放服务输出的是 fMP4（moov+moof+mdat），原生 `<video src>` 不支持（报 `MEDIA_ERR_SRC_NOT_SUPPORTED` code 4）。修复链：
    1. 回放服务加 CORS 头，前端改用 `fetch(ArrayBuffer)` + `MediaSource` 播放 fMP4
    2. 回放服务从 avcC 的 SPS 解析并补齐 avc1 的 width/height（原为 0，MSE 报 Invalid video decoder config）
    3. 回放服务在 `X-Playback-Codec` 响应头返回实际 codec 串（如 `avc1.42001F`），前端据此创建 SourceBuffer，避免声明不存在的音频轨导致 append 超时
    4. 自动播放被浏览器策略拦截时提示改为“录像已加载，请点击播放器播放按钮观看”
  - 浏览器实测：video.error=null、readyState=4、960x576、Uint8Array 缓冲成功，`play()` 成功启动播放。

  ## 2026-12-21 16:20 流式播放（边下边播）

  - 阶段：实现完成
  - 做了什么：
    - 用户指出当前实现是全量下载完才播放。改为流式：`fetch` 响应体用 `response.body.getReader()` 逐 chunk 读取。
    - 新增 `extractFrames()`：按 fMP4 顶层 box 边界切出可安全 append 的片段，`moof` 与紧随的 `mdat` 合并为一段；网络 chunk 切断 box 时保留尾部等待后续数据。
    - `feedStream()` 合并 pending 字节并增量 append；`updateend` 驱动 `appendNext()` 继续喂队列。
    - 修复 TypeScript 5.7 的 `Uint8Array<ArrayBufferLike>` 与 BufferSource 类型不兼容（显式标注 `Uint8Array<ArrayBuffer>`，新增 `copyBytes()` 辅助函数）。
  - 结论：`vue-tsc --noEmit` 退出码 0，`vite build` 成功；浏览器实测 video.error=null、readyState=4、960x576，点击播放后 paused=false 成功播放。

  ## 2026-12-21 16:30 流式播放 bug 修复

  - 阶段：验证中（用户反馈画面黑）
  - 做了什么：
    - 用户反馈"画面出不来"。浏览器实测发现 `extractFrames()` 在 `moof` 的 `mdat` 未到齐时 break，`rest` 从 mdat 起点开始——moof 被丢弃，下次永远凑不齐 moof+mdat，导致只 append 了约 1 秒数据。
    - 修复：未完整时从 moof 起点保留（`cutStart = box.start`），下次凑齐 moof+mdat 再 append。
  - 结论：修复后浏览器实测 10 秒范围 `duration=11.081`、`bufferedEnd=11.081`，播放中 `currentTime=0.81`，画面 89.6% 非黑像素。用户之前看到黑屏是因为选的时间范围落在分段开始之前，回放只返回 1 秒。

  ## 2026-12-21 17:00 最终方案：标准 MP4 + Range 流式输出

  - 阶段：已完成
  - 背景：用户指出 fMP4 播放器不通用，且 MSE 方案仍不够"给地址就边下边播"。
  - 做了什么：
    - 回放服务改为输出**标准 MP4**（ftyp + moov[完整样本表 stts/stsc/stsz/stco] + mdat），前端回到原生 `<video src>`，任何播放器通用。
    - `Mp4Muxer` 新增 `buildMp4Header()`：生成 ftyp+moov 头部并回填 stco 绝对偏移；`buildStandardMp4()` 重写为标准 MP4 打包。
    - 修复多个 box 字段错误：stsz sample_size/count 顺序、stts entry_count、stsc chunk 样本数、stco entry_count 与偏移、mvhd duration 偏移。
    - `PlaybackServer` 改为：先发 ftyp+moov（浏览器拿到即可初始化），再按样本区间边读文件边发 mdat；支持 `Range` 请求（返回 206 + Content-Range + Accept-Ranges），用 `onBufferFull`/`onBufferDrain` 做背压控制。
    - 前端 `RecordView.vue` 去掉全部 MSE 逻辑，改为原生 `<video :src="videoSrc" autoplay>`。
  - 结论：
    - `ffmpeg -v error -i /tmp/std_mp4.mp4 -f null -` 无错误；`ffprobe` 识别 H.264 960x576。
    - curl 实测完整请求与 Range 请求均正确（206 Partial Content，Content-Range 正确），6 秒范围请求稳定 0.1-0.2 秒。
    - 浏览器 UI 实测：点击"回放"→设置时间→"播放"，约 1 秒内出画面，截图确认正常监控画面（960x576）。
    - `php tests/smoke.php` 222 项通过；`vue-tsc --noEmit` 通过；`vite build` 成功；8 个 worker 全部稳定。
  - 下一步：用户确认后提交（用户要求先不提交）。

## 2026-12-21/22 提交与收尾

- 阶段：已完成并提交
- 做了什么：
  - `8897d56` 提交：录像页面聚合/清理、自动录像开关、标准 MP4 回放与 Range 流式输出、RTSP 认证与关键帧修复、record 稳定性修复（42 个文件）。
  - `375b853` 提交：回填标准 MP4 的 mdhd/tkhd duration，解决回放时间轴不能拖动的问题。
  - 时间轴问题根因：mvhd/stts 时长正确（11081ms），但 mdhd/tkhd duration 为 0，浏览器 `seekable` 为空；回填后实测 `duration=11.081`、`seekableEnd=11.081`，跳到 5 秒正常。
- 结论：全部改动已提交到 `develop`，工作区干净；`ffmpeg` 解码无错误，浏览器 UI 实测约 1 秒出画面且时间轴可拖动；`tests/smoke.php` 222 项通过，`vue-tsc`/`vite build` 通过，8 个 worker 稳定。
  - 用户反馈“点了全部清理，文件还在”。定位为两个原因：① 旧清理只删索引里的文件，未入索引的旧 `.mp4` 未删；② 正在写入的分段文件被清理后，record worker 关闭句柄时又把内容写回磁盘。
  - 修复：新增 `RecordGeneration` 共享内存代次，清理时递增代次；`Mp4Recorder` 检测代次变化，丢弃被清理的旧分段且不再写入索引；`RecordIndex::clear()` 改为按流名前缀删除目录下所有 `.mp4`，并递增清理代次。
- 结论：实测全部清理后 6 个文件删除，等待 8 秒目录仍为空；修复代次 bug 后新录像可正常开始并生成分段；修复后的回放 URL 返回 HTTP 200、视频 H.264 960x576，编码路径仍为 404（证明修复有效）。
- 下一步：页面确认。

## 2026-12-21 15:00 验证中

- 阶段：验证中
- 做了什么：
  - PHP 语法检查通过；`tests/smoke.php` 222 项全部通过。
  - 前端 `vue-tsc --noEmit` 退出码 0，`vite build` 成功。
  - 重启 WSL 服务后后台 API `listRecordStreams` 返回 312 条聚合记录，312 个唯一推流路径，每个流一条。
  - 后台 API `clearRecordings` 实测：临时插入的测试流由 1 条索引变 0，文件删除成功；真实录像数据未受影响。
  - 全部 8 个 worker 稳定运行，`exit_count=0`。
- 结论：后端接口、聚合逻辑、清理逻辑、前端构建均验证通过。用户尚未在页面确认视觉效果。
- 下一步：用户检查页面；确认后再决定是否提交。

## 2026-12-22 duration 参数重构（未提交）

- 阶段：实现中
- 做了什么：
  - 按用户要求，把标准 MP4 的 `tkhd` / `mdhd` duration 回填从外部 `substr_replace` 改为构造 box 时直接传入 `$duration`：
    - `tkhd(..., int $duration = 0)` / `mdhd(int $timescale, int $duration = 0)` 内部写 `duration` 字段。
    - `standardVideoTrak()` / `standardAudioTrak()` 直接传轨道 duration，不再在外部按固定偏移改写二进制。
    - fMP4 头部轨道仍使用默认 0，行为不变。
  - 清理 `buildMp4Header()` / `buildStandardMp4()` 中调用 `standardVideoTrak()` / `standardAudioTrak()` 时多余的第三个参数。
- 结论：`php -l src/Recorder/Mp4Muxer.php` 通过；`php tests/smoke.php` 222 项通过；回放接口仍返回 HTTP 200。
- 追加：`mvhd` 也同步参数化：标准 MP4 的影片总时长在构造 `mvhd` 时直接传入，不再对组装后的 `moov` 做固定偏移回填；fMP4 头部仍传 0。
- 下一步：用户确认；**暂不提交**。
