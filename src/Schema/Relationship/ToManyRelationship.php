<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Relationship;

use haddowg\JsonApi\Schema\Data\DataInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Transformer\ResourceTransformation;
use haddowg\JsonApi\Transformer\ResourceTransformer;

/**
 * A to-many relationship: its data member is a list of resource identifiers,
 * or an empty list when the relationship has no members.
 *
 * @see https://jsonapi.org/format/1.1/#document-resource-object-relationships
 */
final class ToManyRelationship extends AbstractRelationship
{
    /**
     * Renders `$members` in order as the linkage without reading their targets. Each
     * member's `target` runs only when the relationship is included, to supply the
     * object `included` renders with the member's `resource`; `$resource` is the
     * relationship's own serializer. A member's `withheld`, asked after its target was
     * read or not, leaves the member out of the linkage when it answers `true`.
     *
     * @internal Set by {@see \haddowg\JsonApi\Resource\Field\MorphToMany} for a
     *           relation declared with `identifiedBy()`.
     *
     * @param list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta?: array<string, mixed>, withheld?: \Closure(): bool}> $members
     *
     * @return $this
     */
    public function setStoredMembers(array $members, SerializerInterface $resource): static
    {
        $this->setData([], $resource);
        $this->storedMembers = $members;

        return $this;
    }

    /**
     * {@see setStoredMembers()} with the members read only when the linkage renders, so a
     * document that leaves the linkage out never reads them.
     *
     * @internal Set by {@see \haddowg\JsonApi\Resource\Field\MorphToMany} for a
     *           relation declared with `queriedBy()`.
     *
     * @param \Closure(): list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta?: array<string, mixed>}> $members
     *
     * @return $this
     */
    public function setStoredMembersAsCallable(\Closure $members, SerializerInterface $resource): static
    {
        $this->setData([], $resource);
        $this->storedMembers = $members;

        return $this;
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $defaultRelationships
     *
     * @return list<array<string, mixed>>|false
     */
    protected function transformData(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        array $defaultRelationships,
    ): array|false {
        if ($this->resource === null) {
            return false;
        }

        if ($this->storedMembers !== null) {
            $members = $this->storedMembers instanceof \Closure ? ($this->storedMembers)() : $this->storedMembers;
            $result = [];
            foreach ($members as $member) {
                $this->includeStoredTarget($transformation, $resourceTransformer, $data, $member['type'], $member['resource'], $member['target'], $defaultRelationships);
                if (isset($member['withheld']) && ($member['withheld'])()) {
                    continue;
                }
                $identifier = ['type' => $member['type'], 'id' => $member['id']];
                if (($member['meta'] ?? []) !== []) {
                    $identifier['meta'] = $member['meta'];
                }
                $result[] = $identifier;
            }

            return $result;
        }

        $object = $this->getData();
        if (\is_iterable($object) === false) {
            return [];
        }

        $result = [];
        foreach ($object as $item) {
            $resourceIdentifier = $this->transformResourceIdentifier($transformation, $resourceTransformer, $data, $item, $defaultRelationships);

            if ($resourceIdentifier !== null) {
                $result[] = $resourceIdentifier;
            }
        }

        return $result;
    }
}
