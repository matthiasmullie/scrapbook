<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters\Utils;

/**
 * Wrapper around \PDO::prepare, with the sole purpose of making
 * it behave as if \PDO::ATTR_ERRMODE is set to \PDO::ERRMODE_SILENT,
 * which we should not unilaterally enforce in order not to interfere
 * with the original SQL client, in case it is also used elsewhere
 * in the application.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2026, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class SilentPreparedStatement
{
    private \PDOStatement $statement;

    public function __construct(private \PDO $client, string $query)
    {
        try {
            $statement = @$this->client->prepare($query);
            if ($statement !== false) {
                $this->statement = $statement;
            }
        } catch (\PDOException $e) {
        }
    }

    public function bindColumn(
        string|int $column,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        int $maxLength = 0,
        mixed $driverOptions = null,
    ): bool {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->bindColumn($column, $var, $type, $maxLength, $driverOptions);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function bindValue(
        string|int $param,
        mixed $value,
        int $type = \PDO::PARAM_STR,
    ): bool {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->bindValue($param, $value, $type);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function bindParam(
        string|int $param,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        int $maxLength = 0,
        mixed $driverOptions = null,
    ): bool {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->bindParam($param, $var, $type, $maxLength, $driverOptions);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function closeCursor(): bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->closeCursor();
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function columnCount(): int
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return 0;
        }

        try {
            return @$this->statement->columnCount();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public function debugDumpParams(): ?bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->debugDumpParams();
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function errorCode(): ?string
    {
        if (!isset($this->statement)) {
            return $this->client->errorCode();
        }

        return @$this->statement->errorCode();
    }

    public function errorInfo(): array
    {
        if (!isset($this->statement)) {
            return $this->client->errorInfo();
        }

        return @$this->statement->errorInfo();
    }

    public function execute(?array $params = null): bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->execute($params);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function fetch(
        int $mode = \PDO::FETCH_DEFAULT,
        int $cursorOrientation = \PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->fetch($mode, $cursorOrientation, $cursorOffset);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function fetchAll(
        int $mode = \PDO::FETCH_DEFAULT,
        ...$more,
    ): array {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return [];
        }

        try {
            return @$this->statement->fetchAll($mode, ...$more);
        } catch (\PDOException $e) {
            return [];
        }
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->fetchColumn($column);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->fetchObject($class, $constructorArgs);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function getAttribute(int $name): mixed
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->getAttribute($name);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function getColumnMeta(int $column): array|false
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->getColumnMeta($column);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function getIterator(): \Iterator
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return new \ArrayIterator([]);
        }

        try {
            return @$this->statement->getIterator();
        } catch (\PDOException $e) {
            return new \ArrayIterator([]);
        }
    }

    public function nextRowset(): bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->nextRowset();
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function rowCount(): int
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return 0;
        }

        try {
            return @$this->statement->rowCount();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return false;
        }

        try {
            return @$this->statement->setAttribute($attribute, $value);
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function setFetchMode(int $mode, ...$more): bool
    {
        if (!isset($this->statement) || !in_array($this->statement->errorCode(), [null, '00000'])) {
            return true;
        }

        try {
            return @$this->statement->setFetchMode($mode, ...$more);
        } catch (\PDOException $e) {
            return true;
        }
    }
}
