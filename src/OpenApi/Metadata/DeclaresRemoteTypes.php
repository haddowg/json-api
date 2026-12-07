<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

use haddowg\JsonApi\Remote\RemoteTypeDescriptor;

/**
 * Server metadata for a server that renders types another server owns. Each is described
 * by the descriptor the server registered it from with
 * {@see \haddowg\JsonApi\Server\Server::withRemoteType()}.
 *
 * The projector copies each remote type's components into the document stamped
 * `x-remote: <owner>`, projects relations to it as it projects relations to a related-only
 * type, and lets `included` and the `fields[<type>]` parameters reach it. It projects no
 * operation for it. The scope table reads each one's read scopes from its descriptor.
 *
 * A separate, opt-in contract rather than a method on {@see ServerMetadataInterface}, so an
 * existing implementation keeps compiling.
 */
interface DeclaresRemoteTypes extends ServerMetadataInterface
{
    /**
     * @return list<RemoteTypeDescriptor>
     */
    public function remoteTypes(): array;
}
