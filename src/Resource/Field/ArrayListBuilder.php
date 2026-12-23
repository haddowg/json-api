<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\Nullable;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Constraint\UniqueItems;

/**
 * The mutable **field builder** for a zero-indexed array attribute. Adds the
 * element-type / item-count / uniqueness / per-item helpers on top of the common
 * {@see AbstractFieldBuilder} surface; {@see build()} freezes it into a readonly
 * {@see ArrayList} value object.
 *
 * @template-covariant TValue = mixed
 *
 * @extends AbstractFieldBuilder<TValue>
 */
final class ArrayListBuilder extends AbstractFieldBuilder
{
    /** @use DeclaresDeserializeHook<TValue> */
    use DeclaresDeserializeHook;
    use DeclaresDefault;
    /** @use DeclaresFillHook<TValue> */
    use DeclaresFillHook;
    use NamesSchemaComponent;
    use ReceivesNestedFieldset;

    /**
     * The JSON type of each element, surfaced as the OpenAPI `items` type. Defaults
     * to `string` so a list attribute never projects as an untyped `unknown[]`; set
     * another scalar, or a structured element, with {@see of()}.
     */
    private string $elementType = 'string';

    private Obj|ObjBuilder|OneOf|OneOfBuilder|null $element = null;

    private Union|UnionBuilder|null $union = null;

    private bool $sorted = false;

    public function build(): ArrayList
    {
        $element = $this->element instanceof FieldBuilderInterface ? $this->element->build() : $this->element;
        if ($element !== null) {
            $this->assertStructurable($element);
            Internal\FieldDefaults::refuseIn($element, \sprintf('the elements of ArrayList "%s"', $this->name()));
        }

        $union = $this->union instanceof UnionBuilder ? $this->union->build() : $this->union;
        if ($union !== null) {
            $this->assertUnionElement($union);
            Internal\FieldDefaults::refuseIn($union, \sprintf('the elements of ArrayList "%s"', $this->name()));
        }

        return new ArrayList($this->fieldState(), $union?->valueType() ?? $this->elementType, $this->sorted, $element, $union);
    }

    protected function wholeNumberItems(): bool
    {
        return $this->element === null && $this->union === null && $this->elementType === 'integer';
    }

    /**
     * Declares what each list element is. A JSON scalar type — `string` (the default),
     * `integer`, `number` or `boolean` — narrows only the projected `items` schema; it
     * does not cast the serialized value, and any `each()` item constraints compose on
     * top of it.
     *
     * An {@see Obj} or {@see OneOf} (built or still a builder) makes a structured list:
     * every element reads and writes through that shape's children, as the shape would
     * as an attribute of its own. Its name is never used. A structured list takes no
     * `each()` and no `sorted()`; constrain the children instead.
     *
     * A {@see Union}, usually an unnamed {@see Union::of()}, makes each element one of its
     * members, picked by the element's JSON type. It takes no `each()`, no `sorted()` and no
     * `nullable()`; constrain the members instead.
     *
     * The element type sets the list `TValue` a write hook receives, such as `list<int>`
     * for `integer` and `list<float>` for `number`.
     *
     * @phpstan-self-out ($element is 'string' ? static<list<string>|(TValue&null)> : ($element is 'integer' ? static<list<int>|(TValue&null)> : ($element is 'number' ? static<list<float>|(TValue&null)> : ($element is 'boolean' ? static<list<bool>|(TValue&null)> : ($element is Union|UnionBuilder ? static<list<string|int|float|bool|list<mixed>>|(TValue&null)> : ($element is Obj|ObjBuilder|OneOf|OneOfBuilder ? static<list<array<array-key, mixed>>|(TValue&null)> : static<list<mixed>|(TValue&null)>))))))
     * @return $this
     */
    public function of(string|Obj|ObjBuilder|OneOf|OneOfBuilder|Union|UnionBuilder $element): static
    {
        if ($element instanceof Union || $element instanceof UnionBuilder) {
            $this->element = null;
            $this->union = $element;
            $this->elementType = 'string';

            return $this;
        }

        if (!\is_string($element)) {
            $this->element = $element;
            $this->union = null;
            $this->elementType = 'object';

            return $this;
        }

        $allowed = ['string', 'integer', 'number', 'boolean'];
        if (!\in_array($element, $allowed, true)) {
            throw new \InvalidArgumentException(\sprintf(
                'ArrayList "%s" element type must be one of %s, or an Obj or OneOf, got "%s".',
                $this->name(),
                \implode(', ', $allowed),
                $element,
            ));
        }

        $this->element = null;
        $this->union = null;
        $this->elementType = $element;

        return $this;
    }

