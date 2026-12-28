<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Collection\LinkRows;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Internal\InverseBinding;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Filter\ThroughPath;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;

/**
 * Reads an inverse relation in memory, by scanning the stored owners and the link rows each
 * one holds under the forward relation. It applies the rules {@see InverseLinkRows} sets and
 * is the witness a data layer's own query is checked against, not a production query layer.
 *
 * Owners come from `$owners`, given the owner type, in storage order. Leave out the ones the
 * caller may not see, or narrow the members afterwards by their targets; either way do it
 * before a page is cut or counted.
 */
final readonly class InMemoryInverseLinkRows
{
    /**
     * @param \Closure(string): iterable<mixed> $owners every stored owner of a type
     */
    public function __construct(
        private SerializerResolverInterface $resolver,
        private \Closure $owners,
        private JsonApiRequestInterface $request,
    ) {}

    /**
     * The owners linking each of `$keys`, keyed by the key's position, every position
     * present. Each member carries its owner as the target and the link row its pivot fields
     * read. One scan answers the whole batch.
     *
     * Each key is a member's primary key, or its alternate key when
     * {@see InverseLinkRows::storesAlternateKeys()}.
     *
     * @param list<string|int|\Stringable> $keys
     *
     * @return array<int, list<IdentifiedMember>>
     *
     * @throws \LogicException when `$relation` is not a bound inverse
     */
    public function members(BelongsToMany $relation, array $keys): array
    {
        $rows = self::rowsOf($relation);

        return $this->lookup($rows, $this->scan($rows), $keys);
    }

    /**
     * A reader for {@see \haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler::withRelationReader()}
     * that finds the owners behind an inverse hop, and returns `null` for any other, so the
     * handler reads those as before. `$type` is the type the filter runs against. `$keyOf`
     * receives a type and one of its rows and returns the row's key, as {@see members()}
     * takes it, or `null` for a row with none. The stored owners are scanned once per
     * relation, on the first row that needs them, so make a reader for each filter applied.
     *
     * @param \Closure(string, mixed, InverseLinkRows): (string|int|\Stringable|null) $keyOf
     *
     * @return \Closure(mixed, string, ?RelationInterface): (list<mixed>|null)
     */
    public function relationReader(string $type, \Closure $keyOf): \Closure
    {
        /** @var \WeakMap<RelationInterface, array{InverseLinkRows, array<int, mixed>, array<array-key, array<int, mixed>>}> $scans */
        $scans = new \WeakMap();
        /** @var array<string, ?RelationInterface> $named */
        $named = [];

        return function (mixed $row, string $path, ?RelationInterface $relation) use ($type, $keyOf, $scans, &$named): ?array {
            if ($relation === null) {
                if (!\array_key_exists($path, $named)) {
                    $named[$path] = $this->relationAt($path, $type);
                }
                $relation = $named[$path];
            }
            if (!$relation instanceof BelongsToMany || !$relation->isInverse()) {
                return null;
            }

            if (!isset($scans[$relation])) {
                $rows = self::rowsOf($relation);
                $scans[$relation] = [$rows, ...$this->scan($rows)];
            }
            [$rows, $owners, $held] = $scans[$relation];

            $key = $keyOf($rows->memberType, $row, $rows);
            $found = $key === null ? [] : self::rowsFor($rows, $held, $key);

            return \array_map(static fn(int $position): mixed => $owners[$position], \array_keys($found));
        };
    }

    private static function rowsOf(BelongsToMany $relation): InverseLinkRows
    {
        return $relation->inverseLinkRows()
            ?? throw new \LogicException(\sprintf('Relation "%s" was not declared with inverseOf(), so no other type\'s link rows list its members.', $relation->name()));
    }

    /**
     * The relation the last segment of the storage path `$path` names, or `null` when it
     * names none.
     */
    private function relationAt(string $path, string $type): ?RelationInterface
    {
        $fields = InverseBinding::resource($type, $this->resolver)?->allFields() ?? [];
        $walked = ThroughPathResolver::forResolver($this->resolver)->relationsAlong($path, $fields);

        return $walked !== [] && \count($walked) === \count(ThroughPath::split($path)) ? $walked[\count($walked) - 1][0] : null;
    }

    /**
     * Every stored owner, and for each member key the one row that links it to each owner
     * holding one, keyed by the owner's position.
     *
     * @return array{array<int, mixed>, array<array-key, array<int, mixed>>}
     */
    private function scan(InverseLinkRows $rows): array
    {
        $owners = [];
        $held = [];
        foreach (($this->owners)($rows->ownerType) as $owner) {
            $position = \count($owners);
            $owners[] = $owner;
            foreach ($rows->forward->heldRows($owner, $this->request) as $row) {
                $member = $rows->fields->member($row);
                if ($member === null || $member->type !== $rows->memberType) {
                    continue;
                }

                $key = StoredIdForms::comparable($member->id);
                if (!isset($held[$key][$position]) || self::precedes($row, $held[$key][$position])) {
                    $held[$key][$position] = $row;
                }
            }
        }

        return [$owners, $held];
    }

    /**
     * @param array{array<int, mixed>, array<array-key, array<int, mixed>>} $scan
     * @param list<string|int|\Stringable>                                  $keys
     *
     * @return array<int, list<IdentifiedMember>>
     */
    private function lookup(InverseLinkRows $rows, array $scan, array $keys): array
    {
        [$owners, $held] = $scan;
        $serializer = $this->resolver->serializerFor($rows->ownerType);

        $members = [];
        foreach ($keys as $index => $key) {
            $members[$index] = [];
            foreach (self::rowsFor($rows, $held, $key) as $position => $row) {
                $owner = $owners[$position];
                $members[$index][] = new IdentifiedMember($rows->ownerType, $serializer->getId($owner), \is_object($owner) ? $owner : null, $row);
            }
        }

        return $members;
    }

    /**
     * The row linking `$key` to each owner that has one, keyed by the owner's position, in
     * storage order.
     *
     * @param array<array-key, array<int, mixed>> $held
     *
     * @return array<int, mixed>
     */
    private static function rowsFor(InverseLinkRows $rows, array $held, string|int|\Stringable $key): array
    {
        $found = [];
        $keys = [];
        foreach ($rows->keyForms($key) as $form) {
            if (\is_string($form) || \is_int($form)) {
                $keys[StoredIdForms::comparable($form)] = true;
            }
        }
        foreach (\array_keys($keys) as $form) {
            foreach ($held[$form] ?? [] as $position => $row) {
                if (!isset($found[$position]) || self::precedes($row, $found[$position])) {
                    $found[$position] = $row;
                }
            }
        }
        \ksort($found);

        return $found;
    }

    /**
     * Whether `$row` has a lower `id` than `$other`. Rows without one keep the order the
     * owner holds them in.
     */
    private static function precedes(mixed $row, mixed $other): bool
    {
        $id = Accessor::get($row, 'id');
        $otherId = Accessor::get($other, 'id');

        return $id !== null && $otherId !== null && InMemoryLinkRows::compare($id, $otherId) < 0;
    }
}
