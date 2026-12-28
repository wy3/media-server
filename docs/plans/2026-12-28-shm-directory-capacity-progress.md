# 共享内存流目录扩容进度

## 2026-12-28 需求提出 / 排查

- 阶段：已完成（待提交）
- 做了什么：
  - 定位压测 5058/5166 路停滞原因：`ShmStreamDirectory::CAPACITY = 256` 固定容量，超过后 `register()` 走 `capacity exhausted` 只告警不报错。
  - 确认该实现在 develop 既有（`905d248`、`14bd006`），与 `feature-aot` 无关。
  - 在独立 worktree `/mnt/f/work-data/ms-fix-shm-dir`、基于 `develop` 创建分支 `fix/shm-directory-capacity` 实施修复。
- 结论：
  - 容量改为可配置 `MP_SHM_DIRECTORY_CAPACITY`（默认 8192），段大小按容量动态计算，段头写入实际容量，旧段（version=1/256）自动重建。
  - 注销改为写墓碑 state=2，线性探测遇 state=0 才终止，避免删除截断探测链。
  - 新增 `tests/bench/verify_shm_directory.php` 22 项断言全过；`php tests/smoke.php` 244 项全过。
- 下一步：提交到 `fix/shm-directory-capacity` 并合并回 develop；`feature-aot` 合并后重编 AOT 产物再复核 6400 路压测。
