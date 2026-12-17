<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Tests\Adapters\MemoryStore;

use MatthiasMullie\Scrapbook\Tests\Scale\StampedeProtector\AbstractStaleWhileRevalidateTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('stampede')]
#[Group('stale-while-revalidate')]
class StampedeProtectorStaleWhileRevalidateTest extends AbstractStaleWhileRevalidateTestCase
{
    use AdapterProviderTrait;
}
