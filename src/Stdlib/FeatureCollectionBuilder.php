<?php
namespace GeoJson\Stdlib;

use Doctrine\DBAL\Connection;
use Laminas\Log\LoggerInterface;
use Omeka\File\Store\StoreInterface;

/**
 * Builds an RFC 7946 FeatureCollection from a list of item ids.
 *
 * The item ids come from a regular Omeka API search, so they are already
 * filtered by permissions and by every query argument the caller passed. This
 * class only turns them into features, and it does so with plain SQL rather
 * than with the entity manager: an item set of 26.000 parcels is perfectly
 * ordinary here, and hydrating that many resources is not.
 *
 * Output is written to a stream as it is produced, so memory use does not grow
 * with the size of the collection.
 */
class FeatureCollectionBuilder
{
    /**
     * Number of item ids per SQL batch.
     */
    const CHUNK_SIZE = 5000;

    /**
     * Slashes and unicode are left alone for readability. Malformed UTF-8 is
     * substituted rather than allowed to fail the encode: one unencodable byte
     * would otherwise take the whole FeatureCollection down with it.
     */
    const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @var Connection
     */
    protected $connection;

    /**
     * @var PropertyMap
     */
    protected $propertyMap;

    /**
     * @var StoreInterface
     */
    protected $store;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var array
     */
    protected $settings;

    public function __construct(
        Connection $connection,
        PropertyMap $propertyMap,
        StoreInterface $store,
        LoggerInterface $logger,
        array $settings
    ) {
        $this->connection = $connection;
        $this->propertyMap = $propertyMap;
        $this->store = $store;
        $this->logger = $logger;
        $this->settings = $settings;
    }

    /**
     * Write a FeatureCollection of the given items to a stream.
     *
     * @param array $itemIds
     * @param resource $stream
     * @param array $context Keys: api_url_prefix, include_private
     * @return int The number of features written
     */
    public function build(array $itemIds, $stream, array $context)
    {
        fwrite($stream, '{"type":"FeatureCollection","features":[');
        $count = 0;
        foreach (array_chunk($itemIds, self::CHUNK_SIZE) as $chunk) {
            $count += $this->writeChunk($chunk, $stream, $context, 0 === $count);
        }
        fwrite($stream, ']}');
        return $count;
    }

    /**
     * @param array $itemIds
     * @param resource $stream
     * @param array $context
     * @param bool $isFirstChunk
     * @return int
     */
    protected function writeChunk(array $itemIds, $stream, array $context, $isFirstChunk)
    {
        $geometries = $this->fetchGeometries($itemIds);
        // Items without a geometry cannot become a feature.
        $itemIds = array_values(array_filter($itemIds, function ($itemId) use ($geometries) {
            return isset($geometries[$itemId]);
        }));
        if (!$itemIds) {
            return 0;
        }

        $properties = $this->fetchProperties($itemIds, $context);
        $thumbnails = $this->fetchThumbnails($itemIds, $context);

        $count = 0;
        foreach ($itemIds as $itemId) {
            $feature = $this->buildFeature(
                $itemId,
                $geometries[$itemId],
                $properties[$itemId] ?? [],
                $thumbnails[$itemId] ?? null,
                $context
            );
            if (null === $feature) {
                continue;
            }
            if (!$isFirstChunk || $count > 0) {
                fwrite($stream, ',');
            }
            fwrite($stream, $feature);
            $count++;
        }
        return $count;
    }

