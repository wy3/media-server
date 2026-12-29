# 第三方组件声明

本项目在 `packages/SabreAMF/` 目录内包含 SabreAMF 的部分源代码，仅保留 MediaServer 的 AMF0/AMF3 编解码所依赖的文件。

## SabreAMF

- 上游项目：http://code.google.com/p/sabreamf/
- 版权所有：Copyright (C) 2006-2009 Rooftop Solutions. All rights reserved.
- 作者：Evert Pot（http://www.rooftopsolutions.nl/），以及 SabreAMF  contributors（详见各文件头）
- 许可协议：BSD 4-Clause，完整条款见 [packages/SabreAMF/LICENCE](packages/SabreAMF/LICENCE)

### 本项目内的修改

- 移除未被 MediaServer 引用的客户端、服务端、消息类型与异常类等文件，以及 `SabreAMF_InputStream` / `SabreAMF_OutputStream`；AMF 编解码统一使用本项目的 `MediaServer\Utils\BinaryInputStream`（读）与 `MediaServer\Utils\BinaryOutputStream`（写），并补齐 AMF 所需的 `readBuffer`/`readInt`/`readLong`/`readDouble`/`isEnd`/`writeBuffer`/`writeInt`/`writeLong`/`writeDouble` 等方法。
- 移除顶层 `require_once` 语句，改由 `composer.json` 的 `classmap` 自动加载。
- 补充 PHP 类型声明，并将按引用传参/赋值改为 TypePHP AOT 兼容的写法。
- `BinaryInputStream::readDouble()` / `BinaryOutputStream::writeDouble()` 使用 `unpack('E')` / `pack('E')` 显式按大端 IEEE-754 双精度读写；原 SabreAMF 实现通过探测本机字节序决定是否反转字节，在 TypePHP AOT 生成的原生代码中字节序探测结果不正确。
- `SabreAMF_ClassMapper::$maps` 清空默认映射，因为映射指向的 AMF3 消息类和 `ArrayCollection` 已不在精简文件集合中。

各源文件头部保留了上游版权声明，并标注了本地修改说明。
