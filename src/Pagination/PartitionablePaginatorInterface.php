<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * A strategy that can cut a partitioned page, on a collection endpoint only: with `page[partition]=<key>`, one page per
 * value of the list filter `<key>`, each cut the way the strategy cuts an unpartitioned
 * page. Partitioning is a capability of a strategy rather than a strategy of its own, since
 * it says nothing about how each window is cut.
 *
 * An author opts a collection in per key with {@see partitionableBy()}. Each key must name
 * a list filter the type declares, which {@see \haddowg\JsonApi\Serializer\PartitionKeyValidator}
 * checks at boot. When the request sends `page[partition]`, {@see partitionedWindow()}
 * returns a {@see PartitionedWindow} wrapping the strategy's own window, and the data layer's
 * {@see PartitionedCollectionResult} becomes a {@see PartitionedPage} through
 * {@see paginatePartitions()} or {@see paginatePartitionsWithoutCount()}.
 */
interface PartitionablePaginatorInterface extends PaginatorInterface
{
    /**
     * The `page[…]` member that names the key a page is partitioned by.
     */
    public const string PARTITION_KEY = 'partition';

    /**
     * A copy that partitions its pages by any of `$keys`, each the key of a list filter the
     * type declares. No keys turns partitioning off.
     */
    public function partitionableBy(string ...$keys): static;

    /**
     * The keys this strategy partitions by, in declaration order.
     *
     * @return list<string>
     */
    public function partitionKeys(): array;

    /**
     * The window of a partitioned page: a {@see PartitionedWindow} around the strategy's own
     * window, cut per value. `null` when the request sends no `page[partition]`, or when
     * this strategy partitions by no key, which ignores `page[partition]` as it ignores any
     * unknown `page[…]` member. A data layer asks for it first and falls back to
     * {@see window()} when it is `null`; {@see window()} itself never partitions.
     *
     * @throws \haddowg\JsonApi\Exception\PagePartitionUnrecognized      when `page[partition]` names a key this strategy does not partition by
     * @throws \haddowg\JsonApi\Exception\PagePartitionFilterMissing     when the request sends no value for that key's filter
     * @throws \haddowg\JsonApi\Exception\PagePartitionCursorUnsupported when a cursor strategy is sent a cursor beside `page[partition]`
     */
    public function partitionedWindow(JsonApiRequestInterface $request): ?PartitionedWindow;

    /**
     * Builds the partitioned page from each value's result. A value whose result carries a
     * `total` gets a counted page, the rest count-free pages driven by `hasMore`. A cursor
     * strategy takes each partition's boundary cursors from its
     * {@see \haddowg\JsonApi\Collection\CursorCollectionResult}, and its `from` and `to`
     * from `$id`, as a plain cursor page takes them.
     *
     * @param PartitionedCollectionResult<object>     $result
     * @param (\Closure(mixed): (int|string))|null    $id     a member's resource id, for a cursor page's `from` and `to`
     *
     * @return PartitionedPage<mixed>
     *
     * @throws \LogicException when the request does not partition its page
     */
    public function paginatePartitions(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage;

    /**
     * Builds the partitioned page without counts: every partition's page is count-free and
     * driven by its result's `hasMore`, whatever `total` it carries.
     *
     * @param PartitionedCollectionResult<object>     $result
     * @param (\Closure(mixed): (int|string))|null    $id     a member's resource id, for a cursor page's `from` and `to`
     *
     * @return PartitionedPage<mixed>
     *
     * @throws \LogicException when the request does not partition its page
     */
    public function paginatePartitionsWithoutCount(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage;

    /**
     * The object schema of the `meta.page` this strategy's pages render, which types each
     * partition's `page` in `meta.partitions`.
     */
    public function describePageMetaSchema(): Schema;
}
