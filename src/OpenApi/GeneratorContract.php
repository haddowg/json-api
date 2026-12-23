<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * The compatibility signal the projector stamps onto every document it emits, as
 * `info.x-generator`:
 *
 * ```json
 * "info": { "x-generator": { "contract": 1 } }
 * ```
 *
 * A single monotonic integer, bumped by hand whenever the **emitted structure**
 * changes in a way a document consumer could care about — a new member, a renamed or
 * removed one, a rewired `$ref`, a new vendor extension. It is not the package
 * version: `1.4.2 → 1.4.3` may emit exactly the same structure while a minor release
 * changes it, so a code generator keying on semver would accept or reject for reasons
 * unrelated to what it reads.
 *
 * It is nonetheless **release-scoped**, like the package version. The contract names the
 * shape a *release* emits, so it moves at most once per release cycle however many
 * commits that cycle takes: the first change to move the structure moves the contract,
 * and every later change in the same cycle leaves it alone. Only a released document is
 * a document a generator has ever seen.
 *
 * **An absent `info.x-generator` means contract 1.** v1.0.0 shipped before this field
 * existed, so contract 1 denotes the shape it emitted rather than "no signal" — every
 * published document is readable, and a generator supporting `[1, 2]` handles both v1.0.0
 * and the release that added the stamp.
 *
 * A code generator declares the contract range it understands and compares:
 *
 * - **below its minimum** — error. The document predates a structure the generator
 *   requires.
 * - **above its maximum** — warn. The server describes capabilities this generator
 *   does not know how to read, so the client it emits is silently missing them. That
 *   silent under-generation is the failure this field exists to catch; the opposite
 *   direction already fails loudly when a required member turns out to be absent.
 *
 * The field carries compatibility signalling and nothing else. The JSON:API version is
 * `#/components/schemas/JsonApi`'s `version` const, and the supported profiles and
 * extensions are that component's `profile` / `ext` enums; none of it is repeated here.
 * There is deliberately no feature-token list either — it would name what changed at
 * the cost of two hand-maintained lists (the server's and every generator's known-set)
 * that must agree forever.
 *
 * **A bump can be scoped to a structure only some documents use.** {@see CONTRACT} is the
 * highest contract the projector emits, and a document using none of the scoped
 * structures carries {@see BASELINE} instead, so a generator that cannot read a structure
 * is warned only by the documents that contain it. There are thirty-nine scoped
 * structures today: an action's non-JSON:API response bodies ({@see RAW_CONTENT}), the
 * request bodies it declares it accepts ({@see ACCEPTED_BODIES}), the worked example
 * on an operation's request and responses ({@see EXAMPLES}), the named links a
 * resource declares ({@see DECLARED_LINKS}), the per-method operation ids of an action
 * answering to several methods ({@see ACTION_METHOD_IDS}), an action's declared safety
 * ({@see ACTION_SAFETY}), its own vendor extensions ({@see ACTION_EXTENSIONS}), the
 * scopes an operation needs ({@see SCOPES}), a polymorphic relation with a single
 * related type ({@see SINGLE_TARGET_POLYMORPHISM}), an action answering with a URL
 * ({@see ACTION_LOCATION}) and one whose media type varies ({@see VARYING_LOCATION_TYPE}),
 * the `type`-discriminated unions of a polymorphic relation
 * or a typed `included` ({@see DISCRIMINATED_UNIONS}), a `sort` parameter accepting
 * a family of keys by prefix ({@see SORT_FAMILIES}), a list attribute whose items are
 * objects or a discriminated union ({@see STRUCTURED_LIST_ELEMENTS}), a deprecation
 * marker ({@see DEPRECATION}), a collection action's filter parameters
 * ({@see ACTION_FILTERS}), an action answering `201 Created` ({@see ACTION_CREATED}),
 * a related-only type ({@see RELATED_ONLY}), a `filter` parameter accepting a family of
 * keys by prefix ({@see FILTER_FAMILIES}), a filter taking its list as
 * `filter[<key>][]` ({@see LIST_FILTERS}), the declared members of a linkage
 * identifier's `meta` ({@see IDENTIFIER_META}), an object open to members it does
 * not declare ({@see OPEN_OBJECTS}), the queried link rows of a polymorphic to-many
 * identified by stored pairs ({@see IDENTIFIED_PIVOTS}), the error code of a relation
 * whose members are fixed ({@see FIXED_MEMBERSHIP}), a value of several primitive
 * types ({@see UNIONS}), a field's shape declared as a named component
 * ({@see NAMED_COMPONENTS}), a singleton type ({@see SINGLETONS}), a document
 * declaring its top-level `meta` ({@see TYPED_DOCUMENT_META}), a `fields[<type>]`
 * parameter accepting single keys of an attribute ({@see NESTED_FIELDSETS}), a declared
 * request, resource object, pivot or identifier `meta` object ({@see TYPED_REQUEST_META}),
 * an enum reference narrowed to some of the enum's values ({@see NARROWED_ENUMS}), a
 * value whose repeated constraints hold through more than one condition
 * ({@see COMBINED_CONSTRAINTS}), a to-many relationship object requiring its `data`
 * ({@see RENDERED_LINKAGE}), a to-one whose read linkage is never `null`
 * ({@see GUARANTEED_LINKAGE}), a linkage identifier requiring its declared `meta`
 * ({@see REQUIRED_IDENTIFIER_META}), identifier meta declared as a shared, named
 * component ({@see NAMED_IDENTIFIER_META}), an atomic batch limited to the types its
 * metadata lists ({@see ATOMIC_TYPES}), a to-one an update may only clear
 * ({@see CLEAR_ONLY_LINKAGE}), a type serving endpoints whose resources carry no
 * `self` link ({@see SELF_LINK_OPT_OUT}) and an attribute with a default on create
 * ({@see FIELD_DEFAULTS}).
 * A change that moves every
 * document raises `BASELINE` and `CONTRACT` together; the second witness,
 * `contract-witness-baseline.json`, and the CI guard hold `BASELINE` to that.
 *
 * @see \haddowg\JsonApi\Tests\OpenApi\ContractWitnessTest the test that fails when the
 *      emitted structure moves, so the bump cannot be forgotten
 */
