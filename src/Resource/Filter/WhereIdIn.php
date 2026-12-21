<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

/**
 * Matches the resource id against any value in a set — the built, readonly value
 * object an adapter consumes. Equivalent to a {@see WhereIn} targeting the id
 * column; ships as a dedicated type because id filtering is the most common case.
 * Authors declare one with {@see make()}, which returns a mutable {@see WhereIdInBuilder}.
 */
final readonly class WhereIdIn implements \haddowg\JsonApi\Resource\Through\FiltersThrough, \haddowg\JsonApi\Resource\Deprecatable, \haddowg\JsonApi\Resource\Filter\DescribedFilter, \haddowg\JsonApi\Resource\Filter\ExemplifiedFilter, \haddowg\JsonApi\Resource\Filter\DescribesQueryParameter, \haddowg\JsonApi\Resource\Filter\AcceptsList, \haddowg\JsonApi\Resource\Filter\HasRemovableDefault, \haddowg\JsonApi\Resource\Filter\TargetsColumn
{
    use \haddowg\JsonApi\Resource\Through\ResolvesThrough;
    use \haddowg\JsonApi\Resource\Filter\DescribesDelimitedList;
    use \haddowg\JsonApi\Resource\Filter\ExposesValueMetadata;

    /**
     * @param list<\haddowg\JsonApi\Resource\Constraint\ConstraintInterface> $constraints    declared value constraints
     * @param bool                                                           $columnDeclared whether `$column` was declared; when it wasn't and is `id`, it follows the type's `Id`
     * @param \haddowg\JsonApi\Resource\Field\Id|null                         $idField        the type's own `Id`, once the type's filters are built or resolved, whose encoder decodes a requested id
     */
    public function __construct(
        public string $key = 'id',
        public string $column = 'id',
        public ?string $delimiter = null,
        public mixed $default = null,
        public bool $hasDefault = false,
        public array $constraints = [],
        public ?string $description = null,
        public bool $hasExample = false,
        public mixed $example = null,
        public bool $deprecated = false,
        public ?ListValue $list = null,
        public ?string $through = null,
        public ?\haddowg\JsonApi\Resource\Through\RelationPath $resolvedThrough = null,
        public bool $columnDeclared = false,
        public ?\haddowg\JsonApi\Resource\Field\Id $idField = null,
    ) {}

    /**
     * With no `$column`, the filter compares the column the type's `Id` reads: `identifier`
     * for `Id::make('identifier')` or `Id::make()->storedAs('identifier')`, and `id` for a
     * computed id or one rendered by `serializeUsing()`, whose wire id is no column's value.
     */
    public static function make(string $key = 'id', ?string $column = null): WhereIdInBuilder
    {
        return WhereIdInBuilder::make($key, $column);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function listValue(): ?ListValue
    {
        return $this->list;
    }

    /**
     * A copy comparing `$column`, the column the type's `Id` reads, as a filter declared
     * with no column of its own does.
     *
     * @internal Set when the type's filters are built or resolved.
     */
    public function withIdColumn(string $column): static
    {
        return $this->rebuilt(['column' => $column]);
    }

    /**
     * A copy carrying `$id`, the `Id` of the type it filters, so a data layer decodes the
     * requested ids through its encoder.
     *
     * @internal Set when the type's filters are built or resolved.
     */
    public function withIdField(\haddowg\JsonApi\Resource\Field\Id $id): static
    {
        return $this->rebuilt(['idField' => $id]);
    }

    /**
     * The requested ids as the filter's column holds them: each decoded through the type's
     * id encoder when the filter compares the column the `Id` reads, a value the encoder
     * can't decode kept as sent, and a uuid-shaped one in both cases a column may keep it
     * in. Anything else is unchanged.
     *
     * @param list<mixed> $members
     *
     * @return list<mixed>
     */
    public function storageIds(array $members): array
    {
        $encoder = $this->idField?->encoder();
        if ($encoder === null || $this->through !== null || $this->idField?->lookupColumn() !== $this->column) {
            return $members;
        }

        return \haddowg\JsonApi\Resource\Field\StoredIdForms::forms(null, \array_map(
            static fn(mixed $member): mixed => \is_string($member) || \is_int($member) ? $encoder->decode((string) $member) ?? $member : $member,
            $members,
        ));
    }

    public function targetColumn(): string
    {
        return $this->column;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function defaultValue(): mixed
    {
        return $this->default;
    }

    public function withoutDefault(): static
    {
        return $this->rebuilt(['default' => null, 'hasDefault' => false]);
    }

    protected function throughLeaf(): array
    {
        return [\haddowg\JsonApi\Resource\Through\LeafKind::Id, 'column'];
    }

    public function leafValue(mixed $value): mixed
    {
        return \haddowg\JsonApi\Resource\Through\FilterLeafValues::members($this->resolvedThrough, $this->key, $value, $this->list, $this->delimiter);
    }
}
