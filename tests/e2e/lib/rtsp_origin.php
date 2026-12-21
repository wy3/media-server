<?php

declare(strict_types=1);

/**
 * 本地 RTSP 源站（E2E 测试用假摄像头）。
 *
 * 实现 RTSP over TCP 的 interleaved 模式：
 *   OPTIONS → DESCRIBE（返回 SDP）→ SETUP → PLAY → 持续发送交织 RTP 包
 * 支持 Digest 认证（固定 nonce），样本由 ffmpeg 生成的 H.264+AAC 裸流驱动。
 *
 * 用法：php tests/e2e/lib/rtsp_origin.php <port> <视频文件> <aac文件> <流时长秒> [h264|h265]
 *   视频文件：h264 = Annex-B .h264；h265 = Annex-B .h265（均含 VPS/SPS/PPS/IDR）
 */

if ($argc < 5) {
    fwrite(STDERR, "usage: php rtsp_origin.php <port> <video> <aac> <duration> [h264|h265]\n");
    exit(1);
}
$port = (int)$argv[1];
$videoFile = $argv[2];
$aacFile = $argv[3];
$duration = max(1.0, (float)$argv[4]);
$codec = strtolower($argv[5] ?? 'h264');
if (!in_array($codec, ['h264', 'h265'], true)) {
    fwrite(STDERR, "codec must be h264 or h265\n");
    exit(1);
}
$isHevc = $codec === 'h265';

if (!is_file($videoFile) || !is_file($aacFile)) {
    fwrite(STDERR, "sample not found\n");
    exit(1);
}

// 解析视频 Annex-B：收集参数集与 IDR 帧数据
$videoData = (string)file_get_contents($videoFile);
$vps = $sps = $pps = '';
$idrNalus = [];
$i = 0;
$len = strlen($videoData);
while ($i + 3 <= $len) {
    $start = 0;
    if (substr($videoData, $i, 4) === "\x00\x00\x00\x01") {
        $start = 4;
    } elseif (substr($videoData, $i, 3) === "\x00\x00\x01") {
        $start = 3;
    }
    if ($start === 0) {
        $i++;
        continue;
    }
    $i += $start;
    $next = strpos($videoData, "\x00\x00\x01", $i);
    if ($next === false) {
        $next = $len;
    }
    $nalu = substr($videoData, $i, $next - $i);
    if ($isHevc) {
        $type = (ord($nalu[0]) >> 1) & 0x3f;
        if ($type === 32 && $vps === '') {
            $vps = $nalu;
        } elseif ($type === 33 && $sps === '') {
            $sps = $nalu;
        } elseif ($type === 34 && $pps === '') {
            $pps = $nalu;
        } elseif (in_array($type, [19, 20, 21], true)) {
            $idrNalus[] = $nalu;
        }
    } else {
        $type = ord($nalu[0]) & 0x1f;
        if ($type === 7) {
            $sps = $nalu;
        } elseif ($type === 8) {
            $pps = $nalu;
        } elseif ($type === 5) {
            $idrNalus[] = $nalu;
        }
    }
    $i = $next;
}
if ($sps === '' || $pps === '' || $idrNalus === []) {
    fwrite(STDERR, "video sample missing parameter sets/idr\n");
    exit(1);
}
if ($isHevc && $vps === '') {
    fwrite(STDERR, "h265 sample missing vps\n");
    exit(1);
}

// AAC：raw 帧序列（ADTS 已由 ffmpeg -f adts 输出，这里按帧切分）
$aacRaw = parseAdtsFrames((string)file_get_contents($aacFile));
if ($aacRaw === []) {
    fwrite(STDERR, "aac sample has no frames\n");
    exit(1);
}

$spsB64 = base64_encode($sps);
$ppsB64 = base64_encode($pps);
if ($isHevc) {
    $vpsB64 = base64_encode($vps);
    // H.265：PT=98，rtpmap codec=H265，三个独立 sprop 属性
    $sdp = "v=0\r\n"
        . "o=- 0 0 IN IP4 127.0.0.1\r\n"
        . "s=MediaServer RTSP Origin\r\n"
        . "m=video 0 RTP/AVP 98\r\n"
        . "a=rtpmap:98 H265/90000\r\n"
        . "a=control:trackID=1\r\n"
        . "a=fmtp:98 profile-id=1; level-id=93; sprop-vps={$vpsB64}; sprop-sps={$spsB64}; sprop-pps={$ppsB64}\r\n";
    $videoPt = 98;
} else {
    $sdp = "v=0\r\n"
        . "o=- 0 0 IN IP4 127.0.0.1\r\n"
        . "s=MediaServer RTSP Origin\r\n"
        . "m=video 0 RTP/AVP 96\r\n"
        . "a=rtpmap:96 H264/90000\r\n"
        . "a=control:trackID=1\r\n"
        . "a=fmtp:96 packetization-mode=1; sprop-parameter-sets={$spsB64},{$ppsB64}\r\n";
    $videoPt = 96;
}
// AAC-hbr（RFC 3640）：fmtp 声明 AU 头位域宽度，与 MediaMTX/摄像头一致
$sdp .= "m=audio 0 RTP/AVP 97\r\n"
    . "a=rtpmap:97 mpeg4-generic/48000/2\r\n"
    . "a=control:trackID=2\r\n"
    . "a=fmtp:97 streamtype=5; profile-level-id=1; mode=AAC-hbr; config=1210; sizelength=13; indexlength=3; indexdeltalength=3;\r\n";

