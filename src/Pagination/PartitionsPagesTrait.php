<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\Exception\PagePartitionFilterMissing;
use haddowg\JsonApi\Exception\PagePartitionUnrecognized;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * The partition handling the built-in strategies share: reading `page[partition]` and the
 * values of its filter, and assembling a {@see PartitionedPage} from one page per value.
 *
 * @internal
 *
 * @property-read list<string> $partitionKeys
 */
trait PartitionsPagesTrait
{
    /**
     * @return list<string>
     */
    public function partitionKeys(): array
    {
        return $this->partitionKeys;
    }

    /**
     * The {@see PartitionedWindow} around the window `$window` builds, or `null` when the
     * request sends no `page[partition]` or this strategy partitions by no key, so a
     * strategy that never opted in ignores the member as it ignores any unknown `page[…]`.
     *
     * @param \Closure(): WindowInterface $window
     *
     * @throws PagePartitionUnrecognized  when the key is not one this strategy partitions by
     * @throws PagePartitionFilterMissing when the request sends no value for its filter
     */
    private function partitionedWindowAround(JsonApiRequestInterface $request, \Closure $window): ?PartitionedWindow
    {
        $key = PartitionRequest::key($request);
        if ($key === null || $this->partitionKeys === []) {
            return null;
        }

        if (!\in_array($key, $this->partitionKeys, true)) {
            throw new PagePartitionUnrecognized($key, $this->partitionKeys);
        }

        $values = PartitionRequest::values($request, $key);
        if ($values === []) {
            throw new PagePartitionFilterMissing($key);
        }

        return new PartitionedWindow($key, $values, $window());
    }

    /**
     * The partitioned page, one page per requested value built by `$page` from that value's
     * result.
     *
     * @param PartitionedCollectionResult<object>                       $result
     * @param \Closure(CollectionResult<object>): PageInterface<mixed> $page
     *
     * @return PartitionedPage<mixed>
     */
    private function partitionedPage(JsonApiRequestInterface $request, PartitionedCollectionResult $result, \Closure $page): PartitionedPage
    {
        $window = $this->partitionedWindow($request);
        if ($window === null) {
            throw new \LogicException('A partitioned page needs a request that sends page[partition].');
        }

        $pages = [];
        foreach ($window->values as $value) {
            $pages[$value] = $page($result->partition($value));
        }

        return new PartitionedPage($window->key, $pages);
    }

    /**
     * The normalised partition keys: distinct and non-empty, in declaration order.
     *
     * @param array<array-key, string> $keys
     *
     * @return list<string>
     */
    private static function normalisePartitionKeys(array $keys): array
    {
        return \array_values(\array_unique(\array_filter($keys, static fn(string $key): bool => $key !== '')));
    }
}
