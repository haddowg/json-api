<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Through\LeafKind;
use haddowg\JsonApi\Resource\Through\ReachesThrough;
use haddowg\JsonApi\Resource\Through\RelationPath;
use haddowg\JsonApi\Resource\Through\ResolvesThrough;
use haddowg\JsonApi\Resource\Through\ThroughPaths;

/**
 * Matches rows by comparing two of their columns: `WhereColumn::make('revision', '<>',
 * 'publishedRevision')` keeps the rows whose `revision` differs from their
 * `publishedRevision`. Presence-only, like {@see WhereNull}: sending the key applies the
 * condition and the value carried with it is ignored, so it works on its own and as a
 * child of {@see WhereMatches}.
 *
 * The operators are `=`, `<>`, `<`, `<=`, `>` and `>=`, with `!=` read as `<>`. A row
 * where either column is null doesn't match, as SQL compares them: the comparison is
 * unknown, so under a {@see WhereMatches} it falls to `false`.
 *
 * {@see through()} moves the second column onto the type a path of to-one relations
 * reaches, `WhereColumn::make('renderedRevision', '<', 'publishedRevision')->through('template')`,
 * and compares it with the first column of the row itself. A data layer applies that as a
 * correlated `EXISTS` through the path, under each reached type's scope, so a row whose
 * related row the caller can't see doesn't match. Resolving a path that crosses a to-many
 * relation or a pivot fails. Unlike a filter reaching through with a value, it is no
 * {@see \haddowg\JsonApi\Resource\Through\FiltersThrough}: its leaf compares a column of
 * the outer row, so a data layer applies it in its own arm, reading the reached column
 * from {@see RelationPath::leafColumn()}.
 */
