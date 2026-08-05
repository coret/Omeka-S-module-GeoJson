<?php
namespace GeoJson;

use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Http\Request as HttpRequest;
use Laminas\Http\Response as HttpResponse;
use Laminas\Http\Response\Stream as StreamResponse;
use Laminas\Mvc\MvcEvent;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Entity\Item;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Media;
use Omeka\Module\AbstractModule;

/**
 * Renders Omeka S API item queries as RFC 7946 GeoJSON.
 *
 * @see https://forum.omeka.org/t/itemsets-as-geojson-module-proposal/18749
 *
 * @copyright Bob Coret, 2026
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL-3.0-or-later
 */
class Module extends AbstractModule
{
    const FORMAT = 'geojson';
    const MEDIA_TYPE = 'application/geo+json';

    public function getConfig()
    {
        return include sprintf('%s/config/module.config.php', __DIR__);
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        // The "EventManager" service is created without identifiers, so the
        // shared manager only ever consults its wildcard bucket for these two.
        // Attaching them to a class name would silently never fire.
        $sharedEventManager->attach('*', 'api.output.formats', [$this, 'registerFormat']);
        $sharedEventManager->attach('*', 'api.output.serialize', [$this, 'serialize']);

        // Core serializes the whole hydrated payload before firing
        // api.output.serialize, which is unaffordable for collections of tens
        // of thousands of items. Intercept the dispatch instead and build the
        // output from item ids only.
        $sharedEventManager->attach(
            'Omeka\Controller\ApiController',
            MvcEvent::EVENT_DISPATCH,
            [$this, 'onApiDispatch'],
            100
        );

        foreach (['Omeka\Api\Adapter\ItemAdapter', 'Omeka\Api\Adapter\ItemSetAdapter', 'Omeka\Api\Adapter\MediaAdapter'] as $adapter) {
            foreach (['api.create.post', 'api.update.post', 'api.delete.post'] as $event) {
                $sharedEventManager->attach($adapter, $event, [$this, 'invalidateCache']);
            }
        }
    }

    /**
     * Register GeoJSON as an API output format, so that content negotiation
     * and the Content-Type header are handled by core.
     */
    public function registerFormat(Event $event)
    {
        $formats = $event->getParam('formats');
        $formats[self::FORMAT] = self::MEDIA_TYPE;
        $event->setParam('formats', $formats);
    }

    /**
     * Render the payload as GeoJSON.
     *
     * This is the fallback for requests the dispatch listener did not handle,
     * such as the api-local route. It reuses the same builder, so there is
     * only ever one definition of what a feature looks like.
     */
    public function serialize(Event $event)
    {
        if (self::FORMAT !== $event->getParam('format')) {
            return;
        }
        $payload = $event->getParam('payload');
        $itemIds = [];
        foreach (is_array($payload) ? $payload : [$payload] as $resource) {
            if ($resource instanceof ItemRepresentation) {
                $itemIds[] = $resource->id();
            }
        }

        $stream = fopen('php://temp', 'w+');
        $this->getBuilder()->build($itemIds, $stream, $this->getBuildContext());
        rewind($stream);
        $event->setParam('output', stream_get_contents($stream));
        fclose($stream);
    }

