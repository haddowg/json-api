<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Document;

use haddowg\JsonApi\Exception\InclusionDepthExceeded;
use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Exception\RelationshipCountNotAllowed;
use haddowg\JsonApi\Resource\Internal\RegisteredResource;
use haddowg\JsonApi\Serializer\CountableControlsInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Transformer\IncludePathGuard;
use haddowg\JsonApi\Transformer\ResourceDocumentTransformation;

/**
 * Base for resource documents. Stateless: the per-pass request, primary object
 * and additional meta are carried on the {@see ResourceDocumentTransformation}
 * and passed to {@see getData()} / {@see getRelationshipData()} directly.
 *
 * @internal
 */
abstract class AbstractResourceDocument implements ResourceDocumentInterface
{
    /**
     * Resolves the effective maximum include depth for a render rooted at
     * `$primary`, applying the root-scoped include safeguards up front:
     *
     *  - Capability C (allowed include paths): if the primary serializer is
     *    {@see IncludeControlsInterface} and declares a non-null whitelist, every
     *    requested path must be a listed path or an ancestor of one (a listed deep
     *    path implies its intermediates), else {@see InclusionNotAllowed}.
     *  - Capability B (max include depth): the effective cap is the primary's
     *    per-resource override (if any) else the server default carried on the
     *    transformation, normalised so `<= 0` means unlimited (null); any
     *    requested path deeper than the cap is an {@see InclusionDepthExceeded}.
     *
     * Returns the normalised effective cap so the caller can set it on the root
     * {@see \haddowg\JsonApi\Transformer\ResourceTransformation} for the recursion
     * guard. (Capability A — per-relation includability — is enforced per-level
     * inside the transformer, not here.)
     */
    protected function resolveEffectiveMaxIncludeDepth(
        ResourceDocumentTransformation $transformation,
        SerializerInterface $primary,
    ): ?int {
        $this->validateCountedRelationships($transformation, $primary);

        $target = $this->polymorphicTarget($primary, $transformation);
        if ($target !== null) {
            return IncludePathGuard::targetSafeguards(
                $transformation->request->getIncludePaths(),
                $target,
                $transformation->maxIncludeDepth,
                $transformation->request,
            );
        }

        return IncludePathGuard::rootSafeguards(
            $transformation->request->getIncludePaths(),
            $primary,
            $transformation->maxIncludeDepth,
            $transformation->request,
        );
    }

