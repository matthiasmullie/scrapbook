<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Tests\Scale\StampedeProtector;

use MatthiasMullie\Scrapbook\Adapters\Apc;
use MatthiasMullie\Scrapbook\Adapters\Couchbase;
use MatthiasMullie\Scrapbook\Adapters\Memcached;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Adapters\Redis;
use MatthiasMullie\Scrapbook\Adapters\SQL;
use MatthiasMullie\Scrapbook\KeyValueStore;
use MatthiasMullie\Scrapbook\Scale\StampedeProtector\StaleWhileRevalidate;
use MatthiasMullie\Scrapbook\Tests\AbstractKeyValueStoreTestCase;

abstract class AbstractStaleWhileRevalidateTestCase extends AbstractKeyValueStoreTestCase
{
    /**
     * Time (in seconds) to protect against stampede.
     *
     * @var int
     */
    protected const SLA = 1;

    public function getTestKeyValueStore(KeyValueStore $keyValueStore): KeyValueStore
    {
        return new StaleWhileRevalidate($keyValueStore, static::SLA);
    }

    public function testStampedeGetExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value', 2);
        $this->adapterKeyValueStore->set('key.stampede-swr', 0, 1);

        /*
         * Verify that we WERE able to fetch the value and DIDN'T alter the
         * "stampede" indicator file.
         */
        $this->assertEquals('value', $this->testKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeGetExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that we WEREN'T able to fetch the value, even though it is
         * still in cache to be served stale, and DID create a tmp "stampede"
         * indicator file to allow follow-up calls to serve stale (while this
         * one is regenerating.)
         */
        $this->assertFalse($this->testKeyValueStore->get('key'));
        $this->assertEquals('swr', $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeGetExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that we WERE able to fetch the stale value.
         */
        $this->assertEquals('stale-value', $this->testKeyValueStore->get('key'));
    }

    public function testStampedeGetNonExisting(): void
    {
        /*
         * Verify that we WEREN'T able to fetch the value and DIDN'T create a
         * tmp "stampede" indicator file.
         */
        $this->assertFalse($this->testKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeGetStampede(): void
    {
        if (!$this->isForkable()) {
            $this->markTestSkipped("Can't test stampede without forking");
        }

        // setup: value still in cache, but expired (no .stampede-swr)
        $this->adapterKeyValueStore->set('key', 'stale-value');

        $pid = pcntl_fork();
        if ($pid === -1) {
            // can't fork, ignore this test...
        } elseif ($pid === 0) {
            // request expired key: this should make us go in stampede-
            // protection mode if another process/thread requests it again...
            $this->testKeyValueStore->get('key');

            // meanwhile, sleep for a small portion of the stampede-protection
            // time - this could be an expensive computation
            usleep((int) (static::SLA / 10 * 1000000 + 1));

            // now that we've computed the new value, store it!
            $this->assertTrue($this->testKeyValueStore->set('key', 'value'));

            // exit child process, since I don't want the child to output any
            // test results (would be rather confusing to have output twice)
            exit;
        } else {
            /*
             * Thread execution is in OS scheduler's hands. We don't want to
             * start testing stampede protection until the other thread has done
             * the first request though, so let's wait a bit...
             */
            while ($this->adapterKeyValueStore->get('key.stampede-swr') !== 'swr') {
                usleep(200);
            }

            // verify that we got the stale value while the key was under protection
            $this->assertEquals('stale-value', $this->testKeyValueStore->get('key'));

            // wait for revalidated value to become available
            while ($this->adapterKeyValueStore->get('key.stampede-swr') !== 0) {
                usleep(200);
            }

            // verify that we got the new value
            $this->assertEquals('value', $this->testKeyValueStore->get('key'));

            pcntl_waitpid(0, $status, WNOHANG);
        }
    }

    public function testStampedeGetMultiExisting(): void
    {
        $this->adapterKeyValueStore->setMulti(['key' => 'value', 'key2' => 'value2']);
        $this->adapterKeyValueStore->setMulti(['key.stampede-swr' => 0, 'key2.stampede-swr' => 0]);

        /*
         * Verify that we WERE able to fetch the values and DIDN'T change tmp
         * "stampede" indicator files.
         */
        $this->assertEquals(
            ['key' => 'value', 'key2' => 'value2'],
            $this->testKeyValueStore->getMulti(['key', 'key2']),
        );
        $this->assertEquals(
            ['key.stampede-swr' => 0, 'key2.stampede-swr' => 0],
            $this->adapterKeyValueStore->getMulti(['key.stampede-swr', 'key2.stampede-swr']),
        );
    }

    public function testStampedeGetMultiExpired(): void
    {
        $this->adapterKeyValueStore->setMulti(['key' => 'stale-value', 'key2' => 'stale-value2']);

        /*
         * Verify that we WEREN'T able to fetch the values, even though they're
         * still in cache to be served stale, and DID create tmp "stampede"
         * indicator files to allow follow-up calls to serve stale (while this
         * one is regenerating.)
         */
        $this->assertEquals([], $this->testKeyValueStore->getMulti(['key', 'key2']));
        $this->assertEquals(['key.stampede-swr' => 'swr', 'key2.stampede-swr' => 'swr'], $this->adapterKeyValueStore->getMulti(['key.stampede-swr', 'key2.stampede-swr']));
    }

    public function testStampedeGetMultiExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->setMulti(['key' => 'stale-value', 'key2' => 'stale-value2']);
        $this->adapterKeyValueStore->setMulti(['key.stampede-swr' => 'swr', 'key2.stampede-swr' => 'swr']);

        /*
         * Verify that we WERE able to fetch the stale values.
         */
        $this->assertEquals(['key' => 'stale-value', 'key2' => 'stale-value2'], $this->testKeyValueStore->getMulti(['key', 'key2']));
    }

    public function testStampedeGetMultiNonExisting(): void
    {
        /*
         * Verify that we WEREN'T able to fetch the value and DIDN'T create a
         * tmp "stampede" indicator file.
         */
        $this->assertEquals(
            [],
            $this->testKeyValueStore->getMulti(['key', 'key2']),
        );
        $this->assertEquals(
            [],
            $this->adapterKeyValueStore->getMulti(['key.stampede-swr', 'key2.stampede-swr']),
        );
    }

    public function testStampedeGetMultiOfAllKinds(): void
    {
        // key = valid
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);
        // key2 = expired
        $this->adapterKeyValueStore->set('key2', 'stale-value');
        // key3 = expired, but revalidating
        $this->adapterKeyValueStore->set('key3', 'stale-value-revalidating');
        $this->adapterKeyValueStore->set('key3.stampede-swr', 'swr');
        // key4 = non-existing

        /*
         * Verify that we got the valid & stale-but-revalidating values, and
         * that a revalidating entry was also created for the other stale one
         * that was not already being revalidated.
         */
        $this->assertEquals(
            ['key' => 'value', 'key3' => 'stale-value-revalidating'],
            $this->testKeyValueStore->getMulti(['key', 'key2', 'key3', 'key4']),
        );
        $this->assertEquals(
            ['key.stampede-swr' => 0, 'key2.stampede-swr' => 'swr', 'key3.stampede-swr' => 'swr'],
            $this->adapterKeyValueStore->getMulti(['key.stampede-swr', 'key2.stampede-swr', 'key3.stampede-swr', 'key4.stampede-swr']),
        );
    }

    public function testStampedeGetMultiStampede(): void
    {
        if (!$this->isForkable()) {
            $this->markTestSkipped("Can't test stampede without forking");
        }

        // key = valid
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);
        // key2 = expired
        $this->adapterKeyValueStore->set('key2', 'stale-value');
        // key3 = expired, but revalidating
        $this->adapterKeyValueStore->set('key3', 'stale-value-revalidating');
        $this->adapterKeyValueStore->set('key3.stampede-swr', 'swr');
        // key4 = non-existing

        $pid = pcntl_fork();
        if ($pid === -1) {
            // can't fork, ignore this test...
        } elseif ($pid === 0) {
            // request expired key: this should make us go in stampede-
            // protection mode if another process/thread requests it again...
            $this->testKeyValueStore->getMulti(['key', 'key2', 'key3', 'key4']);

            // meanwhile, sleep for a small portion of the stampede-protection
            // time - this could be an expensive computation
            usleep((int) (static::SLA / 10 * 1000000 + 1));

            // now that we've computed the new value, store it!
            $this->assertTrue($this->testKeyValueStore->set('key2', 'value2'));

            // exit child process, since I don't want the child to output any
            // test results (would be rather confusing to have output twice)
            exit;
        } else {
            /*
             * Thread execution is in OS scheduler's hands. We don't want to
             * start testing stampede protection until the other thread has done
             * the first request though, so let's wait a bit...
             */
            while ($this->adapterKeyValueStore->get('key2.stampede-swr') !== 'swr') {
                usleep(200);
            }

            // verify that we got the stale value while the key was under protection
            $this->assertEquals(
                ['key' => 'value', 'key2' => 'stale-value', 'key3' => 'stale-value-revalidating'],
                $this->testKeyValueStore->getMulti(['key', 'key2', 'key3', 'key4']),
            );

            // wait for revalidated value to become available
            while ($this->adapterKeyValueStore->get('key2.stampede-swr') !== 0) {
                usleep(200);
            }

            // verify that we got the new value
            $this->assertEquals(
                ['key' => 'value', 'key2' => 'value2', 'key3' => 'stale-value-revalidating'],
                $this->testKeyValueStore->getMulti(['key', 'key2', 'key3', 'key4']),
            );

            pcntl_waitpid(0, $status, WNOHANG);
        }
    }

