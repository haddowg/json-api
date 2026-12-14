<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Atomic Operations metadata that names the types a batch may write. A type left off the
 * list gets no atomic shapes, its writes put no error codes on the batch endpoint, and the
 * adapter refuses a batch naming it. Linking to it from a listed type is still allowed.
 */
interface DeclaresAtomicTypes extends AtomicOperationsMetadataInterface
{
    /**
     * The types a batch may target, or `null` for every type.
     *
     * @return list<string>|null
     */
    public function types(): ?array;
}
