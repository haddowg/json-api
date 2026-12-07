<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * A relation that says whether its remote targets' ids are checked before its linkage
 * renders ({@see AbstractRelationBuilder::admitsLinkage()}). Core carries the flag; the
 * host's remote provider acts on it.
 */
interface AdmitsLinkageInterface
{
    public function admitsLinkage(): bool;
}
