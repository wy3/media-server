<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Rtsp;

use Evenement\EventEmitter;
use Workerman\Connection\AsyncTcpConnection;

/**
 * RTSP 信令客户端：OPTIONS → DESCRIBE → SETUP → PLAY，SDP 解析，Digest 认证，
 * interleaved TCP 模式下的二进制交织帧收发。
 *
 * 传输固定为 TCP 交织：单条连接同时承载信令文本与 RTP/RTCP 二进制包，
 * 无需独立 UDP socket。代理场景走 AsyncTcpConnection::proxyHttp CONNECT 隧道。
 *
 * 事件：
 *  - sdp：SDP 解析完成（轨道列表）
 *  - rtp：收到 RTP 包（channel 0/1）
 *  - error：连接/信令失败
 *  - close：连接关闭
 */
final class RtspClient extends EventEmitter
{
    /** 连接建立超时（秒） */
    private const CONNECT_TIMEOUT = 5.0;

    /** 读静默超时（秒）：无任何数据（信令或 RTP）即断线 */
    private const READ_TIMEOUT = 15.0;

    /** @var AsyncTcpConnection|null */
    private ?AsyncTcpConnection $conn = null;

    /** @var string 接收缓冲：信令文本与交织二进制混流 */
    private string $buffer = '';

    /** @var bool 是否已收到 PLAY 成功响应 */
    private bool $playing = false;

    /** @var bool 是否已停止 */
    private bool $stopped = false;

    /** @var int 当前 CSeq */
    private int $cseq = 0;

    /** @var string 当前等待响应的请求方法 */
    private string $pendingMethod = '';

    /** @var array<int, array<string, mixed>> SDP 解析出的轨道 */
    private array $tracks = [];

    /** @var string Session ID（SETUP 响应里取得） */
    private string $sessionId = '';

    /** @var string DESCRIBE 响应的 Content-Base，用于拼接相对 control URI */
    private string $contentBase = '';

    /** @var string 当前等待响应的请求 URI（认证重试必须重发被拒绝的方法+URI） */
    private string $pendingUri = '';

    /** @var string 请求 URI（DESCRIBE/SETUP/PLAY 共用，绝对 URL） */
    private string $requestUri = '';

    /** @var string Digest 认证凭据（user:pass），空=无认证 */
    private string $credentials = '';

    /** Digest 认证质询缓存（含 server 一次性 nonce，后续请求必须按 method+uri 重算） */
    /**
     * @var array{
     *     realm: string,
     *     nonce: string,
     *     algorithm: string,
     *     qop: string,
     *     opaque: string|null,
     *     cnonce: string,
     *     nc: int,
     *     ha1: string,
     *     username: string
     * }|null
     */
    private ?array $digestChallenge = null;

    /** @var array<string, true> 本次连接已尝试过的认证方案，避免对同一失败请求无限重试 */
    private array $triedAuthSchemes = [];

    /** @var string 当前认证质询所属方案（digest / basic） */
    private string $authScheme = '';

    /** @var string 最近一次 SETUP 的 Transport 头，认证重试时复用 */
    private string $lastSetupTransport = '';

    /** @var float 最后活动时间 */
    private float $lastActivity = 0.0;

    /** @var int 超时扫描定时器 id */
    private int $timer = 0;

    /** @var int 会话保活定时器 id */
    private int $keepaliveTimer = 0;

    /** @var float 服务端声明的会话超时（秒），来自 SETUP 响应 Session 头的 timeout 参数，缺省 60 */
    private float $sessionTimeout = 60.0;

    public function __construct(
        private readonly string $url,
        private readonly array $headers = [],
        private readonly string $proxyUrl = ''
    ) {
    }

    /**
     * 设置 Digest 认证凭据（URL 中的 user:pass）。
     *
     * @param string $credentials user:pass
     */
    public function setCredentials(string $credentials): void
    {
        $this->credentials = $credentials;
    }

