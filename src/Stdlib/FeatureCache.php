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
     * @var array Keys marked for deletion, flushed once at the end of the request.
     */
    protected $pendingInvalidation = [];

    /**
     * @var bool
     */
    protected $shutdownRegistered = false;

    public function __construct($path, LoggerInterface $logger, array $settings)
    {
        $this->path = rtrim((string) $path, '/');
        $this->logger = $logger;
        $this->settings = $settings;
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
     * @param string $resource
     * @param array $query
     * @return string
     */
    public function getKey($resource, array $query)
    {
        unset($query['format'], $query['pretty_print'], $query['callback']);
        $this->ksortRecursive($query);
        return sha1($resource . '?' . json_encode($query));
    }

    /**
     * Get the path of a fresh cache file, or null when there is no usable entry.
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
     * @param string $key
     * @param string $tempPath
     * @param array $itemSetIds Item sets this query was scoped to, empty when unscoped
     * @return string|null The final path
     */
    public function commit($key, $tempPath, array $itemSetIds)
    {
        $file = $this->getPath($key);
        if (!@rename($tempPath, $file)) {
            @unlink($tempPath);
            $this->logger->err(sprintf('[GeoJSON] Unable to move the cache file into "%s".', $file));
            return null;
        }
        @chmod($file, 0664);
        $this->updateIndex(function (array $index) use ($key, $itemSetIds) {
            $index[$key] = array_values(array_unique(array_map('intval', $itemSetIds)));
            return $index;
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
     * @param string $key
     * @return string
     */
    public function getPath($key)
    {
        return sprintf('%s/%s.geojson', $this->path, $key);
    }

    /**
     * @return bool
     */
    protected function ensureDirectory()
    {
        if (is_dir($this->path)) {
            return is_writable($this->path);
        }
        if (!@mkdir($this->path, 0775, true) && !is_dir($this->path)) {
            $this->logger->err(sprintf('[GeoJSON] Unable to create the cache directory "%s".', $this->path));
            return false;
        }
        return true;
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
