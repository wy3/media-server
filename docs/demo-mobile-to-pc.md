# 演示方案：手机 Web 推流 + 姿态，PC Web 显示

## 1. 目标

验证一条完整链路：手机浏览器采集摄像头和姿态/GPS，视频以 WS-FLV 推到 media-server，元数据走独立 WebSocket 通道，PC 浏览器同时显示画面和姿态信息。

这是链路验证演示，不是产品功能。重点是确认三件事能跑通：浏览器原生编码 FLV、WS-FLV 推流入口可用、元数据与视频按时间戳对齐显示。

```mermaid
flowchart LR
    subgraph Phone["手机 Web"]
        CAM["getUserMedia"] --> ENC["WebCodecs H.264"]
        ENC --> MUX["FLV 封装"]
        SENSOR["DeviceOrientation<br/>Geolocation"] --> SEI["SEI NALU"]
        SEI --> MUX
    end

    MUX -->|"WS /live/phone1.flv<br/>视频 + SEI"| INGEST["ingest 18081"]
    INGEST --> BUS["共享内存帧总线"]
    BUS --> PLAY["play 18080"]
    PLAY -->|"WS-FLV"| PC["PC Web<br/>mpegts.js"]
    PC -->|"sei_arrived 事件"| POSE["显示姿态/GPS"]
    INGEST --> REC["录像（SEI 随视频写入）"]
```

所有数据走一条 WS-FLV 连接：视频帧和承载姿态的 SEI NALU 都封装在 video tag 里。

## 2. 组件

| 组件 | 位置 | 职责 |
|---|---|---|
| 手机采集页 | `tests/demo/mobile-to-pc/phone.html` | 采集摄像头和传感器，编码 H.264，封装 FLV + SEI 并推送 |
| FLV 封装器 | `tests/demo/mobile-to-pc/flv-muxer.js` | WebCodecs 输出转 FLV tag，构造 SEI NALU |
| PC 显示页 | `tests/demo/mobile-to-pc/pc.html` | 用 mpegts.js 播放视频，监听 `sei_arrived` 显示姿态/GPS |
| 演示说明 | `tests/demo/mobile-to-pc/README.md` | 启动步骤与环境要求 |

不需要独立元数据服务——SEI 随视频流一起走。

## 3. 手机采集页

### 3.1 视频编码

浏览器无法直接用 MediaRecorder 输出 FLV（它输出 webm），因此用 WebCodecs 编码 H.264 后手工封装：

| 步骤 | 做法 |
|---|---|
| 取帧 | `MediaStreamTrackProcessor` 从摄像头 track 逐帧取 `VideoFrame` |
| 编码 | `VideoEncoder`，codec `avc1.42001e`，`avc.format = 'avcc'` |
| 序列头 | 首个 chunk 的 `decoderConfig.description` 即 avcC，写成 AVC sequence header tag |
| 后续帧 | chunk 数据已是 AVCC 格式，直接写成 AVC NALU tag |
| 时间戳 | chunk.timestamp 是微秒，FLV 用毫秒 |
| 关键帧 | 每约 2 秒 `encode(frame, {keyFrame:true})`，保证播放端能起播 |

演示参数：640×360、30fps、800kbps。单路视频，不做音频，降低复杂度。

### 3.2 FLV 封装

按 FLV 格式手工拼字节：

```
FLV header（9 字节）
video tag: AVC sequence header（首帧，数据 = avcC）
video tag: AVC NALU × N
每个 tag 前 4 字节为 previous tag size
```

`avc.format = 'avcc'` 是关键——WebCodecs 直接输出带长度前缀的 NALU，与 FLV 要求一致，不需要转 Annex-B。

### 3.2.1 姿态数据走 SEI（推荐方案）

**不需要独立元数据通道**：把姿态/GPS 编码成 SEI NALU，插在 FLV 视频流里一起推送。

```mermaid
flowchart LR
    SENSOR["姿态/GPS"] --> JSON["序列化为 JSON"]
    JSON --> SEI["构造 SEI NALU<br/>user_data_unregistered (type=5)<br/>+ 自定义 UUID"]
    SEI --> INSERT["每 1 秒插入一个<br/>仅含 SEI 的 video tag"]
    INSERT --> WS["WS-FLV 推送"]
```

SEI 装载方式：

