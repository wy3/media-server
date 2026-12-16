<?php

declare(strict_types=1);

/**
 * 本地 HTTP-FLV 源站（E2E 测试用远端源）。
 *
 * 按实时节奏把 FLV 文件以 video/x-flv 流式响应发出，模拟远端 HTTP-FLV 直播源。
 * 发送格式与 FlvPublisherStream 的解析状态机一致：
 *   1. 先单独发送 FLV header（9 字节）
 *   2. 之后逐条发送「4 字节 PreviousTagSize + 11 字节 tag 头 + tag 数据」
 *
 * 用法：php tests/e2e/lib/flv_origin.php <port> <flv文件> <流时长秒>
 */

if ($argc < 4) {
    fwrite(STDERR, "usage: php flv_origin.php <port> <flv> <duration>\n");
    exit(1);
}
$port = (int)$argv[1];
$file = $argv[2];
$duration = max(1.0, (float)$argv[3]);
if (!is_file($file)) {
    fwrite(STDERR, "flv not found: {$file}\n");
    exit(1);
}
$data = (string)file_get_contents($file);
$size = strlen($data);
if ($size < 13) {
    fwrite(STDERR, "flv too small: {$size}\n");
    exit(1);
}

// 解析 FLV：9 字节头（dataOffset=9）+ 4 字节 PreviousTagSize0 + 逐个 tag（11 字节头 + data + 4 字节 PreviousTagSize）
$header = substr($data, 0, 9);
$dataOffset = unpack("N", substr($data, 5, 4))[1];
$offset = $dataOffset + 4;
$tags = [];
while ($offset + 11 <= $size) {
    $tagSize = unpack("N", "\x00" . substr($data, $offset + 1, 3))[1];
    $total = 11 + $tagSize + 4;
    if ($offset + $total > $size) {
        break;
    }
    $tags[] = [
        "size" => 11 + $tagSize,
        "body" => substr($data, $offset, 11 + $tagSize),
    ];
    $offset += $total;
}
if ($tags === []) {
    fwrite(STDERR, "no flv tags parsed\n");
    exit(1);
}
$tagCount = count($tags);
$intervalUs = (int)round($duration / $tagCount * 1000000);
$intervalUs = max(1000, min(500000, $intervalUs));

$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}

while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 2);
    $req = "";
    while (!str_contains($req, "\r\n\r\n")) {
        $chunk = fread($conn, 4096);
        if ($chunk === "" || $chunk === false) {
            break;
        }
        $req .= $chunk;
        if (strlen($req) > 65536) {
            break;
        }
    }
    if (!str_starts_with($req, "GET ")) {
        fclose($conn);
        continue;
    }
    // 头与 tag 分开发送：FlvPublisherStream 读到 header 后会清空缓冲区
    // 先稍作延迟：relay 收到首个数据块前需完成 control 的异步 publish.req，
    // 否则早期数据会被 isRegistered() 门控丢弃导致 FLV 解析错位。
    // 真实直播源从收到请求到开始推流也有建连/鉴权开销，不会瞬间灌数据。
    usleep(300000);
    $head = "HTTP/1.1 200 OK\r\nContent-Type: video/x-flv\r\nConnection: close\r\n\r\n";
    if (@fwrite($conn, $head . $header) === false) {
        fclose($conn);
        continue;
    }
    $alive = true;
    // 循环发送同一份 FLV 样本，模拟持续直播源（不因样本结束而断连）。
    // 每轮从头开始会重新发出 avcC/AAC 序列头，与真实直播源每个 GOP 重发一致。
    // 时间戳按轮次累加，避免循环边界 DTS 回退（真实直播源时间戳持续递增）。
    $round = 0;
    $sampleMs = (int)round($duration * 1000);
    while ($alive) {
        foreach ($tags as $tag) {
            $body = $tag['body'];
            if ($round > 0 && strlen($body) >= 8) {
                $ts = (ord($body[4]) << 16) | (ord($body[5]) << 8) | ord($body[6]);
                $ts |= (ord($body[7]) << 24);
                $ts += $round * $sampleMs;
                $body[4] = chr(($ts >> 16) & 0xFF);
                $body[5] = chr(($ts >> 8) & 0xFF);
                $body[6] = chr($ts & 0xFF);
                $body[7] = chr(($ts >> 24) & 0xFF);
            }
            // PreviousTagSize(4) + tag 头(11) + tag 数据，一次发出
            $packet = pack("N", $tag["size"]) . $body;
            if (@fwrite($conn, $packet) === false) {
                $alive = false;
                break;
            }
            usleep($intervalUs);
        }
        $round++;
    }
    fclose($conn);
}
