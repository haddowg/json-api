<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Transformer;

use haddowg\JsonApi\Exception\InclusionDepthExceeded;
use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Exception\InclusionUnrecognized;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Internal\RegisteredResource;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Checks a request's `?include` paths without any data to render.
 *
 * {@see rootSafeguards()} applies the root-scoped safeguards (the allowed and
 * excluded include paths and the maximum include depth) that every resource document runs
 * before it renders. {@see validateTree()} walks the requested include tree
 * through the registry's resources and rejects a path that no declared relation
 * could ever satisfy, so an empty primary result gets the same `400` a non-empty
 * one does.
 *
 * @internal
 */
final class IncludePathGuard
{
    /**
     * Applies the allowed-include-paths whitelist, then the excluded include paths,
     * then the maximum include depth,
     * for a render rooted at `$primary`, and returns the normalised effective depth
     * cap (`null` = unlimited). `$primary` is `null` when the root has no single
     * serializer to judge, which leaves only the server default depth in force. A
     * {@see PolymorphicSerializer} primary is judged by {@see unionSafeguards()} over
     * its members when `$request` is given.
     *
     * @param list<string> $requestedPaths
     *
     * @throws InclusionNotAllowed    a path is outside the primary's whitelist or under an excluded path
     * @throws InclusionDepthExceeded a path is deeper than the effective cap
     */
    public static function rootSafeguards(array $requestedPaths, ?SerializerInterface $primary, ?int $serverDefaultDepth, ?JsonApiRequestInterface $request = null): ?int
    {
        if ($primary instanceof PolymorphicSerializer && $request !== null) {
            return self::unionSafeguards($requestedPaths, $primary->members(), $serverDefaultDepth, $request);
        }

        if ($primary instanceof IncludeControlsInterface) {
            $offending = self::outsideAllowed($requestedPaths, $primary->getAllowedIncludePaths());
            if ($offending !== []) {
                throw new InclusionNotAllowed($offending);
            }

            $offending = self::underExcluded($requestedPaths, $primary->getExcludedIncludePaths());
            if ($offending !== []) {
                throw new InclusionNotAllowed($offending);
            }
        }

        $override = $primary instanceof IncludeControlsInterface ? $primary->maxIncludeDepth() : null;
        $effective = self::normalisedDepth($override ?? $serverDefaultDepth);
        self::refuseTooDeep($requestedPaths, $effective);

        return $effective;
    }

    /**
     * The root safeguards of a render whose primary data may hold any of several
     * types (a polymorphic related collection or a mixed primary), applied for every
     * candidate type, `$candidates` holding each type's serializer. A type's allowed
     * and excluded include paths judge only the requested paths it could serve, those
     * whose first segment is a relation it declares as {@see validateTree()} reads it,
     * so one type's whitelist never refuses a path only another type has. A candidate
     * with no Resource to say what it declares judges every path. The effective depth
     * cap is the smallest of the candidates' caps, each its own override else the
     * server default, normalised so `<= 0` is unlimited. The order matches
     * {@see rootSafeguards()}: the whitelists, then the excluded paths, then the depth.
     *
     * @param list<string>              $requestedPaths
     * @param list<SerializerInterface> $candidates
     *
     * @throws InclusionNotAllowed
     * @throws InclusionDepthExceeded
     */
    public static function unionSafeguards(array $requestedPaths, array $candidates, ?int $serverDefaultDepth, JsonApiRequestInterface $request): ?int
    {
        $outsideAllowed = [];
        $underExcluded = [];
        $caps = [];
        foreach ($candidates as $candidate) {
            if (!$candidate instanceof IncludeControlsInterface) {
                $caps[] = self::normalisedDepth($serverDefaultDepth);

                continue;
            }

            $served = self::servedPaths($requestedPaths, $candidate, $request);

            \array_push($outsideAllowed, ...self::outsideAllowed($served, $candidate->getAllowedIncludePaths()));
            \array_push($underExcluded, ...self::underExcluded($served, $candidate->getExcludedIncludePaths()));
            $caps[] = self::normalisedDepth($candidate->maxIncludeDepth() ?? $serverDefaultDepth);
        }

        foreach ([$outsideAllowed, $underExcluded] as $offending) {
            if ($offending !== []) {
                throw new InclusionNotAllowed(\array_values(\array_intersect($requestedPaths, $offending)));
            }
        }

        $effective = $caps === [] ? self::normalisedDepth($serverDefaultDepth) : null;
        foreach ($caps as $cap) {
            if ($cap !== null && ($effective === null || $cap < $effective)) {
                $effective = $cap;
            }
        }
        self::refuseTooDeep($requestedPaths, $effective);

        return $effective;
    }

