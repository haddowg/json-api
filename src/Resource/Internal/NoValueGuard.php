<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Internal;

use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMax;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMin;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\Max;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MaxProperties;
use haddowg\JsonApi\Resource\Constraint\Min;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\MinProperties;
use haddowg\JsonApi\Resource\Constraint\Sequentially;

/**
 * Refuses a field or filter whose constraints allow no value: {@see In} constraints that
 * leave no value in common, one of which lists no value at all, or a lower bound above the
 * upper bound of the same kind, such as a `min()` above a `max()` or a `minLength()` above a
 * `maxLength()`, since a write must pass every constraint that applies to it. A field is
 * checked per write: a whole-write constraint meets each scoped one, while an `onCreate()`
 * and an `onUpdate()` one never meet. A filter's constraints all apply together. The checked sets are the
 * top-level and {@see Sequentially} constraints, each {@see Each}'s items, and each
 * {@see AtLeastOneOf} alternative on its own. A `When` stays out.
 *
 * @internal
 */
final class NoValueGuard
{
    /**
     * @param list<ConstraintInterface> $constraints
     *
     * @throws \LogicException when the constraints applying to one write allow no value
     */
    public static function field(string $name, array $constraints): void
    {
        $failures = [];
        $writes = [];
        foreach (['create' => true, 'update' => false] as $label => $creating) {
            $applies = static fn(Context $context): bool => $context->appliesTo($creating);
            foreach (self::conflicts($constraints, $applies, 'value') as $subject => $reason) {
                $writes[$subject][$label] = $reason;
            }
        }

        foreach ($writes as $subject => $byWrite) {
            if (isset($byWrite['create'], $byWrite['update']) && $byWrite['create'] === $byWrite['update']) {
                $failures[] = \sprintf('no %s on create and update: %s', $subject, $byWrite['create']);

                continue;
            }
            foreach ($byWrite as $label => $reason) {
                $failures[] = \sprintf('no %s on %s: %s', $subject, $label, $reason);
            }
        }

        foreach (self::alternatives($constraints) as $reason) {
            $failures[] = \sprintf('no value through an atLeastOneOf() alternative: %s', $reason);
        }

        if ($failures !== []) {
            $subject = $name === '' ? 'A union member' : \sprintf('Field "%s"', $name);

            throw new \LogicException(\sprintf('%s allows %s.', $subject, \implode('; ', $failures)));
        }
    }

    /**
     * @param list<ConstraintInterface> $constraints
     *
     * @throws \LogicException when the filter's constraints allow no value
     */
    public static function filter(string $key, array $constraints): void
    {
        $always = static fn(Context $context): bool => true;
        $failures = [];
        foreach (self::conflicts($constraints, $always, 'value') as $subject => $reason) {
            $failures[] = \sprintf('no %s: %s', $subject, $reason);
        }

        if ($failures !== []) {
            throw new \LogicException(\sprintf('Filter "%s" allows %s.', $key, \implode('; ', $failures)));
        }
    }

    /**
     * Why the constraints allow no value, keyed by what they constrain: the value itself, or
     * an item of it through {@see Each}.
     *
     * @param list<ConstraintInterface>  $constraints
     * @param \Closure(Context): bool     $applies
     *
     * @return array<string, string>
     */
    private static function conflicts(array $constraints, \Closure $applies, string $subject): array
    {
        $ins = [];
        $bounds = [];
        $items = [];
        self::collect($constraints, $applies, $ins, $bounds, $items);

        $conflicts = [];
        $reason = self::reason($ins, $bounds);
        if ($reason !== null) {
            $conflicts[$subject] = $reason;
        }
        if ($items !== []) {
            $conflicts += self::conflicts($items, $applies, 'item');
        }

        return $conflicts;
    }

    /**
     * @param list<ConstraintInterface> $constraints
     * @param \Closure(Context): bool    $applies
     * @param list<list<mixed>>           $ins
     * @param list<ConstraintInterface> $bounds
     * @param list<ConstraintInterface> $items
     *
     * @param-out list<list<mixed>>           $ins
     * @param-out list<ConstraintInterface> $bounds
     * @param-out list<ConstraintInterface> $items
     */
    private static function collect(array $constraints, \Closure $applies, array &$ins, array &$bounds, array &$items): void
    {
        foreach ($constraints as $constraint) {
            if (!$applies($constraint->context())) {
                continue;
            }
            if ($constraint instanceof In) {
                $ins[] = $constraint->values;
            } elseif (self::bound($constraint) !== null) {
                $bounds[] = $constraint;
            } elseif ($constraint instanceof Sequentially) {
                self::collect($constraint->constraints, $applies, $ins, $bounds, $items);
            } elseif ($constraint instanceof Each) {
                \array_push($items, ...$constraint->constraints);
            }
        }
    }

