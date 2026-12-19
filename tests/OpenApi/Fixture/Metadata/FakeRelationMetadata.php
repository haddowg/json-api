<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresAlwaysCounted;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecatedRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDroppedFilterDefaults;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresFixedMembership;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifiedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifierMeta;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresPolymorphicRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDefaultSort;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationExampleId;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;

/**
 * An in-core {@see RelationMetadataInterface} fixture — a plain value carrier so the
 * projector tests need no Symfony.
 */
final class FakeRelationMetadata implements RelationMetadataInterface, \haddowg\JsonApi\OpenApi\Metadata\DeclaresDetachmentRefusal, \haddowg\JsonApi\OpenApi\Metadata\DeclaresLinkageResolution, DeclaresDeprecatedRelation, DeclaresRelationExampleId, DeclaresAlwaysCounted, DeclaresPolymorphicRelation, DeclaresIdentifiedMembers, \haddowg\JsonApi\OpenApi\Metadata\DeclaresQueriedMembers, DeclaresIdentifierMeta, DeclaresRelationDefaultSort, DeclaresFixedMembership, \haddowg\JsonApi\OpenApi\Metadata\DeclaresMemberMoveRefusal, DeclaresDroppedFilterDefaults, \haddowg\JsonApi\OpenApi\Metadata\DeclaresOpenRelationMeta, \haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription
{
    /**
     * @param list<string>          $relatedTypes
     * @param list<FilterInterface> $filters
     * @param list<SortInterface>   $sorts
     * @param list<string>          $relatedIncludablePaths
     * @param list<FieldInterface>  $pivotFields
     * @param list<FieldInterface>  $identifierMetaFields
     * @param list<SortDirective>   $defaultSort
     * @param list<string>          $droppedFilterDefaults
     */
    public function __construct(
        private readonly string $name,
        private readonly array $relatedTypes,
        private readonly bool $toMany,
        private readonly ?string $description = null,
        private readonly bool $includable = true,
        private readonly bool $relatedEndpoint = true,
        private readonly bool $relationshipEndpoint = true,
        private readonly bool $allowsReplace = true,
        private readonly bool $allowsAdd = true,
        private readonly bool $allowsRemove = true,
        private readonly bool $countable = false,
        private readonly ?Schema $pageSchema = null,
        private readonly array $filters = [],
        private readonly array $sorts = [],
        private readonly array $relatedIncludablePaths = [],
        private readonly string|bool|null $securityRead = null,
        private readonly string|bool|null $securityMutate = null,
        private readonly array $pivotFields = [],
        private readonly ?string $exampleId = null,
        private readonly bool $alwaysCounts = false,
        private readonly bool $polymorphic = false,
        private readonly bool $identifiesMembers = false,
        private readonly bool $deprecated = false,
        private readonly array $identifierMetaFields = [],
        private readonly array $defaultSort = [],
        private readonly bool $fixesMembership = false,
        private readonly bool $dropsAllFilterDefaults = false,
        private readonly array $droppedFilterDefaults = [],
        private readonly bool $canRefuseDetachment = true,
        private readonly bool $canMissLinkage = true,
        private readonly ?\haddowg\JsonApi\Resource\Field\AdditionalProperties $pivotAdditional = null,
        private readonly ?\haddowg\JsonApi\Resource\Field\AdditionalProperties $identifierMetaAdditional = null,
        private readonly bool $queried = false,
        private readonly bool $canRefuseMemberMove = false,
        private readonly ?string $writeDescription = null,
    ) {}

    public function writeDescription(): ?string
    {
        return $this->writeDescription;
    }

    public function canRefuseMemberMove(): bool
    {
        return $this->canRefuseMemberMove;
    }

    public function isQueried(): bool
    {
        return $this->queried;
    }

