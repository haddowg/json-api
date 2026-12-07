<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Collection;

/**
 * A data layer's answer to a partitioned fetch: per value of the partition filter, the
 * {@see CollectionResult} of that value's window, carrying the same `total` and `hasMore`
 * facts an unpartitioned page carries. A cursor fetch answers each value with a
 * {@see CursorCollectionResult}.
 *
 * A value the data layer leaves out reads as an empty partition, so every requested value
 * still gets an entry in the page.
 *
 * @template-covariant TEntity of object
 */
final readonly class PartitionedCollectionResult
{
    /**
     * @param array<array-key, CollectionResult<TEntity>> $partitions each requested value's result, keyed by the value
     */
    public function __construct(
        public array $partitions,
    ) {}

    /**
     * The result for `$value`, or an empty windowed result when the data layer returned none.
     *
     * @return CollectionResult<TEntity>
     */
    public function partition(string $value): CollectionResult
    {
        // An integer-like value is an integer array key.
        foreach ($this->partitions as $key => $result) {
            if ((string) $key === $value) {
                return $result;
            }
        }

        return new CollectionResult([], total: 0, windowed: true);
    }
}
