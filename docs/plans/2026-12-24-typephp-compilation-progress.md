# TypePHP 编译支持进度日志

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
