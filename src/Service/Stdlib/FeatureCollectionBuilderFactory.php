<?php
namespace GeoJson\Service\Stdlib;

use GeoJson\Stdlib\FeatureCollectionBuilder;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class FeatureCollectionBuilderFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        return new FeatureCollectionBuilder(
            $services->get('Omeka\Connection'),
            $services->get('GeoJson\PropertyMap'),
            $services->get('Omeka\File\Store'),
            $services->get('Omeka\Logger'),
            $config['geojson'] ?? []
        );
    }
}