final class GeneratorContract
{
    /**
     * The highest contract a document can carry. Bump by exactly one, and at most once
     * per release; see the class docblock for what warrants it and `docs/openapi.md`
     * for the discipline around it.
     */
    public const CONTRACT = 56;

    /**
     * The contract a document carries when it uses none of the scoped structures below:
     * the shape every document shares. Bump it, with {@see CONTRACT}, when a change moves
     * that shape. Contract 13 did, giving every core error code a `detail` narrowing with
     * its example. Contract 18 did again, replacing each type's and relation's links
     * components with one shared component per link context. Contract 19 did too, since
     * the discriminated unions of {@see DISCRIMINATED_UNIONS} reach nearly every
     * document through its typed `included`, so every document now carries 19 and the
     * scoped tiers below name only the contract that first introduced each structure.
     * Contract 23 did again, closing every attributes component and declared nested
     * object with `additionalProperties: false`. Contract 33 did too, giving each
     * operation that raises scoped error codes an inline error response and an error
     * document of its own, named for the operation rather than for the codes. Contract 34
     * did again, writing every schema example as an `examples` list, giving the `sort`
     * parameter an example and its keys' descriptions under `x-sort-descriptions`, giving
     * filter and sort family entries a `description` and a filter family's an `example`,
     * and a relationship object an example. Contract 35 did again, moving the atomic
     * relationship operations' identifier union and its array into the `AtomicIdentifier`
     * and `AtomicIdentifiers` components they reference, and offering each error code
     * tied to an {@see \haddowg\JsonApi\Exception\ErrorFeature} only on the operations
     * that can raise it, so most writes and some reads gained error documents of their own.
     * Contract 36 did again, offering each of core's codes, feature-gated or not, only on the
     * operations whose runtime can raise it, so nearly every operation answers `400` and
     * `404` with an error document of its own, and codes that shared a shape by feature now
     * share one only with the codes following the same rule. It also reads the facts that
     * decide a code exactly, from the field and relation definitions and from what an
     * adapter declares about its security layer, data layer and validation, so a code a
     * predicate, an encoder, a safeguard or a declared refusal cannot raise is left out.
     * Contract 37 did again, documenting `relatedQuery` on every operation rendering
     * resources of one type that has a relation to address, through one parameter component
     * per type listing those relations and each one's sort and filter vocabulary, so the
     * shared `relatedQuery` component is gone. Contract 38 did again, giving every field-level
     * reference to a backed enum or a named shape, and every raw body reference, the
     * referenced schema's `type` beside it, with a `null` added where the use is nullable, so
     * the reference carries the `type` the inline schema would. Contract 39 did again,
     * giving the `filter` members of each `relatedQuery` parameter component the schemas
     * of the related endpoint's `filter[<key>]` parameters, so a backed enum there is a
     * typed reference to its component rather than an inline copy. Contract 43 did again,
     * closing a relation's request and response `meta.pivot` objects with
     * `additionalProperties: false`, and its identifier meta object, which now lists
     * `pivot` among its own properties. It also requires a discriminated union's
     * discriminator in each branch of its update schema, as its create schema does.
     * Contract 44 did again, closing a range filter's `filter[<key>]` object of `min` and
     * `max` with `additionalProperties: false`, wherever the filter is projected.
     * Contract 45 did again, giving a comparison or list filter's value over a `DateTime`,
     * `Date` or `Time` field, on the type or reached through relations, the RFC 3339
     * `format` that field writes.
     * Contract 46 did again, requiring a create's `attributes` when an attribute is required
     * on create and its `relationships` when a relation is, listing each such relation in
     * `relationships.required`, giving a required to-many's write linkage `minItems: 1` and
     * refusing `null` for a required to-one's in each write where the relation is required,
     * the relationship object then narrowed beside its reference in an `allOf`.
     * Contract 54 did again, dropping every schema component nothing in the document
     * references, so a type no operation, relation or union renders has no
     * `<Type>Resource`, and a generator that finds the types by scanning for those
     * components misses it.
     */
    public const BASELINE = 54;

