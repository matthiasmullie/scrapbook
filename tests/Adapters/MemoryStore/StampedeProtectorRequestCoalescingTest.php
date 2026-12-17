<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Tests\Adapters\MemoryStore;

use MatthiasMullie\Scrapbook\Tests\Scale\StampedeProtector\AbstractRequestCoalescingTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('stampede')]
#[Group('request-coalescing')]
class StampedeProtectorRequestCoalescingTest extends AbstractRequestCoalescingTestCase
{
    use AdapterProviderTrait;
}