    /**
     * 开始连接并完成信令握手。
     *
     * @param callable|null $onReady 握手完成（PLAY 成功）回调
     */
    public function start(?callable $onReady = null): void
    {
        $parts = parse_url($this->url);
        if (!is_array($parts) || !isset($parts['host'])) {
            $this->fail('bad url');
            return;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? 'rtsp'));
        if ($scheme !== 'rtsp') {
            $this->fail('unsupported scheme');
            return;
        }
        $host = (string)$parts['host'];
        $port = (int)($parts['port'] ?? 554);
        $path = (string)($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        // 标准 RTSP 请求行使用绝对 URL（gortsplib/MediaMTX 等要求；
        // 相对路径会被静默拒绝）。Digest 的 uri 字段也使用同一值。
        $this->requestUri = $scheme . '://' . $host . ':' . $port . $path;

        $conn = new AsyncTcpConnection("tcp://{$host}:{$port}");
        $this->conn = $conn;
        $this->lastActivity = microtime(true);

        $proxy = $this->proxyUrl !== '' ? parse_url($this->proxyUrl) : false;
        if (is_array($proxy) && isset($proxy['host'])) {
            $conn->proxyHttp = (string)$proxy['host'] . ':' . (int)($proxy['port'] ?? 80);
            if (isset($proxy['user'])) {
                $conn->proxyAuthorization = 'Basic ' . base64_encode(
                    rawurldecode((string)$proxy['user']) . ':' . rawurldecode((string)($proxy['pass'] ?? ''))
                );
            }
        }

        $conn->onConnect = function (AsyncTcpConnection $conn): void {
            // 信令握手：先 OPTIONS，收到响应后再 DESCRIBE（避免响应与请求错位）
            $this->sendRequest('OPTIONS', $this->requestUri);
        };
        $conn->onMessage = function (AsyncTcpConnection $conn, string $data) use ($onReady): void {
            if ($this->stopped) {
                return;
            }
            $this->lastActivity = microtime(true);
            $this->buffer .= $data;
            $this->drainBuffer($onReady);
        };
        $conn->onError = function (AsyncTcpConnection $conn, int $code, string $msg): void {
            $this->fail('connect error ' . $code . ': ' . $msg);
        };
        $conn->onClose = function (?AsyncTcpConnection $closedConn = null) use ($conn): void {
            if (!$this->stopped && $this->conn === $conn) {
                // 服务端断开会话（如长时间运行后 RTSP session 超时）：
                // 必须走 fail 触发上层重连，否则连接静默死亡、码率归 0。
                $this->conn = null;
                $this->fail('connection closed');
            }
        };

        $conn->connect();
        $this->timer = \Workerman\Timer::add(0.5, function (): void {
            if ($this->stopped || $this->conn === null) {
                return;
            }
            $now = microtime(true);
            if (!$this->playing && ($now - $this->lastActivity) > self::CONNECT_TIMEOUT) {
                $this->fail('connect timeout');
                return;
            }
            if ($this->playing && ($now - $this->lastActivity) > self::READ_TIMEOUT) {
                $this->fail('read timeout');
            }
        }, [], true);
    }

