<?php
// 查询示例拉流源状态
$sock = fsockopen('127.0.0.1', 18090, $e, $s, 2);
if (!$sock) { echo "control fail\n"; exit(1); }
stream_set_timeout($sock, 3);
fwrite($sock, json_encode(['mid' => 1, 'op' => 'admin.relay.list']) . "\n");
while (($line = fgets($sock)) !== false) {
    $msg = json_decode(trim($line), true);
    if (is_array($msg) && (int)($msg['mid'] ?? 0) === 1) {
        printf("%-16s %-8s %-10s %-6s %s\n", 'ID', 'TYPE', 'STATUS', 'VIDEO', 'AUDIO');
        foreach ($msg['sources'] ?? [] as $src) {
            if (str_starts_with($src['id'], 'demo_')) {
                printf("%-16s %-8s %-10s %-6s %s\n",
                    $src['id'], $src['type'], $src['status'],
                    $src['videoCodecName'] ?: '-', $src['audioCodecName'] ?: '-');
            }
        }
        break;
    }
}
fclose($sock);
