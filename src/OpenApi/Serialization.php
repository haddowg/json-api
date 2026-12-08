<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * Shared serialization helpers for the OpenAPI 3.1 value objects.
 *
 * The OAS VOs serialize in two complementary forms (mirroring {@see Schema}):
 *
 *  - {@see toArray()} on each VO — the assertion-friendly nested-array form, which
 *    cannot distinguish an empty object `{}` from an empty list `[]` once flattened.
 *  - {@see toObject()} here — the JSON-faithful `stdClass` graph an encoder/validator
 *    consumes, where an **empty map** becomes an empty `stdClass` (a JSON object,
 *    never `[]`) and a **list** stays a JSON array. Nested {@see Schema} nodes and
 *    nested OAS VOs are converted recursively.
 *
 * Example values are the exception: {@see convertExample()} writes an empty array as `[]`,
 * as `json_encode()` does, and an empty object is an empty `stdClass`.
 *
 * VOs build their `toArray()` by **omitting absent/empty members** (so an empty
 * `[]`/`{}` is simply never present where the spec wants it omitted); where the
 * spec *requires* an object that may be empty (the `responses` map, `components`
 * sub-maps, `paths`), the VO emits an empty map and {@see toObject()} renders it as
 * `{}`, not `[]`.
 */
final class Serialization
{
    /**
     * Converts a VO-produced array to the JSON `stdClass` graph: an associative
     * (string-keyed, or empty) array becomes a `stdClass`; a list stays a JSON
     * array; nested {@see Schema}/VO instances and arrays recurse.
     *
     * @param array<array-key, mixed> $value
     */
    public static function toObject(array $value): \stdClass
    {
        $object = new \stdClass();
        foreach ($value as $key => $item) {
            $object->{$key} = self::convert($item);
        }

        return $object;
    }

    /**
     * Converts a single value to its JSON form.
     */
    public static function convert(mixed $value): mixed
    {
        if ($value instanceof Schema) {
            return $value->toJson();
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }

        if (\is_array($value)) {
            if (self::isList($value)) {
                return \array_map(static fn(mixed $item): mixed => self::convert($item), $value);
            }

            return self::toObject($value);
        }

        return $value;
    }

    /**
     * Converts an example value to its JSON form as `json_encode()` would read it: a list,
     * an empty one included, stays a JSON array and a string-keyed array becomes an object.
     * An example holds values rather than VO-produced maps, so its empty objects are the
     * empty `stdClass` instances whoever built it put there.
     */
    public static function convertExample(mixed $value): mixed
    {
        if ($value instanceof Schema) {
            return $value->toJson();
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }

        if ($value instanceof \stdClass) {
            $object = new \stdClass();
            foreach (\get_object_vars($value) as $key => $item) {
                $object->{$key} = self::convertExample($item);
            }

            return $object;
        }

        if (\is_array($value)) {
            if (\array_is_list($value)) {
                return \array_map(static fn(mixed $item): mixed => self::convertExample($item), $value);
            }

            $object = new \stdClass();
            foreach ($value as $key => $item) {
                $object->{$key} = self::convertExample($item);
            }

            return $object;
        }

        return $value;
    }

    /**
     * Whether an array should serialize as a JSON list. An empty array is treated
     * as a **map** (`{}`), because the VOs only ever emit an array where the spec
     * requires an object — an empty *list* member is omitted from `toArray()`
     * entirely, so it never reaches serialization.
     *
     * @param array<array-key, mixed> $value
     */
    private static function isList(array $value): bool
    {
        return $value !== [] && \array_is_list($value);
    }
}
