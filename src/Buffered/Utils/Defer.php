<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Buffered\Utils;

use MatthiasMullie\Scrapbook\Exception\UncommittedTransaction;
use MatthiasMullie\Scrapbook\KeyValueStore;

/**
 * This is a helper class for transactions. It will optimize the write going
 * out and take care of rolling back.
 *
 * Optimizations will be:
 * * multiple set() values (with the same expiration) will be applied in a
 *   single setMulti()
 * * for a set() followed by another set() on the same key, only the latter
 *   one will be applied
 * * same for an replace() followed by an increment(), or whatever operation
 *   happens on the same key: if we can pre-calculate the end result, we'll
 *   only execute 1 operation with the end result
 * * operations before a flush() will not be executed, they'll just be lost
 *
 * Rollback strategy includes:
 * * fetching the original value of operations prone to fail (add, replace &
 *   cas) prior to executing them
 * * executing said operations before the others, to minimize changes of
 *   interfering concurrent writes
 * * if the commit fails, said original values will be restored in case the
 *   new value had already been stored
 *
 * This class must never receive invalid data. E.g. a "replace" can never
 * follow a "delete" of the same key. This should be guaranteed by whatever
 * uses this class: there is no point in re-implementing these checks here.
 * The only acceptable conflicts are when cache values have changed outside,
 * from another process. Those will be handled by this class.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class Defer
{
    /**
     * Cache to write to.
     */
    protected KeyValueStore $cache;

    /**
     * All updates will be scheduled by key. If there are multiple updates
     * for a key, they can just be folded together.
     * E.g. 2 sets, the later will override the former.
     * E.g. set + increment, might as well set incremented value immediately.
     *
     * This is going to be an array that holds horrible arrays of update data,
     * being:
     * * 0: the operation name (set, add, ...) so we're able to sort them
     * * 1: a callable, to apply the update to cache
     * * 2: the array of data to supply to the callable
     *
     * @var array[]
     */
    protected array $keys = [];

    /**
     * Flush is special - it's not specific to (a) key(s), so we can't store
     * it to $keys.
     */
    protected bool $flush = false;

    public function __construct(KeyValueStore $cache)
    {
        $this->cache = $cache;
    }

    /**
     * @throws UncommittedTransaction
     */
    public function __destruct()
    {
        if (!empty($this->keys)) {
            throw new UncommittedTransaction('Transaction is about to be destroyed without having been committed or rolled back.');
        }
    }

    public function set(string $key, mixed $value, int $expire): void
    {
        $args = [
            'key' => $key,
            'value' => $value,
            'expire' => $expire,
        ];
        $this->keys[$key] = [__FUNCTION__, [$this->cache, __FUNCTION__], $args];
    }

    public function setMulti(array $items, int $expire): void
    {
        foreach ($items as $key => $value) {
            // PHP treats numeric keys as integers, but they're allowed
            $key = (string) $key;
            $this->set($key, $value, $expire);
        }
    }

    public function delete(string $key): void
    {
        $args = ['key' => $key];
        $this->keys[$key] = [__FUNCTION__, [$this->cache, __FUNCTION__], $args];
    }

    /**
     * @param string[] $keys
     */
    public function deleteMulti(array $keys): void
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
    }

    public function add(string $key, mixed $value, int $expire): void
    {
        $args = [
            'key' => $key,
            'value' => $value,
            'expire' => $expire,
        ];
        $this->keys[$key] = [__FUNCTION__, [$this->cache, __FUNCTION__], $args];
    }

    public function replace(string $key, mixed $value, int $expire): void
    {
        $args = [
            'key' => $key,
            'value' => $value,
            'expire' => $expire,
        ];
        $this->keys[$key] = [__FUNCTION__, [$this->cache, __FUNCTION__], $args];
    }

    /**
     * @param mixed $originalValue No real CAS token, but the original value for this key
     */
    public function cas(mixed $originalValue, string $key, mixed $value, int $expire): void
    {
        /*
         * If we made it here, we're sure that logically, the CAS applies with
         * respect to other operations in this transaction. That means we don't
         * have to verify the token here: whatever has already been set/add/
         * replace/cas will have taken care of that and we already know this one
         * applies on top op that change. We can just fold it in there & update
         * the value we set initially.
         */
        if (isset($this->keys[$key]) && in_array($this->keys[$key][0], ['set', 'add', 'replace', 'cas'])) {
            $this->keys[$key][2]['value'] = $value;
            $this->keys[$key][2]['expire'] = $expire;

            return;
        }

        $cache = $this->cache;
        $callback = static function (mixed $originalValue, string $key, mixed $value, int $expire) use ($cache): bool {
            // check if given (local) CAS token was known
            if ($originalValue === null) {
                return false;
            }

            // fetch data from real cache, getting new valid CAS token
            $current = $cache->get($key, $token);

            // check if the value we just read from real cache is still the same
            // as the one we saved when doing the original fetch
            if (serialize($current) === $originalValue) {
                // everything still checked out, CAS the value for real now
                return $cache->cas($token, $key, $value, $expire);
            }

            return false;
        };

        $args = [
            'originalValue' => $originalValue,
            'key' => $key,
            'value' => $value,
            'expire' => $expire,
        ];
        $this->keys[$key] = [__FUNCTION__, $callback, $args];
    }

    public function increment(string $key, int $offset, int $initial, int $expire): void
    {
        $this->doIncrement(__FUNCTION__, $key, $offset, $initial, $expire);
    }

    public function decrement(string $key, int $offset, int $initial, int $expire): void
    {
        $this->doIncrement(__FUNCTION__, $key, $offset, $initial, $expire);
    }

    protected function doIncrement(string $operation, string $key, int $offset, int $initial, int $expire): void
    {
        if (isset($this->keys[$key])) {
            if (in_array($this->keys[$key][0], ['set', 'add', 'replace', 'cas'])) {
                // we're trying to in-/decrement a key that's only just being stored
                // in this transaction - might as well combine those
                $symbol = $operation === 'increment' ? 1 : -1;
                $this->keys[$key][2]['value'] = max(0, $this->keys[$key][2]['value'] + $symbol * $offset);
                $this->keys[$key][2]['expire'] = $expire;
            } elseif (in_array($this->keys[$key][0], ['increment', 'decrement'])) {
                // we're trying to increment a key that's already being incremented
                // or decremented in this transaction - might as well combine those

                // we may be combining an increment with a decrement
                // we must carefully figure out how these 2 apply against each other
                $symbol = $this->keys[$key][0] === 'increment' ? 1 : -1;
                $previous = $symbol * $this->keys[$key][2]['offset'];

                $symbol = $operation === 'increment' ? 1 : -1;
                $current = $symbol * $offset;

                $offset = (int) ($previous + $current);
                // initial value must also be adjusted to include the new offset
                $initial = max(0, $this->keys[$key][2]['initial'] + $current);

                // special case: increment/decrement canceling each other out
                // must not result in an increment/decrement with offset 0,
                // which would be rejected by adapters
                if ($offset === 0) {
                    $cache = $this->cache;
                    $args = ['key' => $key, 'value' => $initial, 'expire' => $expire];
                    $this->keys[$key] = ['add', static function (string $key, int $value, int $expire) use ($cache): bool {
                        // only needs to exist; if it already does, that's fine too
                        // note: explicitly *not* doing `set` here to minimize overwriting
                        // other operations that might've happened in other processes)
                        $cache->add($key, $value, $expire);

                        return true;
                    }, $args];

                    return;
                }

                // adjust operation - it might just have switched from increment to
                // decrement or vice versa
                $operation = $offset >= 0 ? 'increment' : 'decrement';
                $args = [
                    'key' => $key,
                    'offset' => abs($offset),
                    'initial' => $initial,
                    'expire' => $expire,
                ];
                $this->keys[$key] = [$operation, [$this->cache, $operation], $args];
            } elseif ($this->keys[$key][0] === 'delete') {
                // after deleting a key, an in-/decrement just initializes it
                $this->set($key, $initial, $expire);
            } else {
                // touch becomes useless if incrementing/decrementing after
                unset($this->keys[$key]);
            }
        }

        if (!isset($this->keys[$key])) {
            $args = [
                'key' => $key,
                'offset' => $offset,
                'initial' => $initial,
                'expire' => $expire,
            ];
            $this->keys[$key] = [$operation, [$this->cache, $operation], $args];
        }
    }

    public function touch(string $key, int $expire): void
    {
        if (isset($this->keys[$key][2]['expire'])) {
            // changing expiration time of a value we're already storing in
            // this transaction - might as well just set new expiration time
            // right away
            $this->keys[$key][2]['expire'] = $expire;
        } else {
            $args = [
                'key' => $key,
                'expire' => $expire,
            ];
            $this->keys[$key] = [__FUNCTION__, [$this->cache, __FUNCTION__], $args];
        }
    }

    public function flush(): void
    {
        // clear all scheduled updates, they'll be wiped out after this anyway
        $this->keys = [];
        $this->flush = true;
    }

    /**
     * Clears all scheduled writes.
     */
    public function clear(): void
    {
        $this->keys = [];
        $this->flush = false;
    }

    /**
     * Commit all deferred writes to cache.
     *
     * When the commit fails, no changes in this transaction will be applied
     * (and those that had already been applied will be undone). False will
     * be returned in that case.
     */
    public function commit(): bool
    {
        [$old, $new] = $this->generateRollback();
        $updates = $this->generateUpdates();
        $updates = $this->combineUpdates($updates);
        usort($updates, [$this, 'sortUpdates']);

        foreach ($updates as $update) {
            // apply update to cache & receive a simple bool to indicate
            // success (true) or failure (false)
            [, $callback, $args] = $update;
            $success = call_user_func_array($callback, $args);
            if ($success === false) {
                $this->rollback($old, $new);

                return false;
            }
        }

        $this->clear();

        return true;
    }

    /**
     * Roll the cache back to pre-transaction state by comparing the current
     * cache values with what we planned to set them to.
     */
    protected function rollback(array $old, array $new): void
    {
        $keys = array_keys($new);
        $currentValues = $this->cache->getMulti($keys, $tokens);
        foreach ($currentValues as $key => $currentValue) {
            $token = $tokens[$key];

            /*
             * If the value right now equals the one we planned to write, it
             * should be restored to what it was before. If it's yet something
             * else, another process must've stored it and we should leave it
             * alone.
             */
            if (serialize($currentValue) === serialize($new[$key])) {
                if (array_key_exists($key, $old)) {
                    /*
                     * CAS the rollback. If it fails, that means another process
                     * has stored in the meantime and we can just leave it alone.
                     * Note that we can't know the original expiration time!
                     */
                    $this->cache->cas($token, $key, $old[$key], 0);
                } else {
                    $this->cache->delete($key);
                }
            }
        }

        $this->clear();
    }

    /**
     * Since we can't perform true atomic transactions, we'll fake it.
     * Most of the operations (set, touch, ...) can't fail. We'll do those last.
     * We'll first schedule the operations that can fail (cas, replace, add)
     * to minimize chances of another process overwriting those values in the
     * meantime.
     * But it could still happen, so we should fetch the current values for all
     * unsafe operations. If the transaction fails, we can then restore them.
     *
     * @return array[] Array of 2 [key => value] maps: current & scheduled data
     */
    protected function generateRollback(): array
    {
        $keys = [];
        $new = [];

        foreach ($this->keys as $key => $data) {
            $operation = $data[0];

            if (in_array($operation, ['cas', 'replace', 'add'])) {
                $keys[] = $key;
                $new[$key] = $data[2]['value'];
            }
        }

        if (empty($keys)) {
            return [[], []];
        }

        // fetch the existing data & return the planned new data as well
        $current = $this->cache->getMulti($keys);

        return [$current, $new];
    }

    /**
     * By storing all updates by key, we've already made sure we don't perform
     * redundant operations on a per-key basis. Now we'll turn those into
     * actual updates.
     */
    protected function generateUpdates(): array
    {
        $updates = [];

        if ($this->flush) {
            $updates[] = ['flush', [$this->cache, 'flush'], []];
        }

        foreach ($this->keys as $data) {
            $updates[] = $data;
        }

        return $updates;
    }

    /**
     * We may have multiple sets & deletes, which can be combined into a single
     * setMulti or deleteMulti operation.
     */
    protected function combineUpdates(array $updates): array
    {
        $setMulti = [];
        $deleteMulti = [];

        foreach ($updates as $i => $update) {
            [$operation, , $args] = $update;

            switch ($operation) {
                // all set & delete operations can be grouped into setMulti & deleteMulti
                case 'set':
                    unset($updates[$i]);

                    // only group sets with same expiration
                    $setMulti[$args['expire']][$args['key']] = $args['value'];
                    break;
                case 'delete':
                    unset($updates[$i]);

                    $deleteMulti[] = $args['key'];
                    break;
                default:
                    break;
            }
        }

        if (!empty($setMulti)) {
            $cache = $this->cache;

            /*
             * We'll use the return value of all deferred writes to check if they
             * should be rolled back.
             * commit() expects a single bool, not a per-key array of success bools.
             */
            $callback = static function (array $items, int $expire) use ($cache): bool {
                $success = $cache->setMulti($items, $expire);

                return !in_array(false, $success, true);
            };

            foreach ($setMulti as $expire => $items) {
                $updates[] = ['setMulti', $callback, [$items, $expire]];
            }
        }

        if (!empty($deleteMulti)) {
            $cache = $this->cache;

            /*
             * commit() expected a single bool, not an array of success bools.
             * Besides, deleteMulti() is never cause for failure here: if the
             * key didn't exist because it has been deleted elsewhere already,
             * the data isn't corrupt, it's still as we'd expect it.
             */
            $callback = static function (array $keys) use ($cache): bool {
                $cache->deleteMulti($keys);

                return true;
            };

            $updates[] = ['deleteMulti', $callback, [$deleteMulti]];
        }

        return $updates;
    }

    /**
     * Change the order of the updates in this transaction to ensure we have those
     * most likely to fail first. That'll decrease odds of having to roll back, and
     * make rolling back easier.
     *
     * @param array $a Update, where index 0 is the operation name
     * @param array $b Update, where index 0 is the operation name
     */
    protected function sortUpdates(array $a, array $b): int
    {
        $updateOrder = [
            // there's no point in applying this after doing the below updates
            // we also shouldn't really worry about cas/replace failing after this,
            // there won't be any after cache having been flushed
            'flush',

            // prone to fail: they depend on certain conditions (token must match
            // or value must (not) exist)
            'cas',
            'replace',
            'add',

            // unlikely/impossible to fail, assuming the input is valid
            'touch',
            'increment',
            'decrement',
            'set', 'setMulti',
            'delete', 'deleteMulti',
        ];

        if ($a[0] === $b[0]) {
            return 0;
        }

        return array_search($a[0], $updateOrder, true) < array_search($b[0], $updateOrder, true) ? -1 : 1;
    }
}
