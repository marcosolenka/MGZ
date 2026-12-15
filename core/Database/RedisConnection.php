<?php

namespace Core\Database;

use Redis;
use Throwable;

class RedisConnection
{
    private static ?Redis $client = null;

    public static function getClient(): ?Redis
    {
        if (self::$client !== null) {
            return self::$client;
        }

        try {
            $redis = new Redis();
            $host = $_ENV['REDIS_HOST'] ?? 'redis';
            $port = (int) ($_ENV['REDIS_PORT'] ?? 6379);
            $redis->connect($host, $port, 1.5);
            self::$client = $redis;
            return self::$client;
        } catch (Throwable) {
            return null;
        }
    }

    public static function defaultTtl(): int
    {
        return (int) ($_ENV['REDIS_CATALOG_TTL'] ?? 300);
    }

    public static function ping(): bool
    {
        try {
            $client = self::getClient();
            if ($client === null) {
                return false;
            }
            $pong = $client->ping();
            return $pong === true || $pong === '+PONG' || $pong === 'PONG';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|array<int, mixed>|null
     */
    public static function getJson(string $key): ?array
    {
        try {
            $client = self::getClient();
            if ($client === null) {
                return null;
            }
            $raw = $client->get($key);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|array<int, mixed> $data
     */
    public static function setJson(string $key, array $data, ?int $ttl = null): bool
    {
        try {
            $client = self::getClient();
            if ($client === null) {
                return false;
            }
            $seconds = $ttl ?? self::defaultTtl();
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                return false;
            }
            return (bool) $client->setex($key, $seconds, $encoded);
        } catch (Throwable) {
            return false;
        }
    }

    public static function ttl(string $key): int
    {
        try {
            $client = self::getClient();
            return $client !== null ? (int) $client->ttl($key) : -2;
        } catch (Throwable) {
            return -2;
        }
    }

    public static function deleteByPrefix(string $prefix): int
    {
        try {
            $client = self::getClient();
            if ($client === null) {
                return 0;
            }
            $keys = $client->keys($prefix . '*');
            if (!is_array($keys) || $keys === []) {
                return 0;
            }
            return (int) $client->del($keys);
        } catch (Throwable) {
            return 0;
        }
    }
}
