<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters;

use MatthiasMullie\Scrapbook\Adapters\Utils\SilentPreparedStatement;

/**
 * PostgreSQL adapter. Basically just a wrapper over \PDO, but in an
 * exchangeable (KeyValueStore) interface.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class PostgreSQL extends SQL
{
    protected bool $conflictSupport = true;

    protected const BIND_VALUE_TYPE = \PDO::PARAM_LOB;

    public function flush(): bool
    {
        $statement = new SilentPreparedStatement(
            $this->client,
            "TRUNCATE TABLE $this->table",
        );

        return $statement->execute();
    }

    public function get(string $key, mixed &$token = null): mixed
    {
        $return = parent::get($key, $token);

        if ($token !== null) {
            // BYTEA data return streams - we actually need the data in
            // serialized format, not some silly stream
            $token = $this->serialize($return);
        }

        return $return;
    }

    public function getMulti(array $keys, ?array &$tokens = null): array
    {
        $return = parent::getMulti($keys, $tokens);

        foreach ($return as $key => $value) {
            // BYTEA data return streams - we actually need the data in
            // serialized format, not some silly stream
            $tokens[$key] = $this->serialize($value);
        }

        return $return;
    }

    public function set(string $key, mixed $value, int $expire = 0): bool
    {
        if (!$this->conflictSupport) {
            return parent::set($key, $value, $expire);
        }

        $this->clearExpired();

        $serialized = $this->serialize($value);
        $expiration = $this->expire($expire);

        $statement = new SilentPreparedStatement(
            $this->client,
            "INSERT INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire)
            ON CONFLICT (k) DO UPDATE SET v=EXCLUDED.v, e=EXCLUDED.e",
        );
        $statement->bindValue(':key', $key);
        $statement->bindValue(':value', $serialized, static::BIND_VALUE_TYPE);
        $statement->bindValue(':expire', $expiration);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        if (!$this->conflictSupport) {
            return parent::add($key, $value, $expire);
        }

        $this->clearExpired();

        $serialized = $this->serialize($value);
        $expiration = $this->expire($expire);

        $statement = new SilentPreparedStatement(
            $this->client,
            "INSERT INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire)
            ON CONFLICT DO NOTHING",
        );
        $statement->bindValue(':key', $key);
        $statement->bindValue(':value', $serialized, static::BIND_VALUE_TYPE);
        $statement->bindValue(':expire', $expiration);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    protected function init(): void
    {
        // ON CONFLICT is not supported in versions < 9.5, in which case we'll have
        // to let functions that depend on it fall back to generic parent implementation
        $version = $this->client->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $this->conflictSupport = version_compare(strtok($version, ' '), '9.5', '>=');

        $statement = new SilentPreparedStatement(
            $this->client,
            "CREATE TABLE IF NOT EXISTS $this->table (
                k VARCHAR NOT NULL PRIMARY KEY,
                v BYTEA,
                e TIMESTAMP NULL DEFAULT NULL
            )",
        );
        $statement->execute();

        // This one should not be needed, but...
        // Postgres indexes are unique across the DB, so multiple cache tables
        // may have only a single index if all would get the same name, which
        // is what we had been doing all this time!
        // I want to fix this, but also not create a duplicate index for large
        // tables that might've already had one, so... let's try renaming!
        $statement = new SilentPreparedStatement(
            $this->client,
            "SELECT 1 FROM pg_indexes
            WHERE schemaname = current_schema() AND tablename = :table AND indexname = 'e_index'",
        );
        $statement->bindValue(':table', strtolower($this->table));
        if ($statement->execute() && $statement->fetchColumn() !== false) {
            $statement = new SilentPreparedStatement(
                $this->client,
                'ALTER INDEX e_index RENAME TO ' . str_replace('.', '_', $this->table) . '_e_index',
            );
            $statement->execute();
        }

        $statement = new SilentPreparedStatement(
            $this->client,
            'CREATE INDEX IF NOT EXISTS ' . str_replace('.', '_', $this->table) . "_e_index ON {$this->table} (e)",
        );
        $statement->execute();
    }

    protected function unserialize(mixed $value): mixed
    {
        // BYTEA data return streams. Even though it's not how init() will
        // configure the DB by default, it could be used instead!
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return parent::unserialize($value);
    }
}
