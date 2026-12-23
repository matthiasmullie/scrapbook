<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters\Collections;

use MatthiasMullie\Scrapbook\Adapters\Collections\Utils\PrefixKeys;
use MatthiasMullie\Scrapbook\Adapters\Utils\SilentPreparedStatement;
use MatthiasMullie\Scrapbook\Adapters\SQL as Adapter;

/**
 * SQL adapter for a subset of data, accomplished by prefixing keys.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class SQL extends PrefixKeys
{
    protected \PDO $client;

    protected string $table;

    public function __construct(Adapter $cache, \PDO $client, string $table, string $name)
    {
        // Note: escaping $name to prevent collection conflicts (e.g.
        // collection "a" (prefix "collection:a:") could otherwise
        // also end up flushing collection "a:b" (prefix "collection:a:b:")
        $escaped = str_replace(
            ['\\', ':'],
            ['\\\\', '\\:'],
            $name,
        );
        parent::__construct($cache, 'collection:' . $escaped . ':');
        $this->client = $client;
        $this->table = $table;
    }

    public function flush(): bool
    {
        // deleting key with a prefixed LIKE should be fast, they're indexed
        $statement = new SilentPreparedStatement(
            $this->client,
            "DELETE FROM $this->table
            WHERE k LIKE :key ESCAPE '!'",
        );

        return $statement->execute([
            // escape LIKE wildcards in the prefix; '!' is the escape character
            // (escape '!' itself first)
            ':key' => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->prefix) . '%',
        ]);
    }
}
