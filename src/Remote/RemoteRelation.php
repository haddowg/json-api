<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * One relation of a remote type, as its owner's document declares it.
 *
 * `$ownerServes` lists the related types the owner registers itself. A related type it
 * holds as a remote type of its own, or knows only as linkage, is left out: the owner
 * can't include it, so an include path stops being pushed to the owner there.
 */
final readonly class RemoteRelation
{
    /**
     * @param list<string> $relatedTypes
     * @param list<string> $ownerServes  the related types the owner serves itself
     */
    public function __construct(
        public string $name,
        public bool $toMany,
        public array $relatedTypes,
        public bool $includable = true,
        public array $ownerServes = [],
    ) {}

    /**
     * Whether the owner serves the related type `$type` itself.
     */
    public function ownerServes(string $type): bool
    {
        return \in_array($type, $this->ownerServes, true);
    }

    /**
     * @return array{name: string, toMany: bool, relatedTypes: list<string>, includable: bool, ownerServes: list<string>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'toMany' => $this->toMany,
            'relatedTypes' => $this->relatedTypes,
            'includable' => $this->includable,
            'ownerServes' => $this->ownerServes,
        ];
    }

    /**
     * @param array<mixed> $relation
     *
     * @throws RemoteDescriptorInvalid
     */
    public static function fromArray(array $relation): self
    {
        $name = $relation['name'] ?? null;
        $toMany = $relation['toMany'] ?? null;
        $includable = $relation['includable'] ?? true;
        if (!\is_string($name) || $name === '' || !\is_bool($toMany) || !\is_bool($includable)) {
            throw new RemoteDescriptorInvalid('Each relation needs a "name" string and a "toMany" boolean, and "includable" is a boolean.');
        }

        return new self(
            $name,
            $toMany,
            RemoteDescriptorInvalid::stringList($relation['relatedTypes'] ?? null, \sprintf('The relation "%s"', $name), 'relatedTypes'),
            $includable,
            RemoteDescriptorInvalid::stringList($relation['ownerServes'] ?? [], \sprintf('The relation "%s"', $name), 'ownerServes'),
        );
    }
}
