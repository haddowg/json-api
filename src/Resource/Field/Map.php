<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Internal\FieldDefaults;
use haddowg\JsonApi\Resource\Field\Internal\JsonObject;
use haddowg\JsonApi\Resource\Field\Internal\KeyTrim;

/**
 * Exposes a nested JSON object in the resource attributes while spreading its
 * values across multiple flat columns on the **same** domain object — the built,
 * readonly value object the engine walks. Each child field reads/writes its own
 * column; the child's `name()` is the key inside the nested object. Authors declare
 * one with {@see make()}, which returns a mutable {@see MapBuilder}; the resource
 * **builds** it into this value object before use.
 *
 * Top-level constraints are limited to presence (`required()` / `nullable()`);
 * structural constraints belong on the child fields. `Map::on($relation)`
 * (related-model column spread) is out of scope for core — see the Symfony
 * bundle. A map that declares {@see nestedFieldset()} lets a request select its children
 * one by one.
 */
final readonly class Map extends AbstractFieldValue implements NamedSchemaInterface, AcceptsDefaultOutputTimezoneInterface, DeclaresNestedFieldsetInterface
{
    /**
     * @param list<FieldInterface> $children
     */
    public function __construct(
        FieldState $state,
        private array $children = [],
        private ?NestedFieldsetKeys $nestedFieldsetKeys = null,
    ) {
        parent::__construct($state);
    }

    public function nestedFieldsetKeys(): ?NestedFieldsetKeys
    {
        return $this->nestedFieldsetKeys;
    }

    public function keyField(string $key): ?FieldInterface
    {
        foreach ($this->children as $child) {
            if ($child->name() === $key) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return MapBuilder<array<string, mixed>>
     */
    public static function make(string $name): MapBuilder
    {
        return new MapBuilder($name);
    }

    /**
     * @return list<FieldInterface>
     */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * Passes the server's default output zone on to the children, so a `DateTime`
     * nested here renders in it too.
     */
    public function withDefaultOutputTimezone(string $timezone): static
    {
        $children = \array_map(
            static fn(FieldInterface $child): FieldInterface => $child instanceof AcceptsDefaultOutputTimezoneInterface
                ? $child->withDefaultOutputTimezone($timezone)
                : $child,
            $this->children,
        );

        return $children === $this->children ? $this : new self($this->state, $children, $this->nestedFieldsetKeys);
    }

    public function serialize(mixed $model, JsonApiRequestInterface $request, string $name): mixed
    {
        if ($this->state->serializeUsing !== null) {
            return KeyTrim::extract($this->state->serializeUsing, $model, $request, $name, null);
        }

        return $this->serializeChildren($model, $request, $name, null);
    }

    public function serializeNestedFieldset(mixed $model, JsonApiRequestInterface $request, string $name, NestedFieldset $fieldset): mixed
    {
        if ($this->state->serializeUsing !== null) {
            return KeyTrim::trim(KeyTrim::extract($this->state->serializeUsing, $model, $request, $name, $fieldset), $fieldset);
        }

        return $this->serializeChildren($model, $request, $name, $fieldset);
    }

    private function serializeChildren(mixed $model, JsonApiRequestInterface $request, string $name, ?NestedFieldset $fieldset): mixed
    {
        // A computed map spreads its children over the computed value instead of the
        // domain object, so each child still serializes through its own cast.
        $source = $model;
        if ($this->state->extractUsing !== null) {
            $source = KeyTrim::extract($this->state->extractUsing, $model, $request, $name, $fieldset);
            if ($source instanceof \JsonSerializable) {
                $source = $source->jsonSerialize();
            }
            if (!\is_array($source) && !\is_object($source)) {
                return $source;
            }
        }

        $nested = [];
        foreach ($this->children as $child) {
            if ($fieldset !== null && !$fieldset->has($child->name())) {
                continue;
            }

            // Skip a hidden or write-only child the same way the resource skips such a
            // top-level field, including one whose rule is a per-request predicate.
            if ($child->isWriteOnlyFor($request) || $child->isHiddenFor($request, $source)) {
                continue;
            }

            $inner = $fieldset?->nested($child->name());
            $nested[$child->name()] = $inner !== null && $child instanceof DeclaresNestedFieldsetInterface
                ? $child->serializeNestedFieldset($source, $request, $child->name(), $inner)
                : $child->serialize($source, $request, $child->name());
        }

        return JsonObject::of($nested);
    }

    public function hydrate(mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        return $this->hydrateChildren($model, $value, $data, $request, $creating, false);
    }

    /**
     * A map nested in an object writes its children into the nested value, so each keeps
     * a nested child's form.
     *
     * @internal
     */
    public function hydrateNested(mixed $nested, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        return $this->hydrateChildren($nested, $value, $data, $request, $creating, true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function hydrateChildren(mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating, bool $nested): mixed
    {
        if ($this->state->fillUsing !== null) {
            $this->assertWireFormat($value);
            $value = $this->normalizeWireValue($value);
            $result = ($this->state->fillUsing)($model, $value, $data, $this->state->name);

            return $result ?? $model;
        }

        $value = $this->deserializeValue($value);
        if (!\is_array($value)) {
            return $model;
        }

        return JsonObject::hydrateChildren($this->name(), function () use ($model, $value, $data, $request, $creating, $nested): mixed {
            foreach ($this->children as $child) {
                // Gate read-only children the same way the resource gates top-level
                // fields, so a child the author marked readOnly() can't be written
                // through the nested object.
                if (FieldDefaults::overrides($child, $creating, $request)) {
                    $value[$child->name()] = FieldDefaults::valueOf($child, $request);
                } elseif ($child->isHidden() || $child->isReadOnlyFor($creating, $request)) {
                    continue;
                }

                if (\array_key_exists($child->name(), $value)) {
                    $model = $nested && $child instanceof AbstractFieldValue
                        ? $child->hydrateNested($model, $value[$child->name()], $data, $request, $creating)
                        : $child->hydrate($model, $value[$child->name()], $data, $request, $creating);
                }
            }

            return $model;
        });
    }

    /**
     * Checks each child the value carries against the shape it documents.
     *
     * @internal
     */
    public function assertWireFormat(mixed $value): void
    {
        if (\is_array($value)) {
            JsonObject::hydrateChildren($this->name(), function () use ($value): void {
                Obj::assertChildrenWireFormat($this->children, $value);
            });
        }
    }

    /**
     * @internal
     */
    public function normalizeWireValue(mixed $value): mixed
    {
        return \is_array($value) ? Obj::normalizeChildren($this->children, $value) : $value;
    }

    protected function deserializeValue(mixed $value): mixed
    {
        JsonObject::assertNotList($value, $this->name());

        return $value;
    }

    public function componentName(): ?string
    {
        return $this->state->component;
    }
}
