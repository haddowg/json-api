<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Transformer;

use haddowg\JsonApi\Resource\DeclaresFetchOneTypesInterface;
use haddowg\JsonApi\Resource\SerializerResolverAwareInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * @internal
 */
final class FetchOneType
{
    /**
     * Whether `$type`, rendered by `$serializer`, serves a fetch-one route according to
     * the resolver injected into the serializer and the server's `$resolver`. It does
     * unless one of them says otherwise.
     */
    public static function serves(SerializerInterface $serializer, string $type, ?SerializerResolverInterface $resolver = null): bool
    {
        $own = $serializer instanceof SerializerResolverAwareInterface ? $serializer->serializerResolver() : null;
        foreach ([$own, $resolver] as $candidate) {
            if ($candidate instanceof DeclaresFetchOneTypesInterface && !$candidate->servesFetchOne($type)) {
                return false;
            }
        }

        return true;
    }
}
