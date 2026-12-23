<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The mutable **field builder** for a {@see Union} attribute. Collects the members,
 * each a builder or an already-built field, and at {@see build()} freezes them into a
 * readonly {@see Union}.
 *
 * @template-covariant TValue = mixed
 *
 * @extends AbstractFieldBuilder<TValue>
 */
final class UnionBuilder extends AbstractFieldBuilder
{
    /** @use DeclaresDeserializeHook<TValue> */
    use DeclaresDeserializeHook;
    use DeclaresDefault;
    /** @use DeclaresFillHook<TValue> */
    use DeclaresFillHook;
    use NamesSchemaComponent;

    /**
     * @var list<FieldInterface|FieldBuilderInterface>
     */
    private array $members = [];

    public function build(): Union
    {
        $members = \array_values(\array_map(
            static fn(FieldInterface|FieldBuilderInterface $member): FieldInterface => $member instanceof FieldBuilderInterface ? $member->build() : $member,
            $this->members,
        ));
        foreach ($members as $member) {
            Internal\FieldDefaults::refuseIn($member, \sprintf('the members of Union "%s"', $this->name()));
        }

        return new Union($this->fieldState(), $members);
    }

    /**
     * Declares the members, at most one per JSON type: a string-family field, an `Integer`,
     * a `Decimal` or both, a `Boolean`, and an `ArrayList` of scalars or of a nested
     * {@see Union::of()}. With both numeric members, a number's form picks one: an `int`
     * the `Integer`, a `float` the `Decimal`. Their names are never used, so declare them unnamed
     * (`Str::make()`). Presence, visibility and hooks belong on the union.
     *
     * @return static
     */
    public function of(FieldInterface|FieldBuilderInterface ...$members): static
    {
        $this->members = \array_values($members);

        return $this;
    }
}