    /**
     * The Resource of a single resource of a mixed primary, such as the target of a
     * polymorphic to-one, which is held to its own type's safeguards; `null` for any
     * other primary, a mixed collection taking the safeguards of every member type.
     */
    private function polymorphicTarget(SerializerInterface $primary, ResourceDocumentTransformation $transformation): ?\haddowg\JsonApi\Resource\AbstractResource
    {
        if (!$primary instanceof PolymorphicSerializer || $this instanceof AbstractCollectionDocument || !\is_object($transformation->object)) {
            return null;
        }

        $type = $primary->getType($transformation->object);
        foreach ($primary->members() as $member) {
            $resource = RegisteredResource::of($member, null);
            if ($resource !== null && $resource::$type === $type) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * Validates the request's flat `?withCount` against the primary resource's
     * countable targets, up front (root-scoped, like the include allow-list).
     *
     * The reserved `_self_` token (the primary collection's total) is split out and
     * validated against the resource-level
     * {@see \haddowg\JsonApi\Serializer\CountableSelfInterface::isCountable()}: a
     * `?withCount=_self_` against a serializer that is not
     * {@see CountableSelfInterface} — or whose {@see CountableSelfInterface::isCountable()}
     * is `false` — is rejected. The remaining (relation) names are validated against
     * the resource's declared countable relationships: a name the primary serializer
     * does not declare countable — because it is not
     * {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::countable()}, or it is
     * to-one — is rejected. Either offence raises {@see RelationshipCountNotAllowed}
     * (400).
     *
     * On a mixed-type primary (a {@see PolymorphicSerializer}) a name is countable when
     * any of its member types counts it; each member renders its own count and a
     * member whose type lacks the relation renders none.
     *
     * A serializer that is not {@see CountableControlsInterface} declares no countable
     * relationships, and one that is not {@see CountableSelfInterface} is not
     * `_self_`-countable, so any `?withCount` against a bare serializer is rejected —
     * counting is opt-in. An empty `?withCount` (or none) is a no-op.
     */
    private function validateCountedRelationships(
        ResourceDocumentTransformation $transformation,
        SerializerInterface $primary,
    ): void {
        $requested = $transformation->request->getCountedRelationships();
        if ($requested === []) {
            return;
        }

        $offending = [];

        $selfRequested = \in_array(\haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN, $requested, true);
        if ($selfRequested) {
            // A related-collection render supplies the owning relation's `countable()`
            // as the override, so `_self_` is gated by the *relation* (whose endpoint
            // this is), not the related resource that happens to be the primary
            // serializer. Absent an override, `_self_` is gated by the primary
            // serializer's own resource-level countability.
            $selfCountable = $transformation->countableSelfOverride
                ?? ($primary instanceof \haddowg\JsonApi\Serializer\CountableSelfInterface && $primary->isCountable());
            if ($selfCountable === false) {
                $offending[] = \haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN;
            }
        }

        $relationNames = \array_values(\array_filter(
            $requested,
            static fn(string $name): bool => $name !== \haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN,
        ));

        $countable = $this->countableRelationships($primary, $transformation, $this->primaryType($primary, $transformation));

        $offending = [...$offending, ...\array_values(\array_diff($relationNames, $countable))];
        if ($offending !== []) {
            throw new RelationshipCountNotAllowed($offending);
        }
    }

    /**
     * The relationship names `$serializer` can count for this request. A mixed-type
     * serializer can count a name when any of its member types can, each member
     * applying its own write-only exclusion.
     *
     * @return list<string>
     */
    private function countableRelationships(SerializerInterface $serializer, ResourceDocumentTransformation $transformation, ?string $type = null): array
    {
        if ($serializer instanceof PolymorphicSerializer) {
            $names = [];
            foreach ($serializer->members() as $member) {
                \array_push($names, ...$this->countableRelationships($member, $transformation));
            }

            return \array_values(\array_unique($names));
        }

        $countable = $serializer instanceof CountableControlsInterface
            ? $serializer->getCountableRelationships($transformation->object)
            : [];
        // A relation write-only for this request renders no relationship object to
        // carry a count, so it is not countable here either.
        $resource = RegisteredResource::of($serializer, $type, $transformation->resolver);
        if ($resource !== null) {
            $countable = \array_values(\array_filter(
                $countable,
                static fn(string $name): bool => $resource->relationNamed($name)?->isWriteOnlyFor($transformation->request) !== true,
            ));
        }

        return $countable;
    }

    /**
     * The serializers of every type a mixed primary's members may have, or `null` for
     * a primary of one type.
     *
     * @internal
     *
     * @return (\Closure(): list<SerializerInterface>)|null
     */
    protected static function unionMembers(SerializerInterface $primary): ?\Closure
    {
        return $primary instanceof PolymorphicSerializer ? static fn(): array => $primary->members() : null;
    }

    /**
     * The type of the primary data, so a decorated primary serializer still finds its
     * Resource: read off the single resource or the first member of a collection held in
     * an array, else the type dispatch recorded from the operation, which an empty or
     * lazily read collection relies on.
     */
    private function primaryType(SerializerInterface $primary, ResourceDocumentTransformation $transformation): ?string
    {
        $object = $transformation->object;
        if ($this instanceof AbstractCollectionDocument) {
            $object = \is_array($object) && $object !== [] ? $object[\array_key_first($object)] : null;
        }

        if ($primary instanceof PolymorphicSerializer) {
            return null;
        }

        return \is_object($object) ? $primary->getType($object) : $transformation->primaryType;
    }
}
