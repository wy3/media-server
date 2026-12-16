<?php

declare(strict_types=1);

/**
 * E2E 测试媒体工具：ffmpeg 推流/拉流、ffprobe 校验、FLV 样本生成。
 *
 * 推流规格（spec）：
 *   ["codec"=>"h264"|"h265", "video"=>bool, "audio"=>bool, "duration"=>秒, "size"=>"320x240", "fps"=>25]
 */

/**
 * 构造 ffmpeg 推流命令（RTMP / HTTP-FLV 共用）。
 *
 * H.264 与 H.265 均走标准 FLV 封装（ffmpeg 6.x 的 -flvflags enhanced_rtmp
 * 不存在，且服务端对 legacy codecId=12 与 Enhanced 均按 HEVC 解析）。
 * H.265 用 libx265 + keyint=25 保证关键帧周期与 H.264 对齐。
 *
 * @param array $spec 推流规格
 * @param string $url 目标地址
 */
function e2e_ffmpeg_push_cmd(array $spec, string $url): string
{
    $dur = (int)($spec["duration"] ?? 6);
    $codec = $spec["codec"] ?? "h264";
    $hasVideo = $spec["video"] ?? true;
    $hasAudio = $spec["audio"] ?? true;
    $cmd = "ffmpeg -y -loglevel error ";
    if (empty($spec["_no_re"])) {
        $cmd .= "-re ";
    }
    if ($hasVideo) {
        $size = $spec["size"] ?? "320x240";
        $fps = (int)($spec["fps"] ?? 25);
        $cmd .= "-f lavfi -i \"testsrc2=size={$size}:rate={$fps}\" ";
    }
    if ($hasAudio) {
        if (empty($spec["_no_re"])) {
            $cmd .= "-re ";
        }
        $cmd .= "-f lavfi -i \"sine=frequency=440:sample_rate=44100\" ";
    }
    $cmd .= "-t {$dur} ";
    if ($hasVideo) {
        if ($codec === "h265") {
            $cmd .= "-c:v libx265 -preset ultrafast -x265-params \"keyint=25\" -pix_fmt yuv420p ";
        } else {
            $cmd .= "-c:v libx264 -preset ultrafast -tune zerolatency -g 25 -pix_fmt yuv420p ";
        }
    }
    if ($hasAudio) {
        $cmd .= "-c:a aac -b:a 64k -ar 44100 ";
    }
    if (!$hasVideo) {
        $cmd .= "-vn ";
    } elseif (!$hasAudio) {
        $cmd .= "-an ";
    }
    $cmd .= "-f flv " . escapeshellarg($url);
    return $cmd;
}

/**
 * 后台启动推流（RTMP 或 HTTP-FLV），返回 ffmpeg 进程句柄。
 *
 * 推流期间流在注册表中活跃，用例应在推流进行期间查询注册表。
 *
 * @param string $path 流路径（如 /live/x）
 * @param array $spec 推流规格
 * @param int $pushPort 推流端口（RTMP 或 HTTP）
 * @param string $mode "rtmp" 或 "http"
 * @return resource ffmpeg 进程句柄
 */
function e2e_push_start(string $path, array $spec, int $pushPort, string $mode = "rtmp")
{
    $url = $mode === "rtmp"
        ? "rtmp://127.0.0.1:{$pushPort}{$path}"
        : "http://127.0.0.1:{$pushPort}{$path}.flv";
    $cmd = e2e_ffmpeg_push_cmd($spec, $url);
    $desc = [1 => ["file", E2E_LOG_DIR . "/ffmpeg_push.log", "a"], 2 => ["file", E2E_LOG_DIR . "/ffmpeg_push.log", "a"]];
    $p = proc_open($cmd, $desc, $pipes);
    if (!is_resource($p)) {
        e2e_fail("ffmpeg push start failed");
    }
    return $p;
}

/**
 * 等待推流进程结束（超时则终止）。
 *
 * @param resource $p ffmpeg 进程句柄
 * @param array $spec 推流规格（用于超时计算）
 */
