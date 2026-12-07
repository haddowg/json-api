<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

/**
 * The fetch window of a partitioned page: one {@see $window} per value of the list filter
 * {@see $key}, cut by the strategy as it would cut an unpartitioned page.
 *
 * A strategy returns it from {@see PartitionablePaginatorInterface::partitionedWindow()}
 * when the request sends a `page[partition]` it accepts. A data layer fetches each value's window under the request's filters
 * and sort, with the filter `{@see $key}` narrowed to that one value, and answers with a
 * {@see \haddowg\JsonApi\Collection\PartitionedCollectionResult} keyed by the same values.
 */
final readonly class PartitionedWindow implements WindowInterface
{
    /**
     * @param string                $key    the filter key the page is partitioned by
     * @param non-empty-list<string> $values the requested values of that filter, distinct, in request order
     * @param WindowInterface       $window the window the strategy cuts in each partition
     */
    public function __construct(
        public string $key,
        public array $values,
        public WindowInterface $window,
    ) {}
}