    /**
     * The contract that introduced raw action responses: media types other than JSON:API
     * under an action's success `content`, and the schema components they reference. A
     * document carries it only when an action declares one.
     */
    public const RAW_CONTENT = 10;

    /**
     * The contract that introduced accepted request bodies: one `requestBody.content`
     * entry per media type an action declares it accepts, wildcards included, and the
     * schema components they reference. A document carries it only when an action
     * declares accepted bodies.
     */
    public const ACCEPTED_BODIES = 11;

    /**
     * The contract that introduced operation examples: an `example` on the JSON:API media
     * type of an operation's request body and success responses, and of each shared error
     * response, built from the examples the server declares. A document carries it only
     * when at least one such example was emitted.
     */
    public const EXAMPLES = 12;

    /**
     * The contract that introduced declared resource links: a named property of a type's
     * `<Type>ResourceLinks` per link its resources declare, a link object carrying a typed
     * `meta` where the link has meta members. A document carries it only when a type
     * declares a link.
     */
    public const DECLARED_LINKS = 14;

    /**
     * The contract that gave each method of an action answering to several its own
     * operation id, `action.<type>.<path>.<method>`, where every method had shared
     * `action.<type>.<path>`. A document carries it only when such an action exists, so
     * every other document keeps its ids and its stamp.
     */
    public const ACTION_METHOD_IDS = 15;

    /**
     * The contract that introduced an action's declared safety: the `x-safety` extension
     * on its operation, an object holding whichever of `readOnly`, `destructive` and
     * `idempotent` the action declares. A document carries it only when an action
     * declares one.
     */
    public const ACTION_SAFETY = 15;