    /**
     * Assemble one Feature as a JSON string.
     *
     * The geometry arrives from the database as JSON already, so it is spliced
     * in verbatim instead of being decoded and re-encoded.
     *
     * @param int $itemId
     * @param string $geometry
     * @param array $rows Raw value rows of the item
     * @param string|null $thumbnailUrl
     * @param array $context
     * @return string|null
     */
    protected function buildFeature($itemId, $geometry, array $rows, $thumbnailUrl, array $context)
    {
        $rulesByPropertyId = $this->propertyMap->getRulesByPropertyId();

        // Collect candidates per key, keyed by the position of the rule that
        // produced them, so that configuration order decides which one wins
        // regardless of the order the values happen to have in the database.
        $candidates = [];
        foreach ($rows as $row) {
            foreach ($rulesByPropertyId[$row['property_id']] ?? [] as $rule) {
                if (isset($candidates[$rule['key']][$rule['position']])) {
                    continue;
                }
                $value = $this->propertyMap->apply($rule, $row);
                if (null !== $value) {
                    $candidates[$rule['key']][$rule['position']] = $value;
                }
            }
        }

        $properties = [];
        foreach ($candidates as $key => $byPosition) {
            ksort($byPosition);
            $properties[$key] = reset($byPosition);
        }

        // Like the rules themselves, this never overwrites a key that is
        // already filled, so a rule mapped to the thumbnail's key still wins.
        $thumbnailProperty = $this->settings['thumbnail_property'] ?? null;
        if ($thumbnailProperty && null !== $thumbnailUrl && !array_key_exists($thumbnailProperty, $properties)) {
            $properties[$thumbnailProperty] = $thumbnailUrl;
        }

        $id = json_encode($this->buildFeatureId($itemId, $rows, $context), self::JSON_FLAGS);
        $properties = json_encode($properties, self::JSON_FLAGS | JSON_FORCE_OBJECT);
        if (false === $id || false === $properties) {
            // Splicing "false" into the output would produce a document that is
            // not JSON at all, so lose the one feature instead of all of them.
            $this->logger->err(sprintf(
                '[GeoJSON] Skipping item %d: it cannot be encoded as JSON (%s).',
                $itemId,
                json_last_error_msg()
            ));
            return null;
        }

        return sprintf('{"type":"Feature","id":%s,"properties":%s,"geometry":%s}', $id, $properties, $geometry);
    }

    /**
     * @param int $itemId
     * @param array $rows
     * @param array $context
     * @return string|int
     */
    protected function buildFeatureId($itemId, array $rows, array $context)
    {
        $featureId = $this->settings['feature_id'] ?? 'api_url';
        if ('item_id' === $featureId) {
            return (int) $itemId;
        }
        if ('api_url' !== $featureId) {
            $propertyId = $this->propertyMap->getPropertyId($featureId);
            foreach ($rows as $row) {
                if ($propertyId && (int) $row['property_id'] === $propertyId) {
                    $value = $row['uri'] ?: $row['value'];
                    if (null !== $value && '' !== $value) {
                        return $value;
                    }
                }
            }
        }
        return $context['api_url_prefix'] . '/' . $itemId;
    }

    /**
     * Resolve one geometry per item, honouring the configured order of sources.
     *
     * @param array $itemIds
     * @return array item id => GeoJSON geometry string
     */
    protected function fetchGeometries(array $itemIds)
    {
        $precision = (int) ($this->settings['precision'] ?? 6);
        $geometries = [];
        foreach ($this->settings['geometry_sources'] ?? [] as $source) {
            $remaining = array_values(array_diff($itemIds, array_keys($geometries)));
            if (!$remaining) {
                break;
            }
            foreach ($this->fetchGeometrySource($source, $remaining, $precision) as $itemId => $geometry) {
                if (null !== $geometry && '' !== $geometry && !isset($geometries[$itemId])) {
                    $geometries[$itemId] = $geometry;
                }
            }
        }
        return $geometries;
    }

    /**
     * @param array $source
     * @param array $itemIds
     * @param int $precision
     * @return array
     */
    protected function fetchGeometrySource(array $source, array $itemIds, $precision)
    {
        $type = $source['type'] ?? null;
        $parameters = ['ids' => $itemIds, 'precision' => $precision];
        $types = ['ids' => Connection::PARAM_INT_ARRAY, 'precision' => \PDO::PARAM_INT];

        switch ($type) {
            case 'data_type_geometry':
            case 'data_type_geography':
                $table = $type;
                if (!$this->tableExists($table)) {
                    return [];
                }
                $sql = "SELECT resource_id, ST_AsGeoJSON(value, :precision) AS geometry
                        FROM $table
                        WHERE resource_id IN (:ids)";
                if (!empty($source['properties'])) {
                    $propertyIds = $this->propertyMap->getPropertyIds($source['properties']);
                    if (!$propertyIds) {
                        return [];
                    }
                    $sql .= ' AND property_id IN (:property_ids)';
                    $parameters['property_ids'] = $propertyIds;
                    $types['property_ids'] = Connection::PARAM_INT_ARRAY;
                }
                break;

            case 'literal_wkt':
                $propertyIds = $this->propertyMap->getPropertyIds($source['properties'] ?? []);
                if (!$propertyIds) {
                    return [];
                }
                // ST_GeomFromText returns null on malformed input, so a bad
                // value costs that one item its geometry and nothing more.
                $sql = 'SELECT resource_id, ST_AsGeoJSON(ST_GeomFromText(value), :precision) AS geometry
                        FROM value
                        WHERE resource_id IN (:ids)
                          AND property_id IN (:property_ids)
                          AND type = \'literal\'
                          AND value IS NOT NULL';
                $parameters['property_ids'] = $propertyIds;
                $types['property_ids'] = Connection::PARAM_INT_ARRAY;
                break;

            case 'mapping_feature':
                if (!$this->tableExists('mapping_feature')) {
                    return [];
                }
                $sql = 'SELECT item_id AS resource_id, ST_AsGeoJSON(geography, :precision) AS geometry
                        FROM mapping_feature
                        WHERE item_id IN (:ids)';
                break;

            default:
                $this->logger->warn(sprintf('[GeoJSON] Unknown geometry source "%s".', (string) $type));
                return [];
        }

        try {
            return $this->connection->executeQuery($sql, $parameters, $types)->fetchAllKeyValue();
        } catch (\Exception $e) {
            $this->logger->err(sprintf('[GeoJSON] Geometry source "%s" failed: %s', $type, $e->getMessage()));
            return [];
        }
    }