    /**
     * @return static
     */
    public function minItems(int $count): static
    {
        return $this->addConstraint(new MinItems($count, $this->currentContext()));
    }

    /**
     * @return static
     */
    public function maxItems(int $count): static
    {
        return $this->addConstraint(new MaxItems($count, $this->currentContext()));
    }

    /**
     * @return static
     */
    public function uniqueItems(): static
    {
        return $this->addConstraint(new UniqueItems($this->currentContext()));
    }

    /**
     * Applies the given constraints to every item.
     *
     * An {@see \haddowg\JsonApi\Resource\Constraint\In} over a backed enum's cases makes
     * each element of a top-level list the case, so `TValue` takes a list of cases too.
     *
     * @template TConstraint of ConstraintInterface
     *
     * @param TConstraint ...$constraints
     * @phpstan-self-out (TConstraint is \haddowg\JsonApi\Resource\Constraint\In<mixed> ? static<TValue|list<\BackedEnum>> : static<TValue>)
     * @return $this
     */
    public function each(ConstraintInterface ...$constraints): static
    {
        $this->addConstraint(new Each(\array_values($constraints), $this->currentContext()));

        return $this;
    }

    /**
     * Sorts the list on serialization.
     *
     * @return static
     */
    public function sorted(): static
    {
        $this->sorted = true;

        return $this;
    }

    private function assertUnionElement(Union $union): void
    {
        $problem = match (true) {
            $this->sorted => 'cannot be sorted(), since values of different types have no shared order',
            self::declaresEach($this->fieldState()->constraints) => 'cannot take each() item constraints; constrain the union\'s members instead',
            $union->rendersThroughHook() || $union->hydratesThroughHook() => 'cannot use an element with its own serialize, extract, deserialize or fill hook; put the hook on the list',
            \array_filter($union->constraints(), static fn(ConstraintInterface $constraint): bool => $constraint instanceof Nullable || $constraint instanceof Required) !== [] => 'cannot take a required() or nullable() element, since a list never holds null in place of an element',
            default => null,
        };
        if ($problem !== null) {
            throw new \LogicException(\sprintf('ArrayList "%s" has Union elements, so it %s.', $this->name(), $problem));
        }
    }

    /**
     * Whether an {@see Each} is among `$constraints`, directly or inside a {@see Sequentially}.
     *
     * @param list<ConstraintInterface> $constraints
     */
    private static function declaresEach(array $constraints): bool
    {
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Each || ($constraint instanceof Sequentially && self::declaresEach($constraint->constraints))) {
                return true;
            }
        }

        return false;
    }

    private function assertStructurable(Obj|OneOf $element): void
    {
        $problem = match (true) {
            $this->sorted => 'cannot be sorted(), since its elements have no natural order',
            self::declaresEach($this->fieldState()->constraints) => 'cannot take each() item constraints; constrain the element\'s children instead',
            $element->rendersThroughHook() || $element->hydratesThroughHook() => 'cannot use an element with its own serialize, extract, deserialize or fill hook; put the hook on the list or on the element\'s children',
            default => null,
        };
        if ($problem !== null) {
            throw new \LogicException(\sprintf('ArrayList "%s" has structured elements, so it %s.', $this->name(), $problem));
        }
    }
}