    /**
     * The contract that introduced an action's own vendor extensions, merged over the
     * type-wide ones on its operation. A document carries it only when an action declares
     * one.
     */
    public const ACTION_EXTENSIONS = 15;

    /**
     * The contract that introduced operation scopes: each operation's `security` names the
     * OAuth scopes it needs, and the error catalogue offers `INSUFFICIENT_SCOPE`. A
     * document carries it only when some operation needs a scope.
     */
    public const SCOPES = 16;

    /**
     * The contract that projected a polymorphic relation with a single related type as a
     * union, the shape it has with several: its linkage identifier and related resource
     * are a one-member union rather than a `$ref`, and its related and relationship
     * endpoints drop the related type's filter, sort and page parameters. A document
     * carries it only when such a relation exists.
     */
    public const SINGLE_TARGET_POLYMORPHISM = 16;

    /**
     * The contract that introduced an action answering with a URL: an action declaring
     * {@see Metadata\SeeOther} with a media type documents a `200` location document beside
     * its `303`, through the shared `LocationDocument` and `LocationLink` components. A
     * document carries it only when an action declares one.
     */
    public const ACTION_LOCATION = 17;

    /**
     * The contract that stopped narrowing an action's location `type` when the action
     * declares {@see Metadata\SeeOther} with `application/octet-stream`: the type varies,
     * so the location document's `type` is any string with the declared type as its
     * example rather than a `const`. A document carries it only when an action declares
     * one.
     */
    public const VARYING_LOCATION_TYPE = 47;

    /**
     * The contract that made the projection's resource unions discriminated: a
     * polymorphic relation's linkage identifier and related resource are a `oneOf` with a
     * `type` discriminator mapping each type to its `<Type>ResourceIdentifier` or
     * `<Type>Resource`, and a compound document's `included` is a `oneOf` over the
     * `<Type>Resource` of every type its `?include` paths reach, in place of an untyped
     * `{type, id}` item. The atomic operation is a `oneOf` over one component per kind,
     * each carrying a discriminated `data` union. A document carries it when it has a
     * polymorphic relation, a typed `included` or the atomic endpoint, which nearly
     * every document does, so {@see BASELINE} carries it too.
     */
    public const DISCRIMINATED_UNIONS = 19;

    /**
     * The contract that introduced sort families: a `sort` parameter whose items are an
     * `anyOf` of the fixed-key enum and one `pattern` per family of keys matched by
     * prefix, with the families listed under the array schema's `x-sort-families`. A
     * document carries it only when some `sort` parameter accepts a family.
     */
    public const SORT_FAMILIES = 20;

    /**
     * The contract that introduced structured list elements: an `array` attribute, or an
     * array member nested in one, whose `items` is an object schema built from child
     * fields or a `oneOf` with a `discriminator` over such objects, rather than a scalar.
     * A document carries it only when some attribute declares one.
     */
    public const STRUCTURED_LIST_ELEMENTS = 21;

    /**
     * The contract that introduced deprecation markers: `deprecated: true` on an operation,
     * a `filter[<key>]` parameter or an attribute or relationship property, the `sort`
     * schema's `x-deprecated-sorts` list and a `deprecated` member on an `x-sort-families`
     * entry. A document carries it only when something it describes is declared
     * deprecated.
     */
    public const DEPRECATION = 22;

    /**
     * The contract that introduced action filters: the `filter[<key>]` query parameters
     * of a collection-scope action that takes its mount type's filters, shaped as that
     * type's collection fetch shapes them. A document carries it only when such an action
     * takes at least one filter.
     */
    public const ACTION_FILTERS = 25;

    /**
     * The contract that introduced an action answering `201 Created`
     * ({@see Metadata\ActionCreated}): a `201` success response on an action's operation,
     * carrying the named type's resource document and an optional `Location` header. A
     * document carries it only when an action declares one.
     */
    public const ACTION_CREATED = 26;

