---
layout: docs
title: Getting started
eyebrow: Start here
description: From zero to a working cache in a couple of minutes. Install Scrapbook, pick a backend, and start storing things.
permalink: /getting-started/
weight: 0
---

## 1. Install

Scrapbook is available on [Packagist](https://packagist.org/packages/matthiasmullie/scrapbook)
and requires PHP 8.0 or newer.

```sh
composer require matthiasmullie/scrapbook
```

## 2. Pick a backend

Create an adapter for the cache backend you want to use. Most adapters wrap a
client object that you configure exactly like you normally would. Here's Redis:

```php
$client = new \Redis();
$client->connect('127.0.0.1');

$cache = new \MatthiasMullie\Scrapbook\Adapters\Redis($client);
```

No cache server at hand? `MemoryStore` needs no setup at all, which makes it
perfect for trying things out, or for your test suite:

```php
$cache = new \MatthiasMullie\Scrapbook\Adapters\MemoryStore();
```

There are adapters for [Memcached]({{ site.baseurl }}/adapters/memcached/),
[Redis]({{ site.baseurl }}/adapters/redis/),
[Couchbase]({{ site.baseurl }}/adapters/couchbase/),
[APCu]({{ site.baseurl }}/adapters/apc/),
[MySQL]({{ site.baseurl }}/adapters/mysql/),
[SQLite]({{ site.baseurl }}/adapters/sqlite/),
[PostgreSQL]({{ site.baseurl }}/adapters/postgresql/),
[the filesystem]({{ site.baseurl }}/adapters/flysystem/) and
[PHP memory]({{ site.baseurl }}/adapters/memory/).
They all behave exactly the same, so you can swap one for another at any time.

## 3. Use it

```php
// store a value, for 1 hour
$cache->set('greeting', 'hello world', 3600);

// fetch it again
$cache->get('greeting'); // 'hello world'

// only store if the key doesn't exist yet
$cache->add('greeting', 'hi'); // false: already exists

// counters: start at 1, then add 1
$cache->increment('visitors', 1, 1); // 1
$cache->increment('visitors'); // 2

// clean up
$cache->delete('greeting');
```

That's it! The [KeyValueStore]({{ site.baseurl }}/interfaces/key-value-store/)
interface has a few more tricks up its sleeve, like `getMulti`, `cas` and
`getCollection`.

## 4. Add some superpowers (optional)

Features wrap around your cache, and are themselves a cache. That means you
can stack as many as you like, in any order, on top of any adapter:

```php
// avoid repeatedly fetching the same value within a request
$cache = new \MatthiasMullie\Scrapbook\Buffered\BufferedStore($cache);

// prevent a stampede of processes all regenerating the same expired value
$cache = new \MatthiasMullie\Scrapbook\Scale\StampedeProtector\RequestCoalescing($cache);
```

Have a look at [all features]({{ site.baseurl }}/extras/): there's also
[transactions]({{ site.baseurl }}/extras/transactional-cache/) and
[sharding]({{ site.baseurl }}/extras/shard/).

## 5. Prefer a standard interface? (optional)

If your framework or other libraries expect a [PSR-16]({{ site.baseurl }}/interfaces/psr-simplecache/)
or [PSR-6]({{ site.baseurl }}/interfaces/psr-cache/) cache, just wrap your cache
one last time:

```php
$simplecache = new \MatthiasMullie\Scrapbook\Psr16\SimpleCache($cache);
$pool = new \MatthiasMullie\Scrapbook\Psr6\Pool($cache);
```

Not sure what you need? The [interactive builder]({{ site.baseurl }}/#builder)
on the homepage puts together the code for any combination of adapter, features
and interface.
