<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecatedRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDetachmentRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresFixedMembership;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifiedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifierMeta;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresLinkageResolution;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresMemberMoveRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresPolymorphicRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresQueriedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDataWithholding;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDefaultSort;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationExampleId;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationUriFieldName;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresWriteOnlyRelation;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\Nullable;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Constraint\When;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ConditionalFieldInterface;
use haddowg\JsonApi\Resource\Field\ConditionalRelationInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\GuardedRelationInterface;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * Reads the optional facts a relation's metadata may declare through the opt-in
 * `Declares*` interfaces, so the component, path and link projections agree on them.
 *
 * @internal
 */
final class RelationFacts
{
    /**
     * How a relationship object of a {@see queriesMembers()} relation reads.
     */
    public const string ENDPOINT_ONLY_LINKAGE = 'It renders no `data`: its linkage is read from its relationship endpoint.';

    /**
     * How a relationship object of a {@see pagesLinkageData()} relation reads.
     */
    public const string FIRST_PAGE_LINKAGE = 'Its `data`, when present, is the first page of the relationship\'s members in the order its related endpoint serves them, its `links` reach the other pages, and a countable relation\'s `meta.total` is the member count when that page is counted.';

    /**
     * How a relationship object of a {@see pagesLinkageData()} relation that
     * {@see alwaysRendersData()} reads.
     */
    public const string RENDERED_FIRST_PAGE_LINKAGE = 'Its `data` is the first page of the relationship\'s members in the order its related endpoint serves them, its `links` reach the other pages, and a countable relation\'s `meta.total` is the member count when that page is counted.';

    /**
     * The segment the relation's related and relationship paths are keyed by.
     */
    public static function uriFieldName(RelationMetadataInterface $relation): string
    {
        return $relation instanceof DeclaresRelationUriFieldName ? $relation->uriFieldName() : $relation->name();
    }

    /**
     * Whether the relation is unconditionally write-only.
     */
    public static function isWriteOnly(RelationMetadataInterface $relation): bool
    {
        return $relation instanceof DeclaresWriteOnlyRelation && $relation->isWriteOnly();
    }

    /**
     * Whether a create may not set the relation: its relation field among the type's
     * fields is unconditionally read-only on create. A relation read-only only by a
     * request predicate stays settable, so the document describes the superset, as it
     * does for an attribute.
     */
    public static function isReadOnlyOnCreate(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return self::field($type, $relation)?->isReadOnly(true) ?? false;
    }

    /**
     * Whether an update never writes the relation from its body: its relation field among
     * the type's fields is unconditionally read-only on update. A relation read-only only
     * by a request predicate is written for the callers the predicate lets through.
     */
    public static function isReadOnlyOnUpdate(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return self::field($type, $relation)?->isReadOnly(false) ?? false;
    }

    /**
     * Whether an update's body may clear the relation but not re-point it: a to-one that
     * refuses replacement, still allows removal, and takes `null` on update. An update
     * gates a to-one sent as `null` as a removal, so `cannotReplace()` does not refuse it.
     */
    public static function isClearOnlyOnUpdate(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return !$relation->isToMany()
            && !$relation->allowsReplace()
            && $relation->allowsRemove()
            && !self::isReadOnlyOnUpdate($type, $relation)
            && !self::refusesNull($type, $relation, false);
    }

