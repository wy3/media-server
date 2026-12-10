# 解码与转码能力评估

## 1. 结论

主链路保持零转码，仅做封装格式处理与流转发。解码能力只用于旁路功能（截图封面、流健康检测），不进入主播出路径。

这一结论来自对多条技术路径的评估，记录如下，避免重复讨论。

## 2. 为什么主链路不转码

| 能力 | 是否必须解码 |
|---|---|
| 信源切换（等 I 帧、硬切） | 否 |
| 任意时刻切换、不等关键帧 | 是 |
| 录像精确切入、不回退不花屏 | 是 |
| 不同分辨率/帧率混排播出 | 是 |
| 转场动画、画中画、混音 | 是 |

不转码的能力上限是：等待新源关键帧、要求各源编码参数一致、切换点为硬切。这在信源切换场景下够用，详见 [multi-camera-director.md](./multi-camera-director.md)。

节目编排（直播 → 广告 → 录像连续拼接）超出了这个上限。时间戳突变、解码上下文不连续、录像预滚三个问题叠加，不重编码无法解决。若有此类需求，按"多段内容顺序播放、段间硬切"处理，不做无缝拼接。

## 3. FFI 调用 FFmpeg

存在可用的 PHP FFI 绑定库：

- [PHP-WebRTC/av](https://github.com/PHP-WebRTC/av)
- [danog/php-rtc-av](https://github.com/danog/php-rtc-av)（MadelineProto 使用的 fork）

评估结论：

| 维度 | 结论 |
|---|---|
| 技术可行性 | 可行，能在 PHP 内直接调 AVCodec / AVFilter，无需起 FFmpeg 进程 |
| 平台 | **仅 Linux**，Windows 与 macOS 为未来计划 |
| 依赖 | 仍需安装 FFmpeg 动态库，且对版本有严格 ABI 要求（fork 要求 FFmpeg 9.x） |
| 生态 | 非常早期，主库 star 数极低，缺少生产案例 |

结论：可作为 Linux 部署下的备选，不作为主路径。

## 4. 浏览器端转码（WebCodecs / ffmpeg.wasm）

| 技术 | 现状 |
|---|---|
| WebCodecs | 全球支持率约 95.86%，Chrome/Edge/Firefox 支持良好，Safari 较新版本支持 |
| ffmpeg.wasm | [ffmpegwasm/ffmpeg.wasm](https://github.com/ffmpegwasm/ffmpeg.wasm)，约 18k stars，成熟但性能受限 |

这些数据说明**数据在浏览器里时**，浏览器转码是可行的。

但本项目的数据在服务端。检索 `headless browser video transcoding` 未发现任何"服务端推流到浏览器转码再回传"的流行项目。找到的项目均为纯浏览器端处理，例如：

- [scalarhq/videotranscode.space](https://github.com/scalarhq/videotranscode.space)
- [walterlow/freecut](https://github.com/walterlow/freecut)

判断标准：数据在谁那里，就在谁那里转码。服务端绕道浏览器转码会造成数据往返、延迟叠加、资源浪费和不可控，不采用。

## 5. 截图封面的技术路径

当前 PHP 环境实测没有 GD、Imagick 扩展，也没有原生视频解码能力。服务端直接由关键帧生成 JPEG 做不到。

| 方案 | 结论 |
|---|---|
| 浏览器 canvas 抓帧 | 推荐，无服务端依赖，覆盖人工截图场景 |
| 纯 PHP 解码器 | 性能与兼容性不适合 |
| FFI 调 libav | Linux 限定，作为后续扩展 |
| 截图边车进程 | 重新引入 FFmpeg 依赖 |

## 6. 分层实施建议

```text
当前：纯流转发（信源切换，等 I 帧，参数一致）
  ↓
下一步：旁路解码（截图封面、流健康检测），不碰主播出流
  ↓
可选：主链路转码（真正的导播/编排），需重新评估成本
```

第一步保持主链路零转码；第二步接入解码能力但不进入播出路径；第三步只在确有需求且接受成本时再评估。
