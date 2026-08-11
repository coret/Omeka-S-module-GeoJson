<?php
namespace GeoJson\Stdlib;

use Laminas\Log\LoggerInterface;

/**
 * File cache for generated FeatureCollections.
 *
 * One file per normalised query, plus an index that records which item sets a
 * query touched, so that saving an item can invalidate exactly the entries
 * that could have contained it.
 *
 * Only anonymous responses are ever cached: a response built for an
 * authenticated user may contain resources that the next visitor is not
 * allowed to see.
 */
class FeatureCache
{
    const INDEX_FILE = 'index.json';

    /**
     * Omeka setting holding the name of this installation's cache directory.
     */
    const SECRET_SETTING = 'geojson_cache_secret';

    /**
     * @var string
     */
    protected $path;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var array
     */
    protected $settings;

    /**
     * @var string Hash of the configuration that shapes the output.
     */
    protected $fingerprint;

    /**
     * @var array Keys marked for deletion, flushed once at the end of the request.
     */
    protected $pendingInvalidation = [];

    /**
     * @var bool
     */
    protected $shutdownRegistered = false;

    /**
     * @param string $path
     * @param array $settings
     * @param string $fingerprint Changes whenever the configured mapping changes,
     *  so that entries built under the old configuration are never served
     */
    public function __construct($path, LoggerInterface $logger, array $settings, $fingerprint = '')
    {
        $this->path = rtrim((string) $path, '/');
        $this->logger = $logger;
        $this->settings = $settings;
        $this->fingerprint = (string) $fingerprint;
    }

    /**
     * @return bool
     */
    public function isEnabled()
    {
        return !empty($this->settings['enabled']);
    }

    /**
     * Build the cache key of a request.
     *
     * The URL prefix is part of the key because it ends up inside the response,
     * as the feature ids, and it is derived from the requested host. Leaving it
     * out would let one request with a forged Host header write an entry that
     * every later visitor is then served.
     *
     * @param string $resource
     * @param array $query
     * @param string $urlPrefix
     * @return string
     */
    public function getKey($resource, array $query, $urlPrefix = '')
    {
        unset($query['format'], $query['pretty_print'], $query['callback']);
        $this->ksortRecursive($query);
        return sha1(implode("\0", [
            $this->fingerprint,
            (string) $urlPrefix,
            (string) $resource,
            (string) json_encode($query),
        ]));
    }

