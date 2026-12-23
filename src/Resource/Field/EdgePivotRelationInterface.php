<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * A {@see PivotRelationInterface} that decides which pivot fields a link renders from both
 * of its ends. {@see BelongsToMany} and {@see MorphToMany} implement it.
 *
 * A pivot field's `hidden(when:)` predicate receives the member of the relation that declares
 * the field. On an inverse relation ({@see BelongsToManyBuilder::inverseOf()}) that is the
 * resource being rendered, not the related one, so a host rendering a link passes both ends
 * here and core picks.
 */
interface EdgePivotRelationInterface extends PivotRelationInterface
{
    /**
     * The pivot fields the link from `$parent`, the resource declaring this relation, to
     * `$related`, the resource it lists, carries under `meta.pivot` for this request.
     *
     * @return list<FieldInterface>
     */
    public function readablePivotFieldsBetween(JsonApiRequestInterface $request, mixed $parent, mixed $related): array;
}
