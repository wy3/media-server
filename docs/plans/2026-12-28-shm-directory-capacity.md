# 共享内存流目录扩容方案

## 方案确认状态

用户确认（2026-12-28 14:07：“需要扩容”），按本方案实现。

## 目标

消除 `ShmStreamDirectory` 固定 256 条的容量上限，使 6400 路并发推流时每个流都能登记到共享内存流目录，从而 play 的 `resolveLayout()`、record 的任务准入和 cover 的自动发现都能正常找到流布局，不再出现 `[shm-dir] capacity exhausted` 丢登记、HTTP-FLV 404、压测“建不满”的问题。

## 背景

- `ShmStreamDirectory` 的条目区是固定大小的共享内存段（64B 段头 + 256 × 320B），`register()` 在 `findEntry()` 返回 `null` 时只打一条 `[shm-dir] capacity exhausted, skip {path}` WARNING 就返回，调用方 `StreamRegistryControl::publish.req` 仍继续回复 `ok:true`。
- 实测 300 路登记成功 256、失败 44；注销后可复用空位。
- 超过 256 路后：play 进程 `hasPublishStream()` 返回 false、`SharedMemoryFrameBusConsumer::resolveLayout()` 抛 `Missing shm directory entry`、record `assignTask()` 返回 `STREAM_NOT_FOUND`。
- 该实现来自 develop 的既有提交（`905d248` 引入目录、`14bd006` 改为 control 统一登记），与 `feature-aot` 无关。

## 改动范围

- `src/Utils/ShmStreamDirectory.php`
  - 容量由编译期常量改为运行期配置 `ServerConfig::$shmDirectoryCapacity`，默认 8192。
  - 段大小 = 64B + capacity × 320B，由 `open()` 按配置计算；容量写入段头，读者从段头读取实际容量（`$this->capacity` 在 `open()` 时缓存），不依赖本进程配置。
  - 版本号 `VERSION` 升到 2。`open(true)` 时若段头 magic/version/capacity 与当前不符，删除旧段并按当前配置重建。
  - 删除条目写墓碑 `state=2`（不再写回 0），线性探测遇到 `state=0` 才终止；`findEntry()` 优先复用墓碑位，`get()` 遇到 `state=0` 提前返回未命中。避免删除留下空洞导致探测链被截断。
- `src/ServerConfig.php`
  - 新增 `$shmDirectoryCapacity = 8192`，映射环境变量 `MP_SHM_DIRECTORY_CAPACITY`。
- `tests/bench/verify_shm_directory.php`
  - 新增 22 项断言：容量可配置并超过旧上限 256、墓碑不截断探测链、容量满时不覆盖已有条目、墓碑可复用、`purgeDead()` 回收、旧段自动重建。
- `docs/server-side-cover-snapshot.md`、`docs/multiprocess/README.md`、`docs/multiprocess/02-shared-memory.md`
  - 同步目录容量、条目状态与验证脚本说明。

## 实现步骤

1. `ShmStreamDirectory`：移除 `CAPACITY`/`SEGMENT_SIZE` 常量，新增 `capacity()`、`segmentSize()`、`readCapacity()`，`open()` 创建时写段头并处理旧段重建，实例缓存 `$capacity`。
2. 所有读取/探测路径改用 `$this->capacity`；`register()`/`unregister()`/`purgeDead()`/`listAlivePurgingDead()` 写墓碑。
3. `ServerConfig` 增加配置项与 env 映射。
4. 新增验证脚本并更新文档。

## 数据流与状态流转

```text
control publish.req
  → StreamRegistryControl::shmDirectory()->register(path, arena, slot, ...)
  → ShmStreamDirectory::findEntry(path)
       从 crc32(path) % capacity 线性探测
       state=0 空闲 → 可插入，终止
       state=2 墓碑 → 记下候选，继续
       state=1 且 path 相同 → 原地更新
  → shmop_write(state=1 + 字段区)
  → 回复 ok:true

play/record/cover
  → ShmStreamDirectory::open(false) → 从段头读 capacity
  → get(path)/list() 按同一 capacity 探测，找到条目

unpublish
  → unregister(path) → 写 state=2 墓碑
  → 后续探测继续越过墓碑，不截断冲突条目
```

## 验证方式

- `php -l src/Utils/ShmStreamDirectory.php src/ServerConfig.php`
- `php tests/bench/verify_shm_directory.php`（22 项）
- `php tests/smoke.php`（244 项）
- 在修复 worktree 中临时链接 `vendor` 跑 PHP 轨道；AOT 产物需在 feature-aot 合并/重编后复核。

## 风险与影响

- 默认段从约 82KB 增大到约 2.5MB（8192 × 320B + 64B），对 shmmax/shmall（当前 18446744073692774399）无压力。
- 升级后首次启动：旧段（version=1/capacity=256）由 control 的 `open(true)` 删除重建；play/record/cover 只读新段，无需迁移旧条目（旧条目对应进程已重启）。
- 墓碑只增不减：长期运行反复增删不同 path 会把墓碑耗尽；8192 容量下 6400 路并发仍有 1792 个空闲位，且 `purgeDead()` 可回收死进程条目。如需彻底回收墓碑可后续加 rehash。
- `MP_SHM_DIRECTORY_CAPACITY` 必须与 control 一致（只有 control 建段，其它进程以段头为准，因此只需 control 设置）。
