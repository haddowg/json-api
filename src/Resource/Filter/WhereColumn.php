<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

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
     * @param string $column      the column of the row the filter runs against
     * @param string $otherColumn the column compared with it: of the same row, or, with a path, the field the path's reached type declares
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
     * Whether `$left`, the first column's value, compares with `$right`, the second's,
     * under the operator, without PHP's type juggling. Either being null never matches,
     * as in SQL. Two numbers compare numerically, two strings byte by byte, so `'01'` and
     * `'1'` differ and `'10'` sorts before `'9'`, two dates as instants, and two booleans
     * as booleans. A backed enum compares by its backing value and any other `Stringable`
     * as its string. Values of different kinds only ever differ: they match `<>` and no
     * other operator.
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
            \is_bool($left) && \is_bool($right) => $left <=> $right,
            $left instanceof \DateTimeInterface && $right instanceof \DateTimeInterface => $left <=> $right,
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
