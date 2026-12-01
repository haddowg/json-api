<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Validation;

use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\After;
use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\Before;
use haddowg\JsonApi\Resource\Constraint\Between;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\Nullable;
use haddowg\JsonApi\Resource\Constraint\ProvidesJsonSchema;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\ProvidesFieldSchema;
use haddowg\JsonApi\Resource\Internal\MergedConstraints;
use haddowg\JsonApi\Resource\Internal\RepeatedKeywords;

/**
 * Compiles a {@see AbstractResource}'s field + constraint metadata into a decoded
 * draft-2020-12 JSON Schema (`stdClass`) that **tightens** the JSON:API base
 * schema for one resource type, in a given create/update context.
 *
 * The output is exactly the shape {@see DocumentValidator::validateRequest()}'s
 * `$additionalSchemas` list takes: it `allOf`-composes with the base/request
 * root, so it only constrains `data.attributes` / `data.relationships` (and the
 * per-context `required` arrays, `data`'s own naming `attributes` and `relationships`
 * when a create must send an attribute or a relation). The attributes object and each `Map` it holds
 * are closed: a member the resource does not declare is rejected. It does **not** restate base members or touch
 * `unevaluatedProperties` (the composite owns that).
 *
 * Internally the schema is assembled as nested PHP arrays and converted to the
 * `stdClass` tree opis consumes once, at the boundary — keeping the builder
 * statically analysable (no dynamic `stdClass` properties).
 *
 * **Context.** `compile($resource, creating: true)` emits the POST schema
 * (`Required`/`requiredOnCreate` → `required`); `creating: false` emits the
 * PATCH schema (no member required; only supplied values constrained). `When` (an opaque closure) and `CompareField` (no
 * cross-property comparison in draft 2020-12) are **skipped** — they do not
 * round-trip to JSON Schema.
 */
final class SchemaCompiler
{
    private readonly SchemaProjector $projector;

    public function __construct()
    {
        $this->projector = new SchemaProjector();
    }

    /**
     * Produces the per-resource JSON Schema fragment for `$resource` in the
     * given context.
     *
     * @param bool $creating true for the create (POST) schema, false for update (PATCH)
     */
    public function compile(AbstractResource $resource, bool $creating): object
    {
        return $this->toObject($this->compileArray($resource, $creating));
    }