    /**
     * Whether some to-one of a type on `$server` exposing updates {@see isClearOnlyOnUpdate()},
     * which shapes its update request as {@see GeneratorContract::CLEAR_ONLY_LINKAGE} describes.
     */
    public static function anyClearOnlyOnUpdate(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (!\in_array(Metadata\OperationType::Update, $type->operations(), true)) {
                continue;
            }
            foreach ($type->relations() as $relation) {
                if (self::isClearOnlyOnUpdate($type, $relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an update's body may re-point the relation but never clear it: a to-one
     * that allows replacement and refuses removal outright. A removal refused only by a
     * predicate still takes `null` from the callers the predicate lets through.
     */
    public static function refusesClearingOnUpdate(RelationMetadataInterface $relation): bool
    {
        return !$relation->isToMany() && $relation->allowsReplace() && !$relation->allowsRemove();
    }

    /**
     * Whether an update's body may carry the relation's linkage: its replacement is
     * permitted, or it {@see isClearOnlyOnUpdate()}.
     */
    public static function isSettableOnUpdate(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return $relation->allowsReplace() || self::isClearOnlyOnUpdate($type, $relation);
    }

    /**
     * The relation's definition among the type's fields, or `null` when the type declares
     * no field of that name.
     */
    public static function field(TypeMetadataInterface $type, RelationMetadataInterface $relation): ?RelationInterface
    {
        foreach ($type->fields() as $field) {
            if ($field instanceof RelationInterface && $field->name() === $relation->name()) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Whether the relation lets a relationship mutation in `$mode` through: never when its
     * metadata refuses the mode outright, conditionally when its definition gates the mode
     * on a predicate or when no definition says, and always otherwise.
     *
     * `$embedded` asks about linkage sent in an update's body. A relation read-only for
     * the request is skipped there before the guard, so a `readOnly(when:)` predicate
     * refuses nothing and only the guard's own predicate counts
     * ({@see GuardedRelationInterface}).
     */
    public static function mutation(TypeMetadataInterface $type, RelationMetadataInterface $relation, Mode $mode, bool $embedded = false): MutationPermission
    {
        $allows = match ($mode) {
            Mode::Replace => $relation->allowsReplace(),
            Mode::Add => $relation->allowsAdd(),
            Mode::Remove => $relation->allowsRemove(),
        };
        if (!$allows) {
            return MutationPermission::Never;
        }

        $field = self::field($type, $relation);
        if ($embedded && $field instanceof GuardedRelationInterface) {
            return $field->hasGuardPredicate($mode) ? MutationPermission::Conditional : MutationPermission::Allowed;
        }

        return $field instanceof ConditionalRelationInterface && !$field->hasMutationPredicate($mode)
            ? MutationPermission::Allowed
            : MutationPermission::Conditional;
    }

    /**
     * Whether the data layer can refuse to detach one of the relation's members
     * ({@see DeclaresDetachmentRefusal}); `true` when the metadata does not say.
     */
    public static function canRefuseDetachment(RelationMetadataInterface $relation): bool
    {
        return !$relation instanceof DeclaresDetachmentRefusal || $relation->canRefuseDetachment();
    }

    /**
     * Whether linkage a create sends for the relation can name a resource the data layer
     * cannot find ({@see DeclaresLinkageResolution}); `true` when the metadata does not say.
     */
    public static function canMissLinkage(RelationMetadataInterface $relation): bool
    {
        return !$relation instanceof DeclaresLinkageResolution || $relation->canMissLinkage();
    }

    /**
     * Whether a read of the relation's related or relationship endpoint can find the
     * relation absent for the caller and answer `RELATIONSHIP_NOT_EXISTS`: its definition
     * hides it or makes it write-only by a predicate, a relationship read renders it only
     * when `fields[<type>]` names it, or no definition says.
     */
    public static function canBeAbsentFromRead(TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $linkage): bool
    {
        $field = self::field($type, $relation);
        if (!$field instanceof ConditionalFieldInterface) {
            return true;
        }

        return $field->hasHiddenPredicate() || $field->hasWriteOnlyPredicate() || ($linkage && $field->isSparseByDefault());
    }

    /**
     * Whether an `include` path through the relation can be refused with
     * `INCLUSION_NOT_ALLOWED`: it cannot be included, its definition gates inclusion on a
     * predicate, or no definition says. A write-only relation is unknown to `include`, so
     * it never is.
     */
    public static function canRefuseInclusion(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        if (self::isWriteOnly($relation)) {
            return false;
        }
        if (!$relation->isIncludable()) {
            return true;
        }
        $field = self::field($type, $relation);

        return !$field instanceof ConditionalRelationInterface || $field->hasInclusionPredicate();
    }

    /**
     * Whether the relation's definition declares that generated examples show its linkage
     * empty (`exampleNull()` on a to-one, `exampleEmpty()` on a to-many).
     */
    public static function exemplifiesEmpty(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        $field = self::field($type, $relation);

        return $field instanceof AbstractRelationValue && $field->exemplifiesEmptyLinkage();
    }

    /**
     * The linkage a relation declaring {@see exemplifiesEmpty()} shows: `[]` for a to-many
     * and `null` for a to-one.
     *
     * @return list<never>|null
     */
    public static function emptyLinkage(RelationMetadataInterface $relation): ?array
    {
        return $relation->isToMany() ? [] : null;
    }

    /**
     * Whether the relation is a to-one its definition declares `guaranteed()`, so a read
     * renders its linkage as an identifier and never `null`. The author vouches that no
     * caller is refused the target; the projection does not weigh a security layer that
     * could withhold it.
     */
    public static function guaranteesLinkage(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        if ($relation->isToMany()) {
            return false;
        }
        $field = self::field($type, $relation);

        return $field instanceof AbstractRelationValue && $field->guaranteesLinkage();
    }

    /**
     * Whether some to-one of some type on `$server` {@see guaranteesLinkage()}.
     */
    public static function anyGuaranteesLinkage(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::guaranteesLinkage($type, $relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The schema component a relation's declared identifier meta projects as: the name its
     * `identifierMeta()` gives, or `null` when it keeps its own `<Type><Relation>IdentifierMeta`.
     * A pivot-backed relation's identifier meta lists its `pivot` too, so it always keeps its own.
     */
    public static function identifierMetaComponent(TypeMetadataInterface $type, RelationMetadataInterface $relation): ?string
    {
        if (self::hasPivot($relation)) {
            return null;
        }
        $field = self::field($type, $relation);

        return $field instanceof AbstractRelationValue ? $field->identifierMetaComponent() : null;
    }

    /**
     * Whether every response linkage identifier of the relation carries its `meta`: a
     * declared identifier meta member that a read always renders is `required()` or
     * `guaranteed()`, so the resolver promises it on every member.
     */
    public static function requiresIdentifierMeta(RelationMetadataInterface $relation): bool
    {
        foreach (self::identifierMetaFields($relation) as $field) {
            if ($field->isHidden() || $field->isWriteOnly() || $field->hasConditionalReadVisibility()) {
                continue;
            }
            if ($field instanceof AbstractFieldValue && $field->readValueGuarantee() === true) {
                return true;
            }
            foreach ($field->constraints() as $constraint) {
                if ($constraint instanceof Required) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some relation of some type on `$server` {@see requiresIdentifierMeta()}.
     */
    public static function anyRequiresIdentifierMeta(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::requiresIdentifierMeta($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some relation of some type on `$server` projects its identifier meta as a named
     * component ({@see identifierMetaComponent()}).
     */
    public static function anyNamesIdentifierMeta(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::hasIdentifierMeta($relation) && self::identifierMetaComponent($type, $relation) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a write's linkage for the relation differs from what a read renders, so its
     * create and update bodies take `<Type><Rel>WriteRelationship` and its relationship
     * mutations `<Type><Rel>RelationshipRequest` instead of the read shapes: it has a pivot
     * ({@see hasPivot()}), it is a to-one whose read never renders `null` while a write
     * may still send it ({@see guaranteesLinkage()}), or its read identifiers require a
     * `meta` no write carries ({@see requiresIdentifierMeta()}).
     */
    public static function splitsWriteLinkage(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return self::hasPivot($relation) || self::guaranteesLinkage($type, $relation) || self::requiresIdentifierMeta($relation);
    }

    /**
     * The text shown where the relation is written: its declared write description, else
     * its description, else `null`.
     */
    public static function writeDescription(RelationMetadataInterface $relation): ?string
    {
        $written = $relation instanceof DeclaresRelationWriteDescription ? $relation->writeDescription() : null;
        $description = $written !== null && $written !== '' ? $written : $relation->description();

        return $description !== null && $description !== '' ? $description : null;
    }

    /**
     * Whether an addition to the relation updates the pivot values of a member it already
     * holds: it has a pivot, a stored pivot field an update may write, and no
     * `fillUsing()` closure owning the write.
     */
    public static function addUpdatesPivot(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        if (!self::hasPivot($relation)) {
            return false;
        }
        $field = self::field($type, $relation);
        if ($field instanceof HookedRelationInterface && $field->fillsValue()) {
            return false;
        }
        foreach ($relation->pivotFields() as $pivotField) {
            if (!$pivotField->isHidden() && !$pivotField->isReadOnly(false) && !BelongsToMany::isComputedPivotField($pivotField)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the relation is declared deprecated.
     */
    public static function isDeprecated(RelationMetadataInterface $relation): bool
    {
        return $relation instanceof DeclaresDeprecatedRelation && $relation->isDeprecated();
    }

    /**
     * Whether the relation is projected as a union of its related types: it lists more
     * than one, or its metadata declares it polymorphic however many it lists.
     */
    public static function isPolymorphic(RelationMetadataInterface $relation): bool
    {
        return \count($relation->relatedTypes()) > 1
            || ($relation instanceof DeclaresPolymorphicRelation && $relation->isPolymorphic());
    }

    /**
     * Whether the relation is a to-many whose members are stored `[type, id]` pairs, so its
     * relationship endpoint pages them.
     */
    public static function identifiesMembers(RelationMetadataInterface $relation): bool
    {
        return $relation->isToMany() && $relation instanceof DeclaresIdentifiedMembers && $relation->storesIdentifiers();
    }

    /**
     * Whether the relation reads its pages through a closure, so its linkage renders only
     * on its own endpoints and never as `data` in a parent's document
     * ({@see DeclaresQueriedMembers}).
     */
    public static function queriesMembers(RelationMetadataInterface $relation): bool
    {
        return self::identifiesMembers($relation) && $relation instanceof DeclaresQueriedMembers && $relation->isQueried();
    }

    /**
     * Whether the relation's relationship object carries `data` wherever a parent's
     * document renders it. Only a to-many is asked, since a to-one's object is read as
     * possibly lacking `data` anyway. Its definition must render the linkage eagerly
     * (`withData()`, or a `MorphToMany` identified by stored pairs), or render no links,
     * which never defers the linkage. A relation that renders links must also be one no
     * caller can be refused ({@see DeclaresRelationDataWithholding}), because a refused
     * relationship keeps its links and drops `data`. One with no links is left out whole.
     */
    public static function alwaysRendersData(ServerMetadataInterface $server, TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        if (!$relation->isToMany() || self::isWriteOnly($relation) || self::queriesMembers($relation)) {
            return false;
        }

        $field = self::field($type, $relation);
        if ($field === null || !$field->isToMany()) {
            return false;
        }
        if (!$field->includesLinks()) {
            return true;
        }

        return !$field->emitsDataOnlyWhenLoaded()
            && $server instanceof DeclaresRelationDataWithholding
            && !$server->canWithholdRelationData($type, $relation);
    }

    /**
     * Whether some relation of some type on `$server` {@see alwaysRendersData()}.
     */
    public static function anyAlwaysRendersData(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::alwaysRendersData($server, $type, $relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the relation is polymorphic by declaration with a single related type, the
     * one shape a count of its types would mistake for a monomorphic relation.
     */
    public static function isSingleTargetPolymorphic(RelationMetadataInterface $relation): bool
    {
        return \count($relation->relatedTypes()) === 1 && self::isPolymorphic($relation);
    }

    /**
     * The single related type of a monomorphic relation, or `null` for a polymorphic one
     * or one declaring no related types.
     */
    public static function monomorphicType(RelationMetadataInterface $relation): ?string
    {
        $types = $relation->relatedTypes();

        return \count($types) === 1 && !self::isPolymorphic($relation) ? $types[0] : null;
    }

    /**
     * Whether every write in the context must send the relation: an unconditional
     * {@see Required} applying to it. A `Required` inside a `When` applies to some
     * requests only, so it does not count, as for an attribute.
     */
    public static function isRequired(TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $creating): bool
    {
        foreach (self::field($type, $relation)?->constraints() ?? [] as $constraint) {
            if ($constraint instanceof Required && $constraint->context()->appliesTo($creating)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `minItems()` / `maxItems()` a to-many relation's field declares for a create or
     * update, read from the relation field of the same name among the type's fields. Only
     * a write setting the whole membership takes them: an addition or a removal carries a
     * delta. A relation required in the context takes at least one member, as a required
     * list attribute does.
     *
     * @return array{min: int|null, max: int|null}
     */
    public static function itemBounds(TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $creating): array
    {
        $bounds = ['min' => null, 'max' => null];
        if (!$relation->isToMany()) {
            return $bounds;
        }

        foreach ($type->fields() as $field) {
            if (!$field instanceof RelationInterface || $field->name() !== $relation->name()) {
                continue;
            }
            foreach ($field->constraints() as $constraint) {
                if (!$constraint->context()->appliesTo($creating)) {
                    continue;
                }
                if ($constraint instanceof Required) {
                    $bounds['min'] = \max($bounds['min'] ?? 0, 1);
                } elseif ($constraint instanceof MinItems) {
                    $bounds['min'] = \max($bounds['min'] ?? 0, $constraint->value);
                } elseif ($constraint instanceof MaxItems) {
                    $bounds['max'] = $bounds['max'] === null ? $constraint->value : \min($bounds['max'], $constraint->value);
                }
            }
        }

        return $bounds;
    }

    /**
     * Whether a write in the context may not send the relation's to-one linkage as `null`:
     * the relation is required there and declares no `nullable()` that could apply, even
     * inside a `When`, which admits `null` for some requests.
     */
    public static function refusesNull(TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $creating): bool
    {
        if ($relation->isToMany() || !self::isRequired($type, $relation, $creating)) {
            return false;
        }

        foreach (self::field($type, $relation)?->constraints() ?? [] as $constraint) {
            if (!$constraint->context()->appliesTo($creating)) {
                continue;
            }
            if ($constraint instanceof Nullable) {
                return false;
            }
            if ($constraint instanceof When) {
                foreach ($constraint->constraints as $inner) {
                    if ($inner instanceof Nullable && $inner->context()->appliesTo($creating)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * What a write in the context narrows the relation's shared linkage `data` to, beside
     * the relationship object it references: a to-many's {@see itemBounds()}, or `object`
     * for a to-one that {@see refusesNull()} or that an update may never clear
     * ({@see refusesClearingOnUpdate()}), or `null` for one an update may only clear
     * ({@see isClearOnlyOnUpdate()}). Empty when the write takes the shared shape.
     */
    public static function writeLinkageNarrowing(TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $creating): Schema
    {
        if (!$creating && self::isClearOnlyOnUpdate($type, $relation)) {
            return Schema::ofType('null');
        }
        if (self::refusesNull($type, $relation, $creating) || (!$creating && self::refusesClearingOnUpdate($relation))) {
            return Schema::ofType('object');
        }

        return self::withItemBounds(Schema::create(), $type, $relation, $creating);
    }

    /**
     * `$linkage` carrying the relation's {@see itemBounds()} for the write.
     */
    public static function withItemBounds(Schema $linkage, TypeMetadataInterface $type, RelationMetadataInterface $relation, bool $creating): Schema
    {
        ['min' => $min, 'max' => $max] = self::itemBounds($type, $relation, $creating);
        if ($min !== null) {
            $linkage = $linkage->withMinItems($min);
        }

        return $max === null ? $linkage : $linkage->withMaxItems($max);
    }

    /**
     * Whether the relation's linkage carries a typed `meta.pivot`, and so has separate
     * response and request shapes: a monomorphic relation declaring pivot fields, or a
     * polymorphic to-many whose members are identified by the link rows those fields
     * live on.
     */
    public static function hasPivot(RelationMetadataInterface $relation): bool
    {
        return $relation->pivotFields() !== [] && (self::monomorphicType($relation) !== null || self::identifiesMembers($relation));
    }

    /**
     * Whether some relation of a type `$server` describes reaches `$type` through a pivot,
     * so a related endpoint may render a `$type` resource object with its link's `pivot`.
     */
    public static function isPivotTarget(ServerMetadataInterface $server, string $type): bool
    {
        foreach ($server->types() as $owner) {
            foreach ($owner->relations() as $relation) {
                if (self::hasPivot($relation) && \in_array($type, $relation->relatedTypes(), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the relation is a polymorphic to-many identified by stored pairs whose link
     * rows it filters, sorts or renders pivot values from, so its relationship endpoint
     * takes `filter` and `sort` parameters over them and its identifiers carry a typed
     * `meta.pivot`.
     */
    public static function queriesLinkRows(RelationMetadataInterface $relation): bool
    {
        return self::identifiesMembers($relation)
            && self::monomorphicType($relation) === null
            && ($relation->pivotFields() !== [] || $relation->filters() !== [] || $relation->sorts() !== []);
    }

    /**
     * The members the relation declares its identifier meta resolver adds to each linkage
     * identifier's `meta` ({@see DeclaresIdentifierMeta}), empty when it declares none.
     *
     * @return list<FieldInterface>
     */
    public static function identifierMetaFields(RelationMetadataInterface $relation): array
    {
        return $relation instanceof DeclaresIdentifierMeta ? $relation->identifierMetaFields() : [];
    }

    /**
     * Whether the relation's response linkage carries a typed identifier `meta` of its own
     * declared members.
     */
    public static function hasIdentifierMeta(RelationMetadataInterface $relation): bool
    {
        return self::identifierMetaFields($relation) !== [] || self::identifierMetaAdditional($relation) !== null;
    }

    /**
     * The entry that opens the relation's identifier meta, or `null` when it is closed.
     */
    public static function identifierMetaAdditional(RelationMetadataInterface $relation): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $relation instanceof Metadata\DeclaresOpenRelationMeta ? $relation->identifierMetaAdditionalProperties() : null;
    }

    /**
     * The entry that opens the relation's `meta.pivot`, or `null` when it is closed.
     */
    public static function pivotAdditional(RelationMetadataInterface $relation): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $relation instanceof Metadata\DeclaresOpenRelationMeta ? $relation->pivotAdditionalProperties() : null;
    }

    /**
     * The `sort` tokens of the relation's declared default order, a leading `-` marking a
     * descending key, or `[]` when it declares none
     * ({@see DeclaresRelationDefaultSort}).
     *
     * @return list<string>
     */
    public static function defaultSort(RelationMetadataInterface $relation): array
    {
        if (!$relation instanceof DeclaresRelationDefaultSort) {
            return [];
        }

        return \array_map(
            static fn(\haddowg\JsonApi\Resource\Sort\SortDirective $directive): string => ($directive->descending ? '-' : '') . $directive->sort->key(),
            $relation->defaultSort(),
        );
    }

    /**
     * Whether a relationship object's linkage `data` is the first page of its members:
     * a paginated to-many with an endpoint its page links can address. Wherever its
     * `data` renders, included or declared `withData()`, it holds that page.
     */
    public static function pagesLinkageData(RelationMetadataInterface $relation): bool
    {
        return $relation->isToMany()
            && $relation->pageSchema() !== null
            && ($relation->exposesRelationshipEndpoint() || $relation->exposesRelatedEndpoint());
    }

    /**
     * The example of the relation's relationship object: `{data: {type, id}}` for a
     * to-one and `{data: [{type, id}]}` for a to-many, of its first related type. The id
     * is the one the operation examples show, the relation's
     * {@see DeclaresRelationExampleId::exampleId()}, else that type's `Id` example. `null` when neither gives
     * an id, and for a pivot-backed relation or one declaring identifier meta, whose
     * identifiers carry a `meta` this example has no values for:
     * {@see ExampleDocumentBuilder::relationshipObject()} builds those.
     *
     * @param array<string, TypeMetadataInterface> $byType
     *
     * @return array{data: array{type: string, id: string}|list<array{type: string, id: string}>}|null
     */
    public static function relationshipExample(RelationMetadataInterface $relation, array $byType): ?array
    {
        $type = $relation->relatedTypes()[0] ?? null;
        if ($type === null || self::hasPivot($relation) || self::hasIdentifierMeta($relation)) {
            return null;
        }

        $id = self::exampleId($relation, $byType[$type] ?? null);
        if ($id === null) {
            return null;
        }

        $identifier = ['type' => $type, 'id' => $id];

        return ['data' => $relation->isToMany() ? [$identifier] : $identifier];
    }

    /**
     * The id a relation's examples show for its related resource: the id example the
     * relation declares ({@see self::declaredExampleId()}), else `$related`'s `Id` example.
     * `null` when neither gives one.
     */
    public static function exampleId(RelationMetadataInterface $relation, ?TypeMetadataInterface $related): ?string
    {
        return self::declaredExampleId($relation)
            ?? ($related === null ? null : ExampleDocumentBuilder::idExample($related));
    }

    /**
     * The id example the relation declares for its linkage
     * ({@see DeclaresRelationExampleId::exampleId()}), which wins over the related type's
     * `Id` example. `null` when it declares none or an empty one.
     */
    public static function declaredExampleId(RelationMetadataInterface $relation): ?string
    {
        $id = $relation instanceof DeclaresRelationExampleId ? $relation->exampleId() : null;

        return $id === '' ? null : $id;
    }

    /**
     * Whether the relation declares `cannotChangeMembership()`
     * ({@see DeclaresFixedMembership}).
     */
    public static function fixesMembership(RelationMetadataInterface $relation): bool
    {
        return $relation instanceof DeclaresFixedMembership && $relation->fixesMembership();
    }

    /**
     * Whether a write through the relation can be refused for moving a member
     * ({@see DeclaresMemberMoveRefusal}); `false` when the metadata does not say, since
     * only a data layer that tracks each member's one parent raises it.
     */
    public static function canRefuseMemberMove(RelationMetadataInterface $relation): bool
    {
        return $relation instanceof DeclaresMemberMoveRefusal && $relation->canRefuseMemberMove();
    }

    /**
     * Whether some relation of some type on `$server` {@see canRefuseMemberMove()}.
     */
    public static function anyCanRefuseMemberMove(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::canRefuseMemberMove($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some relation of some type on `$server` declares `cannotChangeMembership()`.
     */
    public static function anyFixesMembership(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (self::fixesMembership($relation)) {
                    return true;
                }
            }
        }

        return false;
    }
}