    /**
     * The contract that introduced related-only types ({@see Metadata\DeclaresRelatedOnly}):
     * a `<Type>ResourceLinks` that lists no `self` and doesn't extend the shared
     * `ResourceLinks`. A document carries it only when a type is related-only.
     */
    public const RELATED_ONLY = 27;

    /**
     * The contract that introduced filter families: one `filter` parameter in `deepObject`
     * style whose object schema matches each family's `<prefix>.<suffix>` keys with
     * `patternProperties`, listing the families under `x-filter-families`. A document
     * carries it only when some endpoint accepts a filter family.
     */
    public const FILTER_FAMILIES = 27;

    /**
     * The contract that introduced list filters: a `filter[<key>][]` parameter carrying
     * the `x-filter-list` extension for a filter that takes its value as an array, beside
     * the `filter[<key>]` parameter only while the filter also takes a delimited string.
     * A document carries it only when some filter declares a list.
     */
    public const LIST_FILTERS = 27;

    /**
     * The contract that introduced declared identifier meta: a relation's
     * `<Type><Rel>IdentifierMeta` component, typing the members its `identifierMeta()`
     * resolver adds to each response linkage identifier's `meta`, beside any `pivot`. A
     * document carries it only when a relation declares such members.
     */
    public const IDENTIFIER_META = 28;

    /**
     * The contract that introduced open objects: an object schema built from declared
     * child fields whose `additionalProperties` is a schema describing every member it
     * does not declare, rather than `false`, optionally bounded by `minProperties` and
     * `maxProperties`. A document carries it only when some field declares one.
     */
    public const OPEN_OBJECTS = 29;

    /**
     * The contract that let a polymorphic to-many identified by stored pairs query its
     * link rows: its relationship endpoint takes the `filter[<key>]` and `sort` parameters
     * its related endpoint takes, and its linkage identifiers carry a typed `meta.pivot`
     * with the request and response shapes a monomorphic pivot relation has. A document
     * carries it only when such a relation declares pivot fields, filters or sorts.
     */
    public const IDENTIFIED_PIVOTS = 30;

    /**
     * The contract that introduced fixed membership: the `MEMBERSHIP_CHANGE_PROHIBITED`
     * code in the error catalogue's `403` shape, refusing a replacement that changes the
     * members of a relation declaring `cannotChangeMembership()`. A document carries it
     * only when such a relation exists.
     */
    public const FIXED_MEMBERSHIP = 30;

    /**
     * The contract that introduced primitive unions: a schema whose `type` lists several
     * JSON types, each member's type-scoped keywords beside it, or, when a member carries
     * a keyword not scoped to its type such as `enum`, a `oneOf` of one schema per member.
     * A document carries it only when some field declares a {@see \haddowg\JsonApi\Resource\Field\Union}.
     */
    public const UNIONS = 31;

    /**
     * The contract that introduced named shape components: a field's value shape declared
     * with `component()` projects once as `#/components/schemas/<Name>`, with
     * `<Name>Create` and `<Name>Update` where a write's shape differs, and each use is a
     * `$ref` to it carrying the use's own description, example, deprecation, non-empty
     * keywords and `null`. A document carries it only when it emits such a component.
     */
    public const NAMED_COMPONENTS = 32;

    /**
     * The contract that introduced singleton types ({@see Metadata\DeclaresSingleton}): a
     * type whose fetch and update, relationship, related and action paths hang off
     * `/{uriType}` with no `{id}` parameter, and whose `<Type>Resource` component names that
     * path in an `x-singleton` extension. A document carries it only when a type is a
     * singleton.
     */
    public const SINGLETONS = 40;

    /**
     * The contract that introduced typed document meta ({@see Metadata\DeclaresDocumentMeta},
     * and the `meta` an {@see Metadata\ActionResource}, {@see Metadata\ActionCreated} or
     * {@see Metadata\MetaResult} declares): an operation or action whose success document
     * declares its top-level `meta` answers with a component of its own, an `allOf` of the
     * shared document and an object narrowing `meta` to a closed object of the declared
     * members, marked with an `x-document-meta: true` extension. A document carries it only
     * when such a component exists.
     */
    public const TYPED_DOCUMENT_META = 41;

