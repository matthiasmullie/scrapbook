<?php

declare(strict_types=1);

namespace MatthiasMullie\Scrapbook\Adapters;

use League\Flysystem\FileExistsException;
use League\Flysystem\FileNotFoundException;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use MatthiasMullie\Scrapbook\Adapters\Collections\Flysystem as Collection;
use MatthiasMullie\Scrapbook\KeyValueStore;

/**
 * Flysystem adapter. Data will be written to League\Flysystem\Filesystem.
 *
 * Flysystem doesn't allow locking files, though. To guarantee interference from
 * other processes, we'll create separate lock-files to flag a cache key in use.
 *
 * @author Matthias Mullie <scrapbook@mullie.eu>
 * @copyright Copyright (c) 2014, Matthias Mullie. All rights reserved
 * @license LICENSE MIT
 */
class Flysystem implements KeyValueStore
{
    protected Filesystem $filesystem;

    protected int $version;

    protected array $locks = [];

    public function __construct(Filesystem $filesystem)
    {
        $this->filesystem = $filesystem;

        if (!class_exists(LocalFilesystemAdapter::class)) {
            $this->version = 1;
        } elseif (!method_exists($filesystem, 'has')) {
            $this->version = 2;
        } else {
            $this->version = 3;
        }
    }

    public function get(string $key, mixed &$token = null): mixed
    {
        $token = null;

        $data = $this->read($key, true);

        if ($data === false) {
            return false;
        }

        [$expired, $token, $value] = $data;

        if ($expired) {
            $token = null;
            $this->deleteExpired($key);

            return false;
        }

        return $value;
    }

    public function getMulti(array $keys, ?array &$tokens = null): array
    {
        $results = [];
        $tokens = [];
        foreach ($keys as $key) {
            $token = null;
            $value = $this->get($key, $token);

            if ($token !== null) {
                $results[$key] = $value;
                $tokens[$key] = $token;
            }
        }

        return $results;
    }

    public function set(string $key, mixed $value, int $expire = 0): bool
    {
        // we don't really need a lock for this operation, but we need to make
        // sure it's not locked by another operation, which we could overwrite
        if (!$this->lock($key)) {
            return false;
        }

        $expire = $this->normalizeTime($expire);
        if ($expire !== 0 && $expire < time()) {
            $this->unlock($key);

            // don't waste time storing (and later comparing expiration
            // timestamp) data that is already expired; just delete it already
            $this->delete($key);

            return true;
        }

        $path = $this->keyPath($key);
        $data = $this->wrap($value, $expire);
        try {
            if ($this->version === 1) {
                $this->filesystem->put($path, $data);
            } else {
                $this->filesystem->write($path, $data);
            }
        } catch (FileExistsException|UnableToWriteFile $e) {
            $this->unlock($key);

            return false;
        }

        return $this->unlock($key);
    }

    public function setMulti(array $items, int $expire = 0): array
    {
        $success = [];
        foreach ($items as $key => $value) {
            // PHP treats numeric keys as integers, but they're allowed
            $key = (string) $key;
            $success[$key] = $this->set($key, $value, $expire);
        }

        return $success;
    }

    public function delete(string $key): bool
    {
        if (!$this->exists($key)) {
            return false;
        }

        if (!$this->lock($key)) {
            return false;
        }

        $path = $this->keyPath($key);

        try {
            $this->filesystem->delete($path);

            return $this->unlock($key);
        } catch (FileNotFoundException|UnableToDeleteFile $e) {
            $this->unlock($key);

            return false;
        }
    }

    public function deleteMulti(array $keys): array
    {
        $success = [];
        foreach ($keys as $key) {
            $success[$key] = $this->delete($key);
        }

        return $success;
    }

    public function add(string $key, mixed $value, int $expire = 0): bool
    {
        if (!$this->lock($key)) {
            return false;
        }

        if ($this->exists($key)) {
            $this->unlock($key);

            return false;
        }

        $path = $this->keyPath($key);
        $data = $this->wrap($value, $expire);

        try {
            $this->filesystem->write($path, $data);

            return $this->unlock($key);
        } catch (FileExistsException|UnableToWriteFile $e) {
            $this->unlock($key);

            return false;
        }
    }

    public function replace(string $key, mixed $value, int $expire = 0): bool
    {
        if (!$this->lock($key)) {
            return false;
        }

        if (!$this->exists($key)) {
            $this->unlock($key);

            return false;
        }

        $path = $this->keyPath($key);
        $data = $this->wrap($value, $expire);

        try {
            if ($this->version === 1) {
                $this->filesystem->update($path, $data);
            } else {
                $this->filesystem->write($path, $data);
            }

            return $this->unlock($key);
        } catch (FileNotFoundException|UnableToWriteFile $e) {
            $this->unlock($key);

            return false;
        }
    }

