<?php

declare(strict_types=1);

namespace MediaServer;

/**
 * 各服务监听地址与端口配置。
 *
 * 全部按多进程模式运行，推流（ingest）与拉流（play）的配置彼此独立。
 * 类似 RecorderManager / AdminAuth，在入口脚本中用静态属性覆盖，
 * 各 server 从这里读取，不再在代码里写死 host / port。
 */
final class ServerConfig
{
    // ── 进程数量 ──
    public static int $ingestCount = 1;
    public static int $playCount = 1;
    public static int $recordCount = 1;
    /** 拉流配置拉流 worker 数（MP_RELAY_COUNT） */
    public static int $relayCount = 1;

    // ── 推流进程（ingest）：RTMP 推流 + HTTP-FLV 推流 ──
    public static string $ingestRtmpHost = '0.0.0.0';
    public static int $ingestRtmpPort = 1935;
    public static string $ingestHttpHost = '0.0.0.0';
    public static int $ingestHttpPort = 18081;

    // ── 拉流进程（play）：RTMP 拉流 + HTTP-FLV/WS-FLV 拉流 ──
    public static string $playRtmpHost = '0.0.0.0';
    public static int $playRtmpPort = 1936;
    public static string $playHttpHost = '0.0.0.0';
    public static int $playHttpPort = 18080;

    // ── 管理后台进程（admin）──
    public static string $adminHttpHost = '0.0.0.0';
    public static int $adminHttpPort = 18099;

    // ── 回放进程池（playback）──
    public static string $playbackHttpHost = '0.0.0.0';
    public static int $playbackHttpPort = 18082;
    public static int $playbackCount = 2;

    // ── 封面进程池（cover）──
    public static int $coverCount = 1;

    /** 封面刷新周期（秒，MP_COVER_REFRESH_INTERVAL） */
    public static int $coverRefreshInterval = 60;

    // ── 注册中心进程（control）──
    public static string $registryHost = '0.0.0.0';
    public static int $registryPort = 18090;
    /** 各进程连接 control 的地址 */
    public static string $registryClientAddr = '127.0.0.1:18090';

    /** 录像开关（control 创建录像任务、record worker 执行录像） */
    public static bool $recordingEnabled = true;

    /** 全局 HTTP 代理地址（如 http://127.0.0.1:7890），空=不用代理 */
    public static string $proxyUrl = '';

    /** 单轮刷帧处理下一路流前的时间预算（毫秒，MP_POLL_BUDGET_MS） */
    public static float $pollBudgetMs = 4.0;

    // ── 共享内存（arena 是唯一布局，单流段模式已移除）──
    /** 每段槽数（MP_SHM_SLOTS_PER_ARENA，只调容量，不能关闭） */
    public static int $shmSlotsPerArena = 64;
    /** 帧索引槽数（MP_SHM_FRAMESLOTS，0 = 用默认 200） */
    public static int $shmFrameSlots = 600;
    /** GOP 环容量 KB（MP_SHM_DATAKB，0 = 用默认 2048） */
    public static int $shmDataKb = 8192;
    /** 共享内存 key 前缀（MP_SHM_KEY_PREFIX，空=默认）。用于隔离不同实例的 shm 命名空间 */
    public static string $shmKeyPrefix = '';
    /**
     * 共享内存流目录容量（条目数，MP_SHM_DIRECTORY_CAPACITY，默认 8192）。
     *
     * 每路并发流占 1 条（320B），6400 路需 ≥6400；默认 8192 对应约 2.5MB 段。
     * 创建目录段的进程（control）按此值建段并写入段头，其它进程以段头为准。
     */
    public static int $shmDirectoryCapacity = 8192;

    /**
     * 用环境变量覆盖配置（压测 / 容器场景）。
     *
     * 每个子进程（worker.php 起的 control/ingest/play/admin/record）启动时
     * 都会调用，从而继承 launcher 设置的同一组端口。未设置的环境变量不覆盖。
     */
    public static function loadFromEnv(): void
    {
        $map = [
            'MP_INGEST_RTMP_HOST' => &self::$ingestRtmpHost,
            'MP_INGEST_RTMP_PORT' => &self::$ingestRtmpPort,
            'MP_INGEST_HTTP_HOST' => &self::$ingestHttpHost,
            'MP_INGEST_HTTP_PORT' => &self::$ingestHttpPort,
            'MP_PLAY_RTMP_HOST' => &self::$playRtmpHost,
            'MP_PLAY_RTMP_PORT' => &self::$playRtmpPort,
            'MP_PLAY_HTTP_HOST' => &self::$playHttpHost,
            'MP_PLAY_HTTP_PORT' => &self::$playHttpPort,
            'MP_ADMIN_HTTP_HOST' => &self::$adminHttpHost,
            'MP_ADMIN_HTTP_PORT' => &self::$adminHttpPort,
            'MP_PLAYBACK_HTTP_HOST' => &self::$playbackHttpHost,
            'MP_PLAYBACK_HTTP_PORT' => &self::$playbackHttpPort,
            'MP_PLAYBACK_COUNT' => &self::$playbackCount,
            'MP_COVER_COUNT' => &self::$coverCount,
            'MP_COVER_REFRESH_INTERVAL' => &self::$coverRefreshInterval,
            'MP_REGISTRY_HOST' => &self::$registryHost,
            'MP_REGISTRY_PORT' => &self::$registryPort,
            'MP_REGISTRY_CLIENT_ADDR' => &self::$registryClientAddr,
            'MP_POLL_BUDGET_MS' => &self::$pollBudgetMs,
            'MP_SHM_SLOTS_PER_ARENA' => &self::$shmSlotsPerArena,
            'MP_SHM_FRAMESLOTS' => &self::$shmFrameSlots,
            'MP_SHM_DATAKB' => &self::$shmDataKb,
            'MP_SHM_KEY_PREFIX' => &self::$shmKeyPrefix,
            'MP_SHM_DIRECTORY_CAPACITY' => &self::$shmDirectoryCapacity,
            'MP_INGEST_COUNT' => &self::$ingestCount,
            'MP_PLAY_COUNT' => &self::$playCount,
            'MP_RECORD_COUNT' => &self::$recordCount,
            'MP_RELAY_COUNT' => &self::$relayCount,
            'MP_PROXY_URL' => &self::$proxyUrl,
        ];
        foreach ($map as $envName => &$prop) {
            $v = getenv($envName);
            if ($v === false || $v === '') {
                continue;
            }
            if (is_float($prop)) {
                $prop = (float)$v;
            } else {
                $prop = is_int($prop) ? (int)$v : $v;
            }
        }
    }
}

