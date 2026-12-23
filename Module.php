<?php
namespace GeoJson;

use GeoJson\Stdlib\FeatureCache;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Http\Request as HttpRequest;
use Laminas\Http\Response as HttpResponse;
use Laminas\Http\Response\Stream as StreamResponse;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\Uri\Http as HttpUri;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Entity\Item;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Media;
use Omeka\Module as OmekaModule;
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

    /**
     * Property filter types whose result depends on resources other than the
     * one being matched (see filtersOnLinks()).
     */
    const LINK_FILTER_TYPES = ['lex', 'nlex', 'lres', 'nlres', 'lkq', 'nlkq', 'resq', 'nresq'];

    /**
     * @var array item id => the item sets it belonged to before this request changed it
     */
    protected $previousItemSetIds = [];

    public function getConfig()
    {
        return include sprintf('%s/config/module.config.php', __DIR__);
    }

    /**
     * Leave nothing behind: the cache directory and the setting naming it.
     */
    public function uninstall(ServiceLocatorInterface $serviceLocator)
    {
        // Tidying up must never be the reason a module cannot be removed:
        // leftover cache files are an annoyance, a failed uninstall is not.
        try {
            // Purge first, since the cache resolves its directory from the setting.
            $serviceLocator->get('GeoJson\FeatureCache')->purge();
            $serviceLocator->get('Omeka\Settings')->delete(FeatureCache::SECRET_SETTING);
        } catch (\Exception $e) {
            $serviceLocator->get('Omeka\Logger')->err(sprintf(
                '[GeoJSON] Could not remove the cache directory on uninstall: %s',
                $e->getMessage()
            ));
        }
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

        foreach (['api.update.pre', 'api.delete.pre'] as $event) {
            $sharedEventManager->attach('Omeka\Api\Adapter\ItemAdapter', $event, [$this, 'rememberItemSets']);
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
            // Core reports the individual field errors here, not the message.
            return $this->errorResponse(422, $e->getErrorStore()->getErrors());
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

        // The build context carries the URL prefix that becomes the feature
        // ids, and that prefix depends on the host the client asked for, so it
        // has to be part of the key. Without it, one request with a forged Host
        // header writes an entry that everyone else is then served.
        $context = $this->getBuildContext($resource);
        $key = $cache->getKey($resource, $query, $context['api_url_prefix']);

        if ($isCacheable) {
            $file = $cache->getFile($key);
            // A concurrent invalidation may unlink the entry between the lookup
            // and the open, in which case there is simply nothing to serve and
            // we fall through and build it again.
            if ($file) {
                $response = $this->fileResponse($request, $file, false, false);
                if ($response) {
                    return $response;
                }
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
            $this->getBuilder()->build($itemIds, $stream, $context);
        } catch (\Exception $e) {
            fclose($stream);
            $isCacheable ? $cache->abortWrite($tempPath) : @unlink($tempPath);
            throw $e;
        }
        fclose($stream);

        if ($isCacheable) {
            $file = $cache->commit($key, $tempPath, $this->getQueryItemSetIds($query));
            if ($file) {
                return $this->fileResponseOrFail($request, $file, false, false);
            }
            // The commit failed and left the temporary file alone, so the
            // response we just built can still be sent; it is simply not cached.
        }

        return $this->fileResponseOrFail($request, $tempPath, true, (bool) $identity);
    }

    /**
     * Send a file that must exist, refusing to answer at all if it does not.
     *
     * @param string $path
     * @param bool $cleanup
     * @param bool $isPrivate
     * @return HttpResponse
     */
    protected function fileResponseOrFail(HttpRequest $request, $path, $cleanup, $isPrivate)
    {
        $response = $this->fileResponse($request, $path, $cleanup, $isPrivate);
        if (!$response) {
            // Better a logged 500 than a 200 carrying nothing.
            throw new \RuntimeException(sprintf('Unable to read the generated GeoJSON file "%s".', $path));
        }
        return $response;
    }

    /**
     * Send a file as the response, streaming it rather than reading it into
     * memory, and answering conditional requests with a 304.
     *
     * The handle is opened before anything is measured, and the size and
     * modification time come from that handle, so the response can never
     * describe a file that has since been replaced or removed.
     *
     * @param string $path
     * @param bool $cleanup Delete the file once it has been sent
     * @param bool $isPrivate Whether the body may contain non-public resources
     * @return HttpResponse|null Null when the file could not be opened
     */
    protected function fileResponse(HttpRequest $request, $path, $cleanup, $isPrivate)
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }
        $stat = fstat($handle);
        $size = $stat['size'];
        $modified = $stat['mtime'];
        $etag = sprintf('"%s-%s"', dechex($modified), dechex($size));

        $headers = [
            // This URL answers with either GeoJSON or JSON-LD depending on the
            // Accept header, so a shared cache must key on it.
            'Vary' => 'Accept',
            'Omeka-S-Version' => OmekaModule::VERSION,
            // A response built for an authenticated user can hold private
            // values and private thumbnails. It is only ever built fresh, but
            // saying so is what stops a proxy from storing it and handing it to
            // the next anonymous visitor.
            'Cache-Control' => $isPrivate
                ? 'private, no-store'
                : 'max-age=' . (int) ($this->getSettings()['cache']['max_age'] ?? 3600),
        ];

        $ifNoneMatch = $request->getHeader('If-None-Match');
        if (!$cleanup && !$isPrivate && $ifNoneMatch && trim($ifNoneMatch->getFieldValue()) === $etag) {
            fclose($handle);
            $response = new HttpResponse();
            $response->setStatusCode(304);
            $response->getHeaders()->addHeaders($headers + ['ETag' => $etag]);
            return $response;
        }

        $response = new StreamResponse();
        $response->setStatusCode(200);
        $response->setStream($handle);
        $response->setStreamName($path);
        $response->setCleanup($cleanup);
        $response->getHeaders()->addHeaders($headers + [
            'Content-Type' => self::MEDIA_TYPE,
            'Content-Length' => $size,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'ETag' => $etag,
        ]);
        return $response;
    }

    /**
     * @param int $statusCode
     * @param array|string $errors The error store of a validation failure, or a message
     * @return HttpResponse
     */
    protected function errorResponse($statusCode, $errors)
    {
        $response = new HttpResponse();
        $response->setStatusCode($statusCode);
        $response->getHeaders()->addHeaders([
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'Omeka-S-Version' => OmekaModule::VERSION,
        ]);
        $response->setContent(json_encode(
            ['errors' => is_array($errors) ? $errors : ['error' => $errors]],
            JSON_INVALID_UTF8_SUBSTITUTE
        ));
        return $response;
    }

    /**
     * Record the item sets an item is in before this request changes it.
     *
     * invalidateCache() can only see the item sets an item has once it has been
     * saved. Without this, moving an item out of a set would leave every entry
     * scoped to the set it left still holding a copy of it.
     */
    public function rememberItemSets(Event $event)
    {
        $id = (int) $event->getParam('request')->getId();
        if (!$id) {
            return;
        }
        // This runs inside every item save, so it must not be able to fail one.
        // Losing the lookup costs a stale cache entry; throwing would cost the
        // edit itself.
        try {
            $itemSetIds = $this->getServiceLocator()->get('Omeka\Connection')
                ->executeQuery('SELECT item_set_id FROM item_item_set WHERE item_id = ?', [$id])
                ->fetchFirstColumn();
            $this->previousItemSetIds[$id] = array_map('intval', $itemSetIds);
        } catch (\Exception $e) {
            $this->getServiceLocator()->get('Omeka\Logger')->err(sprintf(
                '[GeoJSON] Could not read the item sets of item %d before the change: %s',
                $id,
                $e->getMessage()
            ));
        }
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
            // Both sides of a move: the sets it is in now and the ones it left.
            $id = $resource->getId();
            $itemSetIds = array_merge($this->getItemSetIds($resource), $this->previousItemSetIds[$id] ?? []);
            // Importing tens of thousands of items in one process would
            // otherwise keep every one of these around until it ends.
            unset($this->previousItemSetIds[$id]);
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
     * A query that filters on links between resources is not scoped at all:
     * whether an item matches it depends on other resources, which may sit in
     * any item set, so an edit anywhere has to invalidate it.
     *
     * @return array
     */
    protected function getQueryItemSetIds(array $query)
    {
        if ($this->filtersOnLinks($query)) {
            return [];
        }
        $itemSetIds = $query['item_set_id'] ?? [];
        return array_filter(array_map('intval', is_array($itemSetIds) ? $itemSetIds : [$itemSetIds]));
    }

    /**
     * Whether a query has a property filter whose result depends on other
     * resources: the Advanced Search types "is linked with ..." (lex, lres,
     * lkq) and "is resource matching query" (resq), with their negations.
     *
     * Rows are read from both "property" (core's name) and "filter" (Advanced
     * Search's).
     *
     * @return bool
     */
    protected function filtersOnLinks(array $query)
    {
        foreach (['property', 'filter'] as $key) {
            if (empty($query[$key]) || !is_array($query[$key])) {
                continue;
            }
            foreach ($query[$key] as $row) {
                if (is_array($row) && isset($row['type']) && is_string($row['type'])
                    && in_array($row['type'], self::LINK_FILTER_TYPES, true)
                ) {
                    return true;
                }
            }
        }
        return false;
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
            'api_url_prefix' => $this->applyBaseUrl(
                $url('api/default', ['resource' => $resource], ['force_canonical' => true])
            ),
            'include_private' => $services->get('Omeka\Acl')->userIsAllowed('Omeka\Entity\Resource', 'view-all'),
        ];
    }

    /**
     * Pin the scheme and host of a canonical URL to the configured base URL.
     *
     * force_canonical takes them from the request, which means the client's
     * Host header decides what goes into the feature ids. Setting "base_url"
     * takes that decision away from the client entirely; leaving it unset keeps
     * the request-derived behaviour, which the cache key then accounts for.
     *
     * @param string $url
     * @return string
     */
    protected function applyBaseUrl($url)
    {
        $baseUrl = $this->getSettings()['base_url'] ?? null;
        if (!$baseUrl) {
            return $url;
        }
        // parse_url rather than Laminas\Uri\Http, whose getPort() answers with
        // the scheme's default port when the URL does not name one. Reading it
        // back through setPort() would pin that default, turning every feature
        // id into https://example.org:443/... rather than https://example.org/...
        $base = parse_url($baseUrl);
        if (empty($base['host'])) {
            // Misconfigured. The request-derived URL is wrong in a way the
            // cache key accounts for; a hostless one would just be broken.
            return $url;
        }
        $uri = new HttpUri($url);
        $uri->setHost($base['host'])
            ->setPort($base['port'] ?? null);
        if (!empty($base['scheme'])) {
            $uri->setScheme($base['scheme']);
        }
        return $uri->toString();
    }
}
