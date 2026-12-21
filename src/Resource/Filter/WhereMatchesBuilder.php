<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

/**
 * The mutable **filter builder** for a {@see WhereMatches} toggle. {@see build()}
 * freezes it, building any child builder, into the readonly {@see WhereMatches}.
 */
final class WhereMatchesBuilder implements FilterBuilderInterface
{
    private ?string $description = null;

    private bool $hasExample = false;

    private mixed $example = null;

    private bool $deprecated = false;

    private ?bool $default = null;

    /**
     * @param list<FilterInterface|FilterBuilderInterface> $children
     */
    public function __construct(
        private readonly string $key,
        private readonly array $children,
    ) {}

    /**
     * @param list<FilterInterface|FilterBuilderInterface> $children
     */
    public static function make(string $key, array $children): self
    {
        return new self($key, $children);
    }

    /**
     * The value applied when the request omits the key; a requested value always wins.
     * The OpenAPI document shows it as the parameter schema's `default`.
     */
    public function default(bool $value): self
    {
        $this->default = $value;

        return $this;
    }

    /**
     * A description for the `filter[<key>]` parameter in the OpenAPI document.
     */
    public function describedAs(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * An example for the `filter[<key>]` parameter in the OpenAPI document.
     */
    public function example(bool $example): self
    {
        $this->hasExample = true;
        $this->example = $example;

        return $this;
    }

    /**
     * Marks the `filter[<key>]` parameter deprecated in the OpenAPI document.
     */
    public function deprecated(): self
    {
        $this->deprecated = true;

        return $this;
    }

    /**
     * @throws \LogicException when there are no children, or a child needs a value
     */
    public function build(): WhereMatches
    {
        $children = \array_map(
            static fn(FilterInterface|FilterBuilderInterface $child): FilterInterface => $child instanceof FilterBuilderInterface ? $child->build() : $child,
            \array_values($this->children),
        );

        return new WhereMatches($this->key, $children, [], $this->description, $this->hasExample, $this->example, $this->deprecated, $this->default);
    }
}
