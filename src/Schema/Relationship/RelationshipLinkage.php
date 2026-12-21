<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Relationship;

/**
 * The linkage `data` a rendered to-many relationship carries when the host supplies
 * it OUT-OF-BAND — through the
 * {@see \haddowg\JsonApi\Serializer\RelationshipLinkageInterface} seam — rather than
 * core reading it off the parent model's backing property.
 *
 * Its motivating consumer is the first-page window: the host (which owns the data
 * layer) cuts a rendered to-many to its first page, ordered and narrowed by any
 * Relationship Queries `relatedQuery`, and would otherwise have to WRITE that page back onto the parent's
 * relation property so core reads it as the linkage. That destructive write
 * corrupts any SIBLING relation that shares the same backing property — core reads
 * every relation's linkage off its column, so a bystander renders the windowed
 * sibling's filtered page (and, under a lazy load-state predicate, flips to
 * "loaded"). Supplying the windowed page through this VO instead leaves the parent
 * property untouched, so a shared-property bystander renders its own membership.
 *
 * The carried `$data` is the related domain value(s) for the windowed relation —
 * the same shape {@see AbstractRelationship::setData()} accepts (a list/iterable of
 * related objects) — or a list of {@see IdentifiedMember} values, which render the
 * linkage without the objects, on any relation. A MorphToMany declared with
 * `identifiedBy()` takes only members. "No override" is signalled by the seam returning `null` (not by
 * this value object), so a returned `RelationshipLinkage` always renders a `data`
 * member — an empty-but-rendered page is a non-null instance carrying `[]`, which
 * renders `data: []` rather than being omitted.
 */
final readonly class RelationshipLinkage
{
    /**
     * @param mixed $data the related domain value(s) for the windowed relation (the
     *                     same shape {@see AbstractRelationship::setData()} accepts)
     */
    public function __construct(
        public mixed $data,
    ) {}
}
