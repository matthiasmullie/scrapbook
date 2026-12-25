# Changelog


## [1.6.1] - 2026-12-25
### Fixed
- Fixed numeric keys lost in SimpleCache::getMultiple
- Shard flush continues with others even when one shard fails to
- Fixed undefined behavior with null arguments to Shard constructor
- Fixed stampede-protected keys not being waited for in getMulti when there's both missing and already-protected
- Fixed PSR-6 Pool::commit not clearing local copies
- Fixed PSR-6 Pool::save not removing deferred same-item copies
- Fixed PSR-6 multiple same-key Pool::getItem mutations affecting one another
- Fixed PSR-6 inability to save explicit null value
- Fixed transaction `touch` value
- Persist transaction `commit`/`rollback` to collections
- Fixed increment-after-set and -delete in Defer
- Fixed increment/decrement that cancel each other out in Defer
- Fixed Defer::rollback


## [1.6.0] - 2026-12-24
### Added
- Implemented StampedeProtector\StaleWhileRevalidate

### Changed
- Renamed StampedeProtector to StampedeProtector\RequestCoalescing (old FQCN remains available, aliased)
- Removed superfluous I/O in Flysystem
- Stopped forcing \PDO::ERRMODE_SILENT on SQL backends

### Fixed
- Fixed PHP 8.5 deprecation of null as an array offset
- Passed SLA forward to StampedeProtector\RequestCoalescing collections
- Fixed read timing/race condition edge cases within Flysystem adapter
- Fixed stuck locks when `cas`'ing expired data in APCu
- Fixed timed-to-forever expiration changes in APCu
- Fixed double-conversion of APCu TTL in `replace`, `increment`, `decrement` and `touch`
- Fixed APCu's `getMulti` reporting numeric key missed as `false`
- Fixed similar collection prefix flushes in APCu, Memcached, Couchbase, MySQL, PostgreSQL & SQLite & MemoryStore (note: for collection names containing `:` or `\`, this will result in a new empty one)
- Fixed numeric keys misses (or inaccurate data from other) in MemoryStore after eviction
- Fixed MemoryStore shorthand byte interpretation to more accurately determine the cache size limit
- Fixed error when flushing a MemoryStore collection holding numeric keys
- Removed stray output buffer `flush` in Couchbase <30d expiration path
- Guarded against unserialization (and potential object injection) of serializable string values in Couchbase
- Fixed collection name collisions in Memcached & Couchbase
- Fixed add/replace existence check on old Redis versions workaround
- Ensured Redis collections don't share same persistent connection socket
- Carried Redis client prefix option over to collections client
- Tighter check for invalid Redis collection names
- Ensured SQL increments don't overwrite (and lose now-unnecessary transaction)
- Fixed PostgreSQL bytea param bind params
- Checked PostgreSQL version upfront in order to not rely on failed query first
- SQLite gets indexes
- PostgreSQL gets a unique index per table


## [1.5.5] - 2026-11-03
### Fixed
- Fixed PHP 8.6 deprecation of spl_object_hash


## [1.5.4] - 2024-12-20
### Fixed
- Fixed PHP 8.4 deprecation of implicit nullable parameters


## [1.5.3] - 2024-04-02
### Fixed
- Fixed Redis TLL override on failure to add key

### Changed
- Moved to PHPUnit >=10.x and attributes


## [1.5.2] - 2024-01-10
### Fixed
- Stampede: removed unnecessary wait caused by lingering stampede key

### Changed
- Refactored tests for PHPUnit 10.x compat


## [1.5.1] - 2023-01-26
### Fixed
- Fixed Couchbase's updated expiration handling


## [1.5.0] - 2022-11-10
### Added
- Compatibility with psr/cache version 3
- Compatibility with psr/simple-cache version 3

### Changed
- Type declarations everywhere

### Removed
- Removed support for PHP versions <8.0
- Removed support for Couchbase SDK <3.0
- Removed support for APC (not APCu)


## [1.4.9] - 2022-11-10
### Added
- Added support for Couchbase v3.x & 4.x versions
- Added psr/cache & psr/simple-cache 2.0 compatibility to composer.json

### Fixed
- Fixed (invalid) APCUIterator check
- Improved handling of Memcached's untimely expiration purge
- Fixed Redis in-/decrement return value for non-existing values with negative expiration
- Fixed StampedeProtector lock time

### Changed
- Dropped built-in server health check option with Couchbase SDK v3.x/4.x support


## [1.4.8] - 2021-01-27
### Added
- Added support for later Couchbase v2.x versions

### Fixed
- Fixed Flysystem support for long keys
- Fixed non-existing getMulti results with certain Redis versions
- Allow longer keys in MySQL-backed cache
- Made handling of binary values with PostgreSQL more robust
- Add support for Flysystem v2.x
- Fix PHP8 error with `cas` in transactional cache
- Fix PHP8 warning in PostgreSQL `set`


## [1.4.7] - 2019-08-30
### Fixed
- Updated Couchbase install instructions in PHP Docker images
- Updated `implode` parameter order for PHP7.4 compliance


## [1.4.6] - 2018-02-14
### Fixed
- Safeguard Apc::getMulti for `false` returned by apcu_fetch


## [1.4.5] - 2017-12-05
### Added
- Dockerize everything needed for testing adapters & versions
- Add test support for Couchbase 5.0
- Add makefile instructions

### Changed
- Use more direct ON CONFLICT functionality for PostgreSQL sets

### Fixed
- Memcached::cas `$token` can be int as well as float
- Fix obscure issue where `$value` is considered `null`
- Count MemoryStore collections towards the memory limit
- Fix PSR SimpleCache to KeyValueStore TTL conversion logic
- Add more workarounds for Couchbase's imprecise expiration purging


## [1.4.4] - 2017-05-12
### Fixed
- Support Memcached>=3.0 new getMulti method signature
- Throw exceptions for Memcached getMulti false (= error) result


## [1.4.3] - 2017-03-01
### Added
- Include cache/integration-tests test suite for PSR-16

### Fixed
- Made APC store setMulti with integer keys
- Let APC getMulti return values for numerical keys
- Short-circuit getting/setting/deleting multiple keys
- Make sure SQLite treats numerical keys as strings, not numbers
- Support numerical keys with Couchbase
- Fix how Couchbase (failed to) handle negative TTLs
- Make Memcached delete-by-expiration more reliable
- Make HHVM work with numerical cache keys in Memcached::setMulti
- Fix Memcached::get for keys that would get encoded
- SQL adapters expire on the exact second, not one later


## [1.4.2] - 2017-02-07
### Fixed
- Stricter handling of invalid keys in Traversables passed to PSR-16
- Allow integers to be used as keys for PSR-16
- Treat a TTL of 0 as expired for PSR-16
- Always return true for PSR-16 deleteMultiple, even when item didn't exist


## [1.4.1] - 2017-01-03
### Fixed
- Return value of PSR-16 delete should always be true
- Improved PSR-16 checks for invalid (characters in) keys


## [1.4.0] - 2017-01-02
### Added
- Added support for collections

### Changed
- Officialize psr/simple-cache support


## [1.3.1] - 2016-12-09
### Added
- Added $default param to PSR-16's `get()`
- Added APCu support
- Strict argument checks for PSR-16 methods
- Return a boolean for PSR-16 delete, clear & deleteMulti

### Changed
- Treat all PSR-16 TTL's as relative
- Renamed PSR-16 `exists()` to `has()`

### Fixed
- Fixed Redis handling of non-expiring ttls

### Removed
- Removed PSR-16 CounterInterface & its methods


## [1.3.0] - 2016-09-20
### Added
- Add preliminary support for proposed PSR-16

### Changed
- Throw exception when invalid object is fed to Item::expiresAt

### Fixed
- Don't cause PHP warnings when Redis connection fails on get/getMulti
- Stop using Couchbase's `counter`, which is not typesafe
- Fixed Couchbase setMulti & deleteMulti failure return values


## [1.2.2] - 2016-05-09
### Fixed
- Make sure expired items are also stored (they may override existing value)


## [1.2.1] - 2016-04-05
### Fixed
- Made MySQL's value a LONGBLOB, which can store bigger values


## [1.2.0] - 2016-03-21
### Removed
- Removed Taggable, since it seems `cache/taggable-cache` now does the same
- Removed deprecated Filesystem adapter


## [1.1.0] - 2016-02-01
### Added
- Added sharding class

### Fixed
- MemoryStore no longer evicts everything if infinite memory is allocated to PHP


## [1.0.10] - 2016-01-22
### Fixed
- Don't let expired deferred items appear to have hit cache


## [1.0.9] - 2016-01-14
### Added
- Add cache/taggable-cache implementation that works for all PSR-6 libraries
- Include cache/integration-tests test suite for PSR-6

### Changed
- Revamped unit tests: no longer use dataProvider, but provide grouped suites

### Fixed
- Worked around APC's weird behavior of only clearing expires per page request
- Store `get` result in buffer if it wasn't in there already
- Encode certain characters in Memcached keys
- Serialize arrays & objects in Couchbase, because it forgets their data type


## [1.0.8] - 2016-01-12
### Fixed
- Deferred items now register as hit in psr/cache Item
- Non-string keys now fail in psr/cache Pool
- Deleting non-existing keys from cache also return true in psr/cache Pool
- Auto-commit deferred items on psr/cache Pool destruction
- If psr/cache Item::expiresAfter is passed null explicitly, default to forever
- SQL adapters now also return same data type as was stored for numerics
- Fixed psr/cache Pool::save return value when storing a non-existing Item


## [1.0.7] - 2015-12-23
### Added
- Properly support PHPUnit's --filter to narrow down adapters

### Fixed
- Distinguish between `false` & no value in cache, where $token should be null


## [1.0.6] - 2015-12-14
### Added
- composer.json now requires `psr/cache`

### Changed
- Travis scripts no longer install services but user Docker containers
- All `Psr6` methods accepting `$key` now throw InvalidArgumentException

### Removed
- Removed included `Psr\Cache` files

### Fixed
- Fixed Couchbase `flush` return value


## [1.0.5] - 2015-11-17
### Added
- Added stampede protection

### Fixed
- Made Redis `multi/exec` consistently return array


## [1.0.4] - 2015-11-04
### Added
- Added `Psr6\Pool::hasItem`, per PSR-6 spec
- Added `Psr6\Pool::deleteItem`, per PSR-6 spec

### Changed
- `Psr6\Pool::deleteItems` returns result instead of `static`, per PSR-6 spec
- `Psr6\Pool::save` returns result instead of `static`, per PSR-6 spec
- `Psr6\Pool::saveDeferred` returns result instead of `static`, per PSR-6 spec

### Removed
- Removed `Psr6\Item::exists`, per PSR-6 spec
- Removed `Psr6\Item::getExpiration`, per PSR-6 spec

### Fixed
- Make sure CAS tokens are null if value doesn't exist
- Normalized CAS token result on HHVM
- Restored original Filesystem adapter (for PHP5.3 B/C), but still deprecated


## [1.0.3] - 2015-10-21
### Added
- Added `league/flysystem` adapter

### Removed
- Deprecated Filesystem adapter


## [1.0.2] - 2015-10-17
### Changed
- Optimized transactions (e.g. multiple `set` can be combined into `setMulti`)
- Transaction rollback now restores original values, instead of clearing them

### Fixed
- When doing `set` on existing value in MemoryStore, don't doublecount the size
- Fixed SQL return values when replacement value is the same


## [1.0.1] - 2015-10-14
### Added
- Added `Psr6\Item::expiresAt`, per PSR-6 spec
- Added `Psr6\Item::expiresAfter`, per PSR-6 spec
- Added memory limit to MemoryStore & evict data, to prevent it from crashing
- Execute tests/Adapters/*, there can be adapter-specific tests too
- Implement nested transactions

### Changed
- Explicitly test file existence instead of using `@file_get_contents`

### Removed
- Removed `Psr6\Item::setExpiration`, per PSR-6 spec

### Fixed
- SQL adapter returns early if there's no data to be deleted


## [1.0.0] - 2015-09-04
### Added
- Apc adapter
- Couchbase adapter
- Filesystem adapter
- Memcached adapter
- MySQL adapter
- PostgreSQL adapter
- Redis adapter
- SQLite adapter
- MemoryStore adapter, for testing
- Buffered cache, to prevent multiple lookups for same value
- Transactional cache, to guarantee consistency of storing multiple values
- PSR-6 compatible interface for all of the above


[1.0.0]: https://github.com/matthiasmullie/scrapbook/compare/16fa802a3e72aee429e48378a724b11da9d4cada...1.0.0
[1.0.1]: https://github.com/matthiasmullie/scrapbook/compare/1.0.0...1.0.1
[1.0.2]: https://github.com/matthiasmullie/scrapbook/compare/1.0.1...1.0.2
[1.0.3]: https://github.com/matthiasmullie/scrapbook/compare/1.0.2...1.0.3
[1.0.4]: https://github.com/matthiasmullie/scrapbook/compare/1.0.3...1.0.4
[1.0.5]: https://github.com/matthiasmullie/scrapbook/compare/1.0.4...1.0.5
[1.0.6]: https://github.com/matthiasmullie/scrapbook/compare/1.0.5...1.0.6
[1.0.7]: https://github.com/matthiasmullie/scrapbook/compare/1.0.6...1.0.7
[1.0.8]: https://github.com/matthiasmullie/scrapbook/compare/1.0.7...1.0.8
[1.0.9]: https://github.com/matthiasmullie/scrapbook/compare/1.0.8...1.0.9
[1.0.10]: https://github.com/matthiasmullie/scrapbook/compare/1.0.9...1.0.10
[1.1.0]: https://github.com/matthiasmullie/scrapbook/compare/1.0.10...1.1.0
[1.2.0]: https://github.com/matthiasmullie/scrapbook/compare/1.1.0...1.2.0
[1.2.1]: https://github.com/matthiasmullie/scrapbook/compare/1.2.0...1.2.1
[1.2.2]: https://github.com/matthiasmullie/scrapbook/compare/1.2.1...1.2.2
[1.3.0]: https://github.com/matthiasmullie/scrapbook/compare/1.2.2...1.3.0
[1.3.1]: https://github.com/matthiasmullie/scrapbook/compare/1.3.0...1.3.1
[1.4.0]: https://github.com/matthiasmullie/scrapbook/compare/1.3.1...1.4.0
[1.4.1]: https://github.com/matthiasmullie/scrapbook/compare/1.4.0...1.4.1
[1.4.2]: https://github.com/matthiasmullie/scrapbook/compare/1.4.1...1.4.2
[1.4.3]: https://github.com/matthiasmullie/scrapbook/compare/1.4.2...1.4.3
[1.4.4]: https://github.com/matthiasmullie/scrapbook/compare/1.4.3...1.4.4
[1.4.5]: https://github.com/matthiasmullie/scrapbook/compare/1.4.4...1.4.5
[1.4.6]: https://github.com/matthiasmullie/scrapbook/compare/1.4.5...1.4.6
[1.4.7]: https://github.com/matthiasmullie/scrapbook/compare/1.4.6...1.4.7
[1.4.8]: https://github.com/matthiasmullie/scrapbook/compare/1.4.7...1.4.8
[1.4.9]: https://github.com/matthiasmullie/scrapbook/compare/1.4.8...1.4.9
[1.5.0]: https://github.com/matthiasmullie/scrapbook/compare/1.4.9...1.5.0
[1.5.1]: https://github.com/matthiasmullie/scrapbook/compare/1.5.0...1.5.1
[1.5.2]: https://github.com/matthiasmullie/scrapbook/compare/1.5.1...1.5.2
[1.5.3]: https://github.com/matthiasmullie/scrapbook/compare/1.5.2...1.5.3
[1.5.4]: https://github.com/matthiasmullie/scrapbook/compare/1.5.3...1.5.4
[1.5.5]: https://github.com/matthiasmullie/scrapbook/compare/1.5.4...1.5.5
[1.6.0]: https://github.com/matthiasmullie/scrapbook/compare/1.5.5...1.6.0
[1.6.1]: https://github.com/matthiasmullie/scrapbook/compare/1.6.0...1.6.1
