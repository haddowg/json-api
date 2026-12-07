<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Serializer;

use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Filter\AcceptsList;
use haddowg\JsonApi\Resource\Filter\FilterFamilyInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;

/**
 * Validates the keys a resource type's collection paginator partitions by **at boot /
 * container warm-up**, so a mistake fails at `cache:clear` or deploy instead of as a `400`
 * on the first partitioned request.
 *
 * Each key must name a filter the type declares by its exact key, not through a family,
 * whose value is a list split on a comma: a partitioned page reads the partition values
 * from `filter[<key>]` that way. A host invokes it once per registered resource with the
 * paginator its collection resolves to, beside the {@see RelationOrderValidator}.
 */
final class PartitionKeyValidator
{
    /**
     * Validates the partition keys of `$paginator`, the paginator the resource `$type`'s
     * collection resolves to. A serializer that is not an {@see AbstractResource} declares no
     * filters here, and a paginator that cannot partition has no keys, so either is a no-op.
     *
     * @throws \LogicException when a key names no filter of the type, or a filter that does not take a comma-separated list
     */
    public function validate(string $type, SerializerInterface $serializer, ?PaginatorInterface $paginator): void
    {
        if (!$serializer instanceof AbstractResource || !$paginator instanceof PartitionablePaginatorInterface) {
            return;
        }

        $filters = \array_values(\array_filter(
            $serializer->allFilters(),
            static fn($filter): bool => !$filter instanceof FilterFamilyInterface,
        ));

        foreach ($paginator->partitionKeys() as $key) {
            $filter = FilterMatcher::match($filters, $key);
            if ($filter === null) {
                throw new \LogicException(\sprintf(
                    'Resource type "%s" partitions its pages by "%s", but declares no filter with that key. Declare a list filter "%s", or remove the key from partitionableBy().',
                    $type,
                    $key,
                    $key,
                ));
            }

            $list = $filter instanceof AcceptsList ? $filter->listValue() : null;
            if ($list?->delimiter !== ',') {
                throw new \LogicException(\sprintf(
                    'Resource type "%s" partitions its pages by "%s", but that filter does not take a comma-separated list. Declare it with acceptsList().',
                    $type,
                    $key,
                ));
            }
        }
    }
}
