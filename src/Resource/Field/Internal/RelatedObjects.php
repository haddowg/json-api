<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field\Internal;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * The related objects a relation holds on a parent, read once and only when asked for.
 *
 * @internal
 */
final class RelatedObjects
{
    /**
     * @var list<object>|null
     */
    private ?array $read = null;

    public function __construct(
        private readonly RelationInterface $relation,
        private readonly mixed $model,
        private readonly JsonApiRequestInterface $request,
    ) {}

    /**
     * @return list<object>
     */
    public function all(): array
    {
        // An inverse's owners are on no parent, so there is nothing to look among.
        if ($this->relation instanceof BelongsToMany && $this->relation->isInverse()) {
            return [];
        }

        if ($this->read === null) {
            $value = $this->relation->readValue($this->model, $this->request);
            $objects = [];
            foreach ($this->relation->isToMany() ? (\is_iterable($value) ? $value : []) : [$value] as $object) {
                if (\is_object($object)) {
                    $objects[] = $object;
                }
            }
            $this->read = $objects;
        }

        return $this->read;
    }
}