    /**
     * The contract that introduced nested fieldsets: a `fields[<type>]` parameter whose
     * items are an `anyOf` of the member enum and one `pattern` per attribute declaring
     * a nested fieldset, matching `<attribute>.<key>`, one per object nested in it that
     * declares a nested fieldset too, matching `<attribute>.<key>.<key>`, and one per path
     * into the items of a list through `*`, a one-of anywhere giving the paths of every
     * variant declaring a nested fieldset. A document carries it only when some
     * `fields[<type>]` parameter accepts such keys.
     */
    public const NESTED_FIELDSETS = 42;

    /**
     * The contract that introduced declared request and resource object `meta`: a write's
     * own request document narrowing its top-level `meta`, marked `x-request-meta`; a
     * type's `<Type>ResourceMeta`, `<Type>CreateResourceMeta` and `<Type>UpdateResourceMeta`
     * objects, marked `x-resource-meta`; an atomic operation kind of a type's own carrying
     * its declared `meta`; a relationship write answering a meta-only document; a `202`
     * document declaring its `meta`; every declared `meta` object closed, pivot and
     * identifier meta included, unless an `additionalProperties` entry opens it, to any
     * value or to its value field's schema. A document carries it only when one of those
     * appears.
     */
    public const TYPED_REQUEST_META = 43;

    /**
     * The contract that introduced narrowed enum references: a use of a backed enum that
     * allows only some of its cases references the enum's component, which lists every
     * case, with an `enum` of the allowed values beside the reference. A generator that
     * reads only the reference types the value as the whole enum and accepts values the
     * server refuses. A document carries it only when some use narrows an enum.
     */
    public const NARROWED_ENUMS = 49;

    /**
     * The contract that introduced combined constraints: a value whose repeated constraints
     * hold through more than one condition. A later `atLeastOneOf()`, `Shape`, `notIn()`,
     * `pattern()`, `format` or fractional `multipleOf()` that repeats a keyword joins the
     * value's `allOf` beside it, a value may carry two of `oneOf`, `anyOf` and `allOf`, which a
     * nullable one wraps in an `anyOf` with the `null` type, and an enum reference may share
     * its `allOf` with such a condition. A nullable value whose `oneOf` `null` could match,
     * `not` or `const` holds it in an `anyOf` beside the `null` type the same way. A
     * generator reading only one of them accepts values the server refuses, or types the
     * reference as its backing scalar. A document carries it only when some value combines
     * constraints this way.
     */
    public const COMBINED_CONSTRAINTS = 49;

    /**
     * The contract that introduced rendered linkage: a to-many's relationship object lists
     * `data` in its `required` when a parent's document renders the relation's linkage every
     * time it renders the relationship, as a `withData()` relation or a `MorphToMany`
     * identified by stored pairs does when no caller can be refused its data. Every other
     * relationship object may carry its `links` alone, so a generator that types every
     * to-many's members as present is wrong for a lazy relation, and one that types none as
     * present has no way to tell the rest apart. A document carries it only when some
     * relationship object requires its `data`.
     */
    public const RENDERED_LINKAGE = 50;

    /**
     * The contract that introduced guaranteed linkage: a to-one declared `guaranteed()` types
     * its read linkage as the identifier alone, with no `null` branch, in its relationship
     * object, its relationship document and its related document's `data`, while its create
     * and update bodies reference a `<Type><Rel>WriteRelationship` and its relationship
     * mutations a `<Type><Rel>RelationshipRequest` that still admit `null`. A generator that
     * recognises a to-one only by an `anyOf` with the `null` type misses the relation. A
     * document carries it only when some to-one is guaranteed.
     */
    public const GUARANTEED_LINKAGE = 51;

