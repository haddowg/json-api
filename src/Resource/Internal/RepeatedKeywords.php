<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Internal;

/**
 * How a bound, `multipleOf`, `pattern` or `format` keyword a schema already holds meets the
 * same keyword from a later constraint, as the OpenAPI projector and the validation schema
 * compiler both merge them. A value passes every constraint, so the strictest bound wins,
 * two integer `multipleOf`s become their least common multiple, and any other pair keeps
 * both: the earlier one in place and the later one as an `allOf` condition.
 *
 * @internal
 */
final class RepeatedKeywords
{
    private const array LOWER = ['minimum' => true, 'exclusiveMinimum' => true, 'minLength' => true, 'minItems' => true, 'minProperties' => true];

    private const array UPPER = ['maximum' => true, 'exclusiveMaximum' => true, 'maxLength' => true, 'maxItems' => true, 'maxProperties' => true];

    private const array BOTH = ['multipleOf' => true, 'pattern' => true, 'format' => true];

    /**
     * The value each keyword in both `$earlier` and `$later` keeps on the schema, and the
     * single-keyword conditions that join its `allOf` because the two values cannot merge
     * into one. A keyword only one side holds, or one outside the bounds, `multipleOf`,
     * `pattern` and `format`, is left out of both.
     *
     * @param array<string, mixed> $earlier the keywords the schema held before the constraint
     * @param array<string, mixed> $later   the keywords the constraint set
     *
     * @return array{array<string, mixed>, list<array<string, mixed>>}
     */
    public static function meet(array $earlier, array $later): array
    {
        $keep = [];
        $conditions = [];
        foreach ($later as $keyword => $value) {
            if (!\array_key_exists($keyword, $earlier) || (!isset(self::LOWER[$keyword]) && !isset(self::UPPER[$keyword]) && !isset(self::BOTH[$keyword]))) {
                continue;
            }
            $prior = $earlier[$keyword];
            if ($prior === $value) {
                continue;
            }
            $numeric = (\is_int($prior) || \is_float($prior)) && (\is_int($value) || \is_float($value));
            if ($numeric && isset(self::LOWER[$keyword])) {
                $keep[$keyword] = \max($prior, $value);
            } elseif ($numeric && isset(self::UPPER[$keyword])) {
                $keep[$keyword] = \min($prior, $value);
            } elseif ($keyword === 'multipleOf' && \is_int($prior) && \is_int($value) && ($multiple = self::lcm($prior, $value)) !== null) {
                $keep[$keyword] = $multiple;
            } else {
                $keep[$keyword] = $prior;
                $conditions[] = [$keyword => $value];
            }
        }

        return [$keep, $conditions];
    }

    /**
     * The least common multiple of two positive integers, or `null` when it overflows.
     */
    private static function lcm(int $a, int $b): ?int
    {
        if ($a <= 0 || $b <= 0) {
            return null;
        }
        [$x, $y] = [$a, $b];
        while ($y !== 0) {
            [$x, $y] = [$y, $x % $y];
        }
        $factor = \intdiv($a, $x);

        return $factor > \intdiv(\PHP_INT_MAX, $b) ? null : $factor * $b;
    }
}
