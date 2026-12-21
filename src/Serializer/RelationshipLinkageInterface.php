<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Serializer;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;

/**
 * Storage-aware resolver that supplies a rendered to-many relation's linkage `data`
 * OUT-OF-BAND — so core renders the supplied page rather than reading the linkage
 * off the parent model's backing property.
 *
 * Its motivating consumer is the first-page window: the host cuts a rendered to-many
 * to its first page, ordered and narrowed by any Relationship Queries `relatedQuery`,
 * and supplies that page here, keyed per (parent model, relation), INSTEAD of writing it back onto the
 * parent property. The write-back is destructive — core reads every relation's
 * linkage off its backing column, so a windowed relation's filtered page would
 * overwrite the column a SIBLING relation sharing it also reads, leaking the
 * windowed page onto a relation the client never addressed (and, under a lazy
 * load-state predicate, flipping it to "loaded" so it emits a `data` member the lazy
 * default would have omitted). Supplying the page through this seam leaves the
 * column untouched, so a shared-column bystander renders its own membership.
 *
 * Consulted for any to-many relation whose linkage data renders (included, or
 * {@see RelationInterface::emitsDataOnlyWhenLoaded()} is false), a polymorphic
 * {@see \haddowg\JsonApi\Resource\Field\MorphToMany} included. A MorphToMany is never
 * windowed, since its members span types with no shared sort or filter, but a host can
 * still supply its members here, for example narrowed to the rows each member type's
 * provider admits. For a MorphToMany declared with `identifiedBy()` the supplied `data`
 * lists {@see \haddowg\JsonApi\Schema\Relationship\IdentifiedMember} values, which
 * replace its stored pairs. Any other relation takes either its related objects or such
 * members, which render its linkage by type and id without the objects, for example
 * from a projection of the related type's id column, as a list or any other iterable.
 * Where core needs an object, for `included`, an `identifierMeta()` resolver or a
 * serializer that reads its identifier meta off the object, it uses the member's target,
 * else the related object on the parent with the same type and id, and refuses a member
 * it finds none for. A relation with pivot fields renders each member's `meta.pivot`
 * from its row; see {@see \haddowg\JsonApi\Schema\Relationship\IdentifiedMember}. When it returns a
 * non-null {@see RelationshipLinkage}, that data is used as the relationship's
 * linkage (eagerly, always emitting a `data` member); when it returns `null` the
 * relation falls back to reading the value off the parent as before. Core ships no
 * implementation: with none injected (standalone library) linkage is always read off
 * the model, exactly as before this seam existed.
 *
 * Injected through the {@see \haddowg\JsonApi\Resource\SerializerResolverInterface},
 * mirroring {@see RelationshipPaginationInterface} / {@see RelationshipCountInterface}
 * / {@see RelationshipLoadStateInterface}. An implementation that also implements
 * {@see ToOneRelationshipLinkageInterface} supplies to-one targets too.
 */
interface RelationshipLinkageInterface
{
    /**
     * Returns the out-of-band linkage `data` for `$relation` on `$model`, or `null`
     * when this resolver supplies none for the (parent, relation) — in which case
     * core reads the linkage off the parent model's backing property as before.
     *
     * The `$relation` carries the cardinality ({@see RelationInterface::isToMany()})
     * and backing column; the `$request` carries the per-relationship sort/filter via
     * {@see JsonApiRequestInterface::getRelatedQuery()}.
     */
    public function linkageForRelationship(
        mixed $model,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
    ): ?RelationshipLinkage;
}
