<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The immutable snapshot of a field's declared configuration, produced by a
 * {@see AbstractFieldBuilder} at {@see AbstractFieldBuilder::build()} time and
 * carried by the readonly {@see AbstractFieldValue} value object.
 *
 * It exists to keep the builder → value-object handover in one place: the builder
 * accumulates mutable state, snapshots it into this DTO, and the value object
 * reads its {@see FieldInterface} accessors straight off the snapshot. Concrete
 * value objects that carry extra state (an {@see Id}'s encoder, a {@see Map}'s
 * children) add their own promoted readonly properties alongside it. Internal
 * plumbing — never part of the authoring or consumption surface.
 *
 * @internal
 */
final readonly class FieldState
{
    /**
     * @param \Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null      $readOnlyOnCreateWhen request predicate gating read-only-on-create
     * @param \Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null      $readOnlyOnUpdateWhen request predicate gating read-only-on-update
     * @param \Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null      $writeOnlyWhen        request predicate gating write-only
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null $hiddenWhen         model + request predicate gating hidden
     * @param list<\haddowg\JsonApi\Resource\Constraint\ConstraintInterface>             $constraints          declared validation constraints
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface, string): mixed|null $serializeUsing serialize hook
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface, string): mixed|null $extractUsing   computed-value hook
     * @param \Closure(mixed, array<string, mixed>): mixed|null                          $deserializeUsing     deserialize hook
     * @param \Closure(mixed, mixed, array<string, mixed>, string): mixed|null           $fillUsing            fill hook
     * @param bool                                                                       $guaranteed           the author asserts every rendered value is non-null
     * @param bool                                                                       $deprecated           documented as deprecated in the OpenAPI document
     * @param string|null                                                                $component            the named schema component the value's shape projects as
     * @param \Closure(mixed, array<string, mixed>): mixed|null                          $deserializeUsingOnCreate deserialize hook declared inside `onCreate()`
     * @param \Closure(mixed, array<string, mixed>): mixed|null                          $deserializeUsingOnUpdate deserialize hook declared inside `onUpdate()`
     * @param bool                                                                       $hasDefault           whether a create that leaves the attribute out takes `$default`
     * @param mixed                                                                      $default              that value, in the form a request sends it
     */
    public function __construct(
        public string $name,
        public ?string $column,
        public ?string $relatedVia = null,
        public bool $readOnlyOnCreate = false,
        public bool $readOnlyOnUpdate = false,
        public bool $writeOnly = false,
        public bool $hidden = false,
        public ?\Closure $readOnlyOnCreateWhen = null,
        public ?\Closure $readOnlyOnUpdateWhen = null,
        public ?\Closure $writeOnlyWhen = null,
        public ?\Closure $hiddenWhen = null,
        public bool $sparseField = true,
        public bool $sparseByDefault = false,
        public bool $sortable = false,
        public array $constraints = [],
        public ?string $description = null,
        public bool $hasExample = false,
        public mixed $example = null,
        public ?\Closure $serializeUsing = null,
        public ?\Closure $extractUsing = null,
        public ?\Closure $deserializeUsing = null,
        public ?\Closure $fillUsing = null,
        public bool $guaranteed = false,
        public bool $deprecated = false,
        public ?string $component = null,
        public ?\Closure $deserializeUsingOnCreate = null,
        public ?\Closure $deserializeUsingOnUpdate = null,
        public bool $hasDefault = false,
        public mixed $default = null,
    ) {}

    /**
     * The deserialize hook a create, or an update, runs: the one declared inside
     * `onCreate()` or `onUpdate()` for that write, else the one declared on the field.
     *
     * @return \Closure(mixed, array<string, mixed>): mixed|null
     */
    public function deserializerFor(bool $creating): ?\Closure
    {
        return ($creating ? $this->deserializeUsingOnCreate : $this->deserializeUsingOnUpdate) ?? $this->deserializeUsing;
    }

    /**
     * Whether any write runs a deserialize hook.
     */
    public function deserializes(): bool
    {
        return $this->deserializeUsing !== null || $this->deserializeUsingOnCreate !== null || $this->deserializeUsingOnUpdate !== null;
    }

    /**
     * This state read-only on create and on update for every request, so with no default.
     */
    public function readOnly(): self
    {
        return new self(
            name: $this->name,
            column: $this->column,
            relatedVia: $this->relatedVia,
            readOnlyOnCreate: true,
            readOnlyOnUpdate: true,
            writeOnly: $this->writeOnly,
            hidden: $this->hidden,
            readOnlyOnCreateWhen: null,
            readOnlyOnUpdateWhen: null,
            writeOnlyWhen: $this->writeOnlyWhen,
            hiddenWhen: $this->hiddenWhen,
            sparseField: $this->sparseField,
            sparseByDefault: $this->sparseByDefault,
            sortable: $this->sortable,
            constraints: $this->constraints,
            description: $this->description,
            hasExample: $this->hasExample,
            example: $this->example,
            serializeUsing: $this->serializeUsing,
            extractUsing: $this->extractUsing,
            deserializeUsing: $this->deserializeUsing,
            fillUsing: $this->fillUsing,
            guaranteed: $this->guaranteed,
            deprecated: $this->deprecated,
            component: $this->component,
            deserializeUsingOnCreate: $this->deserializeUsingOnCreate,
            deserializeUsingOnUpdate: $this->deserializeUsingOnUpdate,
        );
    }
}
