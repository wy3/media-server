# TypePHP 编译支持方案

- 日期：2026-12-24
- 状态：待确认（2026-12-24）；2026-12-24 根据用户反馈修订：不使用 `ext-swoole`、补齐 Composer 扩展依赖、PHP 版本更新为 `^8.4`、运行与构建目标为 WSL（Ubuntu 24.04）

## 目标

为 media-server 增加 TypePHP AOT 编译支持：在保留现有 PHP 解释器运行方式（`php start.php` / `php worker.php`）的前提下，提供一条可重复执行的构建链路，将 `src/` 业务代码提前编译为原生机器码，产出可发布的原生可执行文件，并接入 Docker 与 CI。

明确不做的事：

- 不改变现有 RTMP / HTTP-FLV / WS-FLV / RTSP / HLS / 录像 / 回放 / 管理后台的协议与运行行为；
- 不引入 `ext-swoole` 或 TypePHP 的 `async/await` 原语：TypePHP 的 `composer.json` 只依赖 `swoole/phpx`（C++ 互操作库）与常规 PHP 库，不要求 Swoole 扩展；本项目沿用 Workerman 事件循环；
- 构建与运行目标为 WSL（Ubuntu 24.04，Linux x64），Windows 侧仅作代码编辑与 Composer 依赖解析；
- `composer.json` 将 `php` 约束更新为 `^8.4`，并补齐所有实际使用的扩展声明，AOT 构建与 PHP 运行轨道统一要求 PHP 8.4+；
- 不引入 TypePHP 专有语法（泛型、async/await），保证业务源码仍可被标准 PHP 解析器 `php -l` 检查。

## 事实依据

TypePHP（`swoole/typephp`）是把 PHP 降级为 C++17 再编译为原生机器码的 AOT 编译器，提供 `bin` / `ext` / `lib` 三种产物，要求 PHP 8.4–8.5、GCC 9+、CMake 3.24+、C++17、GMP/MPFR，二进制模式默认链接宿主 `libphp.so`（Embed SAPI）与 PHPX。官方发布包使用 PHP 8.4/8.5 ZTS 构建。

关于 Swoole 的边界：`swoole/typephp` 的 `composer.json` 只声明 `swoole/phpx`（C++ 库）与 `ext-tokenizer`，**不要求 `ext-swoole`**。`swoole` 扩展只在源码使用 TypePHP 的 `async` / `await` 协程原语时才由编译器自动加入 `ext-deps`（要求 Swoole 6.3.0+）。本项目不使用这些原语，因此**无需安装或启用 Swoole 扩展**。

与本项目直接相关的编译器约束：

- 全局作用域不允许可执行语句；`bin` 模式必须有 `function main(): void`（或 `main(int $argc, array $argv)`）。
- 变量类型静态推断后不可变性；调用参数数量必须与声明一致；不支持 `$$var`、`extract()`、`get_defined_vars()`、`Closure::bind()/bindTo()/call()`、`declare(ticks=...)`。
- `embedded-files` 把 Composer `vendor` 以 OPcache opcode 形式打包进 `bin`，构建期需要同版本 PHP CLI 与 Zend OPcache；仅支持 `mode: bin`。
- `extension-dependencies` 只声明 Zend 模块加载顺序，不安装、不静态链接扩展；运行时扩展必须预先就位。
- AOT 类注册为持久内部类，外部 ZendPHP 代码不得覆盖 AOT 类的方法；方法去虚拟化基于同一次编译的类层次。
- 含 TypePHP 扩展语法的源文件不能被标准 `php -l` 解析，本项目 CI 的 lint 会对 `src/` 逐个执行 `php -l`。

本项目现状：

- `src/` 共 103 个 PHP 文件，依赖 `workerman/workerman ^5.2`、`evenement/evenement ^3.0`、`apix/log ^1.2`。
- 入口 `start.php`、`worker.php` 与 `src/functions.php` 含全局可执行语句；`src/functions.php` 使用 `if (!function_exists(...))` 包裹函数声明。
- 进程模型是 Workerman 多进程：`control`、`ingest`、`play`、`relay`、`record`、`cover`、`admin`、`playback`，依赖 `pcntl`、`posix`、`shmop`、`pdo_sqlite`、`event`，封面解码依赖 `ffi` 与精简版 `libavcodec.so.60`（仅 Linux）。
- 动态派发点：`MediaServer::__callStatic()` + `call_user_func_array()`、`callApi()` 的可变参数展开、`self::class . '::publisherOnFrame'` 字符串回调、`method_exists()` 检查；`src/Utils/CoverDecoder.php` 使用 `\FFI::cdef()` 与 CData 操作。
- `Dockerfile` 基于 `php:8.4-cli`，已安装上述扩展；CI 当前 PHP 矩阵为 8.2 / 8.3 / 8.4，需同步更新到 8.4 基线。
- 运行目标为 WSL（Ubuntu 24.04）；WSL 当前 PHP 8.3.6 NTS（扩展齐全、OPcache 可用），需补装 PHP 8.4（含 `libphp.so` Embed SAPI 与全部业务扩展）作为 TypePHP 构建与运行版本；`cmake` / `g++` / `make` / `pkg-config` 已就绪。