    public function cas(mixed $token, string $key, mixed $value, int $expire = 0): bool
    {
        if (!$this->lock($key)) {
            return false;
        }

        $current = $this->get($key);
        if ($token !== serialize($current)) {
            $this->unlock($key);

            return false;
        }

        $path = $this->keyPath($key);
        $data = $this->wrap($value, $expire);

        try {
            if ($this->version === 1) {
                $this->filesystem->update($path, $data);
            } else {
                $this->filesystem->write($path, $data);
            }

            return $this->unlock($key);
        } catch (FileNotFoundException|UnableToWriteFile $e) {
            $this->unlock($key);

            return false;
        }
    }

    public function increment(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        if ($offset <= 0 || $initial < 0) {
            return false;
        }

        return $this->doIncrement($key, $offset, $initial, $expire);
    }

    public function decrement(string $key, int $offset = 1, int $initial = 0, int $expire = 0): int|false
    {
        if ($offset <= 0 || $initial < 0) {
            return false;
        }

        return $this->doIncrement($key, -$offset, $initial, $expire);
    }

    public function touch(string $key, int $expire): bool
    {
        if (!$this->lock($key)) {
            return false;
        }

        $value = $this->get($key);
        if ($value === false) {
            $this->unlock($key);

            return false;
        }

        $path = $this->keyPath($key);
        $data = $this->wrap($value, $expire);

        try {
            if ($this->version === 1) {
                $this->filesystem->update($path, $data);
            } else {
                $this->filesystem->write($path, $data);
            }

            return $this->unlock($key);
        } catch (FileNotFoundException|UnableToWriteFile $e) {
            $this->unlock($key);

            return false;
        }
    }

    public function flush(): bool
    {
        $files = $this->filesystem->listContents('.');
        foreach ($files as $file) {
            try {
                if ($file['type'] === 'dir') {
                    if ($this->version === 1) {
                        $this->filesystem->deleteDir($file['path']);
                    } else {
                        $this->filesystem->deleteDirectory($file['path']);
                    }
                } else {
                    $this->filesystem->delete($file['path']);
                }
            } catch (FileNotFoundException|UnableToDeleteFile $e) {
                // don't care if we failed to unlink something, might have
                // been deleted by another process in the meantime...
            }
        }

        return true;
    }

    public function getCollection(string $name): KeyValueStore
    {
        /*
         * A better solution could be to simply construct a new object for a
         * subfolder, but we can't reliably create a new
         * `League\Flysystem\Filesystem` object for a subfolder from the
         * `$this->filesystem` object we have. I could `->getAdapter` and fetch
         * the path from there, but only if we can assume that the adapter is
         * `League\Flysystem\Adapter\Local` (1.x) or
         * `League\Flysystem\Local\LocalFilesystemAdapter` (2.x), which it may not be.
         * But I can just create a new object that changes the path to write at,
         * by prefixing it with a subfolder!
         */
        if ($this->version === 1) {
            $this->filesystem->createDir($name);
        } else {
            $this->filesystem->createDirectory($name);
        }

        return new Collection($this->filesystem, $name);
    }

    /**
     * Shared between increment/decrement: both have mostly the same logic
     * (decrement just increments a negative value), but need their validation
     * split up (increment won't accept negative values).
     */
    protected function doIncrement(string $key, int $offset, int $initial, int $expire): int|false
    {
        $current = $this->get($key, $token);
        if ($current === false) {
            $success = $this->add($key, $initial, $expire);

            return $success ? $initial : false;
        }

        // NaN, doesn't compute
        if (!is_numeric($current)) {
            return false;
        }

        $value = $current + $offset;
        $value = max(0, $value);

        $success = $this->cas($token, $key, $value, $expire);

        return $success ? $value : false;
    }

    protected function exists(string $key): bool
    {
        $data = $this->read($key);

        if ($data === false) {
            return false;
        }

        [$expired] = $data;
        if ($expired) {
            $this->deleteExpired($key);

            return false;
        }

        return true;
    }

