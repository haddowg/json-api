<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Internal;

use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\Sequentially;

/**
 * The constraints a schema is built from, as the OpenAPI projector and the validation
 * schema compiler both read them: those that apply, with each {@see Sequentially} spread in
 * its place and every {@see Each} joined into one at the first one's place. A value passes
 * all of them, so a later `each()` narrows the items an earlier one described instead of
 * replacing them, and the first backed enum among the items is the one a write hydrates
 * each item to.
 *
 * @internal
 */
final class MergedConstraints
{
    /**
     * @param iterable<ConstraintInterface> $constraints
     * @param \Closure(Context): bool       $applies
     *
     * @return list<ConstraintInterface>
     */
    public static function of(iterable $constraints, \Closure $applies): array
    {
        $merged = [];
        $items = [];
        $each = null;
        self::walk($constraints, $applies, $merged, $items, $each);

        if ($each !== null) {
            $merged[$each] = new Each($items);
        }

        return \array_values($merged);
    }

    /**
     * @param iterable<ConstraintInterface> $constraints
     * @param \Closure(Context): bool       $applies
     * @param list<ConstraintInterface>     $merged
     * @param list<ConstraintInterface>     $items
     *
     * @param-out list<ConstraintInterface> $merged
     * @param-out list<ConstraintInterface> $items
     */
    private static function walk(iterable $constraints, \Closure $applies, array &$merged, array &$items, ?int &$each): void
    {
        foreach ($constraints as $constraint) {
            if (!$applies($constraint->context())) {
                continue;
            }
            if ($constraint instanceof Sequentially) {
                self::walk($constraint->constraints, $applies, $merged, $items, $each);
            } elseif ($constraint instanceof Each) {
                if ($each === null) {
                    $each = \count($merged);
                    $merged[] = $constraint;
                }
                \array_push($items, ...$constraint->constraints);
            } else {
                $merged[] = $constraint;
            }
        }
    }
}