## 改动范围

| 文件 / 目录 | 改动 |
|---|---|
| `composer.json` | 更新 `php` 为 `^8.4`，补齐 `ext-ffi`、`ext-event`、`ext-shmop`、`ext-pdo_sqlite`、`ext-posix`、`ext-pcntl`、`ext-sockets`、`ext-tokenizer`，`require-dev` 增加 `swoole/typephp: ^0.11.0` |
| `.github/workflows/ci.yml` | PHP 矩阵更新为 `8.4`（与原 8.2/8.3 不再兼容 `php ^8.4`） |
| `build/typephp/project.yml` | 新建：AOT 构建配置（`sources`、`embedded-files`、`ext-deps`、`output`、`build-dir`），`ext-deps` 不含 `swoole` |
| `build/typephp/project-release.yml` | 新建：发布构建配置，继承 `project.yml` 并启用优化与嵌入 |
| `build/typephp/main.php` | 新建：AOT 专用入口，提供全局 `main(int $argc, array $argv)`，调用统一启动器 |
| `src/Bootstrap.php` | 新建：把 `start.php` / `worker.php` / `src/functions.php` 的顶层可执行语句收拢为静态初始化与启动方法 |
| `start.php`、`worker.php`、`src/functions.php` | 改为调用 `Bootstrap` 的薄壳，保持命令行用法与环境变量语义不变 |
| `src/MediaServer.php`、`src/Process/*` 等适配点 | 按 `--dry` 探针结果做最小兼容性改造（字符串回调、函数守卫、类型推断冲突等） |
| `scripts/build-typephp.sh` | 新建：构建脚本（安装/定位 `tpc`、执行 `--dry` 检查、执行发布构建、输出产物） |
| `Dockerfile.typephp` | 新建：多阶段镜像，构建原生二进制并复制到精简运行镜像 |
| `.github/workflows/typephp.yml` | 新建：独立 CI job（PHP 8.4 / Linux），执行 `--dry` 与 AOT 二进制冒烟验证 |
| `.gitignore` | 排除 `build/typephp/build/`、`build/typephp/output/` 与 `tpc` 二进制 |
| `README_ZH.md`、`README.md` | 增加“TypePHP 编译构建”章节，说明前置条件、命令、产物与当前限制 |

## 实现步骤

### 步骤 1：可行性探针（不改业务代码）

1. 在 WSL 的 `/mnt/f/work-data/media-server`（项目根）通过 Composer 的 `require-dev` 安装 `swoole/typephp`，入口为 `vendor/bin/tpc.php`。
2. 准备最小 `project.yml`，`sources` 指向 `src/`，`ext-deps` 声明 `pcntl, posix, shmop, pdo_sqlite, ffi, event`，执行 `tpc.php project.yml --dry`。
3. 收集全部转换错误，按文件归类，形成兼容性清单（重点看 `FFI`、`EventEmitter` 动态回调、`Workerman` 生命周期、`shmop` 调用）。
4. 若 `--dry` 通过，再用 `tpc.php --run` 或输出二进制做一次真实启动，验证 ZTS 与 Workerman 多进程组合是否可用。
5. 编译选项只声明业务实际依赖的 PHP 扩展，**不加入 `swoole`**：
   `ext-deps: [pcntl, posix, shmop, pdo_sqlite, ffi, event]`。

探针结论决定后续走哪条路线：

- 路线 A（首选）：`bin` 模式全量 AOT `src/` + `embedded-files: vendor`，产出独立可执行文件；
- 路线 B（回退）：`ext` 模式把 `src/` 编译为 PHP 扩展，由现有 `php start.php` 加载，保留原进程模型但放弃独立二进制与源码保护。

### 步骤 2：统一启动入口与源码适配

1. 新建 `src/Bootstrap.php`，承载：
   - `Bootstrap::loadFunctions()`：原 `src/functions.php` 的函数声明（去掉全局 `if` 守卫，函数只声明一次）；
   - `Bootstrap::initConfig(array $env)`：环境变量覆盖、静态属性初始化、`ServerConfig::loadFromEnv()`；
   - `Bootstrap::start(array $argv)`：解析 `start|stop|restart|status` 子命令，声明所有 Worker，调用 `Worker::runAll()`。