function e2e_push_wait($p, array $spec): void
{
    $deadline = microtime(true) + (int)($spec["duration"] ?? 6) + 25;
    $st = proc_get_status($p);
    while ($st["running"] && microtime(true) < $deadline) {
        usleep(200000);
        $st = proc_get_status($p);
    }
    if ($st["running"]) {
        proc_terminate($p);
    }
    proc_close($p);
}

/**
 * 完整推流用例：后台推流 → 推流期间回调 → 等待结束。
 *
 * @param string $path 流路径
 * @param array $spec 推流规格
 * @param int $pushPort 推流端口
 * @param string $mode "rtmp" 或 "http"
 * @param callable|null $during 推流期间的回调（如注册表校验）
 */
function e2e_push(string $path, array $spec, int $pushPort, string $mode = "rtmp", ?callable $during = null): void
{
    $p = e2e_push_start($path, $spec, $pushPort, $mode);
    try {
        if ($during !== null) {
            $during();
        }
    } finally {
        e2e_push_wait($p, $spec);
    }
}

/**
 * 构造客户端掩码二进制 WebSocket 帧。
 *
 * @param string $payload 载荷
 */
function e2e_ws_binary_frame(string $payload): string
{
    $len = strlen($payload);
    $head = "\x82";
    if ($len < 126) {
        $head .= chr(0x80 | $len);
    } elseif ($len < 65536) {
        $head .= chr(0x80 | 126) . pack("n", $len);
    } else {
        $head .= chr(0x80 | 127) . pack("J", $len);
    }
    $mask = random_bytes(4);
    $masked = $payload ^ str_repeat($mask, (int)ceil($len / 4));
    return $head . $mask . substr($masked, 0, $len);
}

/**
 * WS-FLV 推流用例：生成 FLV 样本，握手后以二进制帧推送，推流期间可回调校验。
 *
 * @param string $path 流路径
 * @param array $spec 推流规格
 * @param callable|null $during 推流期间的回调（注册表校验）
 */