    /**
     * @return array<string, mixed>
     */
    private function compileArray(AbstractResource $resource, bool $creating): array
    {
        $attributeProperties = [];
        $attributeRequired = [];
        $relationshipProperties = [];
        $relationshipRequired = [];

        foreach ($resource->allFields() as $field) {
            if ($field instanceof Id || $field->isHidden()) {
                continue;
            }

            if ($field instanceof \haddowg\JsonApi\Resource\Field\RelationInterface) {
                $relationshipProperties[$field->name()] = $this->relationshipSchema($field, $creating, $this->isRequired($field, $creating));
                if ($this->isRequired($field, $creating)) {
                    $relationshipRequired[] = $field->name();
                }

                continue;
            }

            $attributeProperties[$field->name()] = $this->fieldSchema($field, $creating);
            if ($this->isRequired($field, $creating)) {
                $attributeRequired[] = $field->name();
            }
        }

        $dataProperties = [];

        $attributes = ['type' => 'object', 'additionalProperties' => false];
        if ($attributeProperties !== []) {
            $attributes['properties'] = $attributeProperties;
        }
        if ($creating && $attributeRequired !== []) {
            $attributes['required'] = $attributeRequired;
        }
        $dataProperties['attributes'] = $attributes;

        if ($relationshipProperties !== []) {
            $relationships = ['type' => 'object', 'properties' => $relationshipProperties];
            if ($creating && $relationshipRequired !== []) {
                $relationships['required'] = $relationshipRequired;
            }
            $dataProperties['relationships'] = $relationships;
        }

        $data = ['type' => 'object', 'properties' => $dataProperties];
        $dataRequired = [];
        if ($creating && $attributeRequired !== []) {
            $dataRequired[] = 'attributes';
        }
        if ($creating && $relationshipRequired !== []) {
            $dataRequired[] = 'relationships';
        }
        if ($dataRequired !== []) {
            $data['required'] = $dataRequired;
        }

        return ['type' => 'object', 'properties' => ['data' => $data]];
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldSchema(\haddowg\JsonApi\Resource\Field\FieldInterface $field, bool $creating): array
    {
        // A structured field (an Obj, a OneOf, a Union, a list of any of them, or an application's own
        // ProvidesFieldSchema composite) compiles exactly as the OpenAPI projection
        // describes it, so the two can never disagree about its shape. A child read-only
        // for the write stays optional here, since hydration ignores it rather than
        // rejecting it.
        if ($field instanceof ProvidesFieldSchema || ($field instanceof ArrayList && ($field->element() !== null || $field->elementUnion() !== null))) {
            return $this->projector->admittingReadOnly(fn(): array => $this->projector->projectField($field, $creating)->toArray());
        }

        $schema = $this->typeSchema($field);

        if ($field instanceof Map) {
            $childProperties = [];
            foreach ($field->children() as $child) {
                $childProperties[$child->name()] = $this->fieldSchema($child, $creating);
            }
            if ($childProperties !== []) {
                $schema['properties'] = $childProperties;
            }
            $schema['additionalProperties'] = false;
        }

        foreach (MergedConstraints::of($field->constraints(), self::applies($creating)) as $constraint) {
            $schema = $this->applyConstraint($schema, $constraint, $creating);
        }

        return $this->allowNull($schema, $field, $creating);
    }

    /**
     * @return array<string, mixed>
     */
    private function relationshipSchema(\haddowg\JsonApi\Resource\Field\RelationInterface $relation, bool $creating, bool $required): array
    {
        // A JSON:API relationship object: { "data": <linkage> }. Constrain the
        // linkage type(s) and a to-many's item bounds; cardinality (object vs array)
        // is governed by the base schema, which already validates relationship shape.
        // A required relation may not be sent empty: a to-one takes `null` only when it
        // is nullable too, and a to-many takes at least one member.
        $identifier = ['type' => 'object'];
        $types = $relation->relatedTypes();
        if ($types !== []) {
            $identifier['properties'] = ['type' => ['enum' => \array_values($types)]];
        }

        if (!$relation->isToMany()) {
            $identifier = $required ? $this->allowNull($identifier, $relation, $creating) : ['type' => ['object', 'null']] + $identifier;

            return ['type' => 'object', 'properties' => ['data' => $identifier]];
        }

        $dataSchema = ['type' => 'array', 'items' => $identifier];
        foreach ($relation->constraints() as $constraint) {
            if (($constraint instanceof MinItems || $constraint instanceof MaxItems) && $constraint->context()->appliesTo($creating)) {
                $dataSchema = $this->applyConstraint($dataSchema, $constraint, $creating);
            }
        }
        if ($required) {
            $min = $dataSchema['minItems'] ?? 0;
            $dataSchema['minItems'] = \max(\is_int($min) ? $min : 0, 1);
        }

        return ['type' => 'object', 'properties' => ['data' => $dataSchema]];
    }

    /**
     * @return array<string, mixed>
     */
    private function typeSchema(\haddowg\JsonApi\Resource\Field\FieldInterface $field): array
    {
        $type = match (true) {
            $field instanceof Integer => 'integer',
            $field instanceof Decimal => 'number',
            $field instanceof Boolean => 'boolean',
            $field instanceof ArrayList => 'array',
            $field instanceof ArrayHash, $field instanceof Map => 'object',
            default => 'string',
        };

        // A date/time field's `format` follows its configured serialization format, not
        // its class: emitting `date-time` for a value that is not RFC 3339 would reject
        // the very body the hydrator accepts.
        $format = $field instanceof DateTime ? $field->schemaFormat() : null;

        $schema = ['type' => $type];
        if ($format !== null) {
            $schema['format'] = $format;
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyConstraint(array $schema, \haddowg\JsonApi\Resource\Constraint\ConstraintInterface $constraint, bool $creating): array
    {
        switch (true) {
            // In owns the enum value set; the composites recurse over their wrapped
            // constraints — none reduces to the plain keyword-merge below.
            case $constraint instanceof In: $schema['enum'] = self::bothAllow($schema['enum'] ?? null, $constraint->values);
                break;
            case $constraint instanceof Each: $schema['items'] = $this->eachSchema($constraint, $creating);
                break;
            case $constraint instanceof Before: $schema = $this->applyDateBound($schema, $constraint->bound, false);
                break;
            case $constraint instanceof After: $schema = $this->applyDateBound($schema, $constraint->bound, true);
                break;
            case $constraint instanceof Between:
                $schema = $this->applyDateBound($schema, $constraint->min, true);
                $schema = $this->applyDateBound($schema, $constraint->max, false);
                break;
            case $constraint instanceof Sequentially:
                // All wrapped constraints ultimately hold, so merge them into the
                // field's own schema (ordering is an execution-only concern).
                foreach (MergedConstraints::of($constraint->constraints, self::applies($creating)) as $inner) {
                    $schema = $this->applyConstraint($schema, $inner, $creating);
                }
                break;
            case $constraint instanceof AtLeastOneOf: $schema = self::conjoin($schema, ['anyOf' => $this->atLeastOneOfSchema($constraint, $creating)]);
                break;
                // Every self-describing leaf constraint (length/size/numeric bounds, the
                // format/pattern keywords, `not`) folds its own keyword(s) in through the
                // shared Schema VO — one source of truth with the OpenAPI SchemaProjector.
            case $constraint instanceof ProvidesJsonSchema: $schema = $this->applyProvided($schema, $constraint);
                break;
                // Required/Nullable handled by the caller; When/CompareField intentionally skipped.
            default: break;
        }

        return $schema;
    }

    /**
     * The values both an earlier `In` and this one allow, since a value must pass both. With
     * no earlier one, this one's values. Two `In` constraints sharing no value fail when the
     * field is built, so the result is never empty.
     *
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private static function bothAllow(mixed $prior, array $values): array
    {
        if (!\is_array($prior)) {
            return $values;
        }
        return \array_values(\array_filter($prior, static fn(mixed $value): bool => \in_array($value, $values, true)));
    }

    /**
     * Folds a self-describing constraint's JSON Schema keyword(s) into the field
     * schema array. The constraint builds its fragment on the shared {@see Schema}
     * VO — the single source of truth also consulted by the OpenAPI
     * {@see \haddowg\JsonApi\OpenApi\SchemaProjector} — and {@see Schema::toArray()}
     * yields the keyword map to merge in.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyProvided(array $schema, ProvidesJsonSchema $constraint): array
    {
        $fragment = $constraint->contribute(Schema::create())->toArray();
        // A bound, multipleOf, pattern or format set again keeps the earlier one holding.
        [$keep, $conditions] = RepeatedKeywords::meet($schema, $fragment);
        $fragment = [...$fragment, ...$keep];
        foreach ($conditions as $condition) {
            $schema = self::conjoin($schema, ['allOf' => [$condition]]);
        }
        $earlier = $schema['not'] ?? null;
        $later = $fragment['not'] ?? null;
        if (\is_array($earlier) && \is_array($later) && \array_keys($fragment) === ['not']
            && \array_keys($earlier) === ['enum'] && \array_keys($later) === ['enum']
            && \is_array($earlier['enum']) && \is_array($later['enum'])) {
            // A value must avoid both lists, so the second `NotIn` adds to the first's.
            $excluded = \array_values($earlier['enum']);
            $added = \array_filter($later['enum'], static fn(mixed $value): bool => !\in_array($value, $excluded, true));
            $schema['not'] = ['enum' => [...$excluded, ...\array_values($added)]];

            return $schema;
        }

        return self::conjoin($schema, $fragment);
    }

    /**
     * Adds `$fragment`'s keywords as a further condition. A combinator or `not` the schema
     * already holds keeps holding: the fragment then joins its `allOf`, as
     * {@see Schema::withAlso()} does for the OpenAPI projection. Any other keyword replaces
     * the earlier one, which {@see applyProvided()} has already merged with it.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $fragment
     *
     * @return array<string, mixed>
     */
    private static function conjoin(array $schema, array $fragment): array
    {
        $composite = ['not' => true, 'anyOf' => true, 'oneOf' => true, 'allOf' => true, 'discriminator' => true];
        if (\array_intersect_key($fragment, $composite, $schema) === []) {
            foreach ($fragment as $keyword => $value) {
                $schema[$keyword] = $value;
            }

            return $schema;
        }

        $allOf = \is_array($schema['allOf'] ?? null) ? \array_values($schema['allOf']) : [];
        $added = \array_keys($fragment) === ['allOf'] && \is_array($fragment['allOf']) ? \array_values($fragment['allOf']) : [$fragment];
        $schema['allOf'] = [...$allOf, ...$added];

        return $schema;
    }

    /**
     * @return \Closure(Context): bool
     */
    private static function applies(bool $creating): \Closure
    {
        return static fn(Context $context): bool => $context->appliesTo($creating);
    }

    /**
     * @return array<string, mixed>
     */
    private function eachSchema(Each $each, bool $creating): array
    {
        $items = [];
        foreach (MergedConstraints::of($each->constraints, self::applies($creating)) as $constraint) {
            $items = $this->applyConstraint($items, $constraint, $creating);
        }

        return $items;
    }

    /**
     * Compiles each alternative to its own sub-schema for a JSON Schema `anyOf`.
     *
     * @return list<array<string, mixed>>
     */
    private function atLeastOneOfSchema(AtLeastOneOf $constraint, bool $creating): array
    {
        $alternatives = [];
        foreach ($constraint->constraints as $alternative) {
            if ($alternative->context()->appliesTo($creating)) {
                $alternatives[] = $this->applyConstraint([], $alternative, $creating);
            }
        }

        return $alternatives;
    }

    /**
     * Only fixed (non-closure) bounds round-trip, via draft-2020-12
     * formatMinimum/formatMaximum.
     *
     * @param array<string, mixed> $schema
     * @param \DateTimeInterface|\Closure(): \DateTimeInterface $bound
     * @return array<string, mixed>
     */
    private function applyDateBound(array $schema, \DateTimeInterface|\Closure $bound, bool $isMinimum): array
    {
        if ($bound instanceof \DateTimeInterface) {
            $key = $isMinimum ? 'formatMinimum' : 'formatMaximum';
            $schema[$key] = $bound->format(\DateTimeInterface::ATOM);
        }

        return $schema;
    }

    /**
     * Admits an explicit `null` when the field declares {@see Nullable} in this context.
     *
     * The `type` widens and an `enum` gains `null`. A keyword that applies whatever the type,
     * and so could still refuse `null`, moves into one branch of an `anyOf` whose other branch
     * is the `null` type, as the OpenAPI projection does for several combinators: a `oneOf`,
     * `anyOf` or `allOf`, a `not`, a non-null `const` and a `$ref`. An `allOf` of repeated
     * bounds, patterns or formats stays, since none of them refuses `null`, and so does a
     * `not` over an `enum` without `null`.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function allowNull(array $schema, \haddowg\JsonApi\Resource\Field\FieldInterface $field, bool $creating): array
    {
        $nullable = false;
        foreach ($field->constraints() as $constraint) {
            if ($constraint instanceof Nullable && $constraint->context()->appliesTo($creating)) {
                $nullable = true;

                break;
            }
        }
        if (!$nullable) {
            return $schema;
        }

        $type = $schema['type'] ?? null;
        if (\is_string($type)) {
            $schema['type'] = [$type, 'null'];
        } elseif (\is_array($type) && !\in_array('null', $type, true)) {
            $schema['type'] = [...\array_values($type), 'null'];
        }
        if (\is_array($schema['enum'] ?? null) && !\in_array(null, $schema['enum'], true)) {
            $schema['enum'] = [...\array_values($schema['enum']), null];
        }

        $refusing = [];
        foreach (['$ref', 'const', 'allOf', 'anyOf', 'oneOf', 'not', 'discriminator'] as $keyword) {
            if (\array_key_exists($keyword, $schema) && self::mayRefuseNull($keyword, $schema[$keyword])) {
                $refusing[$keyword] = $schema[$keyword];
            }
        }
        if (\array_diff_key($refusing, ['discriminator' => true]) === []) {
            return $schema;
        }

        $schema = \array_diff_key($schema, $refusing);
        $schema['anyOf'] = [['type' => 'null'], $refusing];

        return $schema;
    }

    /**
     * Whether a keyword beside a widened `type` may still refuse `null`.
     */
    private static function mayRefuseNull(string $keyword, mixed $value): bool
    {
        return match ($keyword) {
            'const' => $value !== null,
            'allOf' => !self::onlyTypeSpecific($value),
            'not' => !(\is_array($value) && \array_keys($value) === ['enum'] && \is_array($value['enum']) && !\in_array(null, $value['enum'], true)),
            default => true,
        };
    }

    /**
     * Whether `$allOf` lists only conditions on keywords that apply to one JSON type, such as
     * a `pattern` or a bound, which every `null` passes.
     */
    private static function onlyTypeSpecific(mixed $allOf): bool
    {
        if (!\is_array($allOf) || $allOf === []) {
            return false;
        }
        $typeSpecific = [
            'pattern' => true, 'format' => true, 'multipleOf' => true,
            'minimum' => true, 'maximum' => true, 'exclusiveMinimum' => true, 'exclusiveMaximum' => true,
            'minLength' => true, 'maxLength' => true, 'minItems' => true, 'maxItems' => true,
            'minProperties' => true, 'maxProperties' => true,
            'formatMinimum' => true, 'formatMaximum' => true,
        ];
        foreach ($allOf as $condition) {
            if (!\is_array($condition) || \array_diff_key($condition, $typeSpecific) !== []) {
                return false;
            }
        }

        return true;
    }

    private function isRequired(\haddowg\JsonApi\Resource\Field\FieldInterface $field, bool $creating): bool
    {
        foreach ($field->constraints() as $constraint) {
            if ($constraint instanceof Required && $constraint->context()->appliesTo($creating)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively converts a string-keyed schema array into the `stdClass` tree
     * opis expects, leaving list arrays (e.g. `enum`, `required`) as JSON arrays.
     *
     * @param array<string, mixed> $schema
     */
    private function toObject(array $schema): object
    {
        $object = new \stdClass();
        foreach ($schema as $key => $value) {
            $object->{$key} = $this->convert($value);
        }

        return $object;
    }

    private function convert(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (\array_is_list($value)) {
            return \array_map(fn(mixed $item): mixed => $this->convert($item), $value);
        }

        /** @var array<string, mixed> $value */
        return $this->toObject($value);
    }
}
