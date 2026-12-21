<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The `storesAlternateKeys()` declaration of the polymorphic relation builders.
 *
 * @internal
 */
trait DeclaresStoredAlternateKeys
{
    private bool $storesAlternateKeys = false;

    /**
     * Says the relation's stored pairs hold each target's alternate key, the value its
     * `Id` reads, rather than its primary key.
     *
     * A stored `[type, id]` pair holds the target's primary key by default, so it works as
     * a polymorphic foreign key, and a data layer translates it to the wire id of a target
     * type whose `Id` reads an alternate key. With this declared, it renders the pair as it
     * is. It covers every way the relation reads pairs, and only affects targets whose type
     * has an alternate key, so those types and ones whose `Id` is the primary key can share
     * one pair column. Two alternate-key types stored in different forms on one relation
     * aren't supported. It needs the relation to read stored pairs, so declaring it on one
     * that doesn't fails the build.
     *
     * @return static
     */
    public function storesAlternateKeys(): static
    {
        $this->storesAlternateKeys = true;

        return $this;
    }

    private function guardStoredAlternateKeys(bool $storesPairs, string $relation): void
    {
        if ($this->storesAlternateKeys && !$storesPairs) {
            throw new \LogicException(\sprintf(
                '%s relation "%s" declares storesAlternateKeys(), but it reads no stored pairs. Declare how it identifies its targets first, or drop storesAlternateKeys().',
                $relation,
                $this->name,
            ));
        }
    }
}
