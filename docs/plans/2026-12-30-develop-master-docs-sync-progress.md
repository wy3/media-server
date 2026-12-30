# develop 合并 master 与文档更新进度

## 2026-12-30 需求提出与方案

- 阶段：方案待确认
- 做了什么：
  - 核对本地与远程分支：`origin/master` 为 `e57f606`，本地 `master` 停留在 `0c3bc49`；`origin/develop` 为 `a7aa584`，比 `origin/master` 多 `579bfff`、`be29a3b`、`a7aa584` 三个提交。
  - 检查 `README.md`、`README_ZH.md`、`docs/index.html`、`docs/zh/index.html`、`docs/rtsp-audio.md`、`docs/rtsp-ingest-design.md` 的当前内容。
  - 核对代码：`src/RemoteSource/Rtsp/` 未实现 G.711 解码/转码，仅支持 AAC-hbr 直通；`docs/plans/2026-12-22-rtsp-g711-aac-ffi.md` 状态为待确认方案。
  - 核对网站：仍写着“原生 JS 无构建步骤”，实际管理后台为 Vue 3 + Vite 构建产物；配置卡片列出不存在的 `MP_MEMORY_LIMIT`；默认分支链接仍指向 `main`。
  - 整理 2026-12-30 在 WSL2 下对 `develop` 的复测结果：推流 6400/6400、稳态 CPU 45.4%、回环吞吐 21.03 Gbps；拉流 6000/6000、稳态回环 Tx 25.22 Gbps（101%）。
- 结论：方案已写入 `docs/plans/2026-12-30-develop-master-docs-sync.md`，等待用户确认。
- 下一步：用户确认后，先在 `develop` 提交文档与网站更新，再合并到 `master`，复跑冒烟测试后推送。
## 2026-12-30 17:00 本地 master 更新

- 阶段：实现中
- 做了什么：
  - `git fetch origin --prune`，确认 `origin/master` = `e57f606`、`origin/develop` = `a7aa584`。
  - 切到本地 `master`，执行 `git merge --ff-only origin/master`，快进 `0c3bc49..e57f606`（15 个提交，56 个文件），无冲突。
- 结论：本地 `master` 已与 `origin/master` 一致；方案文档为未跟踪文件，不受切分支影响。
- 下一步：切回 `develop`，按方案更新文档与项目网页。

## 2026-12-30 17:02 方案确认

- 阶段：实现中
- 做了什么：用户确认方案（“好，继续”），切回 `develop` 开始实现。
- 结论：按方案在 `develop` 上修改文档与网站文件，提交后合并到 `master`。
- 下一步：完成文档编辑并做本地校验。
## 2026-12-30 17:05 文档与网站编辑完成

- 阶段：实现中（待提交）
- 做了什么：
  - `README.md` / `README_ZH.md`：远端拉流补充 RTSP 音频（AAC-LC 直通、`audioPolicy`、G.711 暂不支持）；已知限制同步；进一步阅读补充 `docs/rtsp-audio.md`；配置说明补充 `MP_SHM_DIRECTORY_CAPACITY`（默认 8192）；中文 README 修正列表与标题间空行、修正 `rtsp-audio.md` 描述。
  - `docs/index.html` / `docs/zh/index.html`：远端拉流卡片补充 RTSP 音频；限制列表补充 G.711 暂不支持；配置卡片移除不存在的 `MP_MEMORY_LIMIT` 并补充 `MP_SHM_DIRECTORY_CAPACITY`；依赖与后台说明改为 Vue 3 + Vite 预构建产物（运行服务无需 Node）；6 处 `/blob/main/` 链接改为 `/blob/master/`。
  - `docs/rtsp-audio.md`：开头增加当前状态说明；支持范围表 G.711 标注“设计中，尚未实现”；3.2、4、5、6 节标注为设计方案/估算；测试章节补充已实现的 AAC 直通由 `tests/e2e/groups/rtsp.php` 覆盖。
  - `docs/rtsp-ingest-design.md`：音频编码、转码、G.711 段落与风险表改为当前真实能力，并链接实施计划。
  - `tests/bench/RESULTS.md` / `RESULTS_EN.md`：顶部新增“2026-12-30 develop 分支复测（流目录扩容后）”一节，记录推流 6400/6400、稳态 CPU 45.4%、回环吞吐 21.03 Gbps，拉流 6000/6000、回环 Tx 25.22 Gbps（101%），以及 `MP_SHM_DATAKB=2048`、`MP_COVER_COUNT=0` 的运行说明。
- 结论：文档与网站编辑完成；`develop` 上 `php tests/smoke.php` 244 项通过；站内相对链接目标均存在；残留关键词（`/blob/main/`、`MP_MEMORY_LIMIT`、`plain-JS`、`no Node build step`、`无 Node 构建步骤`）检查为 0。
- 下一步：提交文档更新到 `develop`，再合并到 `master` 并复跑冒烟测试。
## 2026-12-30 17:10 提交与合并完成（待推送）

- 阶段：开发完成，待推送
- 做了什么：
  - 在 `develop` 上提交 `e13b8b8 docs: 同步 develop 文档与项目网页（RTSP 音频、流目录容量）`（10 个文件，+278/−35）。
  - 切到 `master`，`git merge --no-ff develop` 生成合并提交 `d85c441 Merge branch 'develop' into master`。
  - 验证：`git merge-base --is-ancestor develop master` 返回成功；`git diff develop master` 无差异；合并后的 `master` 上 `php tests/smoke.php` 244 项全部通过。
  - 已切回 `develop`。
- 结论：本地 `develop` 领先 `origin/develop` 1 个提交（`e13b8b8`），本地 `master` 领先 `origin/master` 5 个提交（`d85c441` 及带入的 4 个提交），尚未推送。
- 下一步：经用户确认后执行 `git push origin develop master`，触发 GitHub Pages 发布。