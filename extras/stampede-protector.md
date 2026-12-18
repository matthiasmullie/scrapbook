---
layout: extra
title: Stampede protection
description: A cache stampede happens when there are a lot of requests for data that is not currently in cache, causing a lot of concurrent complex operations. Scrapbook comes with 2 strategies to prevent that - request coalescing and stale-while-revalidate - so only 1 process regenerates the value instead of crippling the server.
summary: "When a popular value expires, only one process regenerates it while the others wait or get the stale value."
weight: 2
icon: shield
namespace: MatthiasMullie\Scrapbook\Scale\StampedeProtector
---

A cache stampede happens when there are a lot of requests for data that is not
currently in cache, causing a lot of concurrent complex operations. For example:

* cache expires for something that is often under very heavy load
* sudden unexpected high load on something that is likely to not be in cache

In those cases, this huge amount of requests for data that is not in cache at
that time causes that expensive operation to be executed a lot of times, all at
once.

There are multiple strategies that can be applied to handle that, each with
their own benefits and flaws. Scrapbook comes with 2 of them: request coalescing
and stale-while-revalidate. Both just wrap around any KeyValueStore and are
themselves a KeyValueStore. Just use them like you would use any cache, but
enjoy the stampede protection! Just make sure to always store data to the
caches you read from when they turn up empty.


## Request coalescing

```php
// boilerplate code example with Memcached, but any
// MatthiasMullie\Scrapbook\KeyValueStore adapter will work
$client = new \Memcached();
$client->addServer('localhost', 11211);
$cache = new \MatthiasMullie\Scrapbook\Adapters\Memcached($client);

// create request coalescing layer over our real cache
$cache = new \MatthiasMullie\Scrapbook\Scale\StampedeProtector\RequestCoalescing($cache);

// get a value
// if it's stampede-protected, it'll just take a little longer to return,
// otherwise there won't be any difference
$cache->get('key'); // returns 'value'
```

If a value can't be found in cache, a placeholder will be stored to indicate it
was requested but didn't exist. Every follow-up request for a short period of
time will find that indicator and know another process is already generating
that result, so those will just wait until it becomes available, rather than
crippling the servers.

The protection only lasts for a limited time (the second constructor argument,
in milliseconds, 1000 by default), in case the first process fails to store a
new value. After that, follow-up requests will no longer wait.

The drawback of this approach is the "waiting" part: all in-flight requests
are delayed until the new result becomes available. While this is still more
efficient compared to letting them all fight for resources to compute the
same thing, it can still cause congestion on another level.


## Stale-while-revalidate

```php
// boilerplate code example with Memcached, but any
// MatthiasMullie\Scrapbook\KeyValueStore adapter will work
$client = new \Memcached();
$client->addServer('localhost', 11211);
$cache = new \MatthiasMullie\Scrapbook\Adapters\Memcached($client);

// create stale-while-revalidate layer over our real cache
$cache = new \MatthiasMullie\Scrapbook\Scale\StampedeProtector\StaleWhileRevalidate($cache);

// get a value
// once it has expired, the first request gets nothing (and should regenerate
// the value), while the others get the stale value in the meantime
$cache->get('key'); // returns 'value'
```

Stale-while-revalidate tackles the main flaw of request coalescing. It still
makes sure only one process gets to repopulate the cache value, but rather than
waiting around for that data to become available, all other processes will
continue with the expired, stale value.

To make that possible, values are kept in cache for longer than their
expiration time, which is tracked separately. The first request after a value
has expired will act as if it no longer exists in cache, which signals the
caller that it is time to recompute it. All following requests get the stale
value until the new one has been stored.

The second constructor argument controls how long (in seconds) stale values are
kept around after they expire, 60 by default. That is also how long the first
process has to store a new value: once the stale value is gone, all requests
will find nothing in cache again.

The drawback of this approach is the reliance on having a stale value; an empty
cache remains prone to stampedes.
