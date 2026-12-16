<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Hls;

/**
 * m3u8 解析器（首版只输出单码率 media playlist 或第一个 variant）。
 */
final class M3u8Parser
{
    /**
     * @return array{variant:string,segments:list<array{uri:string,duration:float}>,sequence:int,targetDuration:int,endList:bool}
     */
    public static function parse(string $body, string $baseUrl): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $body) ?: [];
        $targetDuration = 2;
        $sequence = 0;
        $endList = false;
        $duration = 0.0;
        $variant = '';
        $inStreamInf = false;
        $segments = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#EXT-X-TARGETDURATION:')) {
                $targetDuration = max(1, (int)substr($line, strlen('#EXT-X-TARGETDURATION:')));
                continue;
            }
            if (str_starts_with($line, '#EXT-X-MEDIA-SEQUENCE:')) {
                $sequence = max(0, (int)substr($line, strlen('#EXT-X-MEDIA-SEQUENCE:')));
                continue;
            }
            if ($line === '#EXT-X-ENDLIST') {
                $endList = true;
                continue;
            }
            if (str_starts_with($line, '#EXTINF:')) {
                $duration = (float)substr($line, strlen('#EXTINF:'));
                continue;
            }
            if (str_starts_with($line, '#EXT-X-STREAM-INF:')) {
                $inStreamInf = true;
                continue;
            }
            if ($line === '#EXT-X-I-FRAME-STREAM-INF' || str_starts_with($line, '#EXT-X-I-FRAME-STREAM-INF:')) {
                $inStreamInf = false;
                continue;
            }
            if (str_starts_with($line, '#')) {
                if (str_contains($line, '#EXT-X-KEY:METHOD=')
                    && !str_contains($line, 'METHOD=NONE')) {
                    throw new \RuntimeException('encrypted HLS is not supported');
                }
                continue;
            }
            // STREAM-INF 后第一个非注释行即 variant URI；master 中只取第一个。
            if ($inStreamInf) {
                if ($variant === '') {
                    $variant = self::resolve($baseUrl, $line);
                }
                $inStreamInf = false;
                continue;
            }
            if ($duration > 0) {
                $segments[] = [
                    'uri' => self::resolve($baseUrl, $line),
                    'duration' => $duration,
                    'sequence' => $sequence + count($segments),
                ];
                $duration = 0.0;
            }
        }

        return [
            'variant' => $variant,
            'segments' => $segments,
            'sequence' => $sequence,
            'targetDuration' => $targetDuration,
            'endList' => $endList,
        ];
    }

    private static function resolve(string $base, string $ref): string
    {
        if (preg_match('~^https?://~i', $ref)) {
            return $ref;
        }
        $parts = parse_url($base);
        if (!is_array($parts)) {
            return $ref;
        }
        $scheme = (string)($parts['scheme'] ?? 'http');
        $host = (string)($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = (string)($parts['path'] ?? '/');
        if (str_starts_with($ref, '/')) {
            return $scheme . '://' . $host . $port . $ref;
        }
        $dir = substr($path, 0, (int)strrpos($path, '/') + 1);
        return $scheme . '://' . $host . $port . $dir . $ref;
    }
}