2. `start.php`、`worker.php` 仅保留 `require_once vendor/autoload.php` 与 `Bootstrap::start($argv)` 调用；`src/functions.php` 由 Composer `files` 自动加载，仅保留纯函数声明，不再有条件包裹。
3. 新建 `build/typephp/main.php`：全局 `main(int $argc, array $argv): void`，加载 `vendor/autoload.php` 后调用 `Bootstrap::initConfig()` 与 `Bootstrap::start()`。
4. 按探针清单逐项改造兼容性问题，遵循最小改动原则：
   - 字符串回调 `self::class . '::publisherOnFrame'` 改为 `[self::class, 'publisherOnFrame']`；
   - 动态调用涉及引用传参时显式使用 `std::ref()`（如探针命中）；
   - 静态类型推断冲突处显式标注类型或隔离到 `std::any()`；
   - 不新增吞错配置、不改变现有异常传播路径。

### 步骤 3：构建配置与脚本

`project.yml` 设计要点：

```yaml
mode: bin
sapi: embed
sources:
  - typephp/main.php
  - src
  - packages/SabreAMF
ignore:
  - src/functions.php
embedded-files:
  - vendor
ext-deps:
  - pcntl
  - posix
  - shmop
  - pdo_sqlite
  - ffi
  - event
build-dir: /tmp/media-server-typephp-build
output: dist/media-server
optimize: 2
```

`packages/SabreAMF` 为随项目携带的精简第三方组件，仅保留 MediaServer AMF0/AMF3 编解码依赖的文件；已去除顶层 `require_once`、补充类型声明并适配 TypePHP AOT，版权与许可声明见 `THIRD_PARTY_NOTICES.md`。它与 `src` 一同进入 `sources` 编译为原生代码，不再作为 opcode 嵌入文件。

`scripts/build-typephp.sh` 流程：检查 WSL/Linux、PHP 8.4+、OPcache、C++17 工具链、CMake 3.24+ → 确认 `vendor/bin/tpc.php` 存在 → 执行 `--dry` 校验 → 执行正式构建 → 输出产物路径与运行时依赖清单。

### 步骤 4：Docker 与 CI 接入

1. `Dockerfile.typephp`：
   - Stage 1（builder）：`php:8.4-cli` + 编译工具链 + GMP/MPFR + OPcache，安装 `tpc.php`，执行 `scripts/build-typephp.sh`；
   - Stage 2（runtime）：`php:8.4-cli` 基础镜像 + 运行扩展 + 精简 FFmpeg 库 + `public/admin` + 构建出的原生二进制，入口为 `CMD ["/app/output/media-server", "start"]`（或按探针结论改用 `php start.php start` 加载扩展）。
2. `.github/workflows/typephp.yml`：独立 workflow，`ubuntu-latest` + PHP 8.4，执行 `tpc.php project.yml --dry` 与构建后 `tests/smoke.php` 的等价验证；现有 `ci.yml` 的矩阵同步收敛到 8.4。
3. `.gitignore` 与文档同步更新。

## 数据流与状态流转

### 构建数据流

```text
build/typephp/main.php + src/*.php + packages/SabreAMF/*.php（标准 PHP 语法）
  + .stub.php（如探针需要声明外部 Zend ABI）
  + vendor/（其余第三方依赖，不参与 AOT）
        │
        ▼
tpc.php：解析、校验、收集全部声明
        │
        ├─ sources → 降级为 C++17 → g++/clang++ → 原生目标文件
        └─ embedded-files → PHP CLI + OPcache 序列化为 opcode 表 → 归档
        │
        ▼
链接 libphp.so + libphpx.so + 原生库 → output/media-server
```

### 运行启动流程

```text
output/media-server start
  → main(int $argc, array $argv)
  → PHP 运行时初始化（Embed SAPI、PHPRC 加载 php.ini、ext-deps 扩展就位）
  → Bootstrap::loadFunctions() + Bootstrap::initConfig()
  → 注册 Worker（control / ingest / play / relay / record / cover / admin / playback）
  → Worker::runAll() fork 子进程
  → 各子进程通过 shmop 共享内存帧总线与 registry TCP 协议协同
```

### 双轨运行

- PHP 轨道：`composer install && php start.php start [-d]`，PHP 8.4+，用于开发与现有部署（WSL 当前 8.3 需在升级 8.4 后运行）；
- AOT 轨道：`scripts/build-typephp.sh` 生成二进制，用于发布与性能/源码保护场景；
- 两条轨道共用 `src/` 与 `Bootstrap`，行为差异仅限 TypePHP 静态编译约束明确列出的边界。

## 验证方式

