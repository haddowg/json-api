<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * A {@see \haddowg\JsonApi\Resource\SerializerResolverInterface} that also hands out the
 * {@see TargetLoaderInterface} a {@see RemoteSerializer} loads missing targets through.
 * The {@see \haddowg\JsonApi\Server\Server} and its registry implement it; a resolver
 * decorating the registry should implement it too and delegate.
 */
interface ProvidesTargetLoaderInterface
{
    public function targetLoader(): ?TargetLoaderInterface;
}
