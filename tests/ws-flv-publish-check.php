<?php

declare(strict_types=1);

/**
 * WS-FLV 推流验证脚本。
 *
 * 手工完成 WebSocket 握手，把本地 FLV 样本以一个二进制帧推到 ingest 的
 * WS-FLV 入口，然后查询 control 注册表确认流已注册。
 *
 * 用法：
 *   php tests/ws-flv-publish-check.php [flv文件] [端口]
 */

$flvFile = $argv[1] ?? __DIR__ . '/tmp/cross_3_h264.flv';
$port = (int)($argv[2] ?? 18081);
$host = '127.0.0.1';
$stream = 'wsflv_check_' . getmypid();

if (!is_file($flvFile)) {
    fwrite(STDERR, "FLV 样本不存在: {$flvFile}\n");
    exit(1);
}
$flv = file_get_contents($flvFile);
if ($flv === false || strlen($flv) < 9) {
    fwrite(STDERR, "FLV 样本读取失败或过短\n");
    exit(1);
}

$key = base64_encode(random_bytes(16));
$path = "/live/{$stream}.flv";

$sock = stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3);
if ($sock === false) {
    fwrite(STDERR, "连接 ingest 失败: {$errstr} ({$errno})\n");
    exit(1);
}
stream_set_timeout($sock, 3);

$request = "GET {$path} HTTP/1.1\r\n"
    . "Host: {$host}:{$port}\r\n"
    . "Upgrade: websocket\r\n"
    . "Connection: Upgrade\r\n"
    . "Sec-WebSocket-Key: {$key}\r\n"
    . "Sec-WebSocket-Version: 13\r\n\r\n";
fwrite($sock, $request);

$handshake = '';
while (!str_contains($handshake, "\r\n\r\n")) {
    $chunk = fread($sock, 1024);
    if ($chunk === '' || $chunk === false) {
        fwrite(STDERR, "WebSocket 握手失败\n");
        exit(1);
    }
    $handshake .= $chunk;
}
if (!str_starts_with($handshake, 'HTTP/1.1 101')) {
    fwrite(STDERR, "WebSocket 握手未返回 101:\n{$handshake}\n");
    exit(1);
}
echo "WebSocket 握手成功\n";

/**
 * 构造一个客户端掩码二进制 WebSocket 帧。
 */
function wsBinaryFrame(string $payload): string
{
    $len = strlen($payload);
    $head = "\x82"; // FIN + binary opcode
    if ($len < 126) {
        $head .= chr(0x80 | $len);
    } elseif ($len < 65536) {
        $head .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $head .= chr(0x80 | 127) . pack('J', $len);
    }
    $mask = random_bytes(4);
    $masked = $payload ^ str_repeat($mask, (int)ceil($len / 4));
    return $head . $mask . substr($masked, 0, $len);
}

fwrite($sock, wsBinaryFrame($flv));
echo "已发送 FLV 样本 " . strlen($flv) . " 字节，路径 /live/{$stream}\n";

usleep(300000);

// 查询 control（18090）注册表确认流已注册。
$ctl = stream_socket_client("tcp://{$host}:18090", $errno, $errstr, 3);
if ($ctl === false) {
    fwrite(STDERR, "无法连接 control 注册表确认结果: {$errstr}\n");
    fclose($sock);
    exit(1);
}
stream_set_timeout($ctl, 3);
fwrite($ctl, json_encode(['mid' => 0, 'op' => 'hello', 'role' => 'admin']) . "\n");
fgets($ctl);
fwrite($ctl, json_encode(['mid' => 1, 'op' => 'admin.list']) . "\n");
$reply = fgets($ctl);
fclose($ctl);

$ok = false;
if ($reply !== false) {
    $data = json_decode(trim($reply), true);
    $paths = array_map(
        static fn($s) => is_array($s) ? (string)($s['publishStreamPath'] ?? '') : (string)$s,
        (array)($data['paths'] ?? [])
    );
    $streams = (array)($data['streams'] ?? []);
    foreach ($streams as $s) {
        $p = (string)($s['publishStreamPath'] ?? '');
        if ($p !== '' && $p[0] !== '/') { $p = '/' . $p; }
        if ($p === '/live/' . $stream) { $ok = true; }
    }
    if (!$ok) {
        foreach ($paths as $p) {
            if ($p !== '' && $p[0] !== '/') { $p = '/' . $p; }
            if ($p === '/live/' . $stream) { $ok = true; }
        }
    }
}

fclose($sock);
if ($ok) {
    echo "验证成功：流 /live/{$stream} 已注册\n";
    exit(0);
}
fwrite(STDERR, "验证失败：注册表中未找到 /live/{$stream}\n");
fwrite(STDERR, "回复: {$reply}\n");
exit(1);
