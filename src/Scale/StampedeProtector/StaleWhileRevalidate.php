<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Scale\StampedeProtector;

use MatthiasMullie\Scrapbook\Exception\InvalidKey;
use MatthiasMullie\Scrapbook\KeyValueStore;
use MatthiasMullie\Scrapbook\Exception\InvalidArgument;

/**
 * Cache is usually used to reduce performing a complex operation. In case of a
 * cache miss, that operation is executed & the result is stored.
 *
 * A cache stampede happens when there are a lot of requests for data that is
 * not currently in cache. Examples could be:
 * * cache expires for something that is often under very heavy load
 * * sudden unexpected high load on something that is likely to not be in cache
 * In those cases, this huge amount of requests for data that is not at that
 * time in cache, causes that expensive operation to be executed a lot of times,
 * all at once.
 *
 * There are multiple strategies that can be applied to handle that, each with
 * their own benefits and flaws. This, stale-while-revalidate, is one of them.
 *
 * Instead of dropping items at their expiration time, we'll actually keep them
 * around for longer, and keep track of the intended expiration separately. If
 * one request then finds that that expiration time has been hit, it will act
 * as if the value no longer exists in cache, which signals the caller that it
 * is time to recompute it. Meanwhile, similar to the request coalescing
 * strategy, it will also mark that value as being revalidated, which in turn
 * informs all following callers that they don't need to recompute this.
 *
 * Instead of waiting for the new result, as is the case with request coalescing,
 * the later callers will simply return the old value - the one that was
 * supposed to be expired already - until the new one becomes available.
 *
 * The drawback of this approach is that it hinges on there being a stale value
 * available in the first place. If that is not the case, there'll be nothing to
 * work with and there will be a stampede after all.
 *
 * Note: this implementation depends on storing a second expiration, which comes
 * with trade-offs. As a guiding principle, these factors matter most when
 * tradeoffs must be weighed in this class, in order order of priority:
 * - reliability/correctness of all operations
 * - `get` and `getMulti` operations efficiency
 * - efficiency of the case where data exists
 * - rest
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2026, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class StaleWhileRevalidate implements KeyValueStore
{
    /**
     * We'll be using a separate key to store both the true TTL, as well as the
     * "revalidating" status. This is an optimization for the hot path (`get`
     * needs to request/check fewer data), but with the right values, we can
     * further optimize some of the write paths as well. TTL needs to be
     * numeric, and "revalidating" non-numeric: that way, we can use `increment`
     * to distinguish between states (non-numeric values can't increment;
     * non-existing entries will initialize at a specific value, existing TTL
     * will increment).
     */
    protected const INDICATOR_VALUE_TTL = 0;
    protected const INDICATOR_VALUE_REVALIDATING = 'swr';

    protected KeyValueStore $cache;

    /**
     * Amount of time, in seconds, this class guarantees protection.
     */
    protected int $sla;

    /**
     * @param KeyValueStore $cache The real cache we'll buffer for
     * @param int $sla Stampede protection time, in seconds
     *                 i.e.: the cache eviction TTL of the stale value (beyond key expiration)
     */
    public function __construct(KeyValueStore $cache, int $sla = 60)
    {
        if ($sla <= 0) {
            throw new InvalidArgument('Invalid SLA: ' . $sla . '. Must be greater than 0.');
        }

        $this->cache = $cache;
        $this->sla = $sla;
    }

    public function get(string $key, mixed &$token = null): mixed
    {
        $values = $this->getMulti([$key], $tokens);
        $token = $tokens[$key] ?? null;

        return $values[$key] ?? false;
    }

    public function getMulti(array $keys, ?array &$tokens = null): array
    {
        // fetch requested keys + stampede protection indicators at once
        $stampedeKeys = array_combine($keys, array_map([$this, 'stampedeKey'], $keys));
        $values = $this->cache->getMulti(
            array_merge($keys, array_values($stampedeKeys)),
            $tokens,
        );

        // collect results: everything still-valid or stale-but-being-revalidated
        $results = [];
        foreach ($keys as $key) {
            $stampedeKey = $stampedeKeys[$key];
            // note: $this->protect *attempts* to mark this key as "suspected
            // to be revalidated by this process" (because it will accurately
            // fail to return the expired value), but can still fail if another
            // has just snagged it, which is the exact same case as when it is
            // revalidating and warrants serving stale content
            if (
                isset($values[$key])
                && (isset($values[$stampedeKey]) || !in_array($key, $this->protect([$key])))
            ) {
                $results[$key] = $values[$key];
            }
        }

        // remove redundant (because their results are missing) tokens
        $tokens = array_intersect_key($tokens, $results);

        return $results;
    }

    public function set(string $key, mixed $value, int $expire = 0): bool
    {
        return $this->setMulti([$key => $value], $expire)[$key];
    }

    public function setMulti(array $items, int $expire = 0): array
    {
        $result = $this->cache->setMulti($items, $this->staleTtl($expire));
        $this->cache->setMulti(
            array_fill_keys(array_map([$this, 'stampedeKey'], array_keys(array_filter($result))), self::INDICATOR_VALUE_TTL),
            $expire,
        );

        return $result;
    }

    public function delete(string $key): bool
    {
        return $this->deleteMulti([$key])[$key];
    }

    public function deleteMulti(array $keys): array
    {
        // The stampede indicator serves a dual purpose: it is a TTL expiration
        // indicator, but also flags when a value is under revalidation protection.
        // This has been done for a couple of reasons: it ensures that revalidating
        // status is wiped out as soon as something writes a new TTL, but it also
        // optimizes the amount of data requested on `get`, the hottest cache path.
        // Sadly, this means a little more work here, where, in order to know what
        // values to return, we need to know what that value was: a TTL key means
        // we've successfully deleted the value, but a revalidating status not,
        // because the value was actually already expired and not supposed to even
        // still be deletable.
        $stampedeKeys = array_map([$this, 'stampedeKey'], $keys);
        $values = $this->cache->getMulti(array_merge($keys, $stampedeKeys));
        $deleted = $this->cache->deleteMulti(array_merge($keys, $stampedeKeys));

        $results = [];
        foreach ($keys as $i => $key) {
            $stampedeKey = $stampedeKeys[$i];
            // return values are also based on "existence"; i.e. if the value
            // didn't exist, false should be returned
            // since TTL is the true existence indicator, those are the values
            // we'll want to return
            $results[$key] = $deleted[$stampedeKey] && ($values[$stampedeKey] ?? null) !== self::INDICATOR_VALUE_REVALIDATING;
        }

        return $results;
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        // Unlike with `replace`, we can't check that status AND update the
        // expiration in a single atomic operation. Well, we can, but that
        // risks changing the TTL when the condition can not actually be
        // satisfied, which we can't unwind... In short: we'll have to bear
        // the cost here and do an additional get operation...
        $stampedeKey = $this->stampedeKey($key);
        $ttlValue = $this->cache->getMulti([$key, $stampedeKey], $tokens);

        // - original value doesn't even exist: perfect, that's what `add` is for
        //   (ttl will be `set` instead for safety, in case of lingering indicator)
        if (!isset($ttlValue[$key])) {
            return $this->cache->add($key, $value, $this->staleTtl($expire))
                && $this->cache->set($stampedeKey, self::INDICATOR_VALUE_TTL, $expire);
        }

        // - value already exists, but TTL expired: again, that's what `add` is for,
        //   but the actual value will have to be `set`
        if (!isset($ttlValue[$stampedeKey])) {
            return $this->cache->add($stampedeKey, self::INDICATOR_VALUE_REVALIDATING, $this->sla)
                && $this->cache->set($key, $value, $this->staleTtl($expire))
                && $this->cache->set($stampedeKey, self::INDICATOR_VALUE_TTL, $expire);
        }

        // - under protection (= akin to expired): fine
        if ($ttlValue[$stampedeKey] === self::INDICATOR_VALUE_REVALIDATING) {
            // CAS to avoid race conditions; only 1 process gets to successfully
            // change the value, others should fail explicitly
            return $this->cache->cas($tokens[$key], $key, $value, $this->staleTtl($expire))
                && $this->cache->set($stampedeKey, self::INDICATOR_VALUE_TTL, $expire);
        }

        return false;
    }

    public function replace(string $key, mixed $value, int $expire = 0): bool
    {
        // `increment` allows distinguishing ttl/protect + setting a new expiration
        // in a single atomic operation:
        // - failure (false, because the indicator value is not numeric in that case),
        //   means the value is currently under protection (a.k.a akin to expired
        //   until populated with a new value; i.e. nothing to replace) - replace fails
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);
        if ($ttlValue === false) {
            return false;
        }

        // - the initial value means the value didn't already exist (expired) - replace fails
        if ($ttlValue === self::INDICATOR_VALUE_TTL) {
            $this->cache->delete($this->stampedeKey($key));

            return false;
        }

        // - a value different from $initial means the value already existed, and we
        //   can proceed to replace
        // (sadly, we'll have to execute another request now for data integrity
        // reasons, because we will want to cas in order to avoid race conditions)
        $this->cache->get($key, $token);

        return $this->cache->cas($token, $key, $value, $this->staleTtl($expire));
    }

    public function cas(mixed $token, string $key, mixed $value, int $expire = 0): bool
    {
        return $this->cache->cas($token, $key, $value, $this->staleTtl($expire))
            && $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire);
    }

    public function increment(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        if ($offset <= 0 || $initial < 0) {
            return false;
        }

        // `increment` allows distinguishing between expired/protected/valid, plus
        // setting a new expiration time in a single atomic operation
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);

        // - if we get a value different than $initial: it means the value already
        //   existed, and we can proceed to increment the real value
        if ($ttlValue > self::INDICATOR_VALUE_TTL) {
            return $this->cache->increment($key, $offset, $initial, $this->staleTtl($expire));
        }

        // - if we got the initial value, it means the value didn't exist (expired),
        //   in which case we're starting over from $initial, so we'll unconditionally
        //   set the new ($initial) value; this may cause loss of increments from
        //   racing processes as this first one wins out. For relative expirations,
        //   this is essentially a non-issue: it would require a key being quiet enough
        //   to come to expire, to suddenly jump to multiple simultaneous requests.
        //   It may, however, strike in absolute time expiration windows, in which case,
        //   when the window resets (i.e. data expires), competing simultaneous
        //   increments may be lost.
        if ($ttlValue === self::INDICATOR_VALUE_TTL) {
            return $this->cache->set($key, $initial, $this->staleTtl($expire)) ? $initial : false;
        }

        // - if it failed (because the indicator value is not numeric in that case),
        //   the value is currently under protection, which is equivalent to "expired"
        //   and allows new data to be written (sadly, we'll have to execute another
        //   request now for data integrity reasons, because we will want to cas in
        //   order to avoid overwriting a racing increment that may have just changed it)
        $this->cache->get($key, $token);
        if ($this->cache->cas($token, $key, $initial, $this->staleTtl($expire))) {
            $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire);

            return $initial;
        }

        // last-ditch effort: CAS failing earlier means a racing process has just
        // set it, in which case it is highly probable that we can simply increment
        // that new value...
        $new = $this->cache->increment($key, $offset, $initial, $this->staleTtl($expire));

        if ($new !== false) {
            return $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire) ? $new : false;
        }

        return false;
    }

    public function decrement(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        if ($offset <= 0 || $initial < 0) {
            return false;
        }

        // `increment` allows distinguishing between expired/protected/valid, plus
        // setting a new expiration time in a single atomic operation
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);

        // - if we get a value different than $initial: it means the value already
        //   existed, and we can proceed to decrement the real value
        if ($ttlValue > self::INDICATOR_VALUE_TTL) {
            return $this->cache->decrement($key, $offset, $initial, $this->staleTtl($expire));
        }

        // - if we got the initial value, it means the value didn't exist (expired),
        //   in which case we're starting over from $initial, so we'll unconditionally
        //   set the new ($initial) value; this may cause loss of decrements from
        //   racing processes as this first one wins out. For relative expirations,
        //   this is essentially a non-issue: it would require a key being quiet enough
        //   to come to expire, to suddenly jump to multiple simultaneous requests.
        //   It may, however, strike in absolute time expiration windows, in which case,
        //   when the window resets (i.e. data expires), competing simultaneous
        //   decrements may be lost.
        if ($ttlValue === self::INDICATOR_VALUE_TTL) {
            return $this->cache->set($key, $initial, $this->staleTtl($expire)) ? $initial : false;
        }

        // - if it failed (because the indicator value is not numeric in that case),
        //   the value is currently under protection, which is equivalent to "expired"
        //   and allows new data to be written (sadly, we'll have to execute another
        //   request now for data integrity reasons, because we will want to cas in
        //   order to avoid overwriting a racing decrement that may have just changed it)
        $this->cache->get($key, $token);
        if ($this->cache->cas($token, $key, $initial, $this->staleTtl($expire))) {
            $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire);

            return $initial;
        }

        // last-ditch effort: CAS failing earlier means a racing process has just
        // set it, in which case it is highly probable that we can simply decrement
        // that new value...
        $new = $this->cache->decrement($key, $offset, $initial, $this->staleTtl($expire));
        if ($new !== false) {
            return $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire) ? $new : false;
        }

        return false;
    }

    public function touch(string $key, int $expire): bool
    {
        // increment only succeeds if the stampede key is of TTL type; if it's
        // an indicator for "revalidating" (which is actually just still "expired"),
        // it'll fail
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);

        // - a key marked as revalidating is still expired
        if ($ttlValue === false) {
            return false;
        }

        // - a newly initialized TTL value means there was none before; i.e. touch
        //   should not have succeeded, and we need to clean up after ourselves
        if ($ttlValue === self::INDICATOR_VALUE_TTL) {
            $this->cache->delete($this->stampedeKey($key));

            return false;
        }

        return $this->cache->touch($key, $this->staleTtl($expire));
    }

    public function flush(): bool
    {
        return $this->cache->flush();
    }

    public function getCollection(string $name): KeyValueStore
    {
        $collection = $this->cache->getCollection($name);

        return new static($collection, $this->sla);
    }

    /**
     * As soon as a key turns up empty (doesn't yet exist in cache), we'll
     * "protect" it for some time. This will be done by writing to a key similar
     * to the original key name. If this key is present (which it will only be
     * for a short amount of time) we'll know it's protected.
     *
     * @return string[] Array of keys that were successfully protected
     */
    protected function protect(array $keys): array
    {
        if (empty($keys)) {
            return [];
        }

        $success = [];
        foreach ($keys as $key) {
            /*
             * Key is add()ed because there may be multiple concurrent processes
             * that are both in the process of protecting - first one to add()
             * wins (and those are returned by the function, so those that are
             * failed to protect can be considered protected)
             */
            $success[$key] = $this->cache->add(
                $this->stampedeKey($key),
                self::INDICATOR_VALUE_REVALIDATING,
                $this->sla,
            );
        }

        return array_keys(array_filter($success));
    }

    protected function staleTtl(int $expire): int
    {
        // negative (intentionally expire) or 0 (never expire)
        // don't need additional expiration padding to allow
        // serving stale results
        if ($expire <= 0) {
            return $expire;
        }

        // addition of SLA will push expiration over 30d threshold,
        // at which point the TTL will be considered absolute time
        // rather than seconds from now
        if ($expire < 30 * 24 * 60 * 60 && $expire + $this->sla >= 30 * 24 * 60 * 60) {
            $expire += time();
        }

        return $expire + $this->sla;
    }

    /**
     * Data will be stored for longer than needed (so we can continue to serve it
     * stale, as needed), but we also need to keep track of the intended TTL to
     * verify when the data should be considered expired so the first caller can
     * begin rebuilding it, as well as keep track of when it is being rebuilt.
     * This key will serve double duty for both of these purposes.
     *
     * @throws InvalidKey
     */
    protected function stampedeKey(string $key): string
    {
        $suffix = '.stampede-swr';

        if (str_ends_with($key, $suffix)) {
            throw new InvalidKey("Invalid key: $key. Keys with suffix '$suffix' are reserved.");
        }

        return $key . $suffix;
    }
}
