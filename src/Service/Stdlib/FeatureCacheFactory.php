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

        // The default location is inside Omeka's public files/ directory, where
        // an entry could otherwise be fetched straight off disk under a name
        // anyone can compute, bypassing the API and everything it enforces. The
        // written .htaccess covers that, but only on servers that read one, so
        // the entries also go in a directory nobody can guess. The name is kept
        // in Omeka's settings so it survives across requests.
        $path .= '/' . $this->cacheSecret($services);

        // The configuration file is this module's only interface, so a cached
        // entry has to stop being served the moment the mapping that produced
        // it changes. Everything that shapes the output goes into the
        // fingerprint; the settings that only govern the cache itself, or which
        // requests reach it, do not.
        $output = $config['geojson'] ?? [];
        unset($output['cache'], $output['resources'], $output['max_items']);
        $fingerprint = sha1((string) json_encode($output));

        return new FeatureCache($path, $services->get('Omeka\Logger'), $settings, $fingerprint);
    }

    /**
     * Get this installation's cache directory name, creating it on first use.
     *
     * @return string
     */
    protected function cacheSecret(ContainerInterface $services)
    {
        $omekaSettings = $services->get('Omeka\Settings');
        $secret = $omekaSettings->get(FeatureCache::SECRET_SETTING);
        if (!$secret) {
            $secret = bin2hex(random_bytes(8));
            $omekaSettings->set(FeatureCache::SECRET_SETTING, $secret);
        }
        return $secret;
    }
}
