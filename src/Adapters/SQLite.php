<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters;

use MatthiasMullie\Scrapbook\Adapters\Utils\SilentPreparedStatement;

/**
 * SQLite adapter. Basically just a wrapper over \PDO, but in an exchangeable
 * (KeyValueStore) interface.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class SQLite extends MySQL
{
    public function setMulti(array $items, int $expire = 0): array
    {
        if (empty($items)) {
            return [];
        }

        $expire = $this->expire($expire);

        $this->clearExpired();

        // SQLite < 3.7.11 doesn't support multi-insert/replace!

        $success = [];
        foreach ($items as $key => $value) {
            $value = $this->serialize($value);

            $statement = new SilentPreparedStatement(
                $this->client,
                "REPLACE INTO $this->table (k, v, e)
                VALUES (:key, :value, :expire)",
            );
            $statement->bindValue(':key', $key);
            $statement->bindValue(':value', $value, static::BIND_VALUE_TYPE);
            $statement->bindValue(':expire', $expire);
            $statement->execute();

            $success[$key] = $statement->rowCount() > 0;
        }

        return $success;
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        $value = $this->serialize($value);
        $expire = $this->expire($expire);

        $this->clearExpired();

        // SQLite-specific way to ignore insert-on-duplicate errors
        $statement = new SilentPreparedStatement(
            $this->client,
            "INSERT OR IGNORE INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire)",
        );
        $statement->bindValue(':key', $key);
        $statement->bindValue(':value', $value, static::BIND_VALUE_TYPE);
        $statement->bindValue(':expire', $expire);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function flush(): bool
    {
        $statement = new SilentPreparedStatement(
            $this->client,
            "DELETE FROM $this->table",
        );

        return $statement->execute();
    }

    protected function init(): void
    {
        $statement = new SilentPreparedStatement(
            $this->client,
            "CREATE TABLE IF NOT EXISTS $this->table (
                k VARCHAR(255) NOT NULL PRIMARY KEY,
                v BLOB,
                e TIMESTAMP NULL DEFAULT NULL
            )",
        );
        $statement->execute();

        $statement = new SilentPreparedStatement(
            $this->client,
            'CREATE INDEX IF NOT EXISTS ' . str_replace('.', '_', $this->table) . "_e_index ON {$this->table} (e)",
        );
        $statement->execute();
    }
}
