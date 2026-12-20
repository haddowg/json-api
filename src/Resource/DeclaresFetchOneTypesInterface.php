<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource;

/**
 * A {@see SerializerResolverInterface} that also says which types serve a fetch-one
 * route, the URL a resource's by-convention `self` link names. The transformer reads it
 * off a rendered resource's injected resolver, then off the server the response renders
 * against, and renders no resource `self` for a type either says serves none. The type's
 * relationship links and any `getLinks()` link still render.
 *
 * The {@see \haddowg\JsonApi\Server\Server} and its registry implement it. A resolver that
 * decorates the registry should implement it too and delegate. A resolver that doesn't
 * implement it leaves every `self` link as it was.
 */
interface DeclaresFetchOneTypesInterface
{
    /**
     * Whether the JSON:API type `$type` serves a fetch-one route.
     */
    public function servesFetchOne(string $type): bool;
}
