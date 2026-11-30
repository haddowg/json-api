<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Exception\AttributeValueInvalid;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\Sequentially;

/**
 * The readonly base for a built {@see FieldInterface} value object. It holds the
 * immutable {@see FieldState} snapshot a {@see AbstractFieldBuilder} produced and
 * implements the whole consumption surface off it: the read-only / hidden /
 * sparse / sortable predicates, the OpenAPI description-and-example accessors, and
 * the serialize / hydrate machinery (the `serializeUsing` / `extractUsing` /
 * `deserializeUsing` / `fillUsing` hooks plus the per-type value cast).
 *
 * Concrete value objects are `final readonly` and add only their type-specific
 * behaviour — overriding {@see serializeValue()} / {@see deserializeValue()} for a
 * cast, or extending the constructor for extra state ({@see Id}'s encoder). The
 * fluent authoring surface lives on the mirror {@see AbstractFieldBuilder}; this
 * object exposes none of it.
 */
abstract readonly class AbstractFieldValue implements FieldInterface, ConditionalFieldInterface, \haddowg\JsonApi\Resource\Deprecatable
{
    public function __construct(
        protected FieldState $state,
    ) {}

    public function name(): string
    {
        return $this->state->name;
    }

    public function column(): ?string
    {
        return $this->state->column;
    }

    public function relatedVia(): ?string
    {
        return $this->state->relatedVia;
    }

    public function isReadOnly(bool $creating): bool
    {
        return $creating ? $this->state->readOnlyOnCreate : $this->state->readOnlyOnUpdate;
    }

    public function isReadOnlyFor(bool $creating, JsonApiRequestInterface $request): bool
    {
        if ($this->isReadOnly($creating)) {
            return true;
        }

        $predicate = $creating ? $this->state->readOnlyOnCreateWhen : $this->state->readOnlyOnUpdateWhen;

        return $predicate !== null && $predicate($request);
    }

    public function isWriteOnly(): bool
    {
        return $this->state->writeOnly;
    }

    public function isWriteOnlyFor(JsonApiRequestInterface $request): bool
    {
        return $this->state->writeOnly
            || ($this->state->writeOnlyWhen !== null && ($this->state->writeOnlyWhen)($request));
    }

    public function isHidden(): bool
    {
        return $this->state->hidden;
    }

    public function isHiddenFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return $this->state->hidden
            || ($this->state->hiddenWhen !== null && ($this->state->hiddenWhen)($model, $request));
    }

    public function hasConditionalReadVisibility(): bool
    {
        // Unconditionally hidden / write-only fields are absent from reads entirely and
        // never reach the read-schema projection; among read-visible fields, presence is
        // request-conditional exactly when a hidden(when:) or writeOnly(when:) predicate
        // is declared.
        return !$this->state->hidden
            && !$this->state->writeOnly
            && ($this->state->hiddenWhen !== null || $this->state->writeOnlyWhen !== null);
    }

    public function hasReadOnlyPredicate(bool $creating): bool
    {
        return ($creating ? $this->state->readOnlyOnCreateWhen : $this->state->readOnlyOnUpdateWhen) !== null;
    }

    public function hasWriteOnlyPredicate(): bool
    {
        return $this->state->writeOnlyWhen !== null;
    }

    public function hasHiddenPredicate(): bool
    {
        return $this->state->hiddenWhen !== null;
    }

    public function isSparseField(): bool
    {
        return $this->state->sparseField;
    }

    public function isSparseByDefault(): bool
    {
        return $this->state->sparseByDefault;
    }

    public function isSortable(): bool
    {
        return $this->state->sortable;
    }

    public function getDescription(): ?string
    {
        return $this->state->description;
    }

    public function hasExample(): bool
    {
        return $this->state->hasExample;
    }

    public function isDeprecated(): bool
    {
        return $this->state->deprecated;
    }

    public function getExample(): mixed
    {
        return $this->state->example;
    }

    public function constraints(): array
    {
        return $this->state->constraints;
    }

    /**
     * What a read can promise about this field's rendered value, for the OpenAPI read
     * schema. `true` means it is never `null`: the author declared `guaranteed()`, or the
     * `serializeUsing()` / `extractUsing()` hook that produces it declares a return type
     * without `null`. `false` means it may be `null` whatever was written: it is
     * flattened through `on()` (any hop may be null), a hook without such a return type
     * produces it, or a request-aware `readOnlyOnCreate()` lets a create skip it. `null`
     * means it renders the written value, so the field's write constraints decide.
     *
     * @internal
     */
    public function readValueGuarantee(): ?bool
    {
        if ($this->state->guaranteed) {
            return true;
        }
        if ($this->state->relatedVia !== null) {
            return false;
        }

        $hook = $this->state->serializeUsing ?? $this->state->extractUsing;
        if ($hook !== null) {
            $type = (new \ReflectionFunction($hook))->getReturnType();

            return $type !== null
                && !$type->allowsNull()
                && !($type instanceof \ReflectionNamedType && \in_array($type->getName(), ['void', 'never'], true));
        }

        return $this->state->readOnlyOnCreateWhen !== null ? false : null;
    }

    /**
     * Whether a `serializeUsing()` or `extractUsing()` hook supplies the read value. Only
     * a `serializeUsing()` one owns its shape ({@see rendersThroughSerializeHook()}).
     *
     * @internal
     */
    public function rendersThroughHook(): bool
    {
        return $this->state->serializeUsing !== null || $this->state->extractUsing !== null;
    }

    /**
     * Whether an `extractUsing()` / `computedUsing()` hook supplies the read value instead
     * of the backing column.
     *
     * @internal
     */
    public function extractsThroughHook(): bool
    {
        return $this->state->extractUsing !== null;
    }

    /**
     * Whether a `serializeUsing()` hook produces the rendered value outright. An
     * `extractUsing()` / `computedUsing()` hook only supplies the value a composite's
     * children then render, so it does not count.
     *
     * @internal
     */
    public function rendersThroughSerializeHook(): bool
    {
        return $this->state->serializeUsing !== null;
    }

    /**
     * Whether a `fillUsing()` or `deserializeUsing()` hook takes over hydration.
     *
     * @internal
     */
    public function hydratesThroughHook(): bool
    {
        return $this->state->fillUsing !== null || $this->state->deserializes();
    }

    /**
     * Whether a `fillUsing()` hook, or a `deserializeUsing()` hook that applies to this
     * write, takes over hydration on a create or an update.
     *
     * @internal
     */
    public function hydratesThroughHookFor(bool $creating): bool
    {
        return $this->state->fillUsing !== null || $this->state->deserializerFor($creating) !== null;
    }

    /**
     * Whether a `fillUsing()` hook takes the written value.
     *
     * @internal
     */
    public function fillsThroughHook(): bool
    {
        return $this->state->fillUsing !== null;
    }

    public function serialize(mixed $model, JsonApiRequestInterface $request, string $name): mixed
    {
        if ($this->state->serializeUsing !== null) {
            return ($this->state->serializeUsing)($model, $request, $name);
        }

        if ($this->state->extractUsing !== null) {
            return $this->serializeComputedValue($this->backingValue(($this->state->extractUsing)($model, $request, $name)));
        }

        $raw = Accessor::get($model, $this->state->column ?? $name);

        return $this->serializeValue($this->backingValue($raw));
    }

    /**
     * The cast applied to an `extractUsing()` / `computedUsing()` value: the field's own
     * {@see serializeValue()}. Each cast passes a value already in wire form through
     * unchanged, so a closure may return either the domain value or its wire form; a
     * field whose cast is not idempotent on its wire form overrides this.
     */
    protected function serializeComputedValue(mixed $value): mixed
    {
        return $this->serializeValue($value);
    }

    /**
     * Serializes the field's value from the domain object alone, without a
     * request. Used for request-independent members such as the resource `id`:
     * an identity must not vary by request, so only the backing column and the
     * value cast are consulted — the request-aware {@see \haddowg\JsonApi\Resource\Field\AbstractFieldBuilder::serializeUsing()} /
     * `extractUsing()` hooks are not.
     *
     * @internal
     */
    public function serializeWithoutRequest(mixed $model): mixed
    {
        $raw = Accessor::get($model, $this->state->column ?? $this->state->name);

        return $this->serializeValue($this->backingValue($raw));
    }

    public function hydrate(mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        return $this->hydrateValue($model, $value, $data, false, $creating);
    }

    /**
     * Hydrates as {@see hydrate()} does, passing the value through `$cast` before it is
     * assigned to an object's member. A field that writes its own way, by overriding
     * `hydrate()`, hydrates through that override with no cast.
     *
     * @internal
     *
     * @param array<string, mixed> $data
     */
    public function hydrateForStorage(mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating, \haddowg\JsonApi\Resource\StorageCastInterface $cast): mixed
    {
        if ((new \ReflectionMethod($this, 'hydrate'))->getDeclaringClass()->getName() !== self::class) {
            return $this->hydrate($model, $value, $data, $request, $creating);
        }

        return $this->hydrateValue($model, $value, $data, false, $creating, $cast);
    }

    /**
     * Hydrates the value into a nested value: a key of an {@see Obj}, a {@see OneOf}
     * variant or a structured {@see ArrayList} element, which a data layer keeps in a
     * JSON column. A value declared with `enum()` stays its backing scalar here rather
     * than becoming the case, as a nested {@see DateTime} stays a string.
     *
     * @internal
     *
     * @param array<string, mixed> $data
     */
    public function hydrateNested(mixed $nested, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        return $this->hydrateValue($nested, $value, $data, true, $creating);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function hydrateValue(mixed $model, mixed $value, array $data, bool $nested, bool $creating, ?\haddowg\JsonApi\Resource\StorageCastInterface $cast = null): mixed
    {
        $value = $this->normalizeWireValue($value);

        if ($this->hydratesThroughHookFor($creating)) {
            $this->assertWireFormat($value);
        }

        if ($this->state->fillUsing !== null) {
            $result = ($this->state->fillUsing)($model, $nested ? $value : $this->toWrittenCase($value, $creating), $data, $this->state->name);

            return $result ?? $model;
        }

        $column = $this->state->column;
        if ($column === null) {
            return $model;
        }

        $deserializer = $this->state->deserializerFor($creating);
        $value = match (true) {
            $deserializer !== null => $deserializer($value, $data),
            $nested => $this->deserializeValue($value),
            default => $this->toWrittenCase($this->deserializeValue($value), $creating),
        };

        if ($cast !== null && \is_object($model)) {
            $value = $cast->forStorage($model, $column, $value, $this);
        }

        return Accessor::set($model, $column, $value);
    }

    /**
     * Refuses a request value in a shape this field documents but does not hold, such as
     * a date in a field documented as an RFC 3339 `date-time`. It runs before a
     * `fillUsing()` or `deserializeUsing()` hook, which still receives the value as sent,
     * so a hook never sees a value the cast would refuse. The error's attribute starts
     * with this field's name. Nothing to check by default.
     *
     * @internal
     *
     * @throws AttributeValueInvalid
     */
    public function assertWireFormat(mixed $value): void {}

    /**
     * The pointer below `$field` that `$e` names, `''` for the field itself, so a
     * composite can move a member's error under its own name.
     *
     * @internal
     */
    protected static function pointerBelow(AttributeValueInvalid $e, FieldInterface $field): string
    {
        return \ltrim(\str_starts_with($e->attribute, $field->name()) ? \substr($e->attribute, \strlen($field->name())) : '', '/');
    }

    /**
     * The validated request value in the PHP type the field documents, before any hydration
     * or write hook sees it: an {@see Integer} turns a whole number sent as `1.0` into an
     * `int`, and a composite does so for each member it declares. Unchanged by default.
     *
     * @internal
     */
    public function normalizeWireValue(mixed $value): mixed
    {
        return $value;
    }

    /**
     * Normalizes a member's value through its field, when the field is one of core's.
     *
     * @internal
     */
    protected static function normalizeMember(FieldInterface $field, mixed $value): mixed
    {
        return $field instanceof self ? $field->normalizeWireValue($value) : $value;
    }

    /**
     * The type's value cast, and the conversion to a case of an enum the field declares
     * for every write. One declared inside `onCreate()` or `onUpdate()` applies only
     * through {@see castWireValueFor()}, which knows the write.
     */
    public function castWireValue(mixed $value): mixed
    {
        return $this->toWrittenCase($this->deserializeValue($value), null);
    }

    /**
     * {@see castWireValue()} for a create or an update, converting to a case of an enum
     * declared for that write, inside `onCreate()` or `onUpdate()` included.
     *
     * @internal
     */
    public function castWireValueFor(mixed $value, bool $creating): mixed
    {
        return $this->toWrittenCase($this->deserializeValue($value), $creating);
    }

    /**
     * The type's value cast alone, leaving a value declared with `enum()` as its backing
     * scalar: the form a value nested in a JSON column keeps.
     *
     * @internal
     */
    public function castNestedWireValue(mixed $value): mixed
    {
        return $this->deserializeValue($value);
    }

    /**
     * Converts a written backing value to the case of the backed enum the field declares
     * with `enum()`, or `in()` over that enum's cases. A field declaring none, `null`, a
     * case already, or a value of the wrong scalar type comes back unchanged, the last for
     * the adapter's validator to refuse.
     *
     * @throws AttributeValueInvalid when the value is not one of the enum's backing values
     */
    protected function toEnumCase(mixed $value): mixed
    {
        return $this->toWrittenCase($value, null);
    }

    /**
     * Converts a written backing value to the case of the backed enum the field declares
     * for this write, as {@see toEnumCase()} does. `$creating` names the write; `null`
     * takes only an enum declared for every write.
     *
     * @throws AttributeValueInvalid when the value is not one of the enum's backing values
     */
    protected function toWrittenCase(mixed $value, ?bool $creating): mixed
    {
        $enum = $this->writtenEnum($creating);

        return $enum === null ? $value : $this->caseOf($enum, $value, $this->state->name);
    }

    /**
     * @param class-string<\BackedEnum> $enum
     *
     * @throws AttributeValueInvalid
     */
    protected function caseOf(string $enum, mixed $value, string $pointer): mixed
    {
        // A Decimal field reads a whole number as a float, which an int-backed enum takes
        // as its int.
        $intBacked = (string) (new \ReflectionEnum($enum))->getBackingType() === 'int';
        $backing = match (true) {
            $intBacked && \is_int($value), !$intBacked && \is_string($value) => $value,
            $intBacked && \is_float($value) && \floor($value) === $value => (int) $value,
            default => null,
        };
        if ($backing === null) {
            return $value;
        }

        return $enum::tryFrom($backing)
            ?? throw new AttributeValueInvalid($pointer, \sprintf('%s is not a value of %s', \json_encode($backing, \JSON_THROW_ON_ERROR), $enum));
    }

    /**
     * The backed enum the first {@see In} among `$constraints` that applies to the write was
     * sourced from, or `null`. An `In` a {@see Sequentially} wraps counts in its place, as
     * the OpenAPI projector merges it into the field's schema there.
     *
     * @param list<ConstraintInterface> $constraints
     *
     * @return class-string<\BackedEnum>|null
     */
    protected static function enumClassIn(array $constraints, ?bool $creating = null, bool $anyWrite = true): ?string
    {
        foreach ($constraints as $constraint) {
            if (!self::appliesToWrite($constraint->context(), $creating, $anyWrite)) {
                continue;
            }
            if ($constraint instanceof In && $constraint->enumClass !== null) {
                return $constraint->enumClass;
            }
            if ($constraint instanceof Sequentially && ($enum = self::enumClassIn($constraint->constraints, $creating, $anyWrite)) !== null) {
                return $enum;
            }
        }

        return null;
    }

    /**
     * Whether a constraint in `$context` applies to the write: to `$creating` when it is
     * given, else to any write when `$anyWrite`, else to every write.
     */
    protected static function appliesToWrite(\haddowg\JsonApi\Resource\Constraint\Context $context, ?bool $creating, bool $anyWrite): bool
    {
        return match (true) {
            $creating !== null => $context->appliesTo($creating),
            $anyWrite => true,
            default => $context->onCreate && $context->onUpdate,
        };
    }

    /**
     * The backed enum a write converts to: the one this field declares for that write,
     * or for a `null` write the one it declares for every write.
     *
     * @return class-string<\BackedEnum>|null
     */
    protected function writtenEnum(?bool $creating): ?string
    {
        return self::enumClassIn($this->state->constraints, $creating, anyWrite: false);
    }

    /**
     * The first backed enum this field declares with `enum()`, or `in()` over that enum's
     * cases, on any write, or `null`.
     *
     * Reading it counts every write, unlike the read schema, which documents only a
     * constraint applying to both. {@see backingValue()} only asks whether there is one, and
     * renders a case of any enum as its own backing value, so the enum it names never
     * changes what a read sends. Counting every write keeps a case an `onUpdate()` enum
     * hydrated rendering as its value even where no enum applies to both writes.
     *
     * @return class-string<\BackedEnum>|null
     */
    protected function declaredEnum(): ?string
    {
        return self::enumClassIn($this->state->constraints);
    }

    /**
     * A case of the declared enum reads as its backing value, so a property typed with
     * the enum renders as one holding the scalar does.
     */
    protected function backingValue(mixed $raw): mixed
    {
        return $raw instanceof \BackedEnum && $this->declaredEnum() !== null ? $raw->value : $raw;
    }

    /**
     * Casts a raw domain value to its serialized representation. Override in
     * concrete value objects (e.g. format a `DateTimeInterface`). Default: identity.
     */
    protected function serializeValue(mixed $raw): mixed
    {
        return $raw;
    }

    /**
     * Casts an incoming JSON value to its domain representation. Override in
     * concrete value objects (e.g. parse a date string). Default: identity.
     */
    protected function deserializeValue(mixed $value): mixed
    {
        return $value;
    }
}
