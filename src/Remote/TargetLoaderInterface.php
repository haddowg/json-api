<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * Loads the targets of a remote resource's relations that its owner's response didn't
 * include, by type and id, through each type's own data provider.
 *
 * {@see RemoteSerializer} asks it once per owner response, relation and related type,
 * for every id that response links to there, and only when the request includes the
 * relation. A target of a local type comes from the local provider, which is how an
 * include path that leaves the owner and comes back loads. A target of a remote type
 * comes from the remote provider.
 *
 * Inject one with {@see \haddowg\JsonApi\Server\Server::withRemoteTargetLoader()}. With
 * none, a target missing from the owner's response renders as linkage only.
 */
interface TargetLoaderInterface
{
    /**
     * The objects of `$type` with the ids `$ids`, keyed by id. An id it can't load, or the
     * caller may not read, is left out, and its linkage renders without an included
     * resource.
     *
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array;
}
