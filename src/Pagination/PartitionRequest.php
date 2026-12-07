<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Filter\ListValue;

/**
 * Reads a partitioned page's request: the `page[partition]` key and the values of its filter.
 *
 * @internal
 */
final class PartitionRequest
{
    /**
     * The `page[partition]` key the request sends, or `null` when it sends none.
     */
    public static function key(JsonApiRequestInterface $request): ?string
    {
        $key = $request->getPagination()[PartitionablePaginatorInterface::PARTITION_KEY] ?? null;

        return \is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * The distinct values of `filter[<key>]`, in request order: each member of the array
     * form, or each token of a comma-separated string. Empty members are dropped.
     *
     * @return list<string>
     *
     * @throws \haddowg\JsonApi\Exception\FilterValueInvalid when the value is not a list of single values
     */
    public static function values(JsonApiRequestInterface $request, string $key): array
    {
        $raw = $request->getFiltering()[$key] ?? null;
        if ($raw === null) {
            return [];
        }

        $values = [];
        foreach (ListValue::delimited()->values($key, $raw) as $member) {
            $value = \is_scalar($member) ? \trim((string) $member) : '';
            if ($value !== '') {
                $values[$value] = true;
            }
        }

        return \array_map(static fn(int|string $value): string => (string) $value, \array_keys($values));
    }
}