    /**
     * The root safeguards of the single target of a polymorphic to-one, held to its own
     * type's: its excluded include paths and depth cap judge every path, as when it is
     * fetched by itself, and its allowed include paths judge only the paths it could
     * serve, as {@see unionSafeguards()} reads them, so a path only another type of the
     * relation declares is never refused by the target's whitelist.
     *
     * @param list<string> $requestedPaths
     *
     * @throws InclusionNotAllowed
     * @throws InclusionDepthExceeded
     */
    public static function targetSafeguards(array $requestedPaths, IncludeControlsInterface&SerializerInterface $target, ?int $serverDefaultDepth, JsonApiRequestInterface $request): ?int
    {
        foreach ([
            self::outsideAllowed(self::servedPaths($requestedPaths, $target, $request), $target->getAllowedIncludePaths()),
            self::underExcluded($requestedPaths, $target->getExcludedIncludePaths()),
        ] as $offending) {
            if ($offending !== []) {
                throw new InclusionNotAllowed($offending);
            }
        }

        $effective = self::normalisedDepth($target->maxIncludeDepth() ?? $serverDefaultDepth);
        self::refuseTooDeep($requestedPaths, $effective);

        return $effective;
    }

    /**
     * The requested paths `$serializer` could serve: those whose first segment is a
     * relation its Resource declares, as {@see validateTree()} reads it. Every path when
     * it has no Resource to say.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function servedPaths(array $paths, SerializerInterface $serializer, JsonApiRequestInterface $request): array
    {
        $resource = RegisteredResource::of($serializer, null);
        if ($resource === null) {
            return $paths;
        }

        return \array_values(\array_filter(
            $paths,
            static fn(string $path): bool => self::declaredRelation($resource, $resource::$type, \explode('.', $path, 2)[0], $request) !== null,
        ));
    }

    /**
     * The paths a whitelist leaves out. A path is permitted when it is a listed path
     * or an ancestor of one: listing `posts.author` implies `posts` is traversable.
     *
     * @param list<string>      $paths
     * @param list<string>|null $allowed
     *
     * @return list<string>
     */
    private static function outsideAllowed(array $paths, ?array $allowed): array
    {
        if ($allowed === null) {
            return [];
        }

        return \array_values(\array_filter(
            $paths,
            static function (string $path) use ($allowed): bool {
                foreach ($allowed as $allowedPath) {
                    if ($allowedPath === $path || \str_starts_with($allowedPath, $path . '.')) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /**
     * The paths at or below an excluded path.
     *
     * @param list<string> $paths
     * @param list<string> $excluded
     *
     * @return list<string>
     */
    private static function underExcluded(array $paths, array $excluded): array
    {
        return \array_values(\array_filter(
            $paths,
            static function (string $path) use ($excluded): bool {
                foreach ($excluded as $excludedPath) {
                    if ($path === $excludedPath || \str_starts_with($path, $excludedPath . '.')) {
                        return true;
                    }
                }

                return false;
            },
        ));
    }

    private static function normalisedDepth(?int $depth): ?int
    {
        return $depth !== null && $depth <= 0 ? null : $depth;
    }

    /**
     * @param list<string> $paths
     *
     * @throws InclusionDepthExceeded
     */
    private static function refuseTooDeep(array $paths, ?int $cap): void
    {
        if ($cap === null) {
            return;
        }

        $tooDeep = \array_values(\array_filter(
            $paths,
            static fn(string $path): bool => \substr_count($path, '.') + 1 > $cap,
        ));
        if ($tooDeep !== []) {
            throw new InclusionDepthExceeded($tooDeep, $cap);
        }
    }

    /**
     * Walks the requested include tree from `$rootTypes` and rejects a segment
     * that no candidate type declares as a visible relationship
     * ({@see InclusionUnrecognized}), or that any candidate type declaring it
     * has made unconditionally non-includable ({@see InclusionNotAllowed}), so the
     * refusal never depends on which types a page holds.
     *
     * A segment through a polymorphic relation continues into the union of its
     * related types, so a nested segment is valid when any of them declares it. An
     * object of a type that does not declare it renders without it
     * ({@see unrecognizedInUnion()}).
     * The walk only judges types whose registered serializer is an
     * {@see AbstractResource} (the only kind with a relation inventory that needs
     * no domain object); below any other type it stops and leaves the path to the
     * render-time check. For the same reason a relation hidden or non-includable
     * only by a per-request predicate passes here and is judged per object while
     * rendering.
     *
     * @param list<string> $rootTypes
     *
     * @throws InclusionUnrecognized
     * @throws InclusionNotAllowed
     */
    public static function validateTree(
        JsonApiRequestInterface $request,
        array $rootTypes,
        SerializerResolverInterface $resolver,
    ): void {
        self::walk($request, '', $rootTypes, $resolver);
    }

    /**
     * The names in `$missing`, requested at a base path but absent from the object being
     * rendered there, that are still unrecognized for it. A name is forgiven when the
     * object sits below a polymorphic relation or in a mixed primary, its own type does
     * not declare the name, and another type of the union, `$members`, does, as
     * {@see validateTree()} judges it. A name its own type declares but hides from this
     * object by a per-request predicate, or an object with no Resource to judge, stays
     * unrecognized.
     *
     * @param list<string>              $missing
     * @param list<SerializerInterface> $members the serializers of every type the object may have
     *
     * @return list<string>
     */
    public static function unrecognizedInUnion(
        array $missing,
        JsonApiRequestInterface $request,
        ?AbstractResource $own,
        string $ownType,
        array $members,
    ): array {
        if ($own === null || $members === []) {
            return $missing;
        }

        return \array_values(\array_filter(
            $missing,
            static function (string $name) use ($request, $own, $ownType, $members): bool {
                if (self::declaredRelation($own, $ownType, $name, $request) !== null) {
                    return true;
                }

                foreach ($members as $member) {
                    if (!$member instanceof AbstractResource || $member::$type === $ownType) {
                        continue;
                    }

                    if (self::declaredRelation($member, $member::$type, $name, $request) !== null) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /**
     * The relation `$name` of `$resource`, registered as `$type`, when this request
     * could render it, so `?include` may name it. A write-only relation never
     * renders, so it is as unknown to `?include` as a hidden one. Mirroring
     * {@see AbstractResource::getRelationships()}, a sparse-by-default relation
     * renders only when `fields[type]` names it. A relation hidden only by a
     * per-request predicate still counts, since judging that needs the object.
     */
    private static function declaredRelation(AbstractResource $resource, string $type, string $name, JsonApiRequestInterface $request): ?RelationInterface
    {
        $relation = $resource->relationNamed($name);
        if ($relation === null || $relation->isWriteOnlyFor($request)) {
            return null;
        }

        if ($relation->isSparseByDefault() && !\in_array($name, $request->getIncludedFields($type), true)) {
            return null;
        }

        return $relation;
    }

    /**
     * @param list<string> $types
     */
    private static function walk(
        JsonApiRequestInterface $request,
        string $basePath,
        array $types,
        SerializerResolverInterface $resolver,
    ): void {
        $names = $request->getIncludedRelationships($basePath);
        if ($names === []) {
            return;
        }

        $resources = [];
        foreach ($types as $type) {
            if (!$resolver->hasSerializerFor($type)) {
                return;
            }

            $serializer = $resolver->serializerFor($type);
            if (!$serializer instanceof AbstractResource) {
                return;
            }

            $resources[$type] = $serializer;
        }

        if ($resources === []) {
            return;
        }

        $unrecognized = [];
        $notAllowed = [];
        /** @var list<array{string, list<string>}> $next */
        $next = [];

        foreach ($names as $name) {
            $declared = false;
            $includable = true;
            $relatedTypes = [];

            foreach ($resources as $type => $resource) {
                $relation = self::declaredRelation($resource, $type, $name, $request);
                if ($relation === null) {
                    continue;
                }

                $declared = true;
                if (!$relation->isIncludable()) {
                    $includable = false;
                }

                foreach ($relation->relatedTypes() as $relatedType) {
                    $relatedTypes[$relatedType] = true;
                }
            }

            $path = ($basePath !== '' ? $basePath . '.' : '') . $name;

            if (!$declared) {
                $unrecognized[] = $path;
            } elseif (!$includable) {
                $notAllowed[] = $path;
            } else {
                $next[] = [$path, \array_keys($relatedTypes)];
            }
        }

        if ($unrecognized !== []) {
            throw new InclusionUnrecognized($unrecognized);
        }

        if ($notAllowed !== []) {
            throw new InclusionNotAllowed($notAllowed);
        }

        foreach ($next as [$path, $relatedTypes]) {
            if ($relatedTypes !== []) {
                self::walk($request, $path, $relatedTypes, $resolver);
            }
        }
    }
}
