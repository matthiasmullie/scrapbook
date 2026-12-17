<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Scale\StampedeProtector;

use MatthiasMullie\Scrapbook\Exception\InvalidKey;
use MatthiasMullie\Scrapbook\KeyValueStore;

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
     * @param int $sla Stampede protection time, in seconds (or 0 for permanent)
     */
    public function __construct(KeyValueStore $cache, int $sla = 0)
    {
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
            $isValid = isset($values[$stampedeKey]) && $values[$stampedeKey] === self::INDICATOR_VALUE_TTL;
            $isRevalidating = isset($values[$stampedeKey]) && $values[$stampedeKey] === self::INDICATOR_VALUE_REVALIDATING;
            // note: $this->protect *attempts* to mark this key as "suspected
            // to be revalidated by this process" (because it will accurately
            // fail to return the expired value), but can still fail if another
            // has just snagged it, which is the exact same case as
            // $isRevalidating and warrants serving stale content
            if (
                isset($values[$key])
                && ($isValid || $isRevalidating || !in_array($key, $this->protect([$key])))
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
        $this->cache->setMulti(
            array_fill_keys(array_map([$this, 'stampedeKey'], array_keys($items)), self::INDICATOR_VALUE_TTL),
            $expire,
        );

        return $this->cache->setMulti($items, $this->staleTtl($expire));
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
        // status is wiped out as soon as somethings writes a new TTL, but it also
        // optimizes the amount of data requested on `get`, the hottest cache path.
        // Sadly, this means a little more work here, where, in order to know what
        // values to return, we need to know what that value was: a TTL key means
        // we've successfully deleted the value, but a revalidating status not,
        // because the value was actually already expired and not supposed to even
        // still be deletable.
        $keys = array_merge($keys, array_map([$this, 'stampedeKey'], $keys));
        $values = $this->cache->getMulti($keys);
        $deleted = $this->cache->deleteMulti($keys);

        // return values are also based on "existence"; i.e. if the value
        // didn't exist, false should be returned
        // since TTL is the true existence indicator, those are the values
        // we'll want to return
        return array_combine(
            array_slice($keys, 0, count($keys) / 2),
            array_map(
                static fn($key) => $deleted[$key] && ($values[$key] ?? null) !== self::INDICATOR_VALUE_REVALIDATING,
                array_keys(array_slice($deleted, count($keys) / 2)),
            ),
        );
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        // Unlike with `replace`, we can't check that status AND update the
        // expiration in a single atomic operation, so we'll have to bear the cost
        // here and do an additional `get` operation...
        $ttlValue = $this->cache->get($this->stampedeKey($key));
        if ($ttlValue !== false || $ttlValue === self::INDICATOR_VALUE_REVALIDATING) {
            return false;
        }

        return $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire)
            && $this->cache->set($key, $value, $this->staleTtl($expire));
    }

    public function replace(string $key, mixed $value, int $expire = 0): bool
    {
        // `increment` allows distinguishing ttl/protect + settings new expiration
        // in a single atomic operation:
        // - failure (false, because the indicator value is not numeric in that case),
        //   means the value is currently under protection - replace fails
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
        return $this->cache->set($key, $value, $this->staleTtl($expire));
    }

    public function cas(mixed $token, string $key, mixed $value, int $expire = 0): bool
    {
        return $this->cache->cas($token, $key, $value, $this->staleTtl($expire))
            && $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire);
    }

    public function increment(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        // `increment` allows distinguishing ttl/protect + settings new expiration
        // in a single atomic operation:
        // - if it failed (because the indicator value is not numeric in that case),
        //   the value is currently under protection, and we'll serve stale data
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);
        if ($ttlValue === false) {
            return $this->cache->get($key);
        }

        // - if we get a value different that $initial: it means the value already
        //   existed, and we can proceed to increment the real value
        if ($ttlValue > 0) {
            return $this->cache->increment($key, $offset, $initial, $this->staleTtl($expire));
        }

        // - if we got the initial value, it means the value didn't exist (expired),
        //   in which case we're starting over from $initial
        return $offset > 0 && $initial >= 0
            && $this->cache->set($key, $initial, $this->staleTtl($expire))
            && $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire)
            ? $initial
            : false;
    }

    public function decrement(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        // The stampede indicator serves a dual purpose: it is a TTL expiration
        // indicator, but also flags when a value is under revalidation protection.
        // `increment` allows distinguishing them in a single atomic operation:
        // - if it failed (because the indicator value is not numeric in that case),
        //   the value is currently under protection, and we'll serve stale data
        $ttlValue = $this->cache->increment($this->stampedeKey($key), 1, self::INDICATOR_VALUE_TTL, $expire);
        if ($ttlValue === false) {
            return $this->cache->get($key);
        }

        // - if we get a value different that $initial: it means the value already
        //   existed, and we can proceed to increment the real value
        if ($ttlValue > 0) {
            return $this->cache->decrement($key, $offset, $initial, $this->staleTtl($expire));
        }

        // - if we got the initial value, it means the value didn't exist (expired),
        //   in which case we're starting over from $initial
        return $offset > 0 && $initial >= 0
        && $this->cache->set($key, $initial, $this->staleTtl($expire))
        && $this->cache->set($this->stampedeKey($key), self::INDICATOR_VALUE_TTL, $expire)
            ? $initial
            : false;
    }

    public function touch(string $key, int $expire): bool
    {
        return $this->cache->touch($this->stampedeKey($key), $expire)
            && $this->cache->touch($key, $this->staleTtl($expire));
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

        // permanent protection; never expire
        if ($this->sla === 0) {
            return 0;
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
