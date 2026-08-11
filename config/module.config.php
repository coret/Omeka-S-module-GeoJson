<?php
namespace GeoJson;

return [
    'service_manager' => [
        'factories' => [
            'GeoJson\PropertyMap' => Service\Stdlib\PropertyMapFactory::class,
            'GeoJson\FeatureCache' => Service\Stdlib\FeatureCacheFactory::class,
            'GeoJson\FeatureCollectionBuilder' => Service\Stdlib\FeatureCollectionBuilderFactory::class,
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],

    'geojson' => [
        // API resources that get the streaming fast path. This does not gate
        // which resources accept format=geojson: the format is registered with
        // core globally, so anything else is answered by the fallback
        // serializer in Module::serialize() instead.
        'resources' => ['items'],

        // Scheme and host to use for the feature "id" URLs. Null derives them
        // from the request, which means the client's Host header decides what
        // ends up in the output. Set this to your canonical URL on any site
        // reachable under more than one name, or fronted by a proxy or CDN.
        //
        //   'base_url' => 'https://example.org',
        'base_url' => null,

        // Decimal digits kept by ST_AsGeoJSON. 6 digits is about 0.11 m.
        'precision' => 6,

        // Refuse to render more than this many items. The response is a 413.
        'max_items' => 100000,

        // Geometry sources, in order of precedence. The first source that
        // yields a geometry for an item wins; items without any geometry are
        // omitted from the FeatureCollection.
        //
        //   data_type_geometry   geometry values stored by module DataTypeGeometry
        //   data_type_geography  geography values stored by module DataTypeGeometry
        //   literal_wkt          plain literal WKT values of the listed properties
        //   mapping_feature      features of module Mapping (2.0 and later)
        'geometry_sources' => [
            ['type' => 'data_type_geometry'],
            ['type' => 'data_type_geography'],
            ['type' => 'literal_wkt', 'properties' => ['geo:asWKT']],
            ['type' => 'mapping_feature'],
        ],

        // The RFC 7946 "id" member of each Feature.
        //   api_url    the API URL of the item, derived from the current request
        //   item_id    the numeric Omeka item id
        //   <term>     an RDF term, e.g. owl:sameAs, using its URI or value
        'feature_id' => 'api_url',

        // Feature property holding the thumbnail URL of the item's primary
        // media. Set to null to omit thumbnails.
        'thumbnail_property' => 'afbeelding',
        'thumbnail_type' => 'square',

        // Property values become feature properties through these rules.
        // Each rule is:
        //   term       required, the RDF term of the property
        //   key        required, the name of the GeoJSON feature property
        //   source     value (default) | uri | resource_id | exists
        //   transform  none (default) | year | lower | upper | int | float
        //              | prefix:<string> | suffix:<string>
        // Rules are evaluated in order and never overwrite a key that an
        // earlier rule already filled, so the order below is a preference
        // chain: skos:prefLabel wins over sdo:name, which wins over
        // dcterms:title.
        'properties' => [
            ['term' => 'skos:prefLabel', 'key' => 'title'],
            ['term' => 'sdo:name', 'key' => 'title'],
            ['term' => 'dcterms:title', 'key' => 'title'],
            ['term' => 'gtm:kadastraleAanduiding', 'key' => 'title', 'transform' => 'prefix:Perceel '],
            ['term' => 'sdo:description', 'key' => 'description'],
            ['term' => 'owl:sameAs', 'key' => 'pid', 'source' => 'uri'],
            ['term' => 'sdo:startDate', 'key' => 'yearFrom', 'transform' => 'year'],
            ['term' => 'sem:hasEarliestBeginTimeStamp', 'key' => 'yearFrom', 'transform' => 'year'],
            ['term' => 'sdo:endDate', 'key' => 'yearUntil', 'transform' => 'year'],
            ['term' => 'sem:hasLatestEndTimeStamp', 'key' => 'yearUntil', 'transform' => 'year'],
            ['term' => 'gtm:status', 'key' => 'status', 'transform' => 'lower'],
            ['term' => 'hg:absorbedBy', 'key' => 'absorbedBy', 'source' => 'exists'],
            ['term' => 'sdo:sameAs', 'key' => 'same as', 'source' => 'resource_id'],
            ['term' => 'sdo:mainEntityOfPage', 'key' => 'mainEntityOfPage_uri', 'source' => 'uri'],
            ['term' => 'sdo:mainEntityOfPage', 'key' => 'mainEntityOfPage_value'],
        ],

        'cache' => [
            'enabled' => true,
            // null puts the cache in OMEKA_PATH/files/geojson
            'path' => null,
            // Seconds before a cache entry expires. 0 disables expiry and
            // relies on event invalidation alone.
            'ttl' => 0,
            'max_age' => 3600,

            // Ceilings on what the cache may occupy. One entry is stored per
            // distinct query string, and the query string is the client's to
            // choose, so without these an anonymous caller can fill the disk by
            // varying arguments that change nothing about the result. When
            // either ceiling is passed, the least recently written entries go
            // first. 0 disables that ceiling.
            'max_entries' => 500,
            'max_bytes' => 536870912, // 512 MiB
        ],
    ],
];