    /**
     * The contract that introduced required identifier meta: a response linkage identifier
     * lists `meta` in `required` when a member its relation's `identifierMeta()` declares is
     * `required()` or `guaranteed()`, and since a request never carries that `meta`, such a
     * relation's create and update bodies reference a `<Type><Rel>WriteRelationship` and its
     * relationship mutations a `<Type><Rel>RelationshipRequest`, as a pivot relation's do. A
     * document carries it only when some relation requires its identifier meta.
     */
    public const REQUIRED_IDENTIFIER_META = 51;

    /**
     * The contract that introduced named identifier meta: a relation whose `identifierMeta()`
     * names a component references `#/components/schemas/<Name>`, shared by every relation
     * naming it, in place of its own `<Type><Rel>IdentifierMeta`. A document carries it only
     * when some relation names one.
     */
    public const NAMED_IDENTIFIER_META = 51;

    /**
     * The contract that introduced atomic type lists: when the Atomic Operations metadata
     * names the types a batch may write, a type left off has no `<Type>AtomicAdd` or
     * `<Type>AtomicUpdate` and no branch in the resource kinds or `AtomicResult`, the shared
     * remove and relationship kinds refuse a `ref` naming it with a `not` on its `type`, and a
     * shared kind no listed type can take is left out, `AtomicOperation` becoming `not: {}`
     * when none is left. A generator that reads every type from the identifier union offers
     * batches the server refuses. A document carries it only when the metadata lists types.
     */
    public const ATOMIC_TYPES = 52;

    /**
     * The contract that introduced clear-only linkage: a to-one that refuses replacement
     * but may still be cleared is listed in its type's update request with its `data`
     * narrowed to the `null` type beside the relationship object in an `allOf`, and in the
     * atomic `update` resource with `data` of the `null` type, and it keeps its `PATCH`
     * relationship operation with a body narrowed the same way. A generator that reads a
     * write narrowing only as a refusal of `null` offers an identifier the server refuses.
     * The baseline is this contract too, so a document carries it with or without such a
     * to-one.
     */
    public const CLEAR_ONLY_LINKAGE = 54;

    /**
     * The contract that introduced types with endpoints and no `self` link: a type that
     * serves endpoints of its own, but no fetch-one or with the link opted out
     * ({@see Metadata\DeclaresSelfLink}), has a `<Type>ResourceLinks` that lists no `self`
     * and doesn't extend the shared `ResourceLinks`. A generator that expects every type
     * with a path to link to itself reads a `self` the server never renders. A document
     * carries it only when a type serving an endpoint of its own has no `self`.
     */
    public const SELF_LINK_OPT_OUT = 55;

    /**
     * The contract that introduced attribute defaults: an attribute whose field declares
     * `default()` carries `default` in its type's `<Type>CreateAttributes`, or in the create
     * component of the named shape holding it, and in no read or update schema. A generator
     * that applies a `default` it reads would send a value the server fills in itself. A
     * document carries it only when a type a client can create has such a field.
     */
    public const FIELD_DEFAULTS = 56;