    /**
     * Answer an API browse request for GeoJSON before core hydrates anything.
     *
     * @return HttpResponse|null Null lets the request continue as usual
     */
    public function onApiDispatch(MvcEvent $event)
    {
        $request = $event->getRequest();
        $routeMatch = $event->getRouteMatch();
        if (!$request instanceof HttpRequest || !$request->isGet() || !$routeMatch) {
            return;
        }
        // Only collections: a single resource has nothing to collect.
        if (false !== $routeMatch->getParam('id', false)) {
            return;
        }
        $resource = $routeMatch->getParam('resource');
        $settings = $this->getSettings();
        if (!in_array($resource, $settings['resources'] ?? [], true)) {
            return;
        }
        if (!$this->isGeoJsonRequested($request)) {
            return;
        }

        // Mirror the status codes core would have sent for the same query, so
        // that asking for GeoJSON never changes what a failure looks like.
        // NotFoundException extends BadRequestException, so it must come first.
        try {
            return $this->renderGeoJson($request, $resource, $settings);
        } catch (\Omeka\Api\Exception\PermissionDeniedException $e) {
            return $this->errorResponse(403, $e->getMessage());
        } catch (\Omeka\Api\Exception\NotFoundException $e) {
            return $this->errorResponse(404, $e->getMessage());
        } catch (\Omeka\Api\Exception\ValidationException $e) {
            return $this->errorResponse(422, $e->getMessage());
        } catch (\Omeka\Api\Exception\BadRequestException $e) {
            return $this->errorResponse(400, $e->getMessage());
        } catch (\Exception $e) {
            $this->getServiceLocator()->get('Omeka\Logger')->err((string) $e);
            return $this->errorResponse(500, $e->getMessage());
        }
    }

    /**
     * @return HttpResponse
     */
    protected function renderGeoJson(HttpRequest $request, $resource, array $settings)
    {
        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');
        $cache = $services->get('GeoJson\FeatureCache');

        $query = $request->getQuery()->toArray();
        unset($query['format'], $query['pretty_print'], $query['callback']);

        // Only anonymous responses may be cached: a response built for an
        // authenticated user can hold resources the next visitor may not see.
        $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
        $isCacheable = $cache->isEnabled() && !$identity;
        $key = $cache->getKey($resource, $query);

        if ($isCacheable) {
            $file = $cache->getFile($key);
            if ($file) {
                return $this->fileResponse($request, $file, false);
            }
        }

        $itemIds = $services->get('Omeka\ApiManager')
            ->search($resource, $query, ['returnScalar' => 'id'])
            ->getContent();
        $itemIds = array_map('intval', array_values($itemIds));

        $maxItems = (int) ($settings['max_items'] ?? 0);
        if ($maxItems > 0 && count($itemIds) > $maxItems) {
            return $this->errorResponse(413, sprintf(
                $translator->translate('Result set too large: %1$d items exceeds the maximum of %2$d.'),
                count($itemIds),
                $maxItems
            ));
        }

        $temp = $isCacheable ? $cache->beginWrite() : null;
        if ($temp) {
            [$stream, $tempPath] = $temp;
        } else {
            $isCacheable = false;
            $tempPath = tempnam(sys_get_temp_dir(), 'geojson-');
            $stream = fopen($tempPath, 'w+');
        }

        try {
            $this->getBuilder()->build($itemIds, $stream, $this->getBuildContext($resource));
        } catch (\Exception $e) {
            fclose($stream);
            $isCacheable ? $cache->abortWrite($tempPath) : @unlink($tempPath);
            throw $e;
        }
        fclose($stream);

        if ($isCacheable) {
            $file = $cache->commit($key, $tempPath, $this->getQueryItemSetIds($query));
            if ($file) {
                return $this->fileResponse($request, $file, false);
            }
            $tempPath = null;
        }

        return $this->fileResponse($request, $tempPath, true);
    }

