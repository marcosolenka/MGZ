<?php

namespace Core\Database;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use stdClass;

class MongoConnection
{
    private static ?Manager $manager = null;

    public static function getManager(): Manager
    {
        if (self::$manager === null) {
            $host = $_ENV['MONGO_HOST'] ?? 'mongodb';
            $port = $_ENV['MONGO_PORT'] ?? '27017';
            $user = rawurlencode($_ENV['MONGO_USERNAME'] ?? 'mgz_user');
            $pass = rawurlencode($_ENV['MONGO_PASSWORD'] ?? 'mgz_pwd');

            $uri = sprintf('mongodb://%s:%s@%s:%s/?authSource=admin', $user, $pass, $host, $port);
            self::$manager = new Manager($uri);
        }

        return self::$manager;
    }

    public static function dbName(): string
    {
        return $_ENV['MONGO_DATABASE'] ?? 'mgz_development';
    }

    public static function ping(): bool
    {
        $cursor = self::getManager()->executeCommand('admin', new Command(['ping' => 1]));
        $res = $cursor->toArray();
        return isset($res[0]->ok) && (int) $res[0]->ok === 1;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    public static function find(string $collection, array $filter = [], array $options = []): array
    {
        $namespace = self::dbName() . '.' . $collection;
        $query = new Query($filter, $options);
        $cursor = self::getManager()->executeQuery($namespace, $query);

        $results = [];
        foreach ($cursor as $doc) {
            $results[] = self::normalize($doc);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    public static function findOne(string $collection, array $filter = [], array $options = []): ?array
    {
        $options['limit'] = 1;
        $rows = self::find($collection, $filter, $options);
        return $rows[0] ?? null;
    }

    /**
     * @param array<int, array<string, mixed>> $documents
     */
    public static function insertMany(string $collection, array $documents): int
    {
        if ($documents === []) {
            return 0;
        }

        $bulk = new BulkWrite();
        foreach ($documents as $doc) {
            $bulk->insert($doc);
        }

        $namespace = self::dbName() . '.' . $collection;
        $result = self::getManager()->executeBulkWrite($namespace, $bulk);
        return (int) $result->getInsertedCount();
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     */
    public static function updateOne(string $collection, array $filter, array $update): int
    {
        $bulk = new BulkWrite();
        $bulk->update($filter, $update, ['multi' => false, 'upsert' => false]);
        $namespace = self::dbName() . '.' . $collection;
        $result = self::getManager()->executeBulkWrite($namespace, $bulk);
        return (int) $result->getModifiedCount();
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     */
    public static function updateMany(string $collection, array $filter, array $update): int
    {
        $bulk = new BulkWrite();
        $bulk->update($filter, $update, ['multi' => true, 'upsert' => false]);
        $namespace = self::dbName() . '.' . $collection;
        $result = self::getManager()->executeBulkWrite($namespace, $bulk);
        return (int) $result->getModifiedCount();
    }

    /**
     * @param array<string, mixed> $filter
     */
    public static function deleteOne(string $collection, array $filter): int
    {
        $bulk = new BulkWrite();
        $bulk->delete($filter, ['limit' => 1]);
        $namespace = self::dbName() . '.' . $collection;
        $result = self::getManager()->executeBulkWrite($namespace, $bulk);
        return (int) $result->getDeletedCount();
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @return array<string, mixed>|null
     */
    public static function findOneAndUpdate(string $collection, array $filter, array $update, bool $upsert = false): ?array
    {
        $cmd = new Command([
            'findAndModify' => $collection,
            'query' => (object) $filter,
            'update' => $update,
            'new' => true,
            'upsert' => $upsert,
        ]);
        $cursor = self::getManager()->executeCommand(self::dbName(), $cmd);
        $res = $cursor->toArray();
        if (!isset($res[0]->value) || $res[0]->value === null) {
            return null;
        }
        return self::normalize($res[0]->value);
    }

    /**
     * @param array<int, array<string, mixed>> $pipeline
     * @return array<int, array<string, mixed>>
     */
    public static function aggregate(string $collection, array $pipeline): array
    {
        $cmd = new Command([
            'aggregate' => $collection,
            'pipeline' => $pipeline,
            'cursor' => new stdClass(),
        ]);

        $cursor = self::getManager()->executeCommand(self::dbName(), $cmd);
        $results = [];
        foreach ($cursor as $doc) {
            $results[] = self::normalize($doc);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $filter
     */
    public static function count(string $collection, array $filter = []): int
    {
        $cmd = new Command([
            'count' => $collection,
            'query' => (object) $filter,
        ]);
        $cursor = self::getManager()->executeCommand(self::dbName(), $cmd);
        $res = $cursor->toArray();
        return isset($res[0]->n) ? (int) $res[0]->n : 0;
    }

    public static function dropDatabase(): void
    {
        self::getManager()->executeCommand(self::dbName(), new Command(['dropDatabase' => 1]));
    }

    /**
     * @param array<int, array<string, mixed>> $indexes
     */
    public static function createIndexes(string $collection, array $indexes): void
    {
        $cmd = new Command([
            'createIndexes' => $collection,
            'indexes' => $indexes,
        ]);
        self::getManager()->executeCommand(self::dbName(), $cmd);
    }

    /**
     * Recursively converts BSON types (ObjectId, UTCDateTime, stdClass) into JSON-friendly PHP arrays.
     */
    public static function normalize(mixed $value): mixed
    {
        if ($value instanceof ObjectId) {
            return (string) $value;
        }

        if ($value instanceof UTCDateTime) {
            return $value->toDateTime()->format(DATE_ATOM);
        }

        if ($value instanceof stdClass) {
            $arr = [];
            foreach ((array) $value as $k => $v) {
                $arr[$k] = self::normalize($v);
            }
            return $arr;
        }

        if (is_array($value)) {
            $arr = [];
            foreach ($value as $k => $v) {
                $arr[$k] = self::normalize($v);
            }
            return $arr;
        }

        return $value;
    }
}