    public function testStampedeDeleteExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to delete the value and that both the
         * value and its TTL indicator are gone.
         */
        $this->assertTrue($this->testKeyValueStore->delete('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDeleteExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that `false` is returned (as if there was no (valid) value
         * there anymore) but the value is truly deleted.
         */
        $this->assertFalse($this->testKeyValueStore->delete('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
    }

    public function testStampedeDeleteNonExisting(): void
    {
        $this->assertFalse($this->testKeyValueStore->delete('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
    }

    public function testStampedeDeleteMultiExisting(): void
    {
        $this->adapterKeyValueStore->setMulti(['key' => 'value', 'key2' => 'value2']);
        $this->adapterKeyValueStore->setMulti(['key.stampede-swr' => 0, 'key2.stampede-swr' => 0]);

        /*
         * Verify that we WERE able to delete the values and that both the
         * values and their TTL indicators are gone.
         */
        $this->assertEquals(
            ['key' => true, 'key2' => true],
            $this->testKeyValueStore->deleteMulti(['key', 'key2']),
        );
        $this->assertEquals(
            [],
            $this->adapterKeyValueStore->getMulti(['key', 'key2', 'key.stampede-swr', 'key2.stampede-swr']),
        );
    }

    public function testStampedeDeleteMultiExpired(): void
    {
        $this->adapterKeyValueStore->setMulti(['key' => 'stale-value', 'key2' => 'stale-value2']);

        /*
         * Verify that `false` is returned (as if there was no (valid) value
         * there anymore) but the value is truly deleted.
         */
        $this->assertEquals(['key' => false, 'key2' => false], $this->testKeyValueStore->deleteMulti(['key', 'key2']));
        $this->assertEquals([], $this->adapterKeyValueStore->getMulti(['key', 'key2', 'key.stampede-swr', 'key2.stampede-swr']));
    }

    public function testStampedeDeleteMultiNonExisting(): void
    {
        $this->assertEquals(
            ['key' => false, 'key2' => false],
            $this->testKeyValueStore->deleteMulti(['key', 'key2']),
        );
        $this->assertEquals(
            [],
            $this->adapterKeyValueStore->getMulti(['key', 'key2']),
        );
    }

    public function testStampedeDeleteMultiOfAllKinds(): void
    {
        // key = valid
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);
        // key2 = expired
        $this->adapterKeyValueStore->set('key2', 'stale-value');
        // key3 = expired, but revalidating
        $this->adapterKeyValueStore->set('key3', 'stale-value-revalidating');
        $this->adapterKeyValueStore->set('key3.stampede-swr', 'swr');
        // key4 = non-existing

        /*
         * Verify that the valid & non-existing keys report accurately, and
         * that all values and TTL indicators are gone.
         */
        $this->assertEquals(
            ['key' => true, 'key2' => false, 'key3' => false, 'key4' => false],
            $this->testKeyValueStore->deleteMulti(['key', 'key2', 'key3', 'key4']),
        );
        $this->assertEquals(
            [],
            $this->adapterKeyValueStore->getMulti([
                'key', 'key2', 'key3', 'key4',
                'key.stampede-swr', 'key2.stampede-swr', 'key3.stampede-swr', 'key4.stampede-swr',
            ]),
        );
    }

    public function testStampedeAddExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WEREN'T able to add the value, since a valid value
         * already exists, and that the original value is unchanged.
         */
        $this->assertFalse($this->testKeyValueStore->add('key', 'new-value'));
        $this->assertEquals('value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeAddExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that we WERE able to add the value, since the existing one
         * is expired (only kept around to serve stale), and that we DID
         * create a TTL indicator.
         */
        $this->assertTrue($this->testKeyValueStore->add('key', 'value'));
        $this->assertEquals('value', $this->testKeyValueStore->get('key'));
        $this->assertEquals('value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeAddExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that the process that got the cache miss (and is now tasked
         * with revalidating) WAS able to add the new value, and that the
         * "revalidating" indicator was replaced by a TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->get('key'));
        $this->assertEquals('swr', $this->adapterKeyValueStore->get('key.stampede-swr'));
        $this->assertTrue($this->testKeyValueStore->add('key', 'value'));
        $this->assertEquals('value', $this->testKeyValueStore->get('key'));
        $this->assertEquals('value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeAddNonExisting(): void
    {
        /*
         * Verify that we WERE able to add the value and DID create a TTL
         * indicator.
         */
        $this->assertTrue($this->testKeyValueStore->add('key', 'value'));
        $this->assertEquals('value', $this->testKeyValueStore->get('key'));
        $this->assertEquals('value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeReplaceExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to replace the value and that the TTL
         * indicator is still present.
         */
        $this->assertTrue($this->testKeyValueStore->replace('key', 'new-value'));
        $this->assertEquals('new-value', $this->testKeyValueStore->get('key'));
        $this->assertEquals('new-value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(1, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeReplaceExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that we WEREN'T able to replace the value, since the
         * existing one is expired (only kept around to serve stale), and
         * that we DIDN'T create a TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->replace('key', 'value'));
        $this->assertEquals('stale-value', $this->adapterKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeReplaceNonExisting(): void
    {
        /*
         * Verify that we WEREN'T able to replace the value and DIDN'T create
         * any value or TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->replace('key', 'value'));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeCasExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to CAS the value and that the TTL
         * indicator is still present.
         */
        $this->testKeyValueStore->get('key', $token);
        $this->assertTrue($this->testKeyValueStore->cas($token, 'key', 'new-value'));
        $this->assertEquals('new-value', $this->testKeyValueStore->get('key'));
        $this->assertEquals('new-value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeCasExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that we DIDN'T get a token for the expired value, so we
         * WEREN'T able to CAS it, and that we DIDN'T create a TTL indicator
         * (but a "revalidating" indicator instead, from the earlier get)
         */
        $this->assertFalse($this->testKeyValueStore->get('key', $token));
        $this->assertFalse($this->testKeyValueStore->cas($token, 'key', 'value'));
        $this->assertEquals('stale-value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals('swr', $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeCasNonExisting(): void
    {
        /*
         * Verify that we WEREN'T able to CAS the value and DIDN'T create any
         * value or TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->get('key', $token));
        $this->assertFalse($this->testKeyValueStore->cas($token, 'key', 'value'));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeIncrementExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 5);
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to increment the value and that the TTL
         * indicator is still present.
         */
        $this->assertEquals(6, $this->testKeyValueStore->increment('key', 1, 0));
        $this->assertEquals(6, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(1, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeIncrementExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 5);

        /*
         * Verify that the expired value was considered non-existing (so it
         * was reset to the initial value instead of incremented), and that
         * we DID create a TTL indicator.
         */
        $this->assertEquals(0, $this->testKeyValueStore->increment('key', 1, 0));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeIncrementNonExisting(): void
    {
        /*
         * Verify that the value was initialized and that we DID create a TTL
         * indicator.
         */
        $this->assertEquals(0, $this->testKeyValueStore->increment('key', 1, 0));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDecrementExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 5);
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to decrement the value and that the TTL
         * indicator is still present.
         */
        $this->assertEquals(4, $this->testKeyValueStore->decrement('key', 1, 0));
        $this->assertEquals(4, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(1, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDecrementExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 5);

        /*
         * Verify that the expired value was considered non-existing (so it
         * was reset to the initial value instead of decremented), and that
         * we DID create a TTL indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->decrement('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDecrementNonExisting(): void
    {
        /*
         * Verify that the value was initialized and that we DID create a TTL
         * indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->decrement('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeIncrementExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->set('key', 5);
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that the value under revalidation was considered expired (so
         * it was reset to the initial value instead of incremented), and that
         * the "revalidating" indicator was replaced by a TTL indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->increment('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeIncrementRevalidatingEvicted(): void
    {
        // the "revalidating" indicator can outlive the stale value it protects
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that the value was initialized, and that the "revalidating"
         * indicator was replaced by a TTL indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->increment('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDecrementExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->set('key', 5);
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that the value under revalidation was considered expired (so
         * it was reset to the initial value instead of decremented), and that
         * the "revalidating" indicator was replaced by a TTL indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->decrement('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeDecrementRevalidatingEvicted(): void
    {
        // the "revalidating" indicator can outlive the stale value it protects
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that the value was initialized, and that the "revalidating"
         * indicator was replaced by a TTL indicator.
         */
        $this->assertEquals(10, $this->testKeyValueStore->decrement('key', 1, 10));
        $this->assertEquals(10, $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(0, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeTouchExisting(): void
    {
        $this->adapterKeyValueStore->set('key', 'value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 0);

        /*
         * Verify that we WERE able to touch the value and that both the
         * value and its TTL indicator are still present.
         */
        $this->assertTrue($this->testKeyValueStore->touch('key', 10));
        $this->assertEquals('value', $this->adapterKeyValueStore->get('key'));
        $this->assertEquals(1, $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeTouchExpired(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');

        /*
         * Verify that we WEREN'T able to touch the value, since it is
         * expired (only kept around to serve stale), and that we DIDN'T
         * create a TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->touch('key', 10));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeTouchExpiredRevalidating(): void
    {
        $this->adapterKeyValueStore->set('key', 'stale-value');
        $this->adapterKeyValueStore->set('key.stampede-swr', 'swr');

        /*
         * Verify that we WEREN'T able to touch the value, since it is
         * expired (only kept around to serve stale), and that the
         * "revalidating" indicator is unchanged.
         */
        $this->assertFalse($this->testKeyValueStore->touch('key', 10));
        $this->assertEquals('swr', $this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    public function testStampedeTouchNonExisting(): void
    {
        /*
         * Verify that we WEREN'T able to touch the value and DIDN'T create
         * any value or TTL indicator.
         */
        $this->assertFalse($this->testKeyValueStore->touch('key', 10));
        $this->assertFalse($this->adapterKeyValueStore->get('key'));
        $this->assertFalse($this->adapterKeyValueStore->get('key.stampede-swr'));
    }

    /**
     * Forking the parent process is the only way to accurately test concurrent
     * requests. However, forking comes with its own set of problems, so we may
     * not want to do it in a bunch of cases.
     */
    protected function isForkable(): bool
    {
        if (!function_exists('pcntl_fork')) {
            return false;
        }

        // Now we know $cache will be just fine when forked, but we may be
        // running tests against multiple adapters & not all of them may be fine
        if (!$this->isForkableAdapter($this->adapterKeyValueStore)) {
            return false;
        }

        return true;
    }

    /**
     * Not all adapters (well, most actually) will handle forking well.
     * E.g. connections will be terminated as soon as child ends, ...
     */
    protected function isForkableAdapter(KeyValueStore $cache): bool
    {
        // MemoryStore can't share its "cache" (which is a PHP array) across
        // processes. Not only does stampede protection make no sense here, we
        // can't even properly test it.
        if ($cache instanceof MemoryStore) {
            return false;
        }

        // Memcached may become unreliable when forked
        // https://gist.github.com/matthiasmullie/e5e856b27ddb68d7cf80
        if ($cache instanceof Memcached) {
            return false;
        }

        // Couchbase, or at least in the config we're using it for tests, is
        // just like Memcached...
        if ($cache instanceof Couchbase) {
            return false;
        }

        // php-redis is known to exhibit connection issues because of pcntl_fork
        // https://github.com/phpredis/phpredis/issues/474
        if ($cache instanceof Redis) {
            return false;
        }

        // PDO connection is closed as soon as first thread finishes
        // http://php.net/manual/en/function.pcntl-fork.php#70721
        // https://bugs.php.net/bug.php?id=62571
        if ($cache instanceof SQL) {
            return false;
        }

        // Looks like Apc, threading & HHVM are not the greatest combo either...
        // https://travis-ci.org/matthiasmullie/scrapbook/jobs/91360815
        if ($cache instanceof Apc && defined('HHVM_VERSION')) {
            return false;
        }

        return true;
    }
}