    /**
     * Get the path of a fresh cache file, or null when there is no usable entry.
     *
     * The caller must be ready for the file to be gone by the time it opens it:
     * a concurrent invalidation may unlink it in between.
     *
     * @param string $key
     * @return string|null
     */
    public function getFile($key)
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $file = $this->getPath($key);
        if (!is_readable($file)) {
            return null;
        }
        $ttl = (int) ($this->settings['ttl'] ?? 0);
        if ($ttl > 0 && (time() - filemtime($file)) > $ttl) {
            return null;
        }
        return $file;
    }

    /**
     * Open a temporary file to write a new cache entry into.
     *
     * @return array|null [handle, temporary path], or null when unavailable
     */
    public function beginWrite()
    {
        if (!$this->isEnabled() || !$this->ensureDirectory()) {
            return null;
        }
        $tempPath = tempnam($this->path, 'tmp-');
        if (false === $tempPath) {
            $this->logger->err(sprintf('[GeoJSON] Unable to create a temporary file in "%s".', $this->path));
            return null;
        }
        $handle = fopen($tempPath, 'w');
        if (false === $handle) {
            @unlink($tempPath);
            return null;
        }
        return [$handle, $tempPath];
    }

    /**
     * Move a finished temporary file into place and index it.
     *
     * The rename is atomic, so a concurrent reader never sees a partial file.
     *
     * On failure the temporary file is left exactly where it was: the caller
     * still owns it and can serve the response it already built, uncached.
     *
     * @param string $key
     * @param string $tempPath
     * @param array $itemSetIds Item sets this query was scoped to, empty when unscoped
     * @return string|null The final path, or null when the entry was not stored
     */
    public function commit($key, $tempPath, array $itemSetIds)
    {
        $file = $this->getPath($key);
        if (!@rename($tempPath, $file)) {
            $this->logger->err(sprintf(
                '[GeoJSON] Unable to move the cache file into "%s"; serving this response uncached.',
                $file
            ));
            return null;
        }
        @chmod($file, 0664);
        $this->updateIndex(function (array $index) use ($key, $itemSetIds) {
            $index[$key] = array_values(array_unique(array_map('intval', $itemSetIds)));
            return $this->evict($index, $key);
        });
        return $file;
    }

    /**
     * Discard a temporary file after a failed build.
     *
     * @param string $tempPath
     */
    public function abortWrite($tempPath)
    {
        @unlink($tempPath);
    }

    /**
     * Mark every entry that could contain an item of these item sets.
     *
     * Entries that were not scoped to any item set are always marked, because
     * an arbitrary query may match any item.
     *
     * The deletion itself is deferred to the end of the request, so that a
     * bulk import of thousands of items does not rewrite the index thousands
     * of times.
     *
     * @param array $itemSetIds
     */
    public function invalidateForItemSets(array $itemSetIds)
    {
        if (!$this->isEnabled()) {
            return;
        }
        $itemSetIds = array_map('intval', $itemSetIds);
        foreach ($this->readIndex() as $key => $keyItemSetIds) {
            if (!$keyItemSetIds || array_intersect($keyItemSetIds, $itemSetIds)) {
                $this->pendingInvalidation[$key] = true;
            }
        }
        $this->registerShutdown();
    }

    /**
     * Delete the entries marked by invalidateForItemSets().
     */
    public function flushInvalidation()
    {
        if (!$this->pendingInvalidation) {
            return;
        }
        $keys = array_keys($this->pendingInvalidation);
        $this->pendingInvalidation = [];
        foreach ($keys as $key) {
            @unlink($this->getPath($key));
        }
        $this->updateIndex(function (array $index) use ($keys) {
            foreach ($keys as $key) {
                unset($index[$key]);
            }
            return $index;
        });
    }

    /**
     * Remove everything this class created, leaving nothing behind on uninstall.
     *
     * Only the files the cache is known to write are removed, never the
     * directory's other contents: the path is configurable and may point
     * somewhere that holds more than the cache.
     */
    public function purge()
    {
        if (!is_dir($this->path)) {
            return;
        }
        $files = array_merge(
            glob($this->path . '/*.geojson') ?: [],
            glob($this->path . '/tmp-*') ?: [],
            [$this->path . '/' . self::INDEX_FILE]
        );
        foreach (array_keys($this->guardFiles()) as $name) {
            $files[] = $this->path . '/' . $name;
        }
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        // Both only succeed if nothing else lives there, which is what we want:
        // the per-installation directory, then the parent it was created in.
        @rmdir($this->path);
        @rmdir(dirname($this->path));
    }

    /**
     * @param string $key
     * @return string
     */
    public function getPath($key)
    {
        return sprintf('%s/%s.geojson', $this->path, $key);
    }

    /**
     * Drop the oldest entries until the cache is within its configured limits.
     *
     * The key space is the query string, which a client controls, so without a
     * ceiling an unauthenticated caller can fill the disk by varying arguments
     * that change nothing about the result.
     *
     * @param array $index
     * @param string $keepKey The entry just written, never a candidate
     * @return array The index with the evicted keys removed
     */
    protected function evict(array $index, $keepKey)
    {
        $maxEntries = (int) ($this->settings['max_entries'] ?? 0);
        $maxBytes = (int) ($this->settings['max_bytes'] ?? 0);
        if ($maxEntries <= 0 && $maxBytes <= 0) {
            return $index;
        }

        $entries = [];
        $bytes = 0;
        foreach (glob($this->path . '/*.geojson') ?: [] as $file) {
            $size = @filesize($file);
            $modified = @filemtime($file);
            if (false === $size || false === $modified) {
                continue;
            }
            $entries[$file] = ['size' => $size, 'modified' => $modified];
            $bytes += $size;
        }
        // Oldest first. The entry just committed is the newest, so it would be
        // the last to go even without the explicit guard below.
        uasort($entries, function ($a, $b) {
            return $a['modified'] <=> $b['modified'];
        });

        $keepPath = $this->getPath($keepKey);
        $count = count($entries);
        $evicted = 0;
        foreach ($entries as $file => $entry) {
            $withinEntries = $maxEntries <= 0 || $count <= $maxEntries;
            $withinBytes = $maxBytes <= 0 || $bytes <= $maxBytes;
            if ($withinEntries && $withinBytes) {
                break;
            }
            if ($file === $keepPath) {
                continue;
            }
            @unlink($file);
            unset($index[basename($file, '.geojson')]);
            $count--;
            $bytes -= $entry['size'];
            $evicted++;
        }

        if ($evicted) {
            $this->logger->info(sprintf(
                '[GeoJSON] Evicted %d cache %s to stay within the configured limits.',
                $evicted,
                1 === $evicted ? 'entry' : 'entries'
            ));
        }
        return $index;
    }

    /**
     * @return bool
     */
    protected function ensureDirectory()
    {
        if (!is_dir($this->path) && !@mkdir($this->path, 0775, true) && !is_dir($this->path)) {
            $this->logger->err(sprintf('[GeoJSON] Unable to create the cache directory "%s".', $this->path));
            return false;
        }
        if (!is_writable($this->path)) {
            $this->logger->err(sprintf('[GeoJSON] The cache directory "%s" is not writable.', $this->path));
            return false;
        }
        $this->writeGuardFiles();
        return true;
    }

    /**
     * Keep the cache directory off the web.
     *
     * The default path is inside Omeka's public files/ directory, so without
     * these an entry could be fetched straight off disk, bypassing the API and
     * everything it enforces. Sites that cannot use .htaccess should move the
     * cache out of the web root with the "path" setting instead.
     */
    protected function writeGuardFiles()
    {
        foreach ($this->guardFiles() as $name => $contents) {
            $file = $this->path . '/' . $name;
            if (!file_exists($file)) {
                @file_put_contents($file, $contents);
            }
        }
    }

    /**
     * @return array file name => contents
     */
    protected function guardFiles()
    {
        return [
            '.htaccess' => <<<'HTACCESS'
# The GeoJSON cache is served through the API, never fetched directly.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>

HTACCESS,
            'web.config' => <<<'WEBCONFIG'
<?xml version="1.0" encoding="UTF-8"?>
<configuration>
    <system.webServer>
        <security>
            <authorization>
                <deny users="*" />
            </authorization>
        </security>
    </system.webServer>
</configuration>

WEBCONFIG,
        ];
    }

    /**
     * @return array
     */
    protected function readIndex()
    {
        $file = $this->path . '/' . self::INDEX_FILE;
        if (!is_readable($file)) {
            return [];
        }
        $index = json_decode((string) file_get_contents($file), true);
        return is_array($index) ? $index : [];
    }

    /**
     * Read, modify and write the index under an exclusive lock.
     *
     * @param callable $modify
     */
    protected function updateIndex(callable $modify)
    {
        if (!$this->ensureDirectory()) {
            return;
        }
        $file = $this->path . '/' . self::INDEX_FILE;
        $handle = fopen($file, 'c+');
        if (false === $handle) {
            $this->logger->err(sprintf('[GeoJSON] Unable to open the cache index "%s".', $file));
            return;
        }
        if (flock($handle, LOCK_EX)) {
            $contents = stream_get_contents($handle);
            $index = json_decode((string) $contents, true);
            $index = $modify(is_array($index) ? $index : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($index));
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }

    protected function registerShutdown()
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function([$this, 'flushInvalidation']);
    }

    /**
     * @param array $array
     */
    protected function ksortRecursive(array &$array)
    {
        ksort($array);
        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
    }
}