final readonly class WhereColumn implements ReachesThrough, \haddowg\JsonApi\Resource\Deprecatable, DescribedFilter, PresenceTriggeredFilter
{
    use ResolvesThrough {
        withResolvedThrough as private resolvedOnto;
    }

    /**
     * The operators a comparison takes, `!=` aside, which is read as `<>`.
     */
    public const array OPERATORS = ['=', '<>', '<', '<=', '>', '>='];

    /**
     * @param string  $column           the column of the row the filter runs against
     * @param string  $otherColumn      the column compared with it: of the same row, or, with a path, the field the path's reached type declares
     * @param Id|null $columnRelated    the related type's `Id` when `$column` holds a to-one relation, once resolved
     * @param Id|null $otherRelated     the related type's `Id` when `$otherColumn` holds a to-one relation of the same row, once resolved
     *
     * @throws \LogicException when the operator is not one {@see OPERATORS} lists; {@see make()} also reads `!=`
     */
    public function __construct(
        public string $key,
        public string $column,
        public string $operator,
        public string $otherColumn,
        public bool $deprecated = false,
        public ?string $description = null,
        public ?string $through = null,
        public ?RelationPath $resolvedThrough = null,
        public ?Id $columnRelated = null,
        public ?Id $otherRelated = null,
    ) {
        if (!\in_array($operator, self::OPERATORS, true)) {
            throw new \LogicException(\sprintf(
                'WhereColumn filter "%s" compares with the operator "%s"; use one of %s, or != for <>.',
                $key,
                $operator,
                \implode(', ', self::OPERATORS),
            ));
        }
    }

    /**
     * Compares `$column` with `$otherColumn` under `$operator`, keyed `$key`, or by
     * `$column` when no key is given.
     *
     * @throws \LogicException when the operator is not one {@see OPERATORS} lists or `!=`
     */
    public static function make(string $column, string $operator, string $otherColumn, ?string $key = null): self
    {
        return new self($key ?? $column, $column, $operator === '!=' ? '<>' : $operator, $otherColumn);
    }

    public function key(): string
    {
        return $this->key;
    }

    /**
     * A copy reading the second column on the type a path of to-one relations reaches,
     * named by their API names: `->through('template')`, or `->through('template.owner')`.
     */
    public function through(string $path): self
    {
        return $this->rebuilt(['through' => ThroughPaths::checked($path), 'resolvedThrough' => null]);
    }

    /**
     * @throws \LogicException when the path crosses a to-many relation or a pivot, or its reached type has no such field
     */
    public function withResolvedThrough(RelationPath $path): static
    {
        foreach (\array_keys($path->hops) as $index) {
            if ($path->hops[$index]->pivot || $path->isToManyHop($index)) {
                throw new \LogicException(\sprintf(
                    'WhereColumn filter "%s" reaches through "%s", which crosses a to-many relation or a pivot; it compares with one related row, so it reaches through to-one relations only.',
                    $this->key,
                    $path->path,
                ));
            }
        }

        return $this->resolvedOnto($path);
    }

    /**
     * A copy marked deprecated in the OpenAPI document. Documentation only.
     */
    public function deprecated(): self
    {
        return $this->rebuilt(['deprecated' => true]);
    }

    public function isDeprecated(): bool
    {
        return $this->deprecated;
    }

    /**
     * A copy carrying a description for its `filter[<key>]` parameter in the OpenAPI
     * document, in place of the generic one.
     */
    public function describedAs(string $description): self
    {
        return $this->rebuilt(['description' => $description]);
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Always presence-triggered: the two columns decide the match.
     */
    public function isPresenceTriggered(): bool
    {
        return true;
    }

    /**
     * A presence-only filter carries no client value to validate.
     *
     * @return list<\haddowg\JsonApi\Resource\Constraint\ConstraintInterface>
     */
    public function constraints(): array
    {
        return [];
    }

    /**
     * A copy knowing which of its columns hold a to-one relation, by the related type's
     * `Id`, so a related object compares by its identity as a foreign key does.
     *
     * @internal Set when a {@see ThroughPathResolver} resolves the filter.
     */
    public function withRelatedIds(?Id $column, ?Id $other): static
    {
        return $this->rebuilt(['columnRelated' => $column, 'otherRelated' => $other]);
    }

    /**
     * The first column's value on `$row`: a related object's identity, the value its
     * type's `Id` lookups compare, when the column holds a to-one relation.
     */
    public function leftOf(mixed $row): mixed
    {
        return self::identity(Accessor::get($row, $this->column), $this->columnRelated);
    }

    /**
     * The second column's value on `$row`, the same row or one a path reached, read from
     * `$column` when given, as the reached row's storage member. A related object reads as
     * its identity, as {@see leftOf()} does.
     */
    public function rightOf(mixed $row, ?string $column = null): mixed
    {
        return self::identity(Accessor::get($row, $column ?? $this->otherColumn), $column === null ? $this->otherRelated : null);
    }

    private static function identity(mixed $value, ?Id $related): mixed
    {
        return $related !== null && \is_object($value) && !$value instanceof \BackedEnum ? Accessor::get($value, $related->lookupColumn()) : $value;
    }

    /**
     * Whether `$left`, the first column's value, compares with `$right`, the second's,
     * under the operator, as SQL compares two columns. Either being null never matches.
     * Two numbers compare numerically, and so does a number against a numeric string, as
     * an integer column against a text one holding digits does. Two strings compare byte
     * by byte, so `'01'` and `'1'` differ and `'10'` sorts before `'9'`. Two dates compare
     * as instants and two booleans as booleans. A backed enum compares by its backing
     * value and any other `Stringable` as its string. Two other objects, related objects
     * the filter was not resolved to read the identity of, are equal only when they are
     * the same object. Values of different kinds only ever differ: they match `<>` and no
     * other operator. Read a row's values with {@see leftOf()} and {@see rightOf()}, which
     * turn a related object into its identity.
     */
    public function compares(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        $order = self::order(self::comparable($left), self::comparable($right));

        return match ($this->operator) {
            '=' => $order === 0,
            '<>' => $order !== 0,
            '<' => $order !== null && $order < 0,
            '<=' => $order !== null && $order <= 0,
            '>' => $order !== null && $order > 0,
            default => $order !== null && $order >= 0,
        };
    }

    private static function comparable(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value,
            $value instanceof \Stringable => (string) $value,
            default => $value,
        };
    }

    /**
     * How `$left` orders against `$right`, or `null` when they are of different kinds.
     */
    private static function order(mixed $left, mixed $right): ?int
    {
        return match (true) {
            (\is_int($left) || \is_float($left)) && (\is_int($right) || \is_float($right)) => $left <=> $right,
            \is_string($left) && \is_string($right) => \strcmp($left, $right) <=> 0,
            (\is_int($left) || \is_float($left)) && \is_string($right) && \is_numeric($right),
            \is_string($left) && \is_numeric($left) && (\is_int($right) || \is_float($right)) => (float) $left <=> (float) $right,
            \is_bool($left) && \is_bool($right) => $left <=> $right,
            $left instanceof \DateTimeInterface && $right instanceof \DateTimeInterface => $left <=> $right,
            \is_object($left) && \is_object($right) => $left === $right ? 0 : null,
            default => null,
        };
    }

    /**
     * @return array{LeafKind, string}
     */
    protected function throughLeaf(): array
    {
        return [LeafKind::Value, 'otherColumn'];
    }
}