    public function pivotAdditionalProperties(): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $this->pivotAdditional;
    }

    public function identifierMetaAdditionalProperties(): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $this->identifierMetaAdditional;
    }

    public function canRefuseDetachment(): bool
    {
        return $this->canRefuseDetachment;
    }

    public function canMissLinkage(): bool
    {
        return $this->canMissLinkage;
    }

    public function dropsAllFilterDefaults(): bool
    {
        return $this->dropsAllFilterDefaults;
    }

    public function droppedFilterDefaults(): array
    {
        return $this->droppedFilterDefaults;
    }

    public function defaultSort(): array
    {
        return $this->defaultSort;
    }

    public function fixesMembership(): bool
    {
        return $this->fixesMembership;
    }

    public function identifierMetaFields(): array
    {
        return $this->identifierMetaFields;
    }

    public function isDeprecated(): bool
    {
        return $this->deprecated;
    }

    /**
     * A polymorphic to-many whose members are stored `[type, id]` pairs, a `MorphToMany`
     * declared with `identifiedBy()`.
     *
     * @param non-empty-list<string> $relatedTypes
     */
    public static function identifiedMorphToMany(string $name, array $relatedTypes, bool $countable = false, ?Schema $pageSchema = null): self
    {
        return new self($name, $relatedTypes, true, countable: $countable, pageSchema: $pageSchema, polymorphic: true, identifiesMembers: true);
    }

    public function storesIdentifiers(): bool
    {
        return $this->identifiesMembers;
    }

    /**
     * A polymorphic relation, which a `MorphTo` or `MorphToMany` is however many types it lists.
     *
     * @param non-empty-list<string> $relatedTypes
     */
    public static function morph(string $name, array $relatedTypes, bool $toMany = false): self
    {
        return new self($name, $relatedTypes, $toMany, polymorphic: true);
    }

    public function isPolymorphic(): bool
    {
        return $this->polymorphic || \count($this->relatedTypes) > 1;
    }

    public function exampleId(): ?string
    {
        return $this->exampleId;
    }

    public function alwaysCounts(): bool
    {
        return $this->alwaysCounts;
    }

    /**
     * @param list<string> $relatedTypes
     */
    public static function toOne(string $name, array $relatedTypes, ?string $description = null): self
    {
        return new self($name, $relatedTypes, false, $description);
    }

    /**
     * @param list<string>         $relatedTypes
     * @param list<FieldInterface> $pivotFields a pivot-backed (belongsToMany) relation's per-edge fields
     */
    public static function toMany(string $name, array $relatedTypes, ?string $description = null, array $pivotFields = []): self
    {
        return new self($name, $relatedTypes, true, $description, countable: true, pivotFields: $pivotFields);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function relatedTypes(): array
    {
        return $this->relatedTypes;
    }

    public function isToMany(): bool
    {
        return $this->toMany;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function isIncludable(): bool
    {
        return $this->includable;
    }

    public function exposesRelatedEndpoint(): bool
    {
        return $this->relatedEndpoint;
    }

    public function exposesRelationshipEndpoint(): bool
    {
        return $this->relationshipEndpoint;
    }

    public function allowsReplace(): bool
    {
        return $this->allowsReplace;
    }

    public function allowsAdd(): bool
    {
        return $this->allowsAdd;
    }

    public function allowsRemove(): bool
    {
        return $this->allowsRemove;
    }

    public function isCountable(): bool
    {
        return $this->countable;
    }

    public function securityRead(): string|bool|null
    {
        return $this->securityRead;
    }

    public function securityMutate(): string|bool|null
    {
        return $this->securityMutate;
    }

    public function pageSchema(): ?Schema
    {
        return $this->pageSchema;
    }

    public function filters(): array
    {
        return $this->filters;
    }

    public function sorts(): array
    {
        return $this->sorts;
    }

    public function relatedIncludablePaths(): array
    {
        return $this->relatedIncludablePaths;
    }

    public function pivotFields(): array
    {
        return $this->pivotFields;
    }
}
