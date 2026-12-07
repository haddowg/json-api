<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionSchema;

/**
 * What a collection's page schema says about partitioned pages: the keys its strategies
 * partition by, read from each strategy's `x-paginator.partitions`, and the page meta each
 * partition renders, read from the `x-page-meta` the strategy stamps beside it. The error
 * catalogue, the error coverage and both projectors read it here, so they never disagree.
 *
 * @internal
 */
final class PagePartitions
{
    /**
     * The keys any strategy of `$page` partitions by, in declaration order.
     *
     * @return list<string>
     */
    public static function keys(?Schema $page): array
    {
        $keys = [];
        foreach (self::partitioning($page) as $branch) {
            $paginator = $branch->extension('paginator');
            \assert(\is_array($paginator) && \is_array($paginator['partitions'] ?? null));
            foreach ($paginator['partitions'] as $key) {
                if (\is_string($key) && !\in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }

    /**
     * Whether a cursor strategy of `$page` partitions, so a cursor can be sent beside
     * `page[partition]` and refused.
     */
    public static function byCursor(?Schema $page): bool
    {
        foreach (self::partitioning($page) as $branch) {
            if ($branch->extension('profile') === CursorPaginationProfile::URI) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page meta of a partition: the one partitioning strategy's, or any of several.
     */
    public static function pageMeta(Schema $page): Schema
    {
        $schemas = [];
        foreach (self::partitioning($page) as $branch) {
            $meta = $branch->extension(PartitionSchema::PAGE_META_EXTENSION);
            $schemas[] = $meta instanceof Schema ? $meta : Schema::ofType('object');
        }

        return \count($schemas) === 1 ? $schemas[0] : Schema::create()->withAnyOf($schemas);
    }

    /**
     * `$page` without the page meta its strategies stamp for the projector, at the top
     * level and in each `oneOf` branch.
     */
    public static function strip(Schema $page): Schema
    {
        $page = $page->withoutExtension(PartitionSchema::PAGE_META_EXTENSION);

        $oneOf = $page->get('oneOf');
        if (!\is_array($oneOf)) {
            return $page;
        }

        $branches = [];
        foreach ($oneOf as $branch) {
            if ($branch instanceof Schema) {
                $branches[] = $branch->withoutExtension(PartitionSchema::PAGE_META_EXTENSION);
            }
        }

        return $branches === [] ? $page : $page->withOneOf($branches);
    }

    /**
     * `$page` without any partition member, `partitions` stamp or page meta, at the top level
     * and in each `oneOf` branch: what a relation's related and relationship reads take,
     * since partitioned pages belong to the collection endpoint.
     */
    public static function without(?Schema $page): ?Schema
    {
        if ($page === null) {
            return null;
        }

        $page = self::withoutPartitions($page);
        $oneOf = $page->get('oneOf');
        if (!\is_array($oneOf)) {
            return $page;
        }

        $branches = [];
        foreach ($oneOf as $branch) {
            if ($branch instanceof Schema) {
                $branches[] = self::withoutPartitions($branch);
            }
        }

        return $branches === [] ? $page : $page->withOneOf($branches);
    }

    /**
     * Whether the type exposes a collection that partitions its pages.
     */
    public static function partitions(TypeMetadataInterface $type): bool
    {
        return \in_array(OperationType::FetchCollection, $type->operations(), true) && self::keys($type->pageSchema()) !== [];
    }

    /**
     * Whether some type exposes a collection that partitions its pages.
     */
    public static function any(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (self::partitions($type)) {
                return true;
            }
        }

        return false;
    }

    private static function withoutPartitions(Schema $schema): Schema
    {
        $paginator = $schema->extension('paginator');
        if (!\is_array($paginator) || !\array_key_exists('partitions', $paginator)) {
            return $schema;
        }

        unset($paginator['partitions']);
        $schema = $schema->withExtension('paginator', $paginator)->withoutExtension(PartitionSchema::PAGE_META_EXTENSION);

        $properties = $schema->get('properties');
        if (\is_array($properties) && \array_key_exists(PartitionablePaginatorInterface::PARTITION_KEY, $properties)) {
            unset($properties[PartitionablePaginatorInterface::PARTITION_KEY]);
            $schema = $schema->without('properties')->withProperties($properties);
        }

        return $schema;
    }

    /**
     * `$page` and its `oneOf` branches that partition by some key.
     *
     * @return list<Schema>
     */
    private static function partitioning(?Schema $page): array
    {
        if ($page === null) {
            return [];
        }

        $candidates = [$page];
        $oneOf = $page->get('oneOf');
        if (\is_array($oneOf)) {
            foreach ($oneOf as $branch) {
                if ($branch instanceof Schema) {
                    $candidates[] = $branch;
                }
            }
        }

        return \array_values(\array_filter($candidates, static function (Schema $candidate): bool {
            $paginator = $candidate->extension('paginator');

            return \is_array($paginator) && \is_array($paginator['partitions'] ?? null) && $paginator['partitions'] !== [];
        }));
    }
}