| 项目 | 做法 |
|---|---|
| NALU 类型 | H.264 `nal_unit_type=6`（SEI） |
| SEI payload type | `5`（user_data_unregistered） |
| 标识 | 自定义 16 字节 UUID，区分自家数据 |
| 载荷 | JSON 字节（姿态 + GPS + 时间戳） |
| 插入频率 | 每 1 秒一个 SEI video tag |

**服务端不用改**：SEI NALU 装在 video tag 里，服务端按普通视频帧透传进帧总线。播放器通常忽略 SEI，不影响画面。

**PC 显示端用 mpegts.js 现成能力**：查证项目内的 mpegts.js（[sei.d.ts](/F:/work-data/media-server/web/node_modules/mpegts.js/d.ts/src/demux/sei.d.ts)）已内置 SEI 解析：

```js
player.on('sei_arrived', (sei) => {
  // sei.user_data 是 Uint8Array
  // 检查 sei.uuid == 自定义 UUID，解析其中的 JSON
  const data = JSON.parse(new TextDecoder().decode(sei.user_data))
  showPose(data)
})
```

事件名 `sei_arrived` 定义在 [player-events.d.ts](/F:/work-data/media-server/web/node_modules/mpegts.js/d.ts/src/player/player-events.d.ts:13)。`SEIData` 包含 `type`、`size`、`uuid`、`user_data`、`pts`，足够解析自定义载荷。

**注意**：服务端会把只含 SEI 的 video tag 当普通视频帧写进录像（[RtmpVideoHandlerTrait.php](/F:/work-data/media-server/src/Rtmp/RtmpVideoHandlerTrait.php) 和 [FlvPublisherStream.php](/F:/work-data/media-server/src/Flv/FlvPublisherStream.php) 都不解析 NALU 类型）。演示阶段可接受——SEI 帧时间戳与视频帧一致，回放时播放器同样能解析出姿态。若将来要避免 SEI 污染录像，再在服务端加 NALU 识别分支。

### 3.3 传感器采集

| 数据 | API | 频率 |
|---|---|---|
| 姿态 | `DeviceOrientationEvent` alpha/beta/gamma | 几十 Hz |
| GPS | `Geolocation.watchPosition` | 约 1 Hz |
| 时间戳 | `performance.now()` | 与视频帧同源 |

iOS 13+ 必须由用户手势触发 `DeviceOrientationEvent.requestPermission()`，页面放一个"开启传感器"按钮。

姿态转方位角：用四元数把摄像头光轴 $(0,0,-1)$ 旋到世界坐标，再 `atan2` 求方位角，补偿 `screen.orientation.angle`。演示阶段可先直接用 beta 作为俯仰角、gamma 作为横滚角、alpha 作为方位角，验证链路后再补精确转换。

### 3.4 推送

一条连接：

- 视频 + SEI：同一条 WS-FLV 连接 `wss://host/ws-push/live/phone1.flv`，`ws.send(arrayBuffer)`，SEI 已封装在视频流的 video tag 里

姿态数据不再需要单独连接。

## 4. PC 显示页

| 区域 | 实现 |
|---|---|
| 视频 | `mpegts.js` 播放 `wss://<host>/ws-play/live/phone1.flv`（经 nginx 反代到 18080，复用项目已有 WS-FLV 播放能力） |
| 姿态 | 监听 `sei_arrived` 事件，解析 SEI 中的 JSON，文字 + 方向指示器显示方位/俯仰/横滚 |
| GPS | 同一 JSON 中的经纬度，可选地图 |

复用现有 [LivePreviewModal.vue](/F:/work-data/media-server/web/src/views/LivePreviewModal.vue) 的播放器接法，但演示页用纯 HTML + mpegts.js，不依赖 Vue 构建。

## 5. 环境要求（Linux / WSL）

### 5.1 浏览器要求

| 环境 | 支持情况 |
|---|---|
| Chrome / Edge 桌面 | 完整支持 WebCodecs + MediaStreamTrackProcessor |
| Android Chrome | 完整支持，手机端推荐 |
| iPhone Safari | WebCodecs 支持较新版本，MediaStreamTrackProcessor 支持有限；演示优先用 Android |

### 5.2 HTTPS / WSS 是硬要求

