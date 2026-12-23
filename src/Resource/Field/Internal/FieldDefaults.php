<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field\Internal;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\DefaultedFieldInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\ValueTypes;

/**
 * Applies the defaults fields declare with `default()` to a create, and refuses the
 * declarations that could never hold.
 *
 * @internal
 */
final class FieldDefaults
{
    /**
     * The request attribute naming the attributes whose value in the body is the server's
     * default rather than one a caller who may not write them sent.
     */
    public const string SUPPLIED_ATTRIBUTE = '_jsonapi_supplied_defaults';

    /**
     * Whether the field, or a child nested in it, declares a default.
     */
    public static function declaredIn(FieldInterface $field): bool
    {
        if ($field instanceof DefaultedFieldInterface && $field->hasDefault()) {
            return true;
        }
        if ($field instanceof Obj || $field instanceof Map) {
            foreach ($field->children() as $child) {
                if (self::declaredIn($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @throws \LogicException when the field, or a child nested in it, declares a default
     */
    public static function refuseIn(FieldInterface $field, string $place): void
    {
        if (self::declaredIn($field)) {
            throw new \LogicException(\sprintf(
                'Field "%s" declares a default() in %s, where none applies: only an attribute a create leaves out takes one.',
                $field->name(),
                $place,
            ));
        }
    }

    /**
     * Whether a create sets the field to its default whatever the request sent, because
     * the caller may not write it.
     *
     * @phpstan-assert-if-true DefaultedFieldInterface $field
     */
    public static function overrides(FieldInterface $field, bool $creating, JsonApiRequestInterface $request): bool
    {
        return $creating
            && $field instanceof DefaultedFieldInterface
            && $field->hasDefault()
            && $field->isReadOnlyFor(true, $request);
    }

    /**
     * Whether the body's value for the field is its default, put there because the caller
     * may not write it ({@see SUPPLIED_ATTRIBUTE}).
     */
    public static function suppliedByServer(FieldInterface $field, JsonApiRequestInterface $request): bool
    {
        $names = $request->getAttribute(self::SUPPLIED_ATTRIBUTE);

        return \is_array($names) && \in_array($field->name(), $names, true);
    }

    /**
     * The field's default with the defaults of its children filled in.
     */
    public static function valueOf(DefaultedFieldInterface $field, ?JsonApiRequestInterface $request = null): mixed
    {
        return self::within($field, $field->defaultValue(), $request);
    }

    /**
     * The attributes a create writes: those sent, with each one left out taking its
     * default. A field the caller may not write is left as sent ({@see overrides()}).
     *
     * @param iterable<FieldInterface> $fields
     * @param array<array-key, mixed>  $values
     *
     * @return array<array-key, mixed>
     */
    public static function fill(iterable $fields, array $values, ?JsonApiRequestInterface $request = null): array
    {
        foreach ($fields as $field) {
            if ($request !== null && $field->isReadOnlyFor(true, $request)) {
                continue;
            }
            $name = $field->name();
            if (\array_key_exists($name, $values)) {
                $values[$name] = self::within($field, $values[$name], $request);
            } elseif ($field instanceof DefaultedFieldInterface && $field->hasDefault()) {
                $values[$name] = self::valueOf($field, $request);
            }
        }

        return $values;
    }

    /**
     * The default as the document shows it, each empty object kept an object.
     */
    public static function documented(DefaultedFieldInterface $field): mixed
    {
        return self::encodable($field, self::valueOf($field));
    }

    /**
     * Checks a declared default, and those of its children, against the JSON type and the
     * enumerated values the field takes on a create.
     *
     * @throws \LogicException when the default is one the field could not take
     */
    public static function check(FieldInterface $field, string $path): void
    {
        if ($field instanceof Obj || $field instanceof Map) {
            foreach ($field->children() as $child) {
                self::check($child, $path . '.' . $child->name());
            }
        }
        if (!$field instanceof DefaultedFieldInterface || !$field->hasDefault()) {
            return;
        }

        $value = self::valueOf($field);
        $type = ValueTypes::of($field);
        $problem = match (true) {
            $value !== null && $type !== null && !ValueTypes::matches($type, $value) => \sprintf('is %s where the field takes %s', self::describe($value), $type),
            $field instanceof OneOf && $value !== null && $field->variantOf($value) === null => 'matches none of its variants',
            default => null,
        };
        if ($problem === null) {
            $mismatch = ValueTypes::mismatchesOf($field, $value, '', true)[0] ?? null;
            $problem = match (true) {
                $mismatch === null => self::outsideEnum($field, $value),
                $mismatch->pointer === '' => 'is null, which the field does not take: declare it nullable()',
                default => \sprintf('holds %s at "%s" where the field takes %s', self::describe($mismatch->value), $mismatch->pointer, $mismatch->expected),
            };
        }
        if ($problem !== null) {
            throw new \LogicException(\sprintf('Field "%s" declares a default() that %s.', $path, $problem));
        }
    }

    /**
     * Replaces each backed enum case with its value, the form a request sends.
     */
    public static function wireForm(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            \is_array($value) => \array_map(self::wireForm(...), $value),
            default => $value,
        };
    }

    private static function within(FieldInterface $field, mixed $value, ?JsonApiRequestInterface $request): mixed
    {
        if (!\is_array($value) || !($field instanceof Obj || $field instanceof Map) || ($value !== [] && \array_is_list($value))) {
            return $value;
        }

        return self::fill($field->children(), $value, $request);
    }

    private static function encodable(FieldInterface $field, mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if ($field instanceof Union) {
            $field = $field->memberFor($value) ?? $field;
        }
        if ($field instanceof ArrayList) {
            $element = $field->element();

            return $element === null ? $value : \array_map(static fn(mixed $item): mixed => self::encodable($element, $item), $value);
        }
        $children = match (true) {
            $field instanceof Obj, $field instanceof Map => $field->children(),
            $field instanceof OneOf => $field->variantOf($value)?->children() ?? [],
            default => [],
        };
        foreach ($children as $child) {
            if (\array_key_exists($child->name(), $value)) {
                $value[$child->name()] = self::encodable($child, $value[$child->name()]);
            }
        }

        return $field instanceof Obj || $field instanceof Map || $field instanceof OneOf || $field instanceof ArrayHash
            ? JsonObject::of($value)
            : $value;
    }

    private static function outsideEnum(FieldInterface $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        foreach ($field->constraints() as $constraint) {
            if (!$constraint->context()->appliesTo(true)) {
                continue;
            }
            if ($constraint instanceof In && !\in_array($value, $constraint->values, true)) {
                return \sprintf('is %s, which is not one of the values it takes', self::describe($value));
            }
            if ($constraint instanceof Each && \is_array($value)) {
                foreach ($constraint->constraints as $inner) {
                    foreach ($value as $item) {
                        if ($inner instanceof In && !\in_array($item, $inner->values, true)) {
                            return \sprintf('holds %s, which is not one of the values its items take', self::describe($item));
                        }
                    }
                }
            }
        }

        return null;
    }

    private static function describe(mixed $value): string
    {
        return \is_scalar($value) ? (string) \json_encode($value) : \get_debug_type($value);
    }
}
