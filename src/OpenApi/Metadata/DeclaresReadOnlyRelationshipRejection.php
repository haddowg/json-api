<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Server metadata that says whether the server rejects a read-only relationship sent in
 * a create or update body, so the document catalogues the `RELATIONSHIP_WRITE_PROHIBITED`
 * code it can then raise.
 *
 * A separate, opt-in contract rather than a method on {@see ServerMetadataInterface},
 * the same shape as {@see DeclaresReadOnlyAttributeRejection}. Metadata that doesn't
 * implement it describes a server that ignores such relationships, which is the default.
 */
interface DeclaresReadOnlyRelationshipRejection extends ServerMetadataInterface
{
    /**
     * Mirrors {@see \haddowg\JsonApi\Server\Server::withReadOnlyRelationshipsRejected()}.
     */
    public function rejectsReadOnlyRelationships(): bool;
}
