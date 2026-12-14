# 手机端视频与姿态采集方案

## 1. 目标与结论

用一部空闲手机作为视频源，同时采集视频、姿态（俯仰/横滚/方位）和 GPS，推送到服务端转播与录像，并让元数据与视频按时间戳对齐。

结论：**采用 Web 页面方案**。浏览器能在同一时钟下同时采集视频帧和传感器数据，并通过 WebSocket 或 HTTP-FLV 推送到服务端现有的推流入口。小程序缺少摄像头帧采集 API，只能做事后文件上传，不适合实时推流；原生 App 能力最强，但开发量最大，作为后续选项。

## 2. 平台能力对比

| 能力 | Web 浏览器 | 微信小程序 | 原生 App |
|---|---|---|---|
| 实时摄像头帧 | `getUserMedia` | 无 API | 完整 |
| 姿态数据 | `DeviceOrientationEvent` | `wx.onDeviceMotionChange` | 完整 |
| GPS | `Geolocation API` | `wx.getLocation` | 完整 |
| 视频+传感器同一时钟 | 是（`performance.now`） | 否（系统相机与小程序不同源） | 是 |
| WebSocket 传二进制 | 原生支持 | `wx.connectSocket` 支持，但无帧可传 | 支持 |
| 实时推流到服务端 | 可以 | 不可以 | 可以 |
| 开发量 | 小 | 小 | 大 |

## 3. Web 采集端设计

### 3.1 数据来源

| 数据 | API | 频率 |
|---|---|---|
| 视频帧 | `getUserMedia({video:true})` | 约 30 fps |
| 姿态 | `DeviceOrientationEvent`（alpha/beta/gamma）或 `DeviceMotionEvent` | 几十 Hz |
| GPS | `Geolocation.watchPosition()` | 约 1 Hz |
| 时间戳 | `performance.now()` | 统一时钟 |

浏览器必须运行在 HTTPS 环境（localhost 除外）。iOS 13+ 必须由用户手势触发 `DeviceOrientationEvent.requestPermission()`，授权后才能拿到姿态数据。

兼容写法：

```js
if (typeof DeviceOrientationEvent.requestPermission === 'function') {
  btn.onclick = async () => {
    const r = await DeviceOrientationEvent.requestPermission()
    if (r === 'granted') startOrientation()
  }
} else {
  startOrientation()  // Android / 老 iOS 直接开始
}
```

Android Web 传感器直接可用；iPhone Web 需要多一步授权按钮；小程序受类目审核和无视频采集 API 限制，不适合作为实时采集端。详见 [telemetry-protocol-research.md](./telemetry-protocol-research.md)。

### 3.2 姿态到方位角的转换

`alpha/beta/gamma` 是设备姿态，视频需要的是摄像头光轴的世界方向。后置摄像头光轴在设备坐标系中是 $(0,0,-1)$，必须用旋转变换映射到世界坐标。

使用四元数时：

$$v_{world} = q \cdot (0,0,-1) \cdot q^{-1}$$

$$\text{azimuth} = \operatorname{atan2}(v_x,\,-v_z) \cdot \frac{180}{\pi}$$

$$\text{pitch} = \arcsin(-v_y) \cdot \frac{180}{\pi}$$

若使用欧拉角，可借助 three.js 的 `Euler.set(alpha, beta, gamma, 'ZXY')` 配合 `Vector3.applyEuler` 完成同样的旋转。

必须补偿的因素：

| 因素 | 处理 |
|---|---|
| 屏幕方向 | 横竖屏时补偿 `screen.orientation.angle`，否则差 90° |
| 前置摄像头 | 光轴为 +Z，不是 -Z |
| 坐标系 | 世界坐标 ENU 与 NED 的符号约定不同 |
| 磁力计干扰 | 室内会漂移，需标注 `absolute` 标志与数据可信度 |

### 3.3 时间戳对齐

姿态、GPS、视频帧三者频率不同，必须靠时间戳对齐。Web 方案的优势是三者都使用 `performance.now()`，属于同一时钟。

每条传感器记录包含：

