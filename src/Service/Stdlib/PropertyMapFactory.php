<?php
namespace GeoJson\Service\Stdlib;

use GeoJson\Stdlib\PropertyMap;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class PropertyMapFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        return new PropertyMap(
            $services->get('Omeka\Connection'),
            $services->get('Omeka\Logger'),
            $config['geojson']['properties'] ?? []
        );
    }
}
