<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Internal;

use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\Sequentially;

/**
 * Refuses a field or filter whose {@see In} constraints leave no value in common, or one of
 * which lists no value at all, since a write must pass every `In` that applies to it. A field is checked per write: a
 * whole-write `In` meets each scoped one, while an `onCreate()` and an `onUpdate()` `In`
 * never meet. A filter's constraints all apply together. The checked sets are the
 * top-level and {@see Sequentially} constraints, each {@see Each}'s items, and each
 * {@see AtLeastOneOf} alternative on its own. A `When` stays out.
 *
 * @internal
 */
final class DisjointInGuard
{
    /**
     * @param list<ConstraintInterface> $constraints
     *
     * @throws \LogicException when the `In` constraints applying to one write allow no value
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
     * @throws \LogicException when the filter's `In` constraints allow no value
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
     * Why the `In` constraints allow no value, keyed by what they constrain: the value
     * itself, or an item of it through {@see Each}.
     *
     * @param list<ConstraintInterface>  $constraints
     * @param \Closure(Context): bool     $applies
     *
     * @return array<string, string>
     */
    private static function conflicts(array $constraints, \Closure $applies, string $subject): array
    {
        $ins = [];
        $items = [];
        self::collect($constraints, $applies, $ins, $items);

        $conflicts = [];
        $reason = self::reason($ins);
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
     * @param list<ConstraintInterface> $items
     *
     * @param-out list<list<mixed>>           $ins
     * @param-out list<ConstraintInterface> $items
     */
    private static function collect(array $constraints, \Closure $applies, array &$ins, array &$items): void
    {
        foreach ($constraints as $constraint) {
            if (!$applies($constraint->context())) {
                continue;
            }
            if ($constraint instanceof In) {
                $ins[] = $constraint->values;
            } elseif ($constraint instanceof Sequentially) {
                self::collect($constraint->constraints, $applies, $ins, $items);
            } elseif ($constraint instanceof Each) {
                \array_push($items, ...$constraint->constraints);
            }
        }
    }

    /**
     * Why each {@see AtLeastOneOf} alternative whose own `In` constraints allow no value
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
                $items = [];
                self::collect([$alternative], $always, $ins, $items);
                $reason = self::reason($ins);
                if ($reason !== null) {
                    $found[] = $reason;
                }
            }
        }

        return $found;
    }

    /**
     * Why the `In` constraints allow no value: one listing none, or several sharing none.
     * `null` when some value passes them all.
     *
     * @param list<list<mixed>> $ins
     */
    private static function reason(array $ins): ?string
    {
        if (\in_array([], $ins, true)) {
            return 'in([]) allows none';
        }
        $disjoint = self::disjoint($ins);

        return $disjoint === null ? null : self::describe($disjoint);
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
