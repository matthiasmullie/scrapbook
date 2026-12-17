<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Tests\Adapters\Couchbase;

use MatthiasMullie\Scrapbook\Tests\Scale\StampedeProtector\AbstractRequestCoalescingTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('stampede')]
class StampedeProtectorRequestCoalescingTest extends AbstractRequestCoalescingTestCase
{
    use AdapterProviderTrait;
}