    /**
     * Why each {@see AtLeastOneOf} alternative whose own constraints allow no value
     * allows none, whatever their contexts, since the OpenAPI projector documents an
     * alternative whole.
     *
     * @param list<ConstraintInterface> $constraints
     *
     * @return list<string>
     */
    private static function alternatives(array $constraints): array
    {
        $always = static fn(Context $context): bool => true;
        $found = [];
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Sequentially || $constraint instanceof Each) {
                \array_push($found, ...self::alternatives($constraint->constraints));
            }
            if (!$constraint instanceof AtLeastOneOf) {
                continue;
            }
            foreach ($constraint->constraints as $alternative) {
                $ins = [];
                $bounds = [];
                $items = [];
                self::collect([$alternative], $always, $ins, $bounds, $items);
                $reason = self::reason($ins, $bounds);
                if ($reason !== null) {
                    $found[] = $reason;
                }
            }
        }

        return $found;
    }

    /**
     * Why the constraints allow no value: an `In` listing none, several sharing none, or a
     * lower bound above the upper bound of its kind. `null` when some value passes them all.
     *
     * @param list<list<mixed>>         $ins
     * @param list<ConstraintInterface> $bounds
     */
    private static function reason(array $ins, array $bounds): ?string
    {
        if (\in_array([], $ins, true)) {
            return 'in([]) allows none';
        }
        $disjoint = self::disjoint($ins);
        if ($disjoint !== null) {
            return self::describe($disjoint);
        }

        return self::emptyRange($bounds);
    }

    /**
     * Why the bounds of one kind leave no value: the strictest lower bound above the
     * strictest upper one, or equal to it when either excludes it. `null` when every kind
     * leaves some value.
     *
     * @param list<ConstraintInterface> $bounds
     */
    private static function emptyRange(array $bounds): ?string
    {
        /** @var array<string, array{lower?: array{int|float, bool, string}, upper?: array{int|float, bool, string}}> $kinds */
        $kinds = [];
        foreach ($bounds as $constraint) {
            $bound = self::bound($constraint);
            if ($bound === null) {
                continue;
            }
            [$kind, $side, $value, $exclusive, $label] = $bound;
            $current = $kinds[$kind][$side] ?? null;
            $stricter = $current === null
                || ($side === 'lower' ? $value > $current[0] : $value < $current[0])
                || ($value == $current[0] && $exclusive && !$current[1]);
            if ($stricter) {
                $kinds[$kind][$side] = [$value, $exclusive, $label];
            }
        }

        foreach ($kinds as $sides) {
            if (!isset($sides['lower'], $sides['upper'])) {
                continue;
            }
            [$low, $lowExclusive, $lowLabel] = $sides['lower'];
            [$high, $highExclusive, $highLabel] = $sides['upper'];
            if ($low > $high || ($low == $high && ($lowExclusive || $highExclusive))) {
                return \sprintf('%s and %s leave none', $lowLabel, $highLabel);
            }
        }

        return null;
    }

    /**
     * The kind, side, value, exclusivity and builder call of a bound constraint, or `null`
     * for any other constraint.
     *
     * @return array{string, 'lower'|'upper', int|float, bool, string}|null
     */
    private static function bound(ConstraintInterface $constraint): ?array
    {
        return match (true) {
            $constraint instanceof Min => ['value', 'lower', $constraint->value, false, \sprintf('min(%s)', $constraint->value)],
            $constraint instanceof ExclusiveMin => ['value', 'lower', $constraint->value, true, \sprintf('exclusiveMin(%s)', $constraint->value)],
            $constraint instanceof Max => ['value', 'upper', $constraint->value, false, \sprintf('max(%s)', $constraint->value)],
            $constraint instanceof ExclusiveMax => ['value', 'upper', $constraint->value, true, \sprintf('exclusiveMax(%s)', $constraint->value)],
            $constraint instanceof MinLength => ['length', 'lower', $constraint->value, false, \sprintf('minLength(%d)', $constraint->value)],
            $constraint instanceof MaxLength => ['length', 'upper', $constraint->value, false, \sprintf('maxLength(%d)', $constraint->value)],
            $constraint instanceof MinItems => ['items', 'lower', $constraint->value, false, \sprintf('minItems(%d)', $constraint->value)],
            $constraint instanceof MaxItems => ['items', 'upper', $constraint->value, false, \sprintf('maxItems(%d)', $constraint->value)],
            $constraint instanceof MinProperties => ['properties', 'lower', $constraint->value, false, \sprintf('minProperties(%d)', $constraint->value)],
            $constraint instanceof MaxProperties => ['properties', 'upper', $constraint->value, false, \sprintf('maxProperties(%d)', $constraint->value)],
            default => null,
        };
    }

    /**
     * The values of the `In` constraints that leave no value in common: the first pair sharing none,
     * else every one up to the one that empties what the earlier ones allowed. `null`
     * when some value passes them all.
     *
     * @param list<list<mixed>> $ins
     *
     * @return list<list<mixed>>|null
     */
    private static function disjoint(array $ins): ?array
    {
        if (\count($ins) < 2) {
            return null;
        }

        $allowed = $ins[0];
        foreach ($ins as $index => $in) {
            $allowed = \array_values(\array_filter($allowed, static fn(mixed $value): bool => \in_array($value, $in, true)));
            if ($allowed !== []) {
                continue;
            }
            for ($earlier = 0; $earlier < $index; ++$earlier) {
                if (!self::shareAny($ins[$earlier], $in)) {
                    return [$ins[$earlier], $in];
                }
            }

            return \array_slice($ins, 0, $index + 1);
        }

        return null;
    }

    /**
     * @param list<mixed> $a
     * @param list<mixed> $b
     */
    private static function shareAny(array $a, array $b): bool
    {
        foreach ($a as $value) {
            if (\in_array($value, $b, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<list<mixed>> $ins
     */
    private static function describe(array $ins): string
    {
        $lists = \array_map(
            static fn(array $values): string => \sprintf('in([%s])', \implode(', ', \array_map(self::scalar(...), $values))),
            $ins,
        );
        $last = \array_pop($lists);

        return \sprintf('%s and %s share none', \implode(', ', $lists), $last);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            \is_int($value), \is_float($value) => (string) $value,
            default => \get_debug_type($value),
        };
    }
}