`getUserMedia` 和传感器 API 要求 secure context；HTTPS 页面里的 `ws://` 会被浏览器拦截，视频和元数据都必须走 `wss://`。手机通过局域网访问时不能用 `localhost`，所以必须配 HTTPS。

Linux / WSL 下用 **nginx + 自签证书 + 反向代理** 是最直接的做法：

```mermaid
flowchart LR
    PHONE["手机"] -->|"https://<host>/phone.html"| NGINX["nginx :443"]
    PC["PC"] -->|"wss://<host>/ws-flv/..."| NGINX
    NGINX -->|"http 127.0.0.1:18081"| INGEST["WS-FLV 推流入口"]
    NGINX -->|"http 127.0.0.1:18080"| PLAY["WS-FLV 播放"]
```

nginx 关键配置：

```nginx
server {
    listen 443 ssl;
    server_name <host>;

    ssl_certificate     /path/to/cert.pem;
    ssl_certificate_key /path/to/key.pem;

    # 手机采集页与 PC 显示页
    root /path/to/tests/demo/mobile-to-pc;

    # WS-FLV 推流（Upgrade 头必须透传）
    location /ws-push/ {
        proxy_pass http://127.0.0.1:18081;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
    }

    # WS-FLV 播放
    location /ws-play/ {
        proxy_pass http://127.0.0.1:18080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
    }
}
```

### 5.3 自签证书的手机信任

自签证书必须让手机信任，否则浏览器会拦截：

1. 生成证书时把局域网 IP 写进 SAN（Subject Alternative Name），例如 `192.168.1.100` 或 WSL 的 IP
2. 把 CA 证书（或自签证书）安装到手机：Android 在「设置 → 安全 → 从存储设备安装」，iPhone 需通过邮件/描述文件安装并在「证书信任设置」里启用
3. 确认证书有效期内的域名/IP 与页面访问地址完全一致，否则仍会警告

内网穿透（ngrok / cloudflared）可替代自签证书：它提供公网 HTTPS 域名，省去证书安装，但需要外网可达且注意数据外发风险。

### 5.4 WSL 网络注意

- WSL2 的 localhost 与 Windows 主机隔离；服务若监听在 WSL 内，手机需访问 WSL 的 IP（`ip addr` 查 eth0），或在 Windows 侧用 `netsh interface portproxy` 转发
- 服务监听地址用 `0.0.0.0`，不要用 `127.0.0.1`
- nginx 与 media-server 都跑在 WSL 内时，proxy_pass 用 `127.0.0.1` 没有问题
- 防火墙放行 443 端口

### 5.5 演示启动顺序

1. 启动 media-server（Linux/WSL 下 `php start.php start -d`，可多 worker）
2. 启动 nginx 并确认 HTTPS 可访问
3. 手机浏览器打开 `https://<host>/phone.html` → 点「开启传感器」授权 → 点「开始推流」
4. PC 浏览器打开 `https://<host>/pc.html` → 确认画面与姿态显示

## 6. 实施步骤

| 步骤 | 内容 | 验证 |
|---|---|---|
| 1 | FLV 封装器：本地 H.264 样本封装为 FLV | 生成的文件能被 ffprobe 识别 |
| 2 | SEI 构造器：JSON 封装为 `user_data_unregistered` NALU，插入 FLV | 本地解析可还原 JSON |
| 3 | 手机采集页：视频编码 + WS-FLV 推送 | 直播列表出现该流，PC 能播放 |
| 4 | PC 显示页：mpegts.js 监听 `sei_arrived`，解析并显示姿态 | 手机旋转时 PC 姿态数值变化 |
| 5 | 录像验证：开启该流录像并回放 | 回放画面正常，姿态可解析 |

## 7. 验收标准

- 手机浏览器打开页面，点击开始，PC 浏览器看到实时画面，延迟在几秒内
- PC 通过 `sei_arrived` 同步显示方位角、俯仰角、经纬度
- 开启录像后回放能看到画面；回放时同样可解析出 SEI 姿态（演示阶段可选验证）
- 手机旋转/移动时，姿态数值随之变化

## 8. 相关文档

推流入口实现见 [IngestHttpServer.php](/F:/work-data/media-server/src/Http/IngestHttpServer.php)，采集方案见 [mobile-telemetry-ingest.md](./mobile-telemetry-ingest.md)，协议调研见 [telemetry-protocol-research.md](./telemetry-protocol-research.md)。