    /**
     * Obtain a lock for a given key.
     * It'll try to get a lock for a couple of times, but ultimately give up if
     * no lock can be obtained in a reasonable time.
     */
    protected function lock(string $key): bool
    {
        if (isset($this->locks[$key])) {
            return false;
        }

        $path = $this->lockPath($key);

        // only allow locks for 60 seconds to prevent stale locks that are
        // the result of crashes
        $locktime = 60;
        $getLastModifiedTimestamp = match ($this->version) {
            1 => fn($path) => $this->filesystem->getTimestamp($path),
            default => fn($path) => $this->filesystem->lastModified($path),
        };

        for ($i = 0; $i < 25; ++$i) {
            try {
                if ($getLastModifiedTimestamp($path) > time() - $locktime) {
                    usleep(1000);
                    continue;
                }

                // lock file exists, but it's old/stale
                $this->filesystem->delete($path);
            } catch (FileNotFoundException|UnableToRetrieveMetadata $e) {
                // no lock file exists to timestamp for - perfect, let's move on
            } catch (UnableToDeleteFile $e) {
                // failed to remove existing stale lockfile
                return false;
            }

            try {
                $this->filesystem->write($path, '');
                $this->locks[$key] = true;

                return true;
            } catch (FileExistsException|UnableToWriteFile $e) {
                usleep(1000);
            }
        }

        return false;
    }

    /**
     * Release the lock for a given key.
     */
    protected function unlock(string $key): bool
    {
        if (!isset($this->locks[$key])) {
            // lock not held by this process - can't delete someone else's
            return false;
        }

        $path = $this->lockPath($key);
        try {
            $this->filesystem->delete($path);
        } catch (FileNotFoundException $e) {
            // v1 (not all versions AFAICT) used to throw when the file-to-delete
            // caught not be found
            // while that's a scenario that should not be happening, it is of no
            // concern to this process (which got what it needed: lock no longer held)
        } catch (UnableToDeleteFile $e) {
            return false;
        } finally {
            unset($this->locks[$key]);
        }

        return true;
    }

    /**
     * Times can be:
     * * relative (in seconds) to current time, within 30 days
     * * absolute unix timestamp
     * * 0, for infinity.
     *
     * The first case (relative time) will be normalized into a fixed absolute
     * timestamp.
     */
    protected function normalizeTime(int $time): int
    {
        // 0 = infinity
        if (!$time) {
            return 0;
        }

        // relative time in seconds, <30 days
        if ($time < 30 * 24 * 60 * 60) {
            $time += time();
        }

        return $time;
    }

    /**
     * Build value, token & expiration time to be stored in cache file.
     */
    protected function wrap(mixed $value, int $expire): string
    {
        $expire = $this->normalizeTime($expire);

        return $expire . "\n" . serialize($value);
    }

    /**
     * Fetch stored data from cache file.
     */
    protected function read(string $key, bool $unserialize = false): array|false
    {
        $path = $this->keyPath($key);

        for ($i = 0; $i < 25; ++$i) {
            $data = $this->readRaw($path);
            if ($data === false) {
                return false;
            }

            if (count($data) < 2) {
                // just some more edge case timing checking; malformed data
                // means it's still being written
                usleep(1000);
                continue;
            }

            $expire = (int) $data[0];
            $serialized = $data[1];

            $value = null;
            if ($unserialize) {
                $value = @unserialize($serialized, ['allowed_classes' => true]);
                if ($value === false && $serialized !== serialize(false)) {
                    // another safety check for incomplete data, in which case
                    // we'll want a new read
                    usleep(1000);
                    continue;
                }
            }

            return [
                $expire !== 0 && $expire < time(),
                $serialized,
                $value,
            ];
        }

        return false;
    }

    protected function readRaw(string $path): array|false
    {
        try {
            $data = $this->filesystem->read($path);
        } catch (FileNotFoundException|UnableToReadFile $e) {
            return false;
        }

        if ($data === false) {
            return false;
        }

        $data = explode("\n", $data, 2);

        return $data;
    }

    protected function deleteExpired(string $key): void
    {
        if (!$this->lock($key)) {
            return;
        }

        // this method is not supposed to be called until it's already been
        // checked & confirmed to be expired, but we'll doublecheck after
        // acquiring a lock to be sure its status hasn't changed since
        $data = $this->read($key);
        if ($data && $data[0]) {
            $path = $this->keyPath($key);
            try {
                $this->filesystem->delete($path);
            } catch (FileNotFoundException|UnableToDeleteFile $e) {
                // should not happen, but doesn't pose immediate issues
            }
        }
        $this->unlock($key);
    }

    protected function keyPath(string $key): string
    {
        return md5($key) . '.cache';
    }

    protected function lockPath(string $key): string
    {
        return md5($key) . '.lock';
    }
}
