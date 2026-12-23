<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters;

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
        return $this->client->exec("TRUNCATE TABLE $this->table") !== false;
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

        $statement = $this->client->prepare(
            "INSERT INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire) 
            ON CONFLICT (k) DO UPDATE SET v=EXCLUDED.v, e=EXCLUDED.e",
        );

        $statement->bindParam(':key', $key);
        $statement->bindParam(':value', $serialized, static::BIND_VALUE_TYPE, strlen($serialized));
        $statement->bindParam(':expire', $expiration);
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

        $statement = $this->client->prepare(
            "INSERT INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire)
            ON CONFLICT DO NOTHING",
        );

        $statement->bindParam(':key', $key);
        $statement->bindParam(':value', $serialized, static::BIND_VALUE_TYPE, strlen($serialized));
        $statement->bindParam(':expire', $expiration);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    protected function init(): void
    {
        // ON CONFLICT is not supported in versions < 9.5, in which case we'll have
        // to let functions that depend on it fall back to generic parent implementation
        $version = $this->client->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $this->conflictSupport = version_compare(strtok($version, ' '), '9.5', '>=');

        $this->client->exec(
            "CREATE TABLE IF NOT EXISTS $this->table (
                k VARCHAR NOT NULL PRIMARY KEY,
                v BYTEA,
                e TIMESTAMP NULL DEFAULT NULL
            )",
        );
        $this->client->exec("CREATE INDEX IF NOT EXISTS e_index ON $this->table (e)");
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
