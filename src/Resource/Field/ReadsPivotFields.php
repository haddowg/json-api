<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * The pivot-field accessors a {@see BelongsToMany} and a {@see MorphToMany} share, read
 * off the `$pivotFields` and `$pivotThrough` each declares. See
 * {@see PivotRelationInterface} for what each one means to a host.
 *
 * @phpstan-require-implements PivotRelationInterface
 */
trait ReadsPivotFields
{
    /**
     * The declared pivot fields, as a list of {@see FieldInterface} definitions.
     *
     * @return list<FieldInterface>
     */
    public function pivotFields(): array
    {
        return \array_values($this->pivotFields);
    }

    /**
     * The declared pivot field named `$name`, or `null` when none is declared.
     */
    public function pivotField(string $name): ?FieldInterface
    {
        return $this->pivotFields[$name] ?? null;
    }

    /**
     * Whether a pivot field is **computed**: it has no backing column (`computed()`,
     * `computedUsing()`). A host renders it through {@see hookedPivotValues()}, never reads
     * it off a join row, and never writes it. An `extractUsing()` hook on a field with a
     * column changes only how it is read, as on an attribute.
     */
    public static function isComputedPivotField(FieldInterface $field): bool
    {
        return $field->column() === null;
    }

    /**
     * Whether a pivot field's rendered value comes from its hook rather than the stored
     * column: a computed field, or a stored one with an `extractUsing()` hook.
     */
    public static function readsPivotFieldThroughHook(FieldInterface $field): bool
    {
        return self::isComputedPivotField($field)
            || ($field instanceof AbstractFieldValue && $field->extractsThroughHook());
    }

    /**
     * The pivot fields a join row stores: every declared field that is not
     * {@see isComputedPivotField() computed}. When this is empty the relation needs no
     * association entity or pivot model behind it. Declaration order is preserved.
     *
     * @return list<FieldInterface>
     */
    public function storedPivotFields(): array
    {
        return \array_values(\array_filter(
            $this->pivotFields,
            static fn(FieldInterface $field): bool => !self::isComputedPivotField($field),
        ));
    }

    /**
     * The {@see isComputedPivotField() computed} pivot fields. Declaration order is
     * preserved.
     *
     * @return list<FieldInterface>
     */
    public function computedPivotFields(): array
    {
        return \array_values(\array_filter(
            $this->pivotFields,
            self::isComputedPivotField(...),
        ));
    }

    /**
     * The values of the pivot fields read through a hook for one link
     * ({@see readsPivotFieldThroughHook()}), keyed by field name: each field's own
     * serialization of a {@see PivotEdge} of `$parent`, `$related` and the link's `$stored`
     * values, so its hook sees both ends and the stored row and its cast applies as it does
     * to an attribute. `$stored` holds the stored fields' values as the host read them,
     * keyed by field name, and is empty when the link has no join row. `$outputTimezone` is
     * the server's default output zone, which a date field adopts unless it set its own.
     * A host renders these over the stored values; it still renders only what
     * {@see readablePivotFieldsBetween()} returns. On an inverse relation the edge keeps
     * the forward relation's direction, so the hook sees the same edge from either side.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public function hookedPivotValues(mixed $parent, mixed $related, array $stored, JsonApiRequestInterface $request, ?string $outputTimezone = null): array
    {
        $edge = $this->edge($parent, $related, $stored);
        $values = [];
        foreach ($this->pivotFields as $field) {
            if (!self::readsPivotFieldThroughHook($field)) {
                continue;
            }
            if ($outputTimezone !== null && $field instanceof AcceptsDefaultOutputTimezoneInterface) {
                $field = $field->withDefaultOutputTimezone($outputTimezone);
            }
            $values[$field->name()] = $field->serialize($edge, $request, $field->name());
        }

        $entry = $this->pivotAdditionalProperties();
        if ($entry !== null && !$entry->isWriteOnly()) {
            foreach ($entry->extract($edge, $request) as $name => $value) {
                if (isset($this->pivotFields[$name])) {
                    \haddowg\JsonApi\Resource\RenderedMeta::clash($request, \sprintf('the pivot of relation "%s"', $this->name()), $name);

                    continue;
                }
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * The `meta.pivot` one member renders: each pivot field readable for this request,
     * keyed by name, its stored value read off the member's row and cast by the field,
     * or produced by its hook. A stored field the row doesn't hold renders `null`. The
     * same values a host renders on the member's resource object on the related
     * endpoint. `$outputTimezone` is the server's default output zone, which a date
     * field adopts unless it set its own.
     *
     * @return array<string, mixed>
     */
    public function pivotValues(\haddowg\JsonApi\Schema\Relationship\IdentifiedMember $member, mixed $parent, JsonApiRequestInterface $request, ?string $outputTimezone = null): array
    {
        $stored = [];
        foreach ($this->storedPivotFields() as $field) {
            $stored[$field->name()] = $member->row === null ? null : Accessor::get($member->row, $field->column() ?? $field->name());
        }

        $hooked = $this->hookedPivotValues($parent, $member->target, $stored, $request, $outputTimezone);

        $values = [];
        foreach ($this->readablePivotFieldsBetween($request, $parent, $member->target) as $field) {
            $name = $field->name();
            if (\array_key_exists($name, $hooked)) {
                $values[$name] = $hooked[$name];

                continue;
            }

            if ($outputTimezone !== null && $field instanceof AcceptsDefaultOutputTimezoneInterface) {
                $field = $field->withDefaultOutputTimezone($outputTimezone);
            }
            $values[$name] = $field->serializeWithoutRequest([$field->column() ?? $name => $stored[$name] ?? null]);
        }

        return $values;
    }

