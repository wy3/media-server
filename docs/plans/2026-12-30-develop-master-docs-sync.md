# develop 合并到 master 与文档/项目网页更新方案

## 确认状态

- 2026-12-30 17:02 用户确认方案（好，继续），开始实现。

## 目标

- 将 `develop` 合并到 `master`，使 `master` 包含以下三项已提交改动：
  - RTSP 音频功能文档与 G.711 转 AAC 方案（`579bfff`）
  - 注册表握手日志误判与 `admin.list` 日志噪音修复（`be29a3b`）
  - 共享内存流目录扩容至可配置容量（默认 8192，`a7aa584`）
- 同步更新 README、项目网站与相关设计文档，使对外内容只描述当前实际能力。
- 把本次 2026-12-30 在 WSL2 下对 `develop` 的复测结果记录到基准测试记录文档。

## 当前分支差异

- `origin/master` = `e57f606`（PR #14 合并了 `develop` 到 `aae067f`）。
- 本地 `master` 停留在 `0c3bc49`，落后 `origin/master` 15 个提交，需先快进到 `origin/master`。
- `origin/develop` = `a7aa584`，比 `origin/master` 多 3 个提交：`579bfff`、`be29a3b`、`a7aa584`。
- `master` 相对 `develop` 没有独有提交。

## 改动范围

### 分支合并

- 快进本地 `master` 到 `origin/master`，再合并 `develop`。
- 文档与网站更新提交在 `develop` 上，再合并到 `master`，保持两分支内容一致。

### 文档与网站文件

| 文件 | 更新内容 |
|---|---|
| `README.md` | 远端拉流补充 RTSP 音频能力（AAC-LC 直通、`audioPolicy`；G.711 暂不支持）；已知限制补充 RTSP 音频仅支持 AAC-LC；进一步阅读补充 `docs/rtsp-audio.md`；配置说明补充共享内存流目录容量 `MP_SHM_DIRECTORY_CAPACITY`（默认 8192） |
| `README_ZH.md` | 与英文版同步：RTSP 音频能力、已知限制、`docs/rtsp-audio.md` 描述修正、共享内存流目录容量说明；修复列表与标题间缺少空行 |
| `docs/index.html` | 远端拉流特性卡片补充 RTSP 音频；限制列表补充 G.711 暂不支持；配置卡片移除不存在的 `MP_MEMORY_LIMIT`，补充 `MP_SHM_DIRECTORY_CAPACITY`；依赖与后台说明改为 Vue 3 + Vite 预构建产物（非“原生 JS 无构建步骤”）；`/blob/main/` 链接改为 `/blob/master/` |
| `docs/zh/index.html` | 与英文站点同步的中文修改 |
| `docs/rtsp-audio.md` | 明确 G.711 → AAC 为设计中方案、尚未实现；当前已支持 AAC-LC 直通与 `audioPolicy=ignore`；方案章节与实施计划文档一致 |
| `docs/rtsp-ingest-design.md` | 音频编码与风险表改为当前真实能力：AAC-hbr 直通；G.711 暂不支持（转码方案见计划文档） |
| `tests/bench/RESULTS.md` | 追加 2026-12-30 `develop` 分支 WSL2 复测记录 |
| `tests/bench/RESULTS_EN.md` | 追加对应的英文复测记录 |
| `docs/plans/2026-12-30-develop-master-docs-sync.md` | 本方案 |
| `docs/plans/2026-12-30-develop-master-docs-sync-progress.md` | 进度日志 |

### 不修改的部分

- 不修改 `src/`、`tests/`（除基准记录文档外）、`web/`、`public/admin/` 业务代码。
- 不修改 README 与项目网站中既有的性能基线数字；2026-12-30 复测数据只写入 `tests/bench/RESULTS.md` 与 `RESULTS_EN.md`。
- 不提交工作区原有的未跟踪目录 `demo/`、`dist/`。

## 实现步骤

1. `git fetch origin`，确认 `origin/master` 与 `origin/develop` 最新状态。
2. `git checkout master && git merge --ff-only origin/master`，使本地 `master` 与 `origin/master` 一致；切回 `develop`。
3. 在 `develop` 上按上表修改文档与网站文件。
4. 本地验证：链接存在性、HTML 基本结构、关键词残留检查。
5. 在 `develop` 上提交文档更新，拟定提交信息：

   ```text
   docs: 同步 develop 文档与项目网页（RTSP 音频、流目录容量）

   - RTSP 音频：明确 AAC-LC 直通为当前能力，G.711 转 AAC 为设计中方案
   - 补充共享内存流目录容量 MP_SHM_DIRECTORY_CAPACITY（默认 8192）
   - 项目网站修正后台技术栈描述、配置变量与默认分支链接
   - 记录 2026-12-30 develop 分支 WSL2 复测结果
   ```

6. 切到 `master`，合并 `develop`（`--no-ff`），拟定合并提交信息：

   ```text
   Merge branch 'develop' into master

   合并 RTSP 音频文档、注册表握手日志修复、共享内存流目录扩容及文档与项目网页更新。
   ```

7. 推送 `develop` 与 `master` 到 `origin`（需用户确认后执行）。
8. 更新进度日志。

## 分支与发布流转

```text
origin/master  e57f606 ── fast-forward ──> 本地 master
                                                \
origin/develop a7aa584 ── docs commit D ──> develop ── merge --no-ff ──> merge commit M (master)
                                                                              │
                                                                       git push origin develop master
                                                                              │
                                                         GitHub Pages workflow（docs/** 变更）发布 docs/ 到项目网站
```

- 文档更新提交在 `develop` 上生成，随后合并进 `master`；`develop` 与 `master` 最终指向同一内容。
- 项目网站由 `docs/` 目录直接发布，`web/` 管理后台源码与 `public/admin/` 构建产物本次不变。

## 验证方式

- `git merge-base --is-ancestor develop master` 返回成功，确认 `develop` 已合并进 `master`。
- `git status --short --branch` 仅剩原有未跟踪目录 `demo/`、`dist/`。
- `php tests/smoke.php` 在合并后的 `master` 上通过（预期 244 项）。
- 用脚本检查 README 与 docs 中相对链接目标文件存在。
- 检查 `docs/index.html`、`docs/zh/index.html` 不再出现 `/blob/main/`、`MP_MEMORY_LIMIT`、`plain-JS`、`no Node build step`、`无 Node 构建步骤`。
- 不执行前端构建（本次无 `web/` 变更）。

## 风险与影响

- 合并带入 `be29a3b` 与 `a7aa584` 的 `src/` 改动，已在 `develop` 上通过冒烟测试；合并后复跑确认。
- 文档修正纠正了 `docs/rtsp-ingest-design.md` 与 `docs/rtsp-audio.md` 对 G.711 转码能力的过度描述，避免用户误以为已支持 G.711 音频。
- 推送 `master` 会触发 GitHub Pages 发布；已先检查站内链接与默认分支路径。
- 本地 `master` 落后 `origin/master`，必须先快进再合并，避免把 `master` 回退到旧提交。
- 推送与合并提交需用户确认后执行。