    /**
     * The `info.x-generator` value for a document, given the scoped structures it uses.
     *
     * @return array{contract: int}
     */
    public static function toArray(
        bool $rawContent = false,
        bool $acceptedBodies = false,
        bool $examples = false,
        bool $declaredLinks = false,
        bool $actionMethodIds = false,
        bool $actionSafety = false,
        bool $actionExtensions = false,
        bool $scopes = false,
        bool $singleTargetPolymorphism = false,
        bool $actionLocations = false,
        bool $varyingLocationTypes = false,
        bool $discriminatedUnions = false,
        bool $sortFamilies = false,
        bool $structuredListElements = false,
        bool $deprecation = false,
        bool $actionFilters = false,
        bool $actionCreated = false,
        bool $relatedOnly = false,
        bool $filterFamilies = false,
        bool $listFilters = false,
        bool $identifierMeta = false,
        bool $openObjects = false,
        bool $identifiedPivots = false,
        bool $fixedMembership = false,
        bool $unions = false,
        bool $namedComponents = false,
        bool $singletons = false,
        bool $typedDocumentMeta = false,
        bool $nestedFieldsets = false,
        bool $typedRequestMeta = false,
        bool $narrowedEnums = false,
        bool $combinedConstraints = false,
        bool $renderedLinkage = false,
        bool $guaranteedLinkage = false,
        bool $requiredIdentifierMeta = false,
        bool $namedIdentifierMeta = false,
        bool $atomicTypes = false,
        bool $clearOnlyLinkage = false,
        bool $selfLinkOptOut = false,
        bool $fieldDefaults = false,
    ): array {
        return ['contract' => \max(
            self::BASELINE,
            $rawContent ? self::RAW_CONTENT : self::BASELINE,
            $acceptedBodies ? self::ACCEPTED_BODIES : self::BASELINE,
            $examples ? self::EXAMPLES : self::BASELINE,
            $declaredLinks ? self::DECLARED_LINKS : self::BASELINE,
            $actionMethodIds ? self::ACTION_METHOD_IDS : self::BASELINE,
            $actionSafety ? self::ACTION_SAFETY : self::BASELINE,
            $actionExtensions ? self::ACTION_EXTENSIONS : self::BASELINE,
            $scopes ? self::SCOPES : self::BASELINE,
            $singleTargetPolymorphism ? self::SINGLE_TARGET_POLYMORPHISM : self::BASELINE,
            $actionLocations ? self::ACTION_LOCATION : self::BASELINE,
            $varyingLocationTypes ? self::VARYING_LOCATION_TYPE : self::BASELINE,
            $discriminatedUnions ? self::DISCRIMINATED_UNIONS : self::BASELINE,
            $sortFamilies ? self::SORT_FAMILIES : self::BASELINE,
            $structuredListElements ? self::STRUCTURED_LIST_ELEMENTS : self::BASELINE,
            $deprecation ? self::DEPRECATION : self::BASELINE,
            $actionFilters ? self::ACTION_FILTERS : self::BASELINE,
            $actionCreated ? self::ACTION_CREATED : self::BASELINE,
            $relatedOnly ? self::RELATED_ONLY : self::BASELINE,
            $filterFamilies ? self::FILTER_FAMILIES : self::BASELINE,
            $listFilters ? self::LIST_FILTERS : self::BASELINE,
            $identifierMeta ? self::IDENTIFIER_META : self::BASELINE,
            $openObjects ? self::OPEN_OBJECTS : self::BASELINE,
            $identifiedPivots ? self::IDENTIFIED_PIVOTS : self::BASELINE,
            $fixedMembership ? self::FIXED_MEMBERSHIP : self::BASELINE,
            $unions ? self::UNIONS : self::BASELINE,
            $namedComponents ? self::NAMED_COMPONENTS : self::BASELINE,
            $singletons ? self::SINGLETONS : self::BASELINE,
            $typedDocumentMeta ? self::TYPED_DOCUMENT_META : self::BASELINE,
            $nestedFieldsets ? self::NESTED_FIELDSETS : self::BASELINE,
            $typedRequestMeta ? self::TYPED_REQUEST_META : self::BASELINE,
            $narrowedEnums ? self::NARROWED_ENUMS : self::BASELINE,
            $combinedConstraints ? self::COMBINED_CONSTRAINTS : self::BASELINE,
            $renderedLinkage ? self::RENDERED_LINKAGE : self::BASELINE,
            $guaranteedLinkage ? self::GUARANTEED_LINKAGE : self::BASELINE,
            $requiredIdentifierMeta ? self::REQUIRED_IDENTIFIER_META : self::BASELINE,
            $namedIdentifierMeta ? self::NAMED_IDENTIFIER_META : self::BASELINE,
            $atomicTypes ? self::ATOMIC_TYPES : self::BASELINE,
            $clearOnlyLinkage ? self::CLEAR_ONLY_LINKAGE : self::BASELINE,
            $selfLinkOptOut ? self::SELF_LINK_OPT_OUT : self::BASELINE,
            $fieldDefaults ? self::FIELD_DEFAULTS : self::BASELINE,
        )];
    }
}