    /**
     * Send a file as the response, streaming it rather than reading it into
     * memory, and answering conditional requests with a 304.
     *
     * @param string $path
     * @param bool $cleanup Delete the file once it has been sent
     * @return HttpResponse
     */
    protected function fileResponse(HttpRequest $request, $path, $cleanup)
    {
        $size = filesize($path);
        $modified = filemtime($path);
        $etag = sprintf('"%s-%s"', dechex($modified), dechex($size));

        $ifNoneMatch = $request->getHeader('If-None-Match');
        if (!$cleanup && $ifNoneMatch && trim($ifNoneMatch->getFieldValue()) === $etag) {
            $response = new HttpResponse();
            $response->setStatusCode(304);
            $response->getHeaders()->addHeaders(['ETag' => $etag]);
            return $response;
        }

        $maxAge = (int) ($this->getSettings()['cache']['max_age'] ?? 3600);

        $response = new StreamResponse();
        $response->setStatusCode(200);
        $response->setStream(fopen($path, 'r'));
        $response->setStreamName($path);
        $response->setCleanup($cleanup);
        $response->getHeaders()->addHeaders([
            'Content-Type' => self::MEDIA_TYPE,
            'Content-Length' => $size,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'ETag' => $etag,
            'Cache-Control' => 'max-age=' . $maxAge,
        ]);
        return $response;
    }

    /**
     * @param int $statusCode
     * @param string $message
     * @return HttpResponse
     */
    protected function errorResponse($statusCode, $message)
    {
        $response = new HttpResponse();
        $response->setStatusCode($statusCode);
        $response->getHeaders()->addHeaders(['Content-Type' => 'application/json']);
        $response->setContent(json_encode(['errors' => ['error' => $message]]));
        return $response;
    }

    /**
     * Drop every cache entry that could have contained the changed resource.
     */
    public function invalidateCache(Event $event)
    {
        $resource = $event->getParam('response')->getContent();
        $itemSetIds = [];
        if ($resource instanceof ItemSet) {
            $itemSetIds[] = $resource->getId();
        } elseif ($resource instanceof Item) {
            $itemSetIds = $this->getItemSetIds($resource);
        } elseif ($resource instanceof Media) {
            $item = $resource->getItem();
            if ($item) {
                $itemSetIds = $this->getItemSetIds($item);
            }
        } else {
            return;
        }
        $this->getServiceLocator()->get('GeoJson\FeatureCache')->invalidateForItemSets($itemSetIds);
    }

    /**
     * @return array
     */
    protected function getItemSetIds(Item $item)
    {
        $itemSetIds = [];
        foreach ($item->getItemSets() as $itemSet) {
            $itemSetIds[] = $itemSet->getId();
        }
        return $itemSetIds;
    }

    /**
     * Item sets a query was scoped to, used to invalidate precisely.
     *
     * @return array
     */
    protected function getQueryItemSetIds(array $query)
    {
        $itemSetIds = $query['item_set_id'] ?? [];
        return array_filter(array_map('intval', is_array($itemSetIds) ? $itemSetIds : [$itemSetIds]));
    }

    /**
     * @return bool
     */
    protected function isGeoJsonRequested(HttpRequest $request)
    {
        if (self::FORMAT === $request->getQuery('format')) {
            return true;
        }
        $accept = $request->getHeader('Accept');
        if (!$accept) {
            return false;
        }
        // Match explicitly, so that a browser sending */* still gets JSON-LD.
        // Compare the type rather than the raw header part, which would carry
        // any q-value the client sent along with it.
        $match = $accept->match(self::MEDIA_TYPE);
        return $match && self::MEDIA_TYPE === $match->getTypeString();
    }

    /**
     * @return \GeoJson\Stdlib\FeatureCollectionBuilder
     */
    protected function getBuilder()
    {
        return $this->getServiceLocator()->get('GeoJson\FeatureCollectionBuilder');
    }

    /**
     * @return array
     */
    protected function getSettings()
    {
        return $this->getServiceLocator()->get('Config')['geojson'] ?? [];
    }

    /**
     * @param string $resource
     * @return array
     */
    protected function getBuildContext($resource = 'items')
    {
        $services = $this->getServiceLocator();
        $url = $services->get('ViewHelperManager')->get('Url');
        return [
            'api_url_prefix' => $url('api/default', ['resource' => $resource], ['force_canonical' => true]),
            'include_private' => $services->get('Omeka\Acl')->userIsAllowed('Omeka\Entity\Resource', 'view-all'),
        ];
    }
}
