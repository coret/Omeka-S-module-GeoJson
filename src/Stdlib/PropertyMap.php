<?php
namespace GeoJson\Stdlib;

use Doctrine\DBAL\Connection;
use Laminas\Log\LoggerInterface;

/**
 * Resolves the configured property rules against the vocabularies of this
 * installation and applies them to raw value rows.
 *
 * Rules are keyed by RDF term rather than by numeric property id, because
 * property ids differ per installation and drift when vocabularies are
 * reinstalled.
 */
class PropertyMap
{
    /**
     * @var Connection
     */
    protected $connection;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var array The rules as configured.
     */
    protected $rules;

    /**
     * @var array|null term => property id
     */
    protected $termIds;

    /**
     * @var array|null property id => list of rules
     */
    protected $rulesByPropertyId;

    public function __construct(Connection $connection, LoggerInterface $logger, array $rules)
    {
        $this->connection = $connection;
        $this->logger = $logger;
        $this->rules = $rules;
    }

    /**
     * Get the property id of a term, or null when the term is unknown here.
     *
     * @param string $term
     * @return int|null
     */
    public function getPropertyId($term)
    {
        $termIds = $this->getTermIds();
        return $termIds[$term] ?? null;
    }

    /**
     * Get the property ids of the terms, skipping the unknown ones.
     *
     * @param array $terms
     * @return array
     */
    public function getPropertyIds(array $terms)
    {
        $ids = [];
        foreach ($terms as $term) {
            $id = $this->getPropertyId($term);
            if (null !== $id) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Get the configured rules indexed by property id, in configuration order.
     *
     * Terms that do not exist in this installation are logged and skipped.
     *
     * @return array
     */
    public function getRulesByPropertyId()
    {
        if (null !== $this->rulesByPropertyId) {
            return $this->rulesByPropertyId;
        }
        $this->rulesByPropertyId = [];
        foreach ($this->rules as $position => $rule) {
            if (!isset($rule['term']) || !isset($rule['key'])) {
                $this->logger->warn('[GeoJSON] Skipping a property rule without a term or a key.');
                continue;
            }
            $propertyId = $this->getPropertyId($rule['term']);
            if (null === $propertyId) {
                $this->logger->warn(sprintf(
                    '[GeoJSON] Skipping the property rule for "%s": no such property in this installation.',
                    $rule['term']
                ));
                continue;
            }
            $rule['position'] = $position;
            $this->rulesByPropertyId[$propertyId][] = $rule;
        }
        return $this->rulesByPropertyId;
    }

    /**
     * Get every property id that has at least one rule.
     *
     * @return array
     */
    public function getMappedPropertyIds()
    {
        return array_keys($this->getRulesByPropertyId());
    }

    /**
     * Apply a rule to a raw row of the value table.
     *
     * @param array $rule
     * @param array $row Keys: value, uri, value_resource_id
     * @return mixed|null Null when the rule yields nothing usable
     */
    public function apply(array $rule, array $row)
    {
        switch ($rule['source'] ?? 'value') {
            case 'uri':
                $value = $row['uri'];
                break;
            case 'resource_id':
                $value = $row['value_resource_id'];
                return (null === $value || '' === $value) ? null : (int) $value;
            case 'exists':
                return '1';
            case 'value':
            default:
                $value = $row['value'];
                break;
        }
        if (null === $value || '' === $value) {
            return null;
        }
        return $this->transform($value, $rule['transform'] ?? 'none');
    }

    /**
     * @param string $value
     * @param string $transform
     * @return mixed|null
     */
    protected function transform($value, $transform)
    {
        if (0 === strpos($transform, 'prefix:')) {
            return substr($transform, 7) . $value;
        }
        if (0 === strpos($transform, 'suffix:')) {
            return $value . substr($transform, 7);
        }
        switch ($transform) {
            case 'year':
                // A leading minus is a BCE year, not noise: keep the sign.
                $isBce = 0 === strpos($value, '-');
                $year = (int) substr(ltrim($value, '-'), 0, 4);
                if ($year <= 0) {
                    return null;
                }
                return $isBce ? -$year : $year;
            case 'lower':
                return mb_strtolower($value);
            case 'upper':
                return mb_strtoupper($value);
            case 'int':
                return is_numeric($value) ? (int) $value : null;
            case 'float':
                return is_numeric($value) ? (float) $value : null;
            case 'none':
            default:
                return $value;
        }
    }

    /**
     * @return array term => property id
     */
    protected function getTermIds()
    {
        if (null === $this->termIds) {
            $sql = 'SELECT CONCAT(v.prefix, \':\', p.local_name) AS term, p.id AS id
                    FROM property p
                    JOIN vocabulary v ON v.id = p.vocabulary_id';
            $this->termIds = array_map('intval', $this->connection->executeQuery($sql)->fetchAllKeyValue());
        }
        return $this->termIds;
    }
}