$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}

/**
 * 构造 RTP 包（interleaved 载荷）。
 *
 * @param int $pt 负载类型
 * @param int $seq 序号
 * @param int $ts 90kHz 时间戳
 * @param string $payload 载荷
 * @return string 完整包（含 $ 交织头）
 */
function rtspInterleaved(int $channel, int $pt, int $seq, int $ts, string $payload, bool $marker = false): string
{
    $b0 = (2 << 6);
    $b1 = ($pt & 0x7f) | ($marker ? 0x80 : 0);
    $rtp = chr($b0) . chr($b1) . chr(($seq >> 8) & 0xff) . chr($seq & 0xff)
        . chr(($ts >> 24) & 0xff) . chr(($ts >> 16) & 0xff) . chr(($ts >> 8) & 0xff) . chr($ts & 0xff)
        . str_repeat("\x00", 4) . $payload;
    return '$' . chr($channel) . chr((strlen($rtp) >> 8) & 0xff) . chr(strlen($rtp) & 0xff) . $rtp;
}

/**
 * 解析 ADTS 帧序列为 raw AAC 帧列表。
 *
 * @param string $data ADTS 字节流
 * @return list<string> raw AAC 帧（不含 ADTS 头）
 */
function parseAdtsFrames(string $data): array
{
    $out = [];
    $pos = 0;
    $len = strlen($data);
    while ($pos + 7 <= $len) {
        $b0 = ord($data[$pos]);
        $b1 = ord($data[$pos + 1]);
        $syncOk = ($b0 === 0xff) && (($b1 & 0xf0) === 0xf0);
        if (!$syncOk) {
            $pos++;
            continue;
        }
        $b3 = ord($data[$pos + 3]);
        $b4 = ord($data[$pos + 4]);
        $b5 = ord($data[$pos + 5]);
        $frameLen = (($b3 & 0x03) * 4096) + ($b4 * 8) + ($b5 >> 5);
        if ($frameLen <= 7 || $pos + $frameLen > $len) {
            break;
        }
        $out[] = substr($data, $pos + 7, $frameLen - 7);
        $pos += $frameLen;
    }
    return $out;
}

/**
 * 构造 FU-A 分片载荷。
 *
 * H.264：FU Indicator(1B) + FU Header(1B) + 分片数据，NALU 头 1 字节
 * H.265：FU Indicator(2B) + FU Header(1B) + 分片数据，NALU 头 2 字节
 *
 * @param string $nalu NALU 字节（含 NALU 头）
 * @param bool $hevc 是否 H.265
 * @return list<string> 分片载荷列表
 */
function fuFragments(string $nalu, bool $hevc = false): array
{
    $out = [];
    $headerLen = $hevc ? 2 : 1;
    if ($hevc) {
        $type = (ord($nalu[0]) >> 1) & 0x3f;
        $layerId = ((ord($nalu[0]) & 0x03) << 5) | (ord($nalu[1]) >> 3);
        $temporalId = ord($nalu[1]) & 0x07;
    } else {
        $type = ord($nalu[0]) & 0x1f;
        $nri = (ord($nalu[0]) >> 5) & 0x03;
    }
    $body = substr($nalu, $headerLen);
    $chunkSize = 1400;
    $offset = 0;
    $first = true;
    while ($offset < strlen($body)) {
        $chunk = substr($body, $offset, $chunkSize);
        $last = ($offset + $chunkSize >= strlen($body));
        if ($hevc) {
            // FU Indicator(2B)：F(1)+type(6)=49+layer(6)+temporal(3)
            $fuIndicator = chr(($type === 0 ? 0 : 0) | (49 << 1) | ($layerId >> 5))
                . chr((($layerId & 0x1f) << 3) | $temporalId);
            $fuHeader = chr(($first ? 0x80 : 0) | ($last ? 0x40 : 0) | $type);
        } else {
            $fuIndicator = chr(($nri << 5) | 28);
            $fuHeader = chr(($first ? 0x80 : 0) | ($last ? 0x40 : 0) | $type);
        }
        $out[] = $fuIndicator . $fuHeader . $chunk;
        $offset += $chunkSize;
        $first = false;
    }
    return $out;
}

