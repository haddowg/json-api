<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter\Internal;

use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;

/**
 * Points an id filter declared with no column at the column its type's `Id` reads.
 *
 * @internal
 */
final class IdFilterColumn
{
    /**
     * `$filter`, a {@see WhereIdIn} or {@see WhereIdNotIn} of the type's own ids, carrying
     * the `Id` among `$fields` so its requested ids decode through the type's encoder, and
     * comparing the column that `Id` reads when its column is the undeclared `id`. A filter keyed by a relation compares that relation's ids instead, and an
     * `Id` that is computed or rendered by `serializeUsing()` keeps `id`, since its wire
     * id is no column's value.
     *
     * @param iterable<FieldInterface> $fields
     */
    public static function apply(FilterInterface $filter, iterable $fields): FilterInterface
    {
        if (!$filter instanceof WhereIdIn && !$filter instanceof WhereIdNotIn) {
            return $filter;
        }

        if ($filter->through !== null || $filter->idField !== null) {
            return $filter;
        }

        $id = null;
        foreach ($fields as $field) {
            if ($field instanceof RelationInterface && $field->name() === $filter->key) {
                return $filter;
            }
            if ($id === null && $field instanceof Id) {
                $id = $field;
            }
        }

        if ($id === null) {
            return $filter;
        }

        $filter = $filter->withIdField($id);
        if ($filter->columnDeclared || $filter->column !== 'id' || $id->lookupColumn() === $filter->column) {
            return $filter;
        }

        return $filter->withIdColumn($id->lookupColumn());
    }
}
