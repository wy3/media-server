<?php

declare(strict_types=1);

namespace MediaServer\RemoteSource\Common;

use PDO;

/**
 * 拉流配置配置持久化。
 */
final class RelaySourceStore
{
    private static ?PDO $pdo = null;

    public static function open(string $file): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("mkdir relay source dir fail: {$dir}");
        }
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS relay_sources (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            type TEXT NOT NULL,
            url TEXT NOT NULL,
            local_path TEXT NOT NULL UNIQUE,
            auto_start INTEGER NOT NULL DEFAULT 0,
            auto_record INTEGER NOT NULL DEFAULT 0,
            audio_policy TEXT NOT NULL DEFAULT \'use\',
            headers_json TEXT NOT NULL DEFAULT \'{}\',
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL
        )');
        $cols = array_column($pdo->query('PRAGMA table_info(relay_sources)')->fetchAll(), 'name');
        if (!in_array('use_proxy', $cols, true)) {
            $pdo->exec('ALTER TABLE relay_sources ADD COLUMN use_proxy INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('auto_record', $cols, true)) {
            $pdo->exec('ALTER TABLE relay_sources ADD COLUMN auto_record INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS relay_settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL DEFAULT \'\'
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS relay_runtime (
            source_id TEXT PRIMARY KEY,
            status TEXT NOT NULL,
            reason TEXT NOT NULL DEFAULT \'\',
            retry_count INTEGER NOT NULL DEFAULT 0,
            owner_pid INTEGER NOT NULL DEFAULT 0,
            epoch INTEGER NOT NULL DEFAULT 0,
            desired_running INTEGER NOT NULL DEFAULT 0,
            last_start_at INTEGER NOT NULL DEFAULT 0,
            last_connected_at INTEGER NOT NULL DEFAULT 0,
            last_error_at INTEGER NOT NULL DEFAULT 0,
            bytes_read_rate REAL NOT NULL DEFAULT 0,
            video_codec_name TEXT NOT NULL DEFAULT \'\',
            audio_codec_name TEXT NOT NULL DEFAULT \'\',
            video_width INTEGER NOT NULL DEFAULT 0,
            video_height INTEGER NOT NULL DEFAULT 0,
            video_fps REAL NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL
        )');
        $columns = $pdo->query('PRAGMA table_info(relay_runtime)')->fetchAll();
        $names = array_column($columns, 'name');
        if (!in_array('desired_running', $names, true)) {
            $pdo->exec('ALTER TABLE relay_runtime ADD COLUMN desired_running INTEGER NOT NULL DEFAULT 0');
        }
        return self::$pdo = $pdo;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listSources(): array
    {
        return self::pdo()->query('SELECT * FROM relay_sources ORDER BY created_at, id')->fetchAll();
    }

    /**
     * 读取代理地址（DB 优先，空则用环境变量）。
     */
    public static function getProxyUrl(): string
    {
        $st = self::pdo()->prepare('SELECT value FROM relay_settings WHERE key = ?');
        $st->execute(['proxy_url']);
        $value = (string)($st->fetchColumn() ?: '');
        if ($value !== '') {
            return $value;
        }
        return (string)(getenv('MP_PROXY_URL') ?: '');
    }

    public static function setProxyUrl(string $url): void
    {
        $st = self::pdo()->prepare('INSERT INTO relay_settings (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value=excluded.value');
        $st->execute(['proxy_url', $url]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function listRuntime(): array
    {
        $out = [];
        foreach (self::pdo()->query('SELECT * FROM relay_runtime')->fetchAll() as $row) {
            $out[(string)$row['source_id']] = $row;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $source
     */
    public static function saveSource(array $source): void
    {
        $now = timestamp();
        $st = self::pdo()->prepare('INSERT INTO relay_sources
            (id, name, type, url, local_path, auto_start, auto_record, audio_policy, use_proxy, headers_json, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET
                name=excluded.name,
                type=excluded.type,
                url=excluded.url,
                local_path=excluded.local_path,
                auto_start=excluded.auto_start,
                auto_record=excluded.auto_record,
                audio_policy=excluded.audio_policy,
                use_proxy=excluded.use_proxy,
                headers_json=excluded.headers_json,
                updated_at=excluded.updated_at');
        $st->execute([
            $source['id'],
            $source['name'],
            $source['type'],
            $source['url'],
            $source['localPath'],
            $source['autoStart'] ? 1 : 0,
            !empty($source['autoRecord']) ? 1 : 0,
            $source['audioPolicy'],
            $source['useProxy'] ? 1 : 0,
            json_encode($source['headers'] ?? [], JSON_UNESCAPED_UNICODE),
            $source['createdAt'] ?? $now,
            $now,
        ]);
    }

    public static function removeSource(string $id): void
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('DELETE FROM relay_sources WHERE id = ?');
        $st->execute([$id]);
        $st = $pdo->prepare('DELETE FROM relay_runtime WHERE source_id = ?');
        $st->execute([$id]);
    }

    /**
     * @param array<string, mixed> $runtime
     */
    public static function saveRuntime(string $id, array $runtime): void
    {
        $st = self::pdo()->prepare('INSERT INTO relay_runtime
            (source_id, status, reason, retry_count, owner_pid, epoch, desired_running, last_start_at, last_connected_at,
             last_error_at, bytes_read_rate, video_codec_name, audio_codec_name, video_width, video_height,
             video_fps, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(source_id) DO UPDATE SET
                status=excluded.status,
                reason=excluded.reason,
                retry_count=excluded.retry_count,
                owner_pid=excluded.owner_pid,
                epoch=excluded.epoch,
                desired_running=excluded.desired_running,
                last_start_at=excluded.last_start_at,
                last_connected_at=excluded.last_connected_at,
                last_error_at=excluded.last_error_at,
                bytes_read_rate=excluded.bytes_read_rate,
                video_codec_name=excluded.video_codec_name,
                audio_codec_name=excluded.audio_codec_name,
                video_width=excluded.video_width,
                video_height=excluded.video_height,
                video_fps=excluded.video_fps,
                updated_at=excluded.updated_at');
        $st->execute([
            $id,
            $runtime['status'],
            $runtime['reason'],
            $runtime['retryCount'],
            $runtime['ownerPid'],
            $runtime['epoch'],
            $runtime['desiredRunning'] ? 1 : 0,
            $runtime['lastStartAt'],
            $runtime['lastConnectedAt'],
            $runtime['lastErrorAt'],
            $runtime['bytesReadRate'],
            $runtime['videoCodecName'],
            $runtime['audioCodecName'],
            $runtime['videoWidth'],
            $runtime['videoHeight'],
            $runtime['videoFps'],
            $runtime['updatedAt'],
        ]);
    }

    private static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new \RuntimeException('RelaySourceStore not initialized');
        }
        return self::$pdo;
    }
}


