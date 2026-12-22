<?php

declare(strict_types=1);

namespace MediaServer\Recorder;

use MediaServer\ServerConfig;

/**
 * 录像清理代次。
 *
 * 每次清理某路流或全部录像时递增对应代次。录制器在切换分段时读取代次，
 * 代次变化说明当前分段已被清理，立即丢弃旧句柄、不再写入索引，
 * 避免清理后正在写入的分段文件“复活”。
 */
final class RecordGeneration
{
    private const MAGIC = 'MSRG';
    private const VERSION = 1;
    private const ENTRY_SIZE = 16; // magic(4) + version(4) + generation(8)
    private const ENTRY_COUNT = 256;
    private const SEGMENT_SIZE = self::ENTRY_SIZE * self::ENTRY_COUNT;

    /** @var \Shmop|resource|false */
    private static $shm = false;

    private static function open(bool $create = false)
    {
        if (self::$shm !== false) {
            return self::$shm;
        }
        if (!extension_loaded('shmop')) {
            return false;
        }
        $key = crc32(ServerConfig::$shmKeyPrefix . 'record:generation') & 0x7FFFFFFF;
        $shm = @shmop_open($key, $create ? 'n' : 'w', 0644, self::SEGMENT_SIZE);
        if ($shm === false && $create) {
            $shm = @shmop_open($key, 'w', 0, 0);
        }
        if ($shm === false) {
            return false;
        }
        self::$shm = $shm;
        if ($create && shmop_read($shm, 0, 4) !== self::MAGIC) {
            shmop_write($shm, self::MAGIC . pack('N', self::VERSION), 0);
        }
        return $shm;
    }

    private static function index(string $path): int
    {
        return crc32($path) % self::ENTRY_COUNT;
    }

    private static function read(string $path): int
    {
        $shm = self::open(false);
        if ($shm === false) {
            return 0;
        }
        $raw = @shmop_read($shm, self::index($path) * self::ENTRY_SIZE, self::ENTRY_SIZE);
        if ($raw === false || strlen($raw) < self::ENTRY_SIZE || substr($raw, 0, 4) !== self::MAGIC) {
            return 0;
        }
        return (int)unpack('Nmagic/Nversion/Jgeneration', $raw)['generation'];
    }

    /**
     * 递增代次。
     *
     * path 为空表示清理全部：递增全局代次，使所有录制器的当前分段失效。
     * path 非空表示清理单流：只递增该流的代次，不影响其它流。
     */
    public static function bump(string $path = ''): void
    {
        $shm = self::open(true);
        if ($shm === false) {
            return;
        }
        if ($path === '') {
            $global = self::read('');
            shmop_write($shm, self::MAGIC . pack('NJ', self::VERSION, $global + 1), self::index('') * self::ENTRY_SIZE);
            return;
        }
        $perPath = self::read($path);
        shmop_write($shm, self::MAGIC . pack('NJ', self::VERSION, $perPath + 1), self::index($path) * self::ENTRY_SIZE);
    }

    /**
     * 判断录制器启动时记录的代次是否已失效。
     *
     * @param string $path 流路径
     * @param int $globalGeneration 启动时的全局代次
     * @param int $pathGeneration 启动时该流的代次
     */
    public static function stale(string $path, int $globalGeneration, int $pathGeneration): bool
    {
        return $globalGeneration !== self::read('') || $pathGeneration !== self::read($path);
    }

    /**
     * 新录制器启动时记录当前全局代次。
     */
    public static function currentGlobal(): int
    {
        return self::read('');
    }

    /**
     * 新录制器启动时记录当前该流的代次。
     */
    public static function currentPath(string $path): int
    {
        return self::read($path);
    }
}
