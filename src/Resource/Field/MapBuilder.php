<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The mutable **field builder** for a {@see Map} attribute. Collects the child
 * fields (each a builder or an already-built field) and, at {@see build()}, freezes
 * them into a readonly {@see Map} value object carrying the built children.
 *
 * @template-covariant TValue = mixed
 *
 * @extends AbstractFieldBuilder<TValue>
 */
final class MapBuilder extends AbstractFieldBuilder
{
    use DeclaresDefault;
    /** @use DeclaresFillHook<TValue> */
    use DeclaresFillHook;
    use BuildsNestedFieldset;
    use NamesSchemaComponent;

    /**
     * @var list<FieldInterface>
     */
    private array $children = [];

    public function build(): Map
    {
        return new Map($this->fieldState(), $this->children, $this->nestedFieldsetKeys);
    }

    /**
     * @return static
     */
    public function fields(FieldInterface|FieldBuilderInterface ...$children): static
    {
        $this->children = \array_values(\array_map(
            static fn(FieldInterface|FieldBuilderInterface $child): FieldInterface => $child instanceof FieldBuilderInterface ? $child->build() : $child,
            $children,
        ));

        return $this;
    }
}
