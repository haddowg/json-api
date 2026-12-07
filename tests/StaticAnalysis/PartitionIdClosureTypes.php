<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\StaticAnalysis;

use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionedPage;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as a
 * consuming project would, so the id closure a partitioned page takes keeps accepting a
 * serializer's getId() and a hand-written closure.
 */
final class PartitionIdClosureTypes
{
    /**
     * @param PartitionedCollectionResult<object> $result
     *
     * @return list<PartitionedPage<mixed>>
     */
    public function accepted(PartitionablePaginatorInterface $paginator, JsonApiRequestInterface $request, PartitionedCollectionResult $result, SerializerInterface $serializer): array
    {
        return [
            $paginator->paginatePartitions($request, $result, $serializer->getId(...)),
            $paginator->paginatePartitionsWithoutCount($request, $result, static fn(mixed $member): string => \is_object($member) ? \spl_object_hash($member) : ''),
            $paginator->paginatePartitions($request, $result),
        ];
    }
}