function e2e_push_wsflv_case(string $path, array $spec, ?callable $during = null): void
{
    $sample = E2E_SAMPLE_DIR . "/ws_push_" . bin2hex(random_bytes(4)) . ".flv";
    e2e_make_flv_sample($spec, $sample);
    $flv = file_get_contents($sample);
    @unlink($sample);
    if ($flv === false || strlen($flv) < 100) {
        e2e_fail("ws-flv sample empty");
    }

    $sock = @stream_socket_client("tcp://127.0.0.1:" . E2E_HTTP_PUSH_PORT, $errno, $errstr, 3);
    if ($sock === false) {
        e2e_fail("ws connect ingest failed: " . $errstr);
    }
    stream_set_timeout($sock, 5);
    $key = base64_encode(random_bytes(16));
    fwrite($sock, "GET {$path}.flv HTTP/1.1\r\n"
        . "Host: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
    $hs = "";
    while (!str_contains($hs, "\r\n\r\n")) {
        $chunk = fread($sock, 4096);
        if ($chunk === "" || $chunk === false) {
            fclose($sock);
            e2e_fail("ws handshake failed");
        }
        $hs .= $chunk;
    }
    if (!str_starts_with($hs, "HTTP/1.1 101")) {
        fclose($sock);
        e2e_fail("ws handshake not 101: " . $hs);
    }
    fwrite($sock, e2e_ws_binary_frame($flv));
    try {
        if ($during !== null) {
            $during();
        }
    } finally {
        usleep(300000);
        fclose($sock);
    }
}

/**
 * HTTP-FLV 拉流：curl 下载到文件，返回 [状态码, 字节数]。
 *
 * 拉流是持续 chunked 流，curl 在 -m 超时后退出（exit 28）属正常结束，
 * 只要 HTTP 状态码与下载字节数有效即返回。
 *
 * @param string $path 流路径
 * @param string $out 输出文件
 */
function e2e_pull_httpflv(string $path, string $out): array
{
    $url = "http://127.0.0.1:" . E2E_HTTP_PULL_PORT . $path . ".flv";
    $meta = E2E_WORK . "/pull_meta.txt";
    @unlink($meta);
    @unlink($out);
    $cmd = "curl --noproxy \"*\" -s -m 8 -o " . escapeshellarg($out)
        . " -w \"%{http_code} %{size_download}\" " . escapeshellarg($url) . " > " . escapeshellarg($meta);
    exec($cmd, $o, $code);
    $raw = trim((string)@file_get_contents($meta));
    $parts = explode(" ", $raw);
    return [(int)($parts[0] ?? 0), (int)($parts[1] ?? 0)];
}

/**
 * WS-FLV 拉流：WebSocket 握手后持续读二进制帧，直到超时或连接关闭。
 *
 * @param string $path 流路径
 * @param string $out 输出文件（拼接所有二进制帧）
 */
function e2e_pull_wsflv(string $path, string $out): array
{
    $sock = @stream_socket_client("tcp://127.0.0.1:" . E2E_HTTP_PULL_PORT, $errno, $errstr, 3);
    if ($sock === false) {
        e2e_fail("ws connect play failed: " . $errstr);
    }
    stream_set_timeout($sock, 3);
    $key = base64_encode(random_bytes(16));
    fwrite($sock, "GET {$path}.flv HTTP/1.1\r\n"
        . "Host: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
    $hs = "";
    while (!str_contains($hs, "\r\n\r\n")) {
        $chunk = fread($sock, 4096);
        if ($chunk === "" || $chunk === false) {
            fclose($sock);
            e2e_fail("ws handshake failed");
        }
        $hs .= $chunk;
    }
    if (!str_starts_with($hs, "HTTP/1.1 101")) {
        fclose($sock);
        e2e_fail("ws handshake not 101: " . $hs);
    }

    $buf = "";
    $deadline = microtime(true) + 6.0;
    while (microtime(true) < $deadline) {
        $frame = e2e_ws_read_frame($sock);
        if ($frame === null) {
            break;
        }
        $buf .= $frame;
    }
    fclose($sock);
    file_put_contents($out, $buf);
    return [200, strlen($buf)];
}

/**
 * 读取一个 WebSocket 帧（服务端帧无掩码），按需读满。
 *
 * @param resource $sock 连接
 * @return string|null 二进制载荷；连接关闭/超时/非二进制返回 null
 */
function e2e_ws_read_frame($sock): ?string
{
    $read = static function (int $n) use ($sock): string {
        $data = "";
        while (strlen($data) < $n) {
            $chunk = fread($sock, $n - strlen($data));
            if ($chunk === "" || $chunk === false) {
                return $data;
            }
            $data .= $chunk;
        }
        return $data;
    };
    $head = $read(2);
    if (strlen($head) < 2) {
        return null;
    }
    $opcode = ord($head[0]) & 0x0F;
    $len = ord($head[1]) & 0x7F;
    if ($len === 126) {
        $ext = $read(2);
        if (strlen($ext) < 2) return null;
        $len = unpack("n", $ext)[1];
    } elseif ($len === 127) {
        $ext = $read(8);
        if (strlen($ext) < 8) return null;
        $len = unpack("J", $ext)[1];
    }
    $payload = $len > 0 ? $read($len) : "";
    if (strlen($payload) < $len) {
        return null;
    }
    if ($opcode === 0x8) {
        return null; // close
    }
    return $opcode === 0x2 ? $payload : null; // 只收二进制帧
}

/**
 * RTMP 拉流：ffmpeg 从 play 端口拉流录制到 mp4。
 *
 * @param string $path 流路径
 * @param string $out 输出 mp4
 */
function e2e_pull_rtmp(string $path, string $out): void
{
    $url = "rtmp://127.0.0.1:" . E2E_RTMP_PULL_PORT . $path;
    $cmd = "ffmpeg -y -loglevel error -rw_timeout 30000000 -i " . escapeshellarg($url)
        . " -t 6 -c copy " . escapeshellarg($out) . " 2>&1";
    exec($cmd, $o, $code);
    if ($code !== 0) {
        e2e_fail("rtmp pull failed: " . implode("\n", $o));
    }
}

/**
 * ffprobe 解析文件轨道：返回 [codec_type => codec_name]。
 *
 * @param string $file 文件路径
 */
function e2e_probe(string $file): array
{
    $cmd = "ffprobe -v error -show_entries stream=codec_type,codec_name -of json " . escapeshellarg($file);
    exec($cmd . " 2>&1", $o, $code);
    if ($code !== 0) {
        return [];
    }
    $json = json_decode(implode("", $o), true);
    $tracks = [];
    foreach (($json["streams"] ?? []) as $s) {
        $tracks[$s["codec_type"]] = $s["codec_name"];
    }
    return $tracks;
}

/**
 * ffmpeg 全量解码，返回错误行数（0 = 可完整解码）。
 *
 * @param string $file 文件路径
 */
function e2e_decode_errors(string $file): int
{
    $cmd = "ffmpeg -v error -i " . escapeshellarg($file) . " -f null - 2>&1";
    exec($cmd, $o);
    return count(array_filter($o, fn($l) => trim($l) !== ""));
}

/**
 * 生成 FLV 样本文件（供 WS-FLV 推流使用）。
 *
 * @param array $spec 推流规格
 * @param string $out 输出文件
 */
function e2e_make_flv_sample(array $spec, string $out): void
{
    // 样本生成本地文件，不需要 -re 实时节奏
    $spec["_no_re"] = true;
    if (!is_dir(E2E_SAMPLE_DIR)) {
        @mkdir(E2E_SAMPLE_DIR, 0777, true);
    }
    // proc_open 不经过 shell，不能用 escapeshellarg（引号会成为文件名的一部分）
    $cmd = e2e_ffmpeg_push_cmd($spec, $out);
    $desc = [1 => ["file", E2E_LOG_DIR . "/ffmpeg_sample.log", "a"], 2 => ["file", E2E_LOG_DIR . "/ffmpeg_sample.log", "a"]];
    $p = proc_open($cmd, $desc, $pipes);
    if (!is_resource($p)) {
        e2e_fail("ffmpeg sample start failed");
    }
    $deadline = microtime(true) + (int)($spec["duration"] ?? 3) + 20;
    $st = proc_get_status($p);
    while ($st["running"] && microtime(true) < $deadline) {
        usleep(200000);
        $st = proc_get_status($p);
    }
    if ($st["running"]) {
        proc_terminate($p);
    }
    proc_close($p);
}

/**
 * control 注册表同步查询（admin 角色）。
 *
 * @param string $op 操作名
 * @param array $args 参数
 */
function e2e_reg_request(string $op, array $args = []): ?array
{
    $s = @fsockopen("127.0.0.1", E2E_CONTROL_PORT, $e, $es, 2);
    if ($s === false) {
        return null;
    }
    stream_set_timeout($s, 3);
    // control 对 admin 角色不回 hello 回复（只对 subscribe 推 notify.hello），
    // 直接发业务请求；control 按 op 前缀自动注册 admin 角色。
    fwrite($s, json_encode(array_merge(["mid" => 1, "op" => $op], $args)) . "\n");
    $deadline = microtime(true) + 3;
    while (microtime(true) < $deadline) {
        $line = fgets($s);
        if (!is_string($line)) break;
        $r = json_decode(trim($line), true);
        if (is_array($r) && !isset($r["op"]) && (int)($r["mid"] ?? -1) === 1) {
            fclose($s);
            return $r;
        }
    }
    fclose($s);
    return null;
}

/**
 * 从注册表回复中提取流路径列表。
 *
 * @param array|null $reply admin.list 回复
 */
function e2e_reg_stream_paths(?array $reply): array
{
    if ($reply === null) {
        return [];
    }
    return array_map(
        static fn($s) => is_array($s) ? (string)($s["publishStreamPath"] ?? "") : (string)$s,
        (array)($reply["streams"] ?? [])
    );
}
