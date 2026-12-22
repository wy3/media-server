# 录像页面修复方案

- 日期：2026-12-21
- 状态：已完成并提交（`8897d56`、`375b853`）

## 目标

修复录像管理页面三个问题：

1. 录像回放弹窗标题过长时关闭按钮 `×` 被挤到下一行。
2. 同一个推流路径的分段分别显示成多行，改为每个流只显示一条聚合记录。
3. 增加清理录像按钮，支持按流清理和全部清理。

## 改动范围

| 文件 | 改动 |
|---|---|
| `src/Recorder/RecordIndex.php` | 新增 `listStreams()` 按流聚合；新增 `clear()` 删除指定流或全部录像的分段文件与索引，并递增清理代次 |
| `src/Recorder/RecordGeneration.php` | 新增：共享内存清理代次，供录制器识别被清理的旧分段 |
| `src/Recorder/Mp4Recorder.php` | 检测清理代次变化，丢弃被清理的旧分段，避免清理后文件“复活” |
| `src/Recorder/Mp4Muxer.php` | 新增 `buildMp4Header()` / `buildStandardMp4()`：输出标准 MP4（ftyp + moov[完整样本表] + mdat） |
| `src/Recorder/PlaybackServer.php` | 改为输出标准 MP4，支持 Range 请求（206）与背压流式发送，浏览器原生 `<video src>` 边下边播 |
| `src/Recorder/RecorderManager.php` | 新增 `listRecordStreams()`、`clearRecordings()` 包装 |
| `src/MediaServer.php` | `callApi()` 增加 `listRecordStreams` / `clearRecordings` |
| `src/Http/AdminHttpServer.php` | `isLocalApi()` 增加 `listRecordStreams` / `clearRecordings` |
| `web/src/types.ts` | 新增 `RecordStream` 类型 |
| `web/src/views/RecordView.vue` | 改为聚合列表；弹窗头部固定关闭按钮；新增按流清理与全部清理按钮 |
| `web/src/i18n/messages.ts` | 中英文文案：`table.size` / `table.segments` / `action.clean` / `record.cleanAll` / `record.cleanConfirm` / `record.cleanFailed` |
| `public/admin/` | 重新执行前端构建生成产物 |

## 数据流与状态流转

### 录像列表

1. 页面加载调用 `listRecordStreams` → admin 本地 API → `MediaServer::callApi()` → `RecorderManager::listRecordStreams()` → `RecordIndex::listStreams()`。
2. `listStreams()` 对 `segments` 表按 `stream_path` 分组，返回每个路径的起止时间、总时长、总大小、分段数。
3. 回放仍使用原有 `PlaybackServer` + `listSegments()`，按时间范围读取所有分段，不受列表聚合影响。

### 清理录像

1. 页面点击“清理”并确认后调用 `clearRecordings`（按流时带 `path`）。
2. admin 本地 API → `MediaServer::callApi()` → `RecorderManager::clearRecordings()` → `RecordIndex::clear()`。
3. `clear()` 从 `segments` 表找到分段文件，删除磁盘文件；再删除 `segments` / `streams` 中对应记录。全部清理时删除所有。同时递增 `RecordGeneration` 代次，让正在写入的录制器丢弃旧分段，避免清理后文件“复活”。
4. 页面重新加载聚合列表；若当前弹窗对应的流被清理则关闭弹窗。

### 回放边下边播与时间轴

1. 回放服务先生成标准 MP4 的 ftyp+moov（完整样本表），浏览器拿到即可初始化播放器；再按样本区间流式发送 mdat，支持 HTTP Range（206）。
2. 播放器使用原生 `<video src>`，不依赖 MSE，任意播放器通用。
3. moov 中 mvhd、每个 trak 的 mdhd/tkhd 都写入正确 duration，浏览器据此计算 `seekable` 范围，时间轴可拖动。

## 验证方式

- PHP 语法检查、`tests/smoke.php` 全量通过。
- 前端 `vue-tsc --noEmit` 通过、`vite build` 成功。
- 后台 API 实测：`listRecordStreams` 返回记录数与推流路径数一致；`clearRecordings` 清理临时流后索引与文件均删除，真实录像不受影响。
- 页面检查：关闭按钮不换行；每个推流路径只显示一条；按流清理与全部清理可用。

## 风险与影响

- 录像列表由“分段维度”改为“流维度”，单条记录里的“分段数”展示原来分别显示的分段数量；回放仍按时间在弹窗内选择，能力不变。
- 清理操作会删除磁盘分段文件，前端通过确认对话框二次确认。
- 回放、录像写入、其它页面不受影响。
