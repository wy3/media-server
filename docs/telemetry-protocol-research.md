# 遥测数据通道与平台能力调研

## 1. 结论

视频与元数据分通道传输时，**传输机制有标准，数据格式没有通用标准**。

- 传输通道：ONVIF 元数据流、WebRTC DataChannel、WebSocket 都有成熟机制
- 数据格式：GPS/姿态这类数据与视频对齐的格式没有行业统一标准，需要自定义
- 采集端：Web 浏览器是最佳选择；小程序受权限和采集 API 限制，不适合实时推流

## 2. 元数据传输的业界机制

| 机制 | 说明 | 适用场景 |
|---|---|---|
| ONVIF 元数据流 | 元数据作为独立 RTSP track，与视频同会话，靠时间戳对齐 | 安防分析设备 |
| WebRTC DataChannel | 与媒体同一连接、独立通道，可靠/非可靠可选 | 无人机、机器人图传 |
| WebSocket + 自定义 JSON | 视频走 WS-FLV，元数据走另一条 WebSocket 或 HTTP POST | Web 浏览器采集 |
| SEI 内嵌 | 元数据写进 H.264/H.265 码流 | 设备端录制、封闭生态 |

本项目采用 WebSocket + 自定义 JSON：改动最小，时间戳由采集端统一控制。

## 3. ONVIF Profile M

查证来源：ONVIF 官方 schema [metadatastream.xsd](https://github.com/onvif/specs/blob/development/wsdl/ver10/schema/metadatastream.xsd)（version 25.12）。

### 3.1 传什么

Profile M 是安防视频分析标准，传的是**分析结果**，不是摄像头自身的 GPS/姿态。

顶层 `Frame` 带必填 `UtcTime`，包含：

| 字段 | 内容 |
|---|---|
| `UtcTime` | UTC 时间戳，用于和视频帧对齐 |
| `PTZStatus` | 云台状态（pan/tilt/zoom） |
| `Object` | 检测到的目标，可多个 |
| `Transformation` | 坐标变换（归一化坐标 ↔ 像素坐标） |
| `SceneImage` / `SceneImageRef` | 场景快照 |

每个 `Object` 的 `Appearance` 包含：

| 字段 | 内容 |
|---|---|
| `Shape` | `BoundingBox`（检测框）、`CenterOfGravity`（中心点）、`Polygon` |
| `Class` | 目标类别 + 可信度（Likelihood） |
| `Color` | 颜色描述 |
| `GeoLocation` | 目标地理位置（不是摄像头位置） |
| `VehicleInfo` / `LicensePlateInfo` | 车型、品牌、颜色；车牌号、类型、国家 |
| `HumanFace` / `HumanBody` | 人脸、人体特征 |
| `BarcodeInfo` | 条码内容（QR、EAN、Code-128 等） |
| `SphericalCoordinate` | 球坐标 |
| `Label` | 标志识别（ISO 标志等） |

`ObjectType` 标准枚举：

```
Animal, HumanFace, Human, Bicycle, Vehicle, LicensePlate,
Bike, Barcode, Fire, Smoke, Drone
```

### 3.2 对本项目的意义

| 本项目数据 | Profile M 对应情况 |
|---|---|
| 检测框 | 对应 `BoundingBox` |
| 目标类别 / 置信度 | 对应 `Class` + `Likelihood` |
| 时间戳对齐 | 对应 `Frame.UtcTime` |
| 车牌 / 人脸 / 条码 / 火 / 烟 / 无人机 | 都有专门结构 |
| 摄像头自身 GPS | 无对应字段（`GeoLocation` 是目标位置） |
| 手机姿态 pitch/roll/yaw | 无对应字段，仅 `PTZStatus` 勉强相关 |

结论：可借鉴时间戳与检测框的数据模型，GPS/姿态仍需自定义。

## 4. 平台能力

### 4.1 微信小程序

查证来源：微信官方文档 `wx.getLocation`、`wx.startDeviceMotionListening`、`wx.connectSocket`、`wx.uploadFile`。

| 能力 | 支持情况 | 限制 |
|---|---|---|
| WebSocket 传数据 | 支持 | `wx.connectSocket`，支持二进制，最多 5 条连接 |
| 姿态数据 | 支持 | `wx.startDeviceMotionListening`，无额外授权要求，基础库 2.3.0+ |
| GPS | 有限支持 | 需 `scope.userLocation` 用户授权 + 小程序类目审核 + `app.json` 声明 |
| 文件上传 | 支持 | `wx.uploadFile`，HTTPS multipart |
| 实时视频帧采集 | **不支持** | 无 API，只能 `wx.chooseMedia` 从相册选 |

`wx.getLocation` 的类目限制：只对电商、医疗、交通、物流、餐饮、工具、旅游、汽车服务、金融、政务民生等类目开放，需在管理后台「开发 - 接口设置」自助开通，代码审核会拦截未开通的接口。

结论：小程序可以上传姿态/GPS 文件，但不能实时推视频流；GPS 还受类目审核限制。不适合作为实时采集端。

### 4.2 iPhone Safari

查证来源：MDN `DeviceOrientationEvent` 相关文档。

| 能力 | 支持情况 | 限制 |
|---|---|---|
| 姿态数据 | 支持 | iOS 13+ 必须由用户手势触发 `DeviceOrientationEvent.requestPermission()`，返回 granted 才能拿到 |
| GPS | 支持 | 用户授权 |
| 摄像头 + MediaRecorder | 支持 | |
| HTTPS | 必需 | secure context，localhost 除外 |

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

### 4.3 iOS 小程序

iOS 微信的姿态数据依赖系统授权，常常为空或精度不足；叠加 GPS 类目限制和无视频采集 API，不建议使用。

### 4.4 平台选型结论

| 平台 | 实时推流 | 姿态 | GPS | 结论 |
|---|---|---|---|---|
| Android Web | 可以 | 直接可用 | 用户授权 | 最佳 |
| iPhone Web | 可以 | 用户手势授权 | 用户授权 | 可用 |
| 微信小程序 | 不可以 | 可以 | 类目审核 | 仅事后上传 |
| iOS 小程序 | 不可以 | 不可靠 | 类目审核 | 不推荐 |

## 5. 自定义元数据格式

没有通用标准，采用带时间戳的 JSON：

```json
{
  "stream": "/live/phone1",
  "t": 12345.67,
  "type": "pose",
  "azimuth": 91.2,
  "pitch": -3.4,
  "roll": 0.8,
  "lat": 30.1,
  "lon": 120.2,
  "absolute": true
}
```

字段约定：

| 字段 | 说明 |
|---|---|
| `stream` | 对应的本地流路径 |
| `t` | 采集端 `performance.now()` 时间戳，与视频帧同源 |
| `type` | 数据类型，便于扩展 |
| `azimuth` / `pitch` / `roll` | 方位角与姿态，单位度 |
| `lat` / `lon` | GPS 坐标 |
| `absolute` | 方位角是否相对真北，室内会漂移 |

设计原则：时间戳同源、字段稳定、可版本演进。

## 6. 相关文档

采集端实现见 [mobile-telemetry-ingest.md](./mobile-telemetry-ingest.md)。
