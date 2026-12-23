<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Tests\Fixtures;

/**
 * Value object to test storage of serialized objects.
 * The serialized form of this object has a namespaced class name
 * (backslashes) and protected/private properties (NUL bytes).
 */
class ObjectValue
{
    private string $raw = "back\\slash\0nul";

    public function __construct(protected string $value) {}
}