    /**
     * Fetch the raw value rows that any rule may consume.
     *
     * @param array $itemIds
     * @param array $context
     * @return array item id => list of rows
     */
    protected function fetchProperties(array $itemIds, array $context)
    {
        $propertyIds = $this->propertyMap->getMappedPropertyIds();
        $featureId = $this->settings['feature_id'] ?? 'api_url';
        if (!in_array($featureId, ['api_url', 'item_id'], true)) {
            $featureIdProperty = $this->propertyMap->getPropertyId($featureId);
            if ($featureIdProperty) {
                $propertyIds[] = $featureIdProperty;
            }
        }
        $propertyIds = array_values(array_unique($propertyIds));
        if (!$propertyIds) {
            return [];
        }

        $sql = 'SELECT resource_id, property_id, value, uri, value_resource_id
                FROM value
                WHERE resource_id IN (:ids)
                  AND property_id IN (:property_ids)';
        if (empty($context['include_private'])) {
            $sql .= ' AND is_public = 1';
        }
        $sql .= ' ORDER BY resource_id, id';

        $statement = $this->connection->executeQuery(
            $sql,
            ['ids' => $itemIds, 'property_ids' => $propertyIds],
            ['ids' => Connection::PARAM_INT_ARRAY, 'property_ids' => Connection::PARAM_INT_ARRAY]
        );

        $rows = [];
        while ($row = $statement->fetchAssociative()) {
            $row['property_id'] = (int) $row['property_id'];
            $rows[(int) $row['resource_id']][] = $row;
        }
        return $rows;
    }

    /**
     * Fetch the thumbnail URL of the primary media of each item.
     *
     * @param array $itemIds
     * @param array $context
     * @return array item id => URL
     */
    protected function fetchThumbnails(array $itemIds, array $context)
    {
        if (empty($this->settings['thumbnail_property'])) {
            return [];
        }
        $type = $this->settings['thumbnail_type'] ?? 'square';

        $sql = 'SELECT i.id AS resource_id, m.storage_id
                FROM item i
                JOIN media m ON m.id = i.primary_media_id
                JOIN resource r ON r.id = m.id
                WHERE i.id IN (:ids)
                  AND m.has_thumbnails = 1
                  AND m.storage_id IS NOT NULL';
        if (empty($context['include_private'])) {
            $sql .= ' AND r.is_public = 1';
        }

        $storageIds = $this->connection
            ->executeQuery($sql, ['ids' => $itemIds], ['ids' => Connection::PARAM_INT_ARRAY])
            ->fetchAllKeyValue();

        $urls = [];
        foreach ($storageIds as $itemId => $storageId) {
            $urls[(int) $itemId] = $this->store->getUri(sprintf('%s/%s.jpg', $type, $storageId));
        }
        return $urls;
    }

    /**
     * @param string $table
     * @return bool
     */
    protected function tableExists($table)
    {
        static $tables = [];
        if (!isset($tables[$table])) {
            $tables[$table] = (bool) $this->connection
                ->executeQuery('SHOW TABLES LIKE ?', [$table])
                ->fetchOne();
        }
        return $tables[$table];
    }
}
