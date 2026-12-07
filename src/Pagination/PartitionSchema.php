<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\OpenApi\Schema;

/**
 * The page schema members a partitionable strategy adds when it partitions by some key:
 * the `partition` property, the `partitions` list in `x-paginator`, and the page meta
 * schema the OpenAPI projector types each partition's `page` with.
 *
 * @internal
 */
final class PartitionSchema
{
    /**
     * The extension, without its `x-` prefix, carrying the strategy's page meta schema on its
     * page schema. The projector reads it and strips it from the emitted parameter.
     */
    public const string PAGE_META_EXTENSION = 'page-meta';

    /**
     * `$page` stamped with its `x-paginator` value, plus the partition members when `$keys`
     * is not empty.
     *
     * @param array<string, mixed> $paginator the `x-paginator` value
     * @param list<string>         $keys
     */
    public static function describe(Schema $page, array $paginator, array $keys, Schema $pageMeta): Schema
    {
        if ($keys === []) {
            return $page->withExtension('paginator', $paginator);
        }

        return $page
            ->withProperty(PartitionablePaginatorInterface::PARTITION_KEY, Schema::ofType('string')->withEnum($keys)->withDescription('Returns one page per value of the list filter this key names, which the request must send.'))
            ->withExtension('paginator', [...$paginator, 'partitions' => $keys])
            ->withExtension(self::PAGE_META_EXTENSION, $pageMeta);
    }

    /**
     * An object schema of integer page meta members.
     *
     * @param list<string> $members
     * @param list<string> $required
     */
    public static function integers(array $members, array $required): Schema
    {
        $schema = Schema::ofType('object');
        foreach ($members as $member) {
            $schema = $schema->withProperty($member, Schema::ofType('integer'));
        }

        return $schema->withRequired($required);
    }
}
