<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The immutable snapshot of a relation's declared configuration, produced by an
 * {@see AbstractRelationBuilder} at {@see AbstractRelationBuilder::build()} time and
 * carried by the readonly {@see AbstractRelationValue} value object — the relation
 * parallel of {@see FieldState}.
 *
 * It keeps the relation builder → value-object handover in one place: the builder
 * accumulates the mutable relationship-shaping state, snapshots it into this DTO,
 * and the value object reads its {@see RelationInterface} accessors straight off the
 * snapshot. Relation types that carry extra state (a {@see BelongsToMany}'s pivot
 * fields) add their own promoted readonly properties alongside it. Internal
 * plumbing — never part of the authoring or consumption surface.
 *
 * @internal
 */
final readonly class RelationState
{
    /**
     * @param list<string>                                                                                              $relatedTypes         the allowed related resource type(s)
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null                              $cannotReplaceWhen    model + request predicate prohibiting replacement
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null                              $cannotRemoveWhen     model + request predicate prohibiting removal
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null                              $cannotAddWhen        model + request predicate prohibiting addition
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null                              $cannotBeIncludedWhen model + request predicate prohibiting inclusion
     * @param \Closure(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): bool|null                              $cannotChangeMembershipWhen model + request predicate prohibiting a change of members
     * @param (\Closure(mixed, mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface): array<string, mixed>)|null     $identifierMetaResolver parent-aware per-identifier meta resolver
     * @param list<FieldInterface>                                                                                      $identifierMetaFields the declared members the identifier meta resolver produces
     * @param list<\haddowg\JsonApi\Resource\Filter\FilterInterface|\haddowg\JsonApi\Resource\Filter\FilterBuilderInterface> $relationFilters extra filters scoped to the related-collection endpoint
     * @param list<\haddowg\JsonApi\Resource\Sort\SortInterface>                                                        $relationSorts        extra sorts scoped to the related-collection endpoint
     * @param list<\haddowg\JsonApi\Resource\Sort\SortDirective>                                                       $defaultSort          the members' read order when a request names no sort
     * @param string|null                                                                                               $positionField        the stored integer field holding each member's position
     * @param list<string>                                                                                              $droppedFilterDefaults the filter keys whose related-type default the relation drops
     * @param string|null                                                                                               $foreignKey           the related type's field or to-one relation holding the parent's id
     * @param bool                                                                                                      $foreignKeyIsMorph    whether the foreign key must name a MorphTo, as MorphMany and MorphOne declare it
     * @param bool                                                                                                      $exampleEmpty         whether generated examples show the linkage empty
     * @param string|null                                                                                               $identifierMetaComponent the schema component the declared identifier meta projects as
     * @param string|null                                                                                               $writeDescription     the description shown where the relation is written
     */
    public function __construct(
        public array $relatedTypes = [],
        public ?string $inverseType = null,
        public ?string $uriFieldName = null,
        public bool $includesLinks = true,
        public bool $dataOnlyWhenLoaded = true,
        public bool $allowsReplace = true,
        public bool $allowsRemove = true,
        public bool $exposesRelatedEndpoint = true,
        public bool $exposesRelationshipEndpoint = true,
        public bool $allowsAdd = true,
        public bool $isIncludable = true,
        public ?\Closure $cannotReplaceWhen = null,
        public ?\Closure $cannotRemoveWhen = null,
        public ?\Closure $cannotAddWhen = null,
        public ?\Closure $cannotBeIncludedWhen = null,
        public string|bool|null $securityRead = null,
        public string|bool|null $securityMutate = null,
        public bool $isCountable = false,
        public ?\Closure $identifierMetaResolver = null,
        public ?\haddowg\JsonApi\Pagination\PaginatorInterface $relationPaginator = null,
        public bool $paginationDisabled = false,
        public array $relationFilters = [],
        public array $relationSorts = [],
        public ?string $exampleId = null,
        public array $identifierMetaFields = [],
        public array $defaultSort = [],
        public ?string $positionField = null,
        public bool $allowsMembershipChange = true,
        public ?\Closure $cannotChangeMembershipWhen = null,
        public bool $dropsAllFilterDefaults = false,
        public array $droppedFilterDefaults = [],
        public ?string $foreignKey = null,
        public ?AdditionalProperties $identifierMetaAdditional = null,
        public ?AdditionalProperties $pivotAdditional = null,
        public bool $foreignKeyIsMorph = false,
        public bool $exampleEmpty = false,
        public ?string $identifierMetaComponent = null,
        public ?string $writeDescription = null,
    ) {}

    /**
     * A copy with `$changes` over this state's properties.
     *
     * @param array<string, mixed> $changes keyed by property name
     */
    public function with(array $changes): self
    {
        // @phpstan-ignore argument.type
        return new self(...[...\get_object_vars($this), ...$changes]);
    }
}