    /**
     * 处理接收缓冲：优先解析交织二进制帧（`$` 开头），其余按 RTSP 文本行处理。
     *
     * 交织帧判定：缓冲以 `$`（0x24）开头且后接 4 字节合法长度。
     * PLAY 200 OK 之后信令与 RTP 可能混在同一缓冲，因此每轮先抽二进制，
     * 再解析文本——否则信令响应会被二进制帧头污染。
     *
     * @param callable|null $onReady
     */
    private function drainBuffer(?callable $onReady): void
    {
        // 交织二进制帧：$ + channel(1B) + length(2B BE) + payload
        while (strlen($this->buffer) >= 4 && $this->buffer[0] === '$') {
            $channel = ord($this->buffer[1]);
            $length = (ord($this->buffer[2]) << 8) | ord($this->buffer[3]);
            if ($length === 0 || strlen($this->buffer) < 4 + $length) {
                break; // 长度非法或数据未收齐
            }
            $payload = substr($this->buffer, 4, $length);
            $this->buffer = substr($this->buffer, 4 + $length);
            $this->onInterleaved($channel, $payload);
        }

        // RTSP 文本响应：一个 TCP 包可能粘多个响应，循环解析直到缓冲里没有完整头
        while (($pos = strpos($this->buffer, "\r\n\r\n")) !== false) {
            $head = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 4);
            $this->handleResponse($head, $onReady);
            // 响应处理后可能进入交织数据（PLAY 200 后紧跟 RTP），优先继续抽二进制
            while (strlen($this->buffer) >= 4 && $this->buffer[0] === '$') {
                $channel = ord($this->buffer[1]);
                $length = (ord($this->buffer[2]) << 8) | ord($this->buffer[3]);
                if ($length === 0 || strlen($this->buffer) < 4 + $length) {
                    return;
                }
                $payload = substr($this->buffer, 4, $length);
                $this->buffer = substr($this->buffer, 4 + $length);
                $this->onInterleaved($channel, $payload);
            }
        }
    }

    /**
     * 处理交织帧：所有通道的载荷都交给 RTP 解析。
     *
     * SETUP 协商的 RTP 通道通常是偶数（0/2/4...），RTCP 为紧随其后的奇数。
     * 这里不预先按通道号过滤——部分源站把第二个轨道的 RTP 放在通道 1，
     * 硬编码"奇数即 RTCP"会误丢音频。RTCP 包（PT 200+）在 RTP 解包器里
     * 因负载类型未映射而被忽略，因此统一投递既兼容标准源站也兼容此类源站。
     *
     * @param int $channel 通道号
     * @param string $payload 载荷
     */
    private function onInterleaved(int $channel, string $payload): void
    {
        $this->emit('rtp', [$payload]);
    }


    /**
     * 处理一条 RTSP 响应头区（状态行 + 头字段，不含空行后的体）。
     *
     * @param callable|null $onReady
     */
    private function handleResponse(string $head, ?callable $onReady): void
    {
        $lines = explode("\r\n", $head);
        $statusLine = array_shift($lines) ?? '';
        if (!preg_match('~^RTSP/\d\.\d\s+(\d{3})(?:\s+(.*))?$~', $statusLine, $m)) {
            $this->fail('bad status line: ' . $statusLine);
            return;
        }
        $code = (int)$m[1];
        $headers = [];
        foreach ($lines as $line) {
            $p = strpos($line, ':');
            if ($p === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $p)));
            $value = trim(substr($line, $p + 1));
            // 同名头（如 WWW-Authenticate 同时返回 Digest 与 Basic）不能覆盖，
            // 否则后一个 Basic 会盖掉 Digest，导致 Digest 认证永远匹配失败。
            if (isset($headers[$name])) {
                $headers[$name] .= "\n" . $value;
            } else {
                $headers[$name] = $value;
            }
        }

        if ($code === 401 || $code === 407) {
            $this->handleAuthChallenge($headers);
            return;
        }
        if ($code >= 400) {
            $this->fail('rtsp ' . $code . ' ' . trim((string)($m[2] ?? '')) . ' ' . $this->pendingUri);
            return;
        }

        $method = $this->pendingMethod;
        $this->pendingMethod = '';
        $this->pendingUri = '';
        if ($method === 'SETUP' && isset($headers['session'])) {
            $session = (string)$headers['session'];
            $parts = explode(';', $session);
            $this->sessionId = trim($parts[0]);
            $this->sessionTimeout = self::parseSessionTimeout($session);
        }
        if ($method === 'DESCRIBE') {
            $base = (string)($headers['content-base'] ?? '');
            $this->contentBase = $base !== '' ? $base : $this->requestUri;
            $length = isset($headers['content-length']) ? (int)$headers['content-length'] : 0;
            if ($length > 0) {
                if (strlen($this->buffer) < $length) {
                    $this->pendingMethod = 'DESCRIBE';
                    return; // SDP body 未收齐，等待后续数据包
                }
                $sdp = substr($this->buffer, 0, $length);
                $this->buffer = substr($this->buffer, $length);
                $this->tracks = self::parseSdp($sdp);
                if ($this->tracks === []) {
                    $this->fail('no media tracks in SDP');
                    return;
                }
                $this->emit('sdp', [$this->tracks]);
                $this->setupTracks();
                return;
            }
        }
        if ($method === 'OPTIONS') {
            // OPTIONS 成功 → 发 DESCRIBE
            $this->sendRequest('DESCRIBE', $this->requestUri, ['Accept' => 'application/sdp']);
        } elseif ($method === 'DESCRIBE') {
            $this->handleDescribeOk();
        } elseif ($method === 'PLAY') {
            $this->handlePlayOk($onReady);
        } elseif ($method === 'SETUP') {
            // 继续下一个轨道的 SETUP；全部完成则 PLAY
            $this->sendNextSetup();
        }
        // OPTIONS / GET_PARAMETER 响应无需处理（收到即证明会话存活，lastActivity 已在 onMessage 更新）
        // OPTIONS / SETUP 在分支中已处理
    }

    /**
     * 解析 DESCRIBE 响应体（无 Content-Length 时的兼容路径）。
     */
    private function handleDescribeOk(): void
    {
        $sdp = $this->extractBody();
        if ($sdp === null) {
            return; // 体未收齐，等下一轮
        }
        $tracks = self::parseSdp($sdp);
        if ($tracks === []) {
            $this->fail('no media tracks in SDP');
            return;
        }
        $this->tracks = $tracks;
        $this->emit('sdp', [$tracks]);
        $this->setupTracks();
    }

    /**
     * 从缓冲提取响应体（SDP 文本，直到下一个 `$` 交织帧或缓冲尾）。
     *
     * @return string|null SDP 文本；未收齐返回 null
     */
    private function extractBody(): ?string
    {
        $pos = strpos($this->buffer, '$');
        if ($pos === false) {
            $body = $this->buffer;
            $this->buffer = '';
            return $body;
        }
        $body = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos);
        return $body;
    }

    /**
     * 逐轨道 SETUP（interleaved TCP），全部 SETUP 成功后再 PLAY。
     *
     * 每次只发一个 SETUP，等响应回来再发下一个——响应按 CSeq 顺序到达，
     * 单个 pendingMethod 即可正确匹配。
     */
    private function setupTracks(): void
    {
        $this->setupIndex = 0;
        $this->sendNextSetup();
    }

    /**
     * 发送下一个轨道的 SETUP；全部完成则发 PLAY。
     */
    private function sendNextSetup(): void
    {
        if ($this->setupIndex >= count($this->tracks)) {
            $this->sendRequest('PLAY', $this->requestUri, [
                'Session' => $this->sessionId,
            ]);
            return;
        }
        $track = $this->tracks[$this->setupIndex];
        $channel = $this->setupIndex * 2;
        $transport = 'RTP/AVP/TCP;unicast;interleaved=' . $channel . '-' . ($channel + 1);
        $uri = $this->requestUri;
        $control = $track['control'];
        if ($control !== '') {
            // SDP a=control 为绝对 URL 时直接用；相对路径则相对 Content-Base 拼接。
            if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $control) === 1) {
                $uri = $control;
            } else {
                $base = $this->contentBase !== '' ? $this->contentBase : $this->requestUri;
                $uri = rtrim($base, '/') . '/' . ltrim($control, '/');
            }
        }
        $headers = ['Transport' => $transport];
        if ($this->sessionId !== '') {
            $headers['Session'] = $this->sessionId;
        }
        $this->setupIndex++;
        $this->sendRequest('SETUP', $uri, $headers);
    }

    /** @var int 下一个待 SETUP 的轨道下标 */
    private int $setupIndex = 0;

    /**
     * PLAY 成功：握手完成。
     *
     * @param callable|null $onReady
     */
    private function handlePlayOk(?callable $onReady): void
    {
        $this->playing = true;
        $this->lastActivity = microtime(true);
        // 会话保活：服务端（如 MediaMTX 默认 60s）在 timeout 内收不到任何请求会销毁会话并断开连接。
        // 播放期间客户端只收 RTP 不发请求，必须按 timeout 的一半周期发 GET_PARAMETER。
        $this->keepaliveTimer = \Workerman\Timer::add($this->sessionTimeout / 2, function (): void {
            if ($this->stopped || !$this->playing || $this->conn === null) {
                return;
            }
            $this->sendRequest('GET_PARAMETER', $this->requestUri, [
                'Session' => $this->sessionId,
            ]);
        });
        if ($onReady !== null) {
            $onReady();
        }
    }

    /**
     * 解析 401/407 认证挑战并重发被拒绝的请求。
     *
     * 认证方案按 Digest → Basic 尝试：每轮只用本次挑战新给出的参数重发原方法+URI。
     * 成功回应后锁定该方案用于后续请求；仅在服务端再次 401 时切换到下一个方案。
     * 这同时满足一次性 nonce 设备和只支持 Basic 的设备。
     *
     * @param array<string, string> $headers 响应头（同名头已用 \n 聚合）
     */
    private function handleAuthChallenge(array $headers): void
    {
        if ($this->credentials === '') {
            $this->fail('auth required but no credentials');
            return;
        }
        $method = $this->pendingMethod !== '' ? $this->pendingMethod : 'DESCRIBE';
        $uri = $this->pendingUri !== '' ? $this->pendingUri : $this->requestUri;
        $headName = ($this->pendingMethod === 'GET_PARAMETER' || $this->pendingUri !== $this->requestUri)
            && isset($headers['proxy-authenticate']) ? 'proxy-authenticate' : 'www-authenticate';
        $challenge = $headers[$headName] ?? $headers['www-authenticate'] ?? $headers['proxy-authenticate'] ?? '';

        $digest = null;
        // 摄像头（如海康）同时返回 Digest 与 Basic，Basic 响应可作为 Digest 失效后的备用方案。
        $basic = false;
        foreach (explode("\n", $challenge) as $line) {
            if (preg_match('/^Digest\s+/i', $line) === 1) {
                $fields = self::parseChallengeFields($line);
                if (!isset($fields['realm'], $fields['nonce'])) {
                    continue;
                }
                $algorithm = strtoupper($fields['algorithm'] ?? 'MD5');
                if ($algorithm !== 'MD5' && $algorithm !== 'MD5-SESS') {
                    continue;
                }
                $qop = '';
                foreach (array_map('trim', explode(',', $fields['qop'] ?? '')) as $candidate) {
                    if (strtolower($candidate) === 'auth') {
                        $qop = 'auth';
                        break;
                    }
                }
                // 同一 nonce 的后续请求必须沿用首轮 cnonce 并递增 nc。
                $cnonce = bin2hex(random_bytes(8));
                $username = strstr($this->credentials, ':', true);
                if ($username === false) {
                    $username = $this->credentials;
                }
                $password = substr($this->credentials, strlen($username) + 1);
                $ha1 = md5($username . ':' . $fields['realm'] . ':' . $password);
                if ($algorithm === 'MD5-SESS') {
                    $ha1 = md5($ha1 . ':' . $fields['nonce'] . ':' . $cnonce);
                }
                $digest = [
                    'realm' => $fields['realm'],
                    'nonce' => $fields['nonce'],
                    'algorithm' => $algorithm,
                    'qop' => $qop,
                    'opaque' => $fields['opaque'] ?? null,
                    'cnonce' => $cnonce,
                    'nc' => 0,
                    'ha1' => $ha1,
                    'username' => $username,
                ];
                break;
            } elseif (preg_match('/^Basic\s+/i', $line) === 1) {
                $basic = true;
            }
        }

        // 已经认证成功过的方案再次收到 401：凭据失效或 nonce 一次性失效，换另一个方案重试。
        if ($this->authScheme !== '' && !isset($this->triedAuthSchemes[$this->authScheme])) {
            $this->triedAuthSchemes[$this->authScheme] = true;
            $this->authScheme = '';
        }

        $retryHeaders = [];
        if ($digest !== null && !isset($this->triedAuthSchemes['digest'])) {
            $this->triedAuthSchemes['digest'] = true;
            $this->digestChallenge = $digest;
            $this->authScheme = 'digest';
            $retryHeaders['Authorization'] = self::digestAuthorization(
                $method, $uri, $this->digestChallenge
            );
        } elseif ($basic && !isset($this->triedAuthSchemes['basic'])) {
            $this->triedAuthSchemes['basic'] = true;
            $this->authScheme = 'basic';
            $this->digestChallenge = null;
            $retryHeaders['Authorization'] = 'Basic ' . base64_encode($this->credentials);
        } else {
            $this->fail('auth failed after trying all offered schemes');
            return;
        }

        // 重发被拒绝的请求而不是固定 DESCRIBE，否则 OPTIONS 的 401 会让后续请求全部错位。
        $authHeaders = $retryHeaders;
        if ($method === 'DESCRIBE') {
            $authHeaders['Accept'] = 'application/sdp';
        } elseif ($method === 'SETUP' && $this->lastSetupTransport !== '') {
            $authHeaders['Transport'] = $this->lastSetupTransport;
        } elseif ($method === 'SETUP' || $method === 'PLAY' || $method === 'GET_PARAMETER'
            || $method === 'TEARDOWN' || $method === 'PAUSE') {
            if ($this->sessionId !== '') {
                $authHeaders['Session'] = $this->sessionId;
            }
        }
        $this->sendRequest($method, $uri, $authHeaders);
    }

    /**
     * 解析认证挑战字段（支持引号/裸值、任意顺序）。
     *
     * @param string $line WWW-Authenticate 单条头值
     * @return array<string, string> 字段名（小写）到值
     */
    private static function parseChallengeFields(string $line): array
    {
        $fields = [];
        if (preg_match_all('/([a-zA-Z0-9_-]+)\s*=\s*("([^"]*)"|([^,\s]+))/', $line, $matches, PREG_SET_ORDER) === 0) {
            return $fields;
        }
        foreach ($matches as $match) {
            $fields[strtolower($match[1])] = $match[3] !== '' ? $match[3] : $match[4];
        }
        return $fields;
    }

    /**
     * 计算 Digest 认证头。
     *
     * 无 qop 时使用 RFC 2069 的 response = md5(HA1:nonce:HA2)；
     * qop=auth 时使用 RFC 2617 的 response = md5(HA1:nonce:nc:cnonce:auth:HA2)。
     * HA1 已在挑战解析时按 MD5 / MD5-sess 规则算好，HA2 的 RTSP 方法保持请求行原始大小写。
     *
     * @param string $method RTSP 方法
     * @param string $uri 请求 URI
     * @param array{realm: string, nonce: string, algorithm: string, qop: string, opaque: string|null, cnonce: string, nc: int, ha1: string, username: string} $challenge 认证质询
     * @return string Authorization 头值
     */
    public static function digestAuthorization(string $method, string $uri, array $challenge): string
    {
        $ha2 = md5($method . ':' . $uri);
        $authorization = 'Digest username="' . $challenge['username'] . '"'
            . ', realm="' . $challenge['realm'] . '"'
            . ', nonce="' . $challenge['nonce'] . '"'
            . ', uri="' . $uri . '"';

        if ($challenge['algorithm'] !== '') {
            $authorization .= ', algorithm=' . $challenge['algorithm'];
        }
        if ($challenge['opaque'] !== null) {
            $authorization .= ', opaque="' . $challenge['opaque'] . '"';
        }

        $response = md5($challenge['ha1'] . ':' . $challenge['nonce'] . ':' . $ha2);
        if ($challenge['qop'] === 'auth') {
            $nc = str_pad(strtoupper(dechex(++$challenge['nc'])), 8, '0', STR_PAD_LEFT);
            $response = md5($challenge['ha1'] . ':' . $challenge['nonce'] . ':' . $nc
                . ':' . $challenge['cnonce'] . ':auth:' . $ha2);
            $authorization .= ', qop=auth, nc=' . $nc . ', cnonce="' . $challenge['cnonce'] . '"';
        }

        return $authorization . ', response="' . $response . '"';
    }

    /**
     * 发送 RTSP 请求。
     *
     * @param string $method OPTIONS / DESCRIBE / SETUP / PLAY
     * @param string $uri 请求 URI
     * @param array<string, string> $headers 附加头
     */
    private function sendRequest(string $method, string $uri, array $headers = []): void
    {
        $this->cseq++;
        $this->pendingMethod = $method;
        $this->pendingUri = $uri;
        if ($method === 'SETUP' && isset($headers['Transport'])) {
            $this->lastSetupTransport = (string)$headers['Transport'];
        }
        if ($this->credentials !== '' && !isset($headers['Authorization'])
            && $this->authScheme === 'digest' && $this->digestChallenge !== null) {
            $challenge = $this->digestChallenge;
            $headers['Authorization'] = self::digestAuthorization($method, $uri, $challenge);
            $this->digestChallenge['nc'] = $challenge['nc'];
        }
        if ($this->credentials !== '' && !isset($headers['Authorization'])
            && $this->authScheme === 'basic') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->credentials);
        }
        $request = $method . ' ' . $uri . ' RTSP/1.0' . "\r\n";
        $request .= 'CSeq: ' . $this->cseq . "\r\n";
        $request .= 'User-Agent: media-server-relay/1.0' . "\r\n";
        // 服务器要求每个请求都带 Authorization；Digest 的 response 与 method+uri 绑定，
        // 因此必须按当前请求实时计算，不能复用上一个请求的认证头。
        if ($this->credentials !== '' && !isset($headers['Authorization'])) {
            if ($this->authScheme === 'digest' && $this->digestChallenge !== null) {
                $challenge = $this->digestChallenge;
                $headers['Authorization'] = self::digestAuthorization($method, $uri, $challenge);
                $this->digestChallenge['nc'] = $challenge['nc'];
            } elseif ($this->authScheme === 'basic') {
                $headers['Authorization'] = 'Basic ' . base64_encode($this->credentials);
            }
        }
        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        $request .= "\r\n";
        $this->conn?->send($request);
    }

    /**
     * 解析 SDP 文本为轨道列表。
     *
     * 每个 m= 行开一个轨道；a=rtpmap 取负载类型与编码名；
     * H.264 的 sprop-parameter-sets（base64 SPS+PPS）与 AAC 的 config
     * （hex AudioSpecificConfig）供解包器构造序列头。
     *
     * @param string $sdp SDP 文本
     * @return array<int, array<string, mixed>> 轨道列表
     */
    public static function parseSdp(string $sdp): array
    {
        $tracks = [];
        $currentIndex = -1;
        foreach (explode("\n", $sdp) as $line) {
            $line = rtrim($line, "\r");
            if (str_starts_with($line, 'm=')) {
                $parts = preg_split('/\s+/', trim(substr($line, 2)), 4);
                $tracks[] = [
                    'type' => $parts[0] ?? 'video',
                    'payloadType' => (int)($parts[3] ?? 0),
                    'codecName' => '',
                    'clockRate' => 0,
                    'control' => '',
                    'config' => '',
                    'sprop' => '',
                    'spropVps' => '',
                    'spropSps' => '',
                    'spropPps' => '',
                    'sizeLength' => 0,
                    'indexLength' => 0,
                    'indexDeltaLength' => 0,
                ];
                $currentIndex = count($tracks) - 1;
                continue;
            }
            if ($currentIndex < 0 || !str_starts_with($line, 'a=')) {
                continue;
            }
            $attr = substr($line, 2);
            if (str_starts_with($attr, 'rtpmap:')) {
                $m = explode(' ', substr($attr, 7), 2);
                $segments = explode('/', $m[1] ?? '');
                $tracks[$currentIndex]['payloadType'] = (int)$m[0];
                $tracks[$currentIndex]['codecName'] = $segments[0] ?? '';
                $tracks[$currentIndex]['clockRate'] = (int)($segments[1] ?? 0);
            } elseif (str_starts_with($attr, 'control:')) {
                $tracks[$currentIndex]['control'] = substr($attr, 8);
            } elseif (str_starts_with($attr, 'fmtp:')) {
                // fmtp 体：`pt param1; param2=value; ...`，参数以分号分隔
                $body = substr($attr, 5);
                $space = strpos($body, ' ');
                $params = $space === false ? '' : substr($body, $space + 1);
                foreach (explode(';', $params) as $param) {
                    $param = trim($param);
                    $eq = strpos($param, '=');
                    if ($eq === false) {
                        continue;
                    }
                    $key = trim(substr($param, 0, $eq));
                    $value = trim(substr($param, $eq + 1));
                    if ($key === 'config') {
                        $tracks[$currentIndex]['config'] = $value;
                    } elseif ($key === 'sprop-parameter-sets') {
                        $tracks[$currentIndex]['sprop'] = $value;
                    } elseif ($key === 'sprop-vps') {
                        $tracks[$currentIndex]['spropVps'] = $value;
                    } elseif ($key === 'sprop-sps') {
                        $tracks[$currentIndex]['spropSps'] = $value;
                    } elseif ($key === 'sprop-pps') {
                        $tracks[$currentIndex]['spropPps'] = $value;
                    } elseif ($key === 'sizelength') {
                        // AAC-hbr（RFC 3640）AU 头位域宽度：AU-size 位数
                        $tracks[$currentIndex]['sizeLength'] = (int)$value;
                    } elseif ($key === 'indexlength') {
                        $tracks[$currentIndex]['indexLength'] = (int)$value;
                    } elseif ($key === 'indexdeltalength') {
                        $tracks[$currentIndex]['indexDeltaLength'] = (int)$value;
                    }
                }
            }
        }
        return array_values(array_filter($tracks, fn($t) => $t['codecName'] !== ''));
    }

    /**
     * 解析 SETUP 响应 Session 头里的 timeout 参数（秒）。
     *
     * Session 头形如 `<id>` 或 `<id>;timeout=60`；未声明 timeout 时按 RTSP 惯例缺省 60 秒。
     * 服务端在该时间内收不到任何请求会销毁会话，保活周期取它的一半。
     *
     * @param string $session Session 头原值
     * @return float 会话超时（秒），下限 5 秒避免异常值导致保活过频
     */
    private static function parseSessionTimeout(string $session): float
    {
        foreach (array_slice(explode(';', $session), 1) as $param) {
            if (preg_match('/^\s*timeout\s*=\s*(\d+)/i', $param, $m) === 1) {
                return max(5.0, (float)$m[1]);
            }
        }
        return 60.0;
    }

    /**
     * 停止并关闭连接。
     */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        if ($this->timer > 0) {
            \Workerman\Timer::del($this->timer);
            $this->timer = 0;
        }
        if ($this->keepaliveTimer > 0) {
            \Workerman\Timer::del($this->keepaliveTimer);
            $this->keepaliveTimer = 0;
        }
        if ($this->playing && $this->conn !== null) {
            $this->cseq++;
            $this->conn->send('TEARDOWN ' . $this->requestUri . ' RTSP/1.0' . "\r\nCSeq: " . $this->cseq . "\r\nSession: " . $this->sessionId . "\r\n\r\n");
        }
        $this->conn?->close();
        $this->conn = null;
    }

    /**
     * 失败：上报错误并关闭。
     *
     * @param string $reason 错误原因
     */
    private function fail(string $reason): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        if ($this->timer > 0) {
            \Workerman\Timer::del($this->timer);
            $this->timer = 0;
        }
        if ($this->keepaliveTimer > 0) {
            \Workerman\Timer::del($this->keepaliveTimer);
            $this->keepaliveTimer = 0;
        }
        $this->emit('error', [$reason]);
        $this->conn?->close();
        $this->conn = null;
    }
}
