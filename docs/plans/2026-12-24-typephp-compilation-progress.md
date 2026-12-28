# TypePHP 编译支持进度日志

## 2026-12-25 · SabreAMF 精简与类型声明（已完成）

- **阶段**：已完成（待用户检查并提交）
- **做了什么**：
  - 删除 `packages/SabreAMF` 中未被 MediaServer 引用的 15 个文件，保留 17 个核心业务文件及 `LICENCE`、`README`、`ChangeLog`。
  - 为保留文件补充属性/参数/返回类型声明，移除顶层 `require_once`，将按引用传参/赋值改为 TypePHP AOT 兼容写法，并加入文件级修改说明。
  - `composer.json` 的 autoload 改为 `classmap: ["packages/SabreAMF"]`；`project.yml` 将 `packages/SabreAMF` 从 `embedded-files` 移到 `sources`，与其它业务源码一同编译为原生代码。
  - 清空 `SabreAMF_ClassMapper::$maps` 默认映射（其指向的 AMF3 消息类与 `ArrayCollection` 已删除）。
  - `SabreAMF_InputStream::readDouble()` / `SabreAMF_OutputStream::writeDouble()` 改用 `unpack('E')` / `pack('E')` 显式大端双精度读写。
  - 新增 `THIRD_PARTY_NOTICES.md` 标明 SabreAMF 版权、BSD 4-Clause 许可与本地修改清单；同步更新方案文档。
  - `PlayHttpServer.php` 抽出 `createThroughStream(TcpConnection $connection): WMChunkStreamInterface`，只构造一个 chunk 流并补回 WebSocket 二进制类型设置。
- **遇到的问题与根因**：
  - AOT 下 FFmpeg 只完成 `connect`，无 `createStream`/`publish`，HTTP-FLV 404。探针对比 PHP 与 AOT 输出发现 `SabreAMF_InputStream::readDouble()` 在 AOT 下把 AMF0 `transId=1.0` 读成 `0.0`：`pack("S*", 256)` + `unpack("C*")` 的本机字节序探测在 AOT 生成代码中判断为大端，进而错误反转双精度字节，导致 `_result` 的 `transId` 编码错误、FFmpeg 停止后续交互。改用 `E` 格式后 PHP 与 AOT 探针输出完全一致。
- **结论 / 验证结果**：
  - `php tests/smoke.php`：244 项全过；`composer dump-autoload -o`：417 classes。
  - `tpc.php project.yml --dry` 与完整编译成功，产物 `dist/media-server` 18MB。
  - AOT 播放链路：HTTP-FLV 200（FLV 头 `46 4c 56 01 ...`）、WS-FLV 101 且 `Sec-WebSocket-Accept` 正确；RTMP 日志完整走到 `connect → releaseStream → FCPublish → createStream → publish → @setDataFrame`，FFmpeg 推流无错误。
  - 推流压测：按 80% CPU 阈值自动停在 3200 路（8 ingest worker，steadyAvgCPU=95.5%，13.68Gbps），`E_CORE_ERROR=0`，共享内存段 51。
- **下一步**：等待用户检查当前工作区改动，确认提交消息后再提交到 `feature-aot`。

## 2026-12-24 · 方案修订（用户反馈）

- **阶段**：方案修订
- **用户反馈要点**：
  - TypePHP 虽位于 `swoole` 组织下，但本项目不打算使用 Swoole 扩展；
  - 需要更新 `composer.json` 的依赖，补齐 `ffi`、`event` 等实际使用但未声明的扩展，并更新 PHP 版本；
  - 明确运行与构建目标为 WSL（Ubuntu 24.04），不是 Windows 本机。
- **核查结论**：
  - `swoole/typephp` 的 `composer.json` 只要求 `php >=8.4 <8.6`、`ext-tokenizer` 与 `swoole/phpx` 等库，**不要求 `ext-swoole`**；仅使用 `async/await` 原语时才需要 Swoole 6.3+，本项目不使用。
  - WSL 当前 PHP 8.3.6 NTS，扩展齐全；需补装 PHP 8.4 才能运行 TypePHP。
  - `composer.json` 已更新为 `php ^8.4`、补齐 8 个扩展声明、`require-dev` 加入 `swoole/typephp ^0.11.0`。
- **下一步**：等待依赖安装完成，确认方案后开始实现。

## 2026-12-24 · 需求提出

- **阶段**：需求提出 / 方案设计
- **做了什么**：
  - 调研 TypePHP（`swoole/typephp` / `swoole/typephp-docs`）的官方文档、编译模式、配置字段与不兼容特性清单。
  - 盘点本项目 `src/`（103 个 PHP 文件）、`start.php`、`worker.php`、`Dockerfile`、`composer.json`、CI 矩阵与动态派发点。
  - 输出方案文档 `docs/plans/2026-12-24-typephp-compilation.md`。
- **结论**：
  - TypePHP AOT 有明确边界：PHP 8.4–8.5、无全局可执行语句、静态类型不可变、`embedded-files` 可嵌入 Composer `vendor`、官方 Release 使用 ZTS。
  - 本项目与 AOT 的主要冲突集中在全局入口脚本、`__callStatic` / `call_user_func_array` / 字符串回调、`FFI` 封面解码，以及 Workerman 在 ZTS 下的运行兼容性。
  - 需要先做 `--dry` 探针与最小 Workerman 启动探针，再决定走 `bin` 独立二进制路线还是 `ext` 扩展路线。
- **下一步**：等待用户确认方案及待确认事项，确认后再开始实现。