1. **探针阶段**：`tpc.php project.yml --dry` 零错误；输出 C++ 文件可供人工复核。
2. **语法与兼容**：现有 `php -l` 全量检查与 `php tests/smoke.php` 全部通过；新增 AOT 二进制启动检查（`--help` / `status` / `start -d` + 端口探测）。
3. **功能回归**：在 Linux 环境对 AOT 产物执行现有 E2E 链路——RTMP 推流 → HTTP-FLV / WS-FLV 播放 → 录像 → 指定时间回放 → 封面生成 → 管理后台 API；对比 PHP 轨道的码率、帧率与延迟。
4. **容器验证**：`docker build -f Dockerfile.typephp .` 成功，容器内启动后 `curl http://127.0.0.1:18099/admin/` 返回正常页面，推流与录像链路可用。
5. **CI 验证**：新增 workflow 通过，且不破坏现有 `ci.yml`。

## 风险与影响

| 风险 | 说明 | 应对 |
|---|---|---|
| ZTS / NTS ABI 差异 | TypePHP 官方二进制使用 PHP 8.4/8.5 ZTS，Workerman 多进程模型按 NTS 设计；ZTS 下 `sapi_globals_struct.request_info` 等状态存在已知兼容性问题（walkor/workerman#1040） | 步骤 1 先用最小 Workerman 程序探针验证 ZTS；不通过则切路线 B（`ext` 模式 + 宿主 NTS PHP） |
| PHP 版本底线 | TypePHP 与 `composer.json` 均要求 PHP 8.4+，CI 矩阵与 WSL 环境同步升级；8.3 及更低版本不再支持 | WSL 安装 PHP 8.4（含 Embed SAPI 与业务扩展），CI 固定 8.4 |
| Swoole 扩展 | 不使用 `async/await`，因此不需要 `ext-swoole`；`swoole/phpx` 是 C++ 库，与 Swoole 扩展无关 | `ext-deps` 不声明 `swoole`，Composer 不引入 `ext-swoole` |
| 扩展依赖 | `pcntl`、`posix`、`shmop`、`pdo_sqlite`、`ffi`、`event` 必须存在于最终运行时的 `libphp` 中；`embedded-files` 不打包扩展实现 | 复用 `Dockerfile` 的扩展安装步骤构建私有 `libphp` 或选择扩展齐全的宿主 PHP；`ext-deps` 显式声明 |
| FFI 封面解码 | `CoverDecoder` 依赖 `ext-ffi` 与 `libavcodec.so.60`，AOT 下 CData 与 `\FFI::cdef()` 行为需实测 | 探针优先验证；若 AOT 不兼容，可让 `cover` 进程保留 PHP 轨道或改用 `sources` 中的 C++ 源实现 |
| 动态派发与类型不可变 | `__callStatic`、`call_user_func_array`、`method_exists`、`...$args` 与字符串回调在 AOT 下可能触发编译错误或行为差异 | 探针逐项定位，按最小改动适配，不引入静默吞错 |
| 许可证 | TypePHP 为 GPL-3.0-only，本项目为 MIT | `swoole/typephp` 仅作为 `require-dev` 构建期工具，不参与发布产物依赖；TypePHP 输出为 PHP 应用编译结果，发布前按 GPL 链接例外与 PHPX 许可确认合规边界 |
| 构建成本与体积 | `embedded-files` 会打包全部 `vendor` 并生成 opcode，首次构建较慢、二进制体积较大 | 开发使用 `--dry` 或不嵌入的 `project.yml`，发布使用 `project-release.yml` 并复用 `build-dir` 缓存 |
| 现有 CI 的 `php -l` | 业务源码若使用 TypePHP 扩展语法会导致 CI lint 失败 | 源码限定标准 PHP 语法子集，不引入泛型/async 语法 |
| 外部类覆盖 | AOT 类注册为内部持久类，外部 ZendPHP 代码不得覆盖其方法 | 不对外暴露需要被第三方继承覆盖的 AOT 类；第三方扩展保持 Zend 轨道 |

## 待确认事项

1. 编译目标形态：路线 A（`bin` 独立原生可执行文件，首选）还是路线 B（`ext` PHP 扩展，保留 `php start.php` 启动）？
2. TypePHP 作为 `require-dev` 写入项目根 `composer.json`（已按此更新，与 PHP 8.4+ 基线一致），确认是否接受其 GPL-3.0-only 仅用于构建期工具。
3. WSL 是否允许安装 PHP 8.4（含 `libphp.so` Embed SAPI 与 `ffi`/`event`/`shmop`/`pdo_sqlite`/`pcntl`/`posix`/`sockets`/`tokenizer` 扩展）？若宿主 PHP 8.4 无 Embed 库，TypePHP 可按文档自动构建私有 `~/.typephp` 运行时。
