<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters;

use MatthiasMullie\Scrapbook\Adapters\Utils\SilentPreparedStatement;

/**
 * MySQL adapter. Basically just a wrapper over \PDO, but in an exchangeable
 * (KeyValueStore) interface.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class MySQL extends SQL
{
    public function set(string $key, mixed $value, int $expire = 0): bool
    {
        $value = $this->serialize($value);
        $expire = $this->expire($expire);

        $this->clearExpired();

        $statement = new SilentPreparedStatement(
            $this->client,
            "REPLACE INTO $this->table (k, v, e)
            VALUES (:key, :value, :expire)",
        );
        $statement->bindValue(':key', $key);
        $statement->bindValue(':value', $value, static::BIND_VALUE_TYPE);
        $statement->bindValue(':expire', $expire);
        $statement->execute();

        // 1 = insert; 2 = update
        return in_array($statement->rowCount(), [1, 2]);
    }

    public function setMulti(array $items, int $expire = 0): array
    {
        if (empty($items)) {
            return [];
        }

        $i = 1;
        $query = [];
        $params = [];
        $expire = $this->expire($expire);

        $this->clearExpired();

        foreach ($items as $key => $value) {
            $value = $this->serialize($value);

            $query[] = "(:key$i, :value$i, :expire$i)";
            $params[] = [":key$i", $key];
            $params[] = [":value$i", $value, static::BIND_VALUE_TYPE];
            $params[] = [":expire$i", $expire];

            ++$i;
        }

        $statement = new SilentPreparedStatement(
            $this->client,
            "REPLACE INTO $this->table (k, v, e)
            VALUES " . implode(',', $query),
        );
        foreach ($params as $args) {
            $statement->bindValue(...$args);
        }
        $statement->execute();

        /*
         * As far as I can tell, there are no conditions under which this can go
         * wrong (if item exists or not, REPLACE INTO will work either way),
         * except for connection problems, in which case all or none will be
         * stored.
         * Can't compare with count($items) because rowCount could be 1 or 2,
         * depending on if REPLACE was an INSERT or UPDATE.
         */
        $success = $statement->rowCount() > 0;

        return array_fill_keys(array_keys($items), $success);
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        $value = $this->serialize($value);
        $expire = $this->expire($expire);

        $this->clearExpired();

        // MySQL-specific way to ignore insert-on-duplicate errors
        $statement = new SilentPreparedStatement(
            $this->client,
            "INSERT IGNORE INTO $this->table (k, v, e)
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
            "TRUNCATE TABLE $this->table",
        );

        return $statement->execute();
    }

    protected function init(): void
    {
        $statement = new SilentPreparedStatement(
            $this->client,
            "CREATE TABLE IF NOT EXISTS $this->table (
                k VARBINARY(1000) NOT NULL PRIMARY KEY,
                v LONGBLOB,
                e TIMESTAMP NULL DEFAULT NULL,
                KEY e (e)
            )",
        );
        $statement->execute();
    }
}
