<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresRemoteTypes;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;

/**
 * The remote types a server's metadata declares ({@see DeclaresRemoteTypes}), and the
 * type metadata the include walk reads their relations from.
 *
 * @internal
 */
final class RemoteTypes
{
    /**
     * The server's remote type descriptors keyed by type, `[]` when it declares none.
     *
     * @return array<string, RemoteTypeDescriptor>
     */
    public static function of(ServerMetadataInterface $server): array
    {
        if (!$server instanceof DeclaresRemoteTypes) {
            return [];
        }

        $byType = [];
        foreach ($server->remoteTypes() as $descriptor) {
            $byType[$descriptor->type] ??= $descriptor;
        }

        return $byType;
    }

    /**
     * Type metadata for each remote type, keyed by type: no operations, no fields of its
     * own, and its descriptor's relations.
     *
     * @return array<string, TypeMetadataInterface>
     */
    public static function metadata(ServerMetadataInterface $server): array
    {
        return \array_map(static fn(RemoteTypeDescriptor $descriptor): TypeMetadataInterface => new RemoteTypeMetadata($descriptor), self::of($server));
    }
}