    /**
     * The entry that opens `meta.pivot` to members the pivot fields do not name, or `null`
     * when it is closed.
     */
    public function pivotAdditionalProperties(): ?AdditionalProperties
    {
        return $this->relationState->pivotAdditional;
    }

    /**
     * The pivot fields and the entry as one {@see \haddowg\JsonApi\Resource\MetaShape},
     * the declaration `meta.pivot` is validated against.
     */
    public function pivotMetaShape(): \haddowg\JsonApi\Resource\MetaShape
    {
        $entry = $this->relationState->pivotAdditional;
        $fields = \array_values($this->pivotFields);

        return \haddowg\JsonApi\Resource\MetaShape::of(
            $entry === null ? $fields : [...$fields, $entry],
            \sprintf('the pivot of relation "%s"', $this->name()),
        );
    }

    /**
     * The pivot fields **writable** in the given operation context — those not
     * read-only there ({@see FieldInterface::isReadOnly()} resolved by create vs
     * update) and not {@see isComputedPivotField() computed}. These are the fields a host
     * may set from the linkage `meta`; any other field is never written from `meta` (it
     * takes its server-owned or computed value). Declaration order is preserved.
     *
     * @param bool $creating true for a create (POST) request, false for update (PATCH)
     * @return list<FieldInterface>
     */
    public function writablePivotFields(bool $creating): array
    {
        return \array_values(\array_filter(
            $this->pivotFields,
            static fn(FieldInterface $field): bool => $field->isReadOnly($creating) === false && !self::isComputedPivotField($field),
        ));
    }

    /**
     * The pivot fields a rendered linkage member carries under `meta.pivot`: every
     * field that is neither hidden nor write-only. A host renders each of them on every
     * member, `null` when the join row holds none, which is what the projected response
     * pivot schema promises. Declaration order is preserved.
     *
     * This is the request-independent superset the OpenAPI projection documents. A
     * host rendering a member calls {@see readablePivotFieldsBetween()} instead.
     *
     * @return list<FieldInterface>
     */
    public function readablePivotFields(): array
    {
        return \array_values(\array_filter(
            $this->pivotFields,
            static fn(FieldInterface $field): bool => !$field->isHidden() && !$field->isWriteOnly(),
        ));
    }

    /**
     * The pivot fields one rendered member carries under `meta.pivot` for this request:
     * every field that is neither hidden ({@see FieldInterface::isHiddenFor()}) nor
     * write-only ({@see FieldInterface::isWriteOnlyFor()}). A pivot field's
     * `hidden(when:)` predicate receives `$relatedMember`, the far-side resource whose
     * linkage or resource object carries the `meta.pivot`, never the join row. Call it
     * once per rendered member. Declaration order is preserved.
     *
     * An inverse relation's predicates take the resource being rendered, which this isn't
     * given, so it refuses one that has any; {@see readablePivotFieldsBetween()} serves both.
     *
     * @return list<FieldInterface>
     *
     * @throws \LogicException when the relation is an inverse with a `hidden(when:)` pivot field
     */
    public function readablePivotFieldsFor(JsonApiRequestInterface $request, mixed $relatedMember): array
    {
        if ($this->rendersInversePivot()) {
            foreach ($this->pivotFields as $field) {
                if (!$field instanceof ConditionalFieldInterface || $field->hasHiddenPredicate()) {
                    throw new \LogicException(\sprintf(
                        'Relation "%s" is an inverse whose pivot field "%s" decides whether it is hidden from the resource being rendered. Call readablePivotFieldsBetween() with both ends of the link.',
                        $this->name(),
                        $field->name(),
                    ));
                }
            }
        }

        return $this->pivotFieldsReadableTo($request, $relatedMember);
    }

    /**
     * The pivot fields the link from `$parent` to `$related` carries under `meta.pivot` for
     * this request, as {@see readablePivotFieldsFor()} decides them, with each
     * `hidden(when:)` predicate given the member of the relation that declares the field:
     * `$related`, or `$parent` on an inverse relation.
     *
     * @return list<FieldInterface>
     */
    public function readablePivotFieldsBetween(JsonApiRequestInterface $request, mixed $parent, mixed $related): array
    {
        return $this->pivotFieldsReadableTo($request, $this->edge($parent, $related)->related);
    }

    /**
     * @return list<FieldInterface>
     */
    private function pivotFieldsReadableTo(JsonApiRequestInterface $request, mixed $member): array
    {
        return \array_values(\array_filter(
            $this->pivotFields,
            static fn(FieldInterface $field): bool => !$field->isWriteOnlyFor($request)
                && !$field->isHiddenFor($request, $member),
        ));
    }

    /**
     * The link between `$parent` and `$related` in the direction its fields were declared,
     * owner to member. An inverse relation renders from the member's side, so its two ends
     * swap.
     *
     * @param array<string, mixed> $stored
     */
    private function edge(mixed $parent, mixed $related, array $stored = []): PivotEdge
    {
        return $this->rendersInversePivot() ? new PivotEdge($related, $parent, $stored) : new PivotEdge($parent, $related, $stored);
    }

    /**
     * Whether this relation renders its link rows from the member's side.
     */
    protected function rendersInversePivot(): bool
    {
        return false;
    }

    /**
     * The declared pivot association entity (the
     * {@see BelongsToManyBuilder::through()} override), or `null` when none was
     * declared.
     */
    public function pivotThrough(): ?string
    {
        return $this->pivotThrough;
    }
}