```json
{"t": 12345.67, "azimuth": 91.2, "pitch": -3.4, "roll": 0.8, "lat": 30.1, "lon": 120.2, "absolute": true}
```

回放时按帧时间戳查找最近的传感器记录，叠加方位信息或绘制方向指示。

## 4. 推流路径

```mermaid
flowchart LR
    C["摄像头 getUserMedia"] --> E["编码<br/>WebCodecs / MediaRecorder"]
    S["姿态 + GPS<br/>performance.now"] --> M["元数据通道"]
    E -->|"WebSocket / HTTP-FLV"| I["现有推流入口<br/>IngestHttpServer"]
    M -->|"WebSocket / HTTP POST"| A["服务端元数据存储"]
    I --> B["共享内存帧总线"]
    B --> P["播放 / 录像 / 回放"]
    A --> R["按时间戳与录像对齐"]
```

视频流进入项目现有的推流链路，复用播放、录像和回放能力。元数据走独立通道存储，不进入视频码流。

### 4.1 为什么元数据走旁路

查证 W3C WebCodecs 规范确认：`VideoEncoder` 没有插入 SEI 或 user data 的 API；`MediaRecorder` 更加封闭。标准 Web API 无法在编码时写 SEI。 ffmpeg.wasm 虽可行，但需要重新编码，成本过高。

因此首版采用 side channel：元数据单独传，回放时叠加。若将来需要"元数据随视频走"，可在服务端转封装时插入 SEI——这是封装层操作，不影响主链路不转码的原则。

### 4.2 服务端对接点

现有 HTTP-FLV 推流入口接收 `POST /live/<stream>.flv`（见 [IngestHttpServer.php](../src/Http/IngestHttpServer.php)），内部经 `FlvPublisherStream` 注册并写入共享内存帧总线。Web 端将编码后的 FLV 数据通过该入口推送即可，无需新增服务端协议。

元数据接口新增：

| 接口 | 用途 |
|---|---|
| `POST /api/ingestTelemetry` | 接收带时间戳的姿态与 GPS 数据 |
| 存储 | 按流路径 + 时间戳写入 SQLite |
| 查询 | 回放时按时间区间读取 |

## 5. 实施阶段

| 阶段 | 内容 | 验证方式 |
|---|---|---|
| 1 | Web 采集页面：视频预览 + 姿态/GPS 记录 + 导出 JSON | 手机浏览器打开，数据正确 |
| 2 | 姿态到方位角转换，屏幕方向补偿 | 面向已知方向时读数正确 |
| 3 | 视频推流到现有 HTTP-FLV 入口 | 本地直播列表出现该流并可播放 |
| 4 | 元数据通道 + 服务端按时间戳存储 | 视频与元数据时间对齐 |
| 5 | 回放时叠加方位信息 | 回放画面显示对应时刻的方位 |

## 6. 风险与边界

| 风险 | 处理 |
|---|---|
| HTTPS 要求 | 部署时配置证书；本地调试用 localhost |
| iOS 授权 | 用户手势触发权限请求，未授权时明确提示 |
| 磁力计漂移 | 标注 `absolute` 与置信度，不将其作为绝对真值 |
| GPS 频率低 | 与高频姿态独立记录，按时间戳插值 |
| WebSocket 丢包 | 元数据批量发送并带序号，服务端去重 |
| 后台运行 | 浏览器切后台会降频，长时间采集需原生 App |

不做的事：Web 端写 SEI、Web 端转码、小程序实时推流。这些受平台 API 限制或成本过高。

## 7. 与其他功能的关系

| 功能 | 关系 |
|---|---|
| 远端源接入 | 本方案是"手机作为远端源"的一个具体接入方式 |
| 信源切换 | 手机流可作为一路信源加入切换 |
| AI 分析 | 姿态/GPS 与 YOLO 检测结果可共用时间戳对齐机制 |
| 录像回放 | 元数据按时间与录像对齐，回放时叠加显示 |

相关文档：[remote-source-ingest.md](./remote-source-ingest.md)、[multi-camera-director.md](./multi-camera-director.md)、[codec-capability-assessment.md](./codec-capability-assessment.md)。
