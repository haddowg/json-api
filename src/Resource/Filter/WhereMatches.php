<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;

/**
 * A boolean toggle over a condition the server composes: `filter[<key>]=true` keeps the
 * rows its children all match, and `filter[<key>]=false` keeps every other row.
 *
 *     WhereMatches::make('global', [
 *         WhereNull::make('artist'),
 *         WhereNull::make('label'),
 *     ])
 *
 * The children are ANDed, so put a {@see WhereAny} inside for OR. Each must need no
 * value: a presence-triggered filter ({@see PresenceTriggeredFilter}) such as
 * {@see WhereNull}, {@see WhereNotNull}, {@see WhereColumn}, {@see WhereHas} or
 * {@see WhereDoesntHave}, a filter pinned with `fixed()`, or a group of those. An
 * application's own self-applying filter qualifies when it reports itself
 * presence-triggered. Any other child, or none, fails the build, naming the child. A
 * data layer negates only a custom child's condition, never its joins, so such a child
 * must keep its joins LEFT or move them into an `EXISTS`.
 *
 * False is the complement of true: the two together are always the whole collection. A
 * row whose condition is unknown in SQL, such as one with a null column under
 * `WhereColumn::make('a', '<>', 'b')`, falls under false.
 *
 * Its value is one boolean in the `FILTER_VALIDATE_BOOLEAN` vocabulary, documented as
 * `type: boolean`, and anything else, a list such as `true,false` included, is a `400`
 * {@see FilterValueInvalid}; {@see matches()} reads it. A declared default is the
 * schema's `default`. Unlike a {@see WhereAll} of presence-triggered children it is
 * never presence-triggered: its value decides the match.
 *
 * It is a {@see WhereGroup}, so every walk over groups reaches its children, their
 * `through()` paths included. Authors declare one with {@see make()}, which returns a
 * mutable {@see WhereMatchesBuilder}.
 */
final readonly class WhereMatches extends WhereGroup implements HasRemovableDefault
{
    /**
     * @param list<FilterInterface>     $children    the conditions true matches, ANDed
     * @param list<ConstraintInterface> $constraints the value's constraints, always the boolean one
     * @param bool|null                 $default     the value applied when the request omits the key, or `null` for none
     *
     * @throws \LogicException when there are no children, or a child needs a value
     */
    public function __construct(
        string $key,
        array $children = [],
        array $constraints = [],
        ?string $description = null,
        bool $hasExample = false,
        mixed $example = null,
        bool $deprecated = false,
        public ?bool $default = null,
    ) {
        parent::__construct($key, $children, $constraints === [] ? [WhereSet::booleanConstraint()] : $constraints, $description, $hasExample, $example, $deprecated);

        if ($children === []) {
            throw new \LogicException(\sprintf('WhereMatches filter "%s" has no children; give it the conditions true matches.', $key));
        }

        foreach ($children as $child) {
            if (!$child instanceof PresenceTriggeredFilter || !$child->isPresenceTriggered()) {
                throw new \LogicException(\sprintf(
                    'WhereMatches filter "%s" has the child "%s" (%s), which needs a value. Its value is the toggle, so each child must apply without one: a presence-triggered filter such as WhereNull, WhereNotNull, WhereColumn or WhereHas, a filter pinned with fixed(), or a group of those.',
                    $key,
                    $child->key(),
                    $child::class,
                ));
            }
        }
    }

    /**
     * @param list<FilterInterface|FilterBuilderInterface> $children
     */
    public static function make(string $key, array $children): WhereMatchesBuilder
    {
        return WhereMatchesBuilder::make($key, $children);
    }

    /**
     * Never presence-triggered: true and false select different rows.
     */
    public function isPresenceTriggered(): bool
    {
        return false;
    }

    /**
     * Whether a requested value asks for the rows the children match (`true`) or every
     * other row (`false`). `$sentKey` is the `filter[<key>]` the value arrived under, which
     * a refusal names: a group's key when this toggle is a group's child, its own
     * otherwise.
     *
     * @throws FilterValueInvalid when the value is not one boolean
     */
    public function matches(mixed $value, ?string $sentKey = null): bool
    {
        $boolean = \is_array($value) ? null : WhereSet::boolean($value);

        return $boolean ?? throw new FilterValueInvalid($sentKey ?? $this->key, ['The value must be one boolean: true or false.']);
    }

    public function hasDefault(): bool
    {
        return $this->default !== null;
    }

    public function defaultValue(): ?bool
    {
        return $this->default;
    }

    public function withoutDefault(): static
    {
        return new static($this->key, $this->children, $this->constraints, $this->description, $this->hasExample, $this->example, $this->deprecated);
    }

    public function withChildren(array $children): static
    {
        return new static($this->key, $children, $this->constraints, $this->description, $this->hasExample, $this->example, $this->deprecated, $this->default);
    }
}