while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) {
        continue;
    }
    stream_set_blocking($conn, false);

    $authed = false;
    $playing = false;
    $seq = 1;
    $ts = 0;       // 视频 RTP 时间戳（90kHz）
    $audioTs = 0;  // 音频 RTP 时间戳（48kHz 采样数，与视频时间轴独立）
    $buffer = '';
    $idrIndex = 0;
    $aacIndex = 0;
    $lastSend = microtime(true);

    while (true) {
        $read = [$conn];
        $write = null;
        $except = null;
        $n = @stream_select($read, $write, $except, 0, 20000);
        if ($n === false) {
            break;
        }

        if ($n > 0) {
            $chunk = fread($conn, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
            // 逐条处理请求（按空行分隔）
            while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
                $request = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 4);
                $lines = explode("\r\n", $request);
                $status = explode(' ', array_shift($lines) ?? '', 3);
                $method = strtoupper($status[0] ?? '');
                $headers = [];
                foreach ($lines as $line) {
                    $p = strpos($line, ':');
                    if ($p !== false) {
                        $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                    }
                }

                if ($method === 'OPTIONS') {
                    $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nPublic: OPTIONS, DESCRIBE, SETUP, PLAY, TEARDOWN\r\n\r\n";
                } elseif ($method === 'DESCRIBE') {
                    if (!$authed && isset($headers['authorization'])) {
                        $authed = true;
                        $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nContent-Type: application/sdp\r\nContent-Length: " . strlen($sdp) . "\r\n\r\n{$sdp}";
                    } elseif (!$authed) {
                        $resp = "RTSP/1.0 401 Unauthorized\r\nCSeq: {$headers['cseq']}\r\nWWW-Authenticate: Digest realm=\"test@host\", nonce=\"fixednonce\"\r\n\r\n";
                    } else {
                        $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nContent-Type: application/sdp\r\nContent-Length: " . strlen($sdp) . "\r\n\r\n{$sdp}";
                    }
                } elseif ($method === 'SETUP') {
                    $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nSession: 12345678;timeout=60\r\n\r\n";
                } elseif ($method === 'PLAY') {
                    $playing = true;
                    $lastSend = microtime(true);
                    $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nSession: 12345678\r\n\r\n";
                } elseif ($method === 'TEARDOWN') {
                    $resp = "RTSP/1.0 200 OK\r\nCSeq: {$headers['cseq']}\r\nSession: 12345678\r\n\r\n";
                    fwrite($conn, $resp);
                    break 2;
                } else {
                    $resp = "RTSP/1.0 405 Method Not Allowed\r\nCSeq: {$headers['cseq']}\r\n\r\n";
                }
                fwrite($conn, $resp);
            }
        }

        if (!$playing) {
            continue;
        }

        // 按 40ms 节奏发送一帧视频 + 一帧音频（25fps 视频 + 21ms 音频）
        $now = microtime(true);
        if (($now - $lastSend) < 0.2) {
            continue;
        }
        $lastSend = $now;

        // 视频：每 200ms 发一个 IDR（5fps 全 IDR 流，降低 shm 压力），
        // 参数集每个 GOP 重发，FU-A 分片完整重组为一个视频帧。
        $idr = $idrNalus[$idrIndex % count($idrNalus)];
        $idrIndex++;
        // 参数集与 IDR 同属一个访问单元（同一 RTP 时间戳），仅最后一个包置 marker=1
        $paramSets = $isHevc ? [$vps, $sps, $pps] : [$sps, $pps];
        $packets = [];
        foreach ($paramSets as $paramSet) {
            $packets[] = $paramSet;
        }
        foreach (fuFragments($idr, $isHevc) as $frag) {
            $packets[] = $frag;
        }
        $lastIndex = count($packets) - 1;
        foreach ($packets as $i => $payload) {
            fwrite($conn, rtspInterleaved(0, $videoPt, $seq, $ts, $payload, $i === $lastIndex));
            $seq = ($seq + 1) % 65536;
        }
        $ts += 18000; // 200ms @ 90kHz

        // 音频：AAC raw 帧（RFC 3640 AAC-hbr：AU-headers-length(位) + 位域 AU 头 + AU 数据）
        // 单个 AU：AU 头 = AU-size(13 位) + AU-Index(3 位) = 2 字节；AU-headers-length = 16 位
        $raw = $aacRaw[$aacIndex % count($aacRaw)];
        $aacIndex++;
        $auSize = strlen($raw);
        $auHeader = (($auSize & 0x1fff) << 3); // AU-Index = 0
        $auPayload = pack('n', 16) . pack('n', $auHeader) . $raw;
        fwrite($conn, rtspInterleaved(1, 97, $seq, $audioTs, $auPayload));
        $seq = ($seq + 1) % 65536;
        $audioTs += 1024; // 1024 采样 @48kHz ≈ 21.33ms（取整采样）
    }
    fclose($conn);
}
