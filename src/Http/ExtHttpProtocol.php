<?php

declare(strict_types=1);

namespace MediaServer\Http;


use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Websocket;

class ExtHttpProtocol extends Http
{
    /** HTTP 头最大长度，与 Workerman v5 Http 协议保持一致（字节）。 */
    protected const MAX_HEADER_LENGTH = 16384;

    /**
     * 识别一个 HTTP 包的长度。
     *
     * 除自定义扩展外完全交回 Workerman v5 父类处理：
     *   - WebSocket 自动升级；
     *   - POST chunked 流式 body。
     *
     * POST chunked 只返回 header 长度，让 header 先经 decode 生成带 bodyStream 的
     * StreamRequest；后续到达的字节在 body 阶段直接喂给该 stream，不再形成 HTTP 包。
     */
    public static function input(string $recv_buffer, TcpConnection $connection): int
    {
        // body 阶段：chunked 字节直接喂给 Request 携带的 bodyStream
        $bodyStream = $connection->context->bodyStream ?? null;
        if ($bodyStream !== null) {
            if (!$bodyStream->isEnded()) {
                $consumed = $bodyStream->feed($recv_buffer);
                if ($consumed > 0) {
                    $connection->consumeRecvBuffer($consumed);
                }
            }
            if ($bodyStream->isEnded()) {
                unset($connection->context->bodyStream);
            }
            return 0;
        }

        $crlfPos = \strpos($recv_buffer, "\r\n\r\n");
        if (false === $crlfPos) {
            if (\strlen($recv_buffer) >= self::MAX_HEADER_LENGTH) {
                $connection->end("HTTP/1.1 431 Request Header Fields Too Large\r\nConnection: close\r\n\r\n", true);
            }
            return 0;
        }
        if ($crlfPos >= self::MAX_HEADER_LENGTH) {
            $connection->end("HTTP/1.1 431 Request Header Fields Too Large\r\nConnection: close\r\n\r\n", true);
            return 0;
        }

        $header = \substr($recv_buffer, 0, $crlfPos);

        if (\preg_match('~\r\nUpgrade[ \t]*:[ \t]*websocket[ \t]*(?:\r\n|\z)~i', $header . "\r\n")) {
            $connection->protocol = Websocket::class;
            return Websocket::input($recv_buffer, $connection);
        }

        $headers = self::parseHeaders($recv_buffer, $crlfPos, $connection);
        if ($headers === null) {
            return 0;
        }

        $method = $headers['_method'][0];
        if ($method !== 'POST' || !isset($headers['transfer-encoding'])) {
            return parent::input($recv_buffer, $connection);
        }

        // POST chunked：只返回 header 长度，body 字节延后到 input() 的 body 阶段。
        // bodyStream 挂在 connection->context 上：input() 每次都会执行，即使
        // Workerman v5 命中 Request 缓存也不会丢失流式 body。
        if (
            isset($headers['content-length'])
            || \count($headers['transfer-encoding']) !== 1
            || \strtolower($headers['transfer-encoding'][0]) !== 'chunked'
        ) {
            $connection->end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n", true);
            return 0;
        }

        $connection->context ??= new \stdClass();
        $connection->context->bodyStream = new RequestBodyStream(null, $connection->maxPackageSize);

        return $crlfPos + 4;
    }

    /**
     * 确保 POST chunked 请求在当前连接上有独立的 bodyStream。
     *
     * Workerman v5 的 Request 缓存可能跳过 ExtHttpProtocol::decode()，此时
     * StreamRequest 会带着旧连接的 bodyStream；这里按当前连接重建并绑定。
     */
    public static function ensureRequestBodyStream(Request $request, TcpConnection $connection): void
    {
        if (
            !$request instanceof StreamRequest
            || $request->method() !== 'POST'
            || \preg_match('~\r\nTransfer-Encoding[ \t]*:~i', $request->rawHead()) !== 1
        ) {
            return;
        }

        $bodyStream = $connection->context->bodyStream ?? null;
        if (!$bodyStream instanceof RequestBodyStream) {
            $bodyStream = new RequestBodyStream(null, $connection->maxPackageSize);
            $connection->context ??= new \stdClass();
            $connection->context->bodyStream = $bodyStream;
        }
        $request->bodyStream = $bodyStream;
        $bodyStream->setRequest($request);
    }

    /**
     * 连接关闭时结束流式 body，触发 publisher 清理。
     *
     * @param TcpConnection $connection
     */
    public static function onClose(TcpConnection $connection): void
    {
        $bodyStream = $connection->context->bodyStream ?? null;
        if ($bodyStream instanceof RequestBodyStream && !$bodyStream->isEnded()) {
            $bodyStream->fail(new \RuntimeException('Connection closed while reading chunked body.'));
        }
        unset($connection->context->bodyStream);
    }

    /**
     * 按 Workerman v5 Http 的规则解析请求行与头部。
     *
     * @return array<string, list<string>>|null 头名小写、值为数组；请求方法放在 _method；校验失败返回 null
     */
    private static function parseHeaders(string $buffer, int $crlfPos, TcpConnection $connection): ?array
    {
        $header = \substr($buffer, 0, $crlfPos + 4);
        $firstLineEnd = \strpos($header, "\r\n");
        if ($firstLineEnd === false || !\preg_match(
            '~^(?-i:GET|POST|OPTIONS|HEAD|DELETE|PUT|PATCH) /[^\x00-\x20\x7f]* (?-i:HTTP)/1\.(?<minor>[0-9])$~',
            \substr($header, 0, $firstLineEnd),
            $matches
        )) {
            $connection->end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n", true);
            return null;
        }

        $headers = ['_method' => [\explode(' ', $matches[0], 2)[0]]];
        $headerBody = \substr($header, $firstLineEnd + 2, $crlfPos - $firstLineEnd - 2);
        foreach (\explode("\r\n", $headerBody) as $line) {
            if ($line === '') {
                continue;
            }
            $parts = \explode(':', $line, 2);
            if (!isset($parts[1]) || !\preg_match('/^[a-zA-Z0-9!#$%&\'*+\-.^_`|~]+$/', $parts[0])) {
                $connection->end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n", true);
                return null;
            }
            $headers[\strtolower($parts[0])][] = \trim($parts[1], " \t");
        }

        $hostCount = \count($headers['host'] ?? []);
        if ($hostCount > 1 || ((int)$matches['minor'] > 0 && $hostCount === 0)) {
            $connection->end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n", true);
            return null;
        }
        if ($hostCount === 1 && !\preg_match('/^(?:\[[^\]\r\n]+\]|[^\s:\/\[\]\r\n]+)(?::[0-9]+)?$/', $headers['host'][0])) {
            $connection->end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n", true);
            return null;
        }

        return $headers;
    }

    /**
     * header 阶段构造 Request；POST chunked 时构造带 bodyStream 的 StreamRequest。
     */
    public static function decode(string $recv_buffer, TcpConnection $connection): mixed
    {
        $bodyStream = $connection->context->bodyStream ?? null;
        if ($bodyStream instanceof RequestBodyStream) {
            $request = new StreamRequest($recv_buffer);
            $request->connection = $connection;
            $request->bodyStream = $bodyStream;
            $bodyStream->setRequest($request);
            return $request;
        }

        return parent::decode($recv_buffer, $connection);
    }
}
