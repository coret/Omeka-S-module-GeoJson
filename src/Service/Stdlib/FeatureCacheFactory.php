<?php
namespace GeoJson\Service\Stdlib;

use GeoJson\Stdlib\FeatureCache;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class FeatureCacheFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        $settings = $config['geojson']['cache'] ?? [];

        $path = $settings['path'] ?? null;
        if (!$path) {
            $basePath = $config['file_store']['local']['base_path'] ?? null;
            if (!$basePath) {
                $basePath = OMEKA_PATH . '/files';
            }
            $path = $basePath . '/geojson';
        }

        return new FeatureCache($path, $services->get('Omeka\Logger'), $settings);
    }
}
