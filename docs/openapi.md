# OpenAPI generation

The library can project a server's worth of JSON:API metadata into an **OpenAPI
3.1** document — every resource type, its CRUD, relationship, related and custom-action
endpoints, their parameters, request bodies and responses, plus the reusable component
schemas they `$ref`. The projection is a **pure, framework-agnostic** part of core:
give it a description of your server (a metadata contract) and it returns an immutable
OpenAPI value-object tree. A framework integration (the Symfony bundle) supplies that
description from its compiled registry, serves the document at an endpoint, and offers a
Swagger/Redoc UI — but the *semantics* (how a JSON:API type becomes an OpenAPI schema,
how an `?include` becomes a parameter) live here, and are fully testable with in-core
fixtures and no framework.

This page is the reference for that projection: the model that builds the document, the
contract you implement to feed it, the field-level authoring surface that shapes the
schemas (`describedAs()` / `example()`), the per-code error catalogue, and the vendor
extensions it emits (`x-generator`, `x-enum-*`, `x-profile`, `x-safety`, `x-sort-families`, `x-sort-descriptions`, `x-filter-list`, `x-filter-families`). For *serving* the document,
the config, and the UI, see the Symfony bundle's OpenAPI docs.

## The projection model

The projection is a small pipeline of **pure** classes in
`haddowg\JsonApi\OpenApi`, composed from the leaf up:

- **`Schema`** — an immutable JSON Schema 2020-12 node, the dialect an OpenAPI 3.1
  Schema Object speaks. Built fluently from typed withers (`Schema::ofType('string')
  ->withEnum([…])`, `Schema::ref('#/components/schemas/…')`, `Schema::never()` for the
  boolean `false` schema), it knows nothing about resources or fields. Vendor extensions
  (`x-…`) are first-class, so the projector can attach `x-enum-varnames` and friends.
  The rest of the VO model (`OpenApi`, `Components`, `PathItem`, `Operation`, `Parameter`,
  `RequestBody`, `Response`, `Tag`, `SecurityScheme`, …) mirrors the OAS 3.1 object set
  the same way.

- **`SchemaProjector`** — maps a [field](fields.md) and its declared
  [constraints](constraints.md) to a `Schema`. A structural constraint self-describes
  its keyword via [`ProvidesJsonSchema`](../src/Resource/Constraint/ProvidesJsonSchema.php),
  so the projector shares one constraint→keyword source of truth with the
  body-validation `SchemaCompiler` (rather than mirroring it) — but emits a
  **standalone, OpenAPI-shaped** schema on top: `description` / `examples`, full
  nullable handling, enum var-names, and the complete attributes / resource-object
  shapes. A constraint that has no faithful JSON Schema
  2020-12 keyword (a `When` with an opaque condition, `CompareField`, a date/time bound
  from `After` / `Before` / `Between`) is **never emitted as a wrong keyword**; instead a
  human-readable note is appended to the schema `description`. The same rule governs a
  date/time field's own `format` keyword. This lossy-by-design degradation keeps the
  document honest.

- **`OperationProjector`** — projects one type's HTTP surface into `PathItem`s: the
  resource-level `GET` / `POST` on `/{uriType}` and `GET` / `PATCH` / `DELETE` on
  `/{uriType}/{id}` (honouring the per-type operation allow-list), each relation's
  exposed related and relationship endpoints, and its custom actions under the
  `-actions` segment. Each operation enumerates its concrete query parameters
  (`filter[…]`, `sort`, `include`, `fields[…]`, `page[…]`, `withCount`, `relatedQuery`), its request body,
  its declared success responses (see [Response declarations](#response-declarations)) and a
  `$ref` per standard error status, and carries its tags and per-operation security.

- **`ErrorCatalogProjector`** — groups the server's error codes into one named shape per
  status, `source` member and `meta` declaration, each code a `const` branch of its shape,
  and the `anyOf` that offers the shapes from `ErrorDocument.errors.items`. See
  [The error-code catalogue](#the-error-code-catalogue).

- **`ErrorResponseProjector`** — projects the `components.responses` entry every operation's
  error `$ref`s resolve to, one per advertised status, each pointing at the narrowest error
  document the catalogue supports, and names the error document an operation raising scoped
  codes answers with instead. See [The shared error responses](#the-shared-error-responses)
  and [Scoping a code](#scoping-a-code-to-the-operations-that-raise-it).

- **`OpenApiProjector`** — the top-level entry point. It consumes a
  `ServerMetadataInterface` and returns one `OpenApi` document: the skeleton
  (`openapi` / `info` / `servers` / `tags` / security schemes), the full component set
  (per-type attributes, resource object, resource identifier, create/update request
  schemas, per-relationship relationship objects, and the single / collection /
  relationship / related document envelopes, and a type's own links component when it has
  named links), the shared components (`JsonApi`, `Meta`, `LinkObject`, `RenderedLink`,
  `Links`, the per-context links components, `Error`, `ErrorDocument` and its per-status
  narrowings), the
  per-code error variants, the shared error responses, the named enum components, the
  optional [Atomic Operations](atomic-operations.md) extension components + path, and —
  via the `OperationProjector` — the `paths`.

Component **names** follow stable PascalCase conventions (`blog-post` → `BlogPost`, so
`BlogPostResource`, `BlogPostCreateRequest`, `BlogPostAuthorRelationship`, …), shared
between the schema and path projections so every `$ref` resolves. The document is
projected once per server: a multi-server API produces one document per server, each
built from that server's registered types.

### Which types a document describes

A server's document describes the types registered on that server, and a resource object
is the shape claim that only a registration can back. So a relation that exposes its
related endpoint must point at a type this server registers. `GET /favorites/{id}/user`
returns a `users` resource object as primary data, and with `users` unregistered here
there is no field inventory to describe one.

The projector refuses that configuration rather than publishing a guess:

```
haddowg\JsonApi\OpenApi\RelatedTypeNotRegistered

Relation "user" on type "favorites" exposes its related endpoint to type "users",
which is not registered on server "Music Catalog API". …
```

Three ways out, all of them honest:

- **register the type on this server** — it then projects from its own fields;
- **point the relation at a type that is registered** — a reduced second type
  (`public-profiles` beside a full `users`) where the real one belongs elsewhere;
- **call `->withoutRelatedEndpoint()`** — linkage-only, which needs no shape at all.

That last case is fully supported and unchanged. A related type reached only as linkage
gets a `<RelatedType>ResourceIdentifier` and no resource object, registered or not: an
identifier is `{type, id}` and asserts nothing about the resource behind it.

Two servers describing the same JSON:API `type` differently is a different thing
entirely, and stays supported — a v2 server serving a reshaped `users` beside v1 is the
versioning pattern, and each document states a shape its own server honours.

`ProjectedTypes` is the accessor for the described set:

```php
use haddowg\JsonApi\OpenApi\ProjectedTypes;

ProjectedTypes::registered($server);   // ['favorites']  — projected from their own fields
ProjectedTypes::relatedOnly($server);  // []             — non-empty means project() refuses
ProjectedTypes::forServer($server);    // ['favorites']
```

A framework integration emits a second artifact from the same metadata — the per-type JSON
Schema bundle served at `/schemas.json` — and keys it from `forServer()`, so the two
artifacts describe one agreed type set. `relatedOnly()` is the diagnostic: read it to fail
a build before the export runs.

### Which schema components a document carries

A document carries a schema component only when something reaches it. The projector builds
the document, then drops every schema that nothing references, starting from everything
outside `components.schemas` and following `$ref`s, discriminator `mapping` values and any
component a vendor extension names by pointer or by name.

So a type's components follow what the server does with it:

- a type with no collection endpoint has no `<Type>Collection`;
- a type no relation links to has no `<Type>ResourceIdentifier`;
- a type with no operation of its own that nothing renders has no `<Type>Resource`, and so
  no `<Type>Attributes` or `<Type>ResourceLinks`. A type that is only an action's document
  input keeps its `<Type>CreateRequest` and `<Type>CreateAttributes`, and a type relations
  only link to keeps its `<Type>ResourceIdentifier`;
- a registered type with no operation, no action and no relation pointing at it has no
  component at all.

A type with an operation of its own always keeps its `<Type>Resource`, with the attributes,
links and relationship objects it references, even when no response renders it. An
operation of its own is any CRUD, relationship or related operation on the type's paths, or
a custom action mounted on it. A type that can only be deleted, or that serves only a
relationship endpoint, is named by no other component, and a generator reads the type and
its relations from the resource object.

So the `<Type>Resource` components are the types the server serves or renders, not every
type it registers. `ProjectedTypes::forServer()` returns exactly that set, read off the
projected document before any decorator, and `ProjectedTypes::registered()` the registered
one. The JSON Schema bundle is keyed from `forServer()`, so a type with no `<Type>Resource`
has no entry in `schemas.json` either. A decorator that keeps a generated resource object
alive by referencing it does not add the type to the bundle, which has its own decorators.

`ErrorDocument` always stays. It is the catalogue of every error the server can return,
including a code no operation documents, and the code generators read it by name.

`project()` and `projectWithDiagnostics()` return the pruned document. To change the
document before it is final, project it unpruned, decorate it, then prune:

```php
$unpruned = $projector->projectUnpruned($server);

$document = $unpruned->document;
foreach ($decorators as $decorator) {
    $document = $decorator->decorate($document);
}

$projection = $unpruned->prune($document);   // a Projection: the document and its diagnostics
```

The pass then runs over the decorated document, so a `$ref` a decorator adds to a generated
schema keeps that schema and everything it references. Only generated schemas are dropped:
one a decorator adds under a name of its own stays, referenced or not, with whatever it
references. A generated schema a decorator replaces under the same name is still dropped
when nothing references it. `$unpruned->roots` lists the
components kept by name, and `UnreferencedSchemas::prune($document, $roots)` is the pass
itself. Running it twice changes nothing. An adapter that applies build-time decorators
prunes after them this way.

### What the schemas capture

The projection is faithful to the **runtime** the server actually serves, not a rough
sketch:

- **Context-correct attributes.** A field's visibility and its `required` set differ by
  representation, so the read, create and update shapes are *distinct* components
  (`<Type>Attributes`, `<Type>CreateAttributes`, `<Type>UpdateAttributes`). A read-only
  field is `readOnly: true`; a create-required one appears in the create shape's
  `required` but not the update shape's (an absent update member means "no change").
  When a create must send an attribute, the create request and the atomic `add` also
  require the resource object's `attributes` member.
  The create/update components are emitted **only** when the type's operation allow-list
  exposes that write, so a read-only type dangles no write components. A type a custom
  action takes as its JSON:API request document is the exception: the action reads it in
  a create context, so the type gets `<Type>CreateAttributes` and `<Type>CreateRequest`
  whether or not it exposes create.
- **Closed objects.** Every attributes component and every nested object a field declares
  (`Map`, `Obj`, each `OneOf` branch, a structured list's element) carries
  `additionalProperties: false`, so a member the type does not declare is rejected rather
  than silently dropped. A nested object a `serializeUsing()` hook renders stays open on a
  read, since that hook's return value goes out as it is. An `extractUsing()` or
  `computedUsing()` hook only supplies the value, which then renders through the declared
  shape, so the read schema is the one the field has with no hook: closed, with an
  undeclared key dropped from the response. A `fillUsing()`/`deserializeUsing()` hook only changes how a write is
  stored, so the write schema keeps the declared shape, open members and counts, and the
  server validates the value against it. A standalone
  serializer with no field inventory keeps an open attributes object.
- **Open objects.** An `Obj` declaring
  [`additionalProperties()`](field-types.md#open-members) projects that field's schema as
  its `additionalProperties`, built exactly as the field would project as a child, beside
  its declared `properties`, with its `minProperties()` / `maxProperties()` as
  `minProperties` / `maxProperties`. The members follow a child's representation rules:
  a read-only member field closes the object on a write, a write-only one on a read.
  `SchemaCompiler` keeps read-only members as accepted ones, as it keeps a read-only
  child. A document holding an open object declares the `OPEN_OBJECTS` contract tier in
  its [`x-generator`](#the-generator-contract-x-generator) stamp.
- **Unions.** A [`Union`](field-types.md#union) projects one schema whose `type` lists
  its members' JSON types, with each member's type-scoped keywords beside it, or a `oneOf`
  of the members' schemas once a member carries `enum`, `const`, a `$ref` or another
  keyword not scoped to its type. A nullable union adds `null` to the `type` list, or a
  `null` branch to the `oneOf`. A document holding a union declares the `UNIONS` contract
  tier in its [`x-generator`](#the-generator-contract-x-generator) stamp.
- **Named shapes.** An `Obj`, `OneOf`, `Union`, `Map` or `ArrayList` declared with
  [`component()`](field-types.md#sharing-a-shape-component) projects its shape once as
  `#/components/schemas/<Name>`, and each field using it is a `$ref` there. The response
  shape takes the bare name. A create or update shape that differs from it, through a
  read-only or write-only member, a member required only on create, a context-scoped
  constraint or an update that merges, is `<Name>Create` or `<Name>Update`, the convention
  `<Type>Attributes` follows; one that doesn't shares the bare name. Each use keeps its
  description, deprecation, example and the non-empty keyword of its `required()` beside
  the `$ref`, and a use that admits `null` is the `anyOf` of the `$ref` and
  `{"type": "null"}`, so the component itself never admits `null`. Each use also carries
  the component's `type`, with `null` added when it admits `null`, exactly as the inline
  shape would (see [typed references](#a-reference-carries-its-components-type)). Two fields claiming one
  name with different shapes, or a name the document already generates, fail the
  projection. A document holding a named shape declares the `NAMED_COMPONENTS` contract
  tier in its [`x-generator`](#the-generator-contract-x-generator) stamp.
- **Read-only children.** A nested object's child that is read-only for a write is left
  out of that write's shape, as a read-only attribute is, in a `Map`, an `Obj`, each
  `OneOf` branch and a structured list's element. A child read-only only by a `when:`
  predicate stays. The request validator `SchemaCompiler` builds from the same projection
  but keeps such a child as an optional member, because hydration ignores it rather than
  rejecting it, so a client echoing a fetched value back still validates.
- **Id policy.** A create request `$ref`s the create attributes and shapes `id`
  according to the type's client-id policy: **forbidden** (a `false` schema) when the
  server assigns it, **permitted** when a client id is allowed, **required** when it is
  mandatory — so a client generated from the spec can never send an `id` the runtime
  would reject.
- **Relationships.** Each declared relation gets a relationship-object component with its
  linkage `data` (a single nullable identifier for a to-one, an array for a to-many; a
  polymorphic relation's identifier is a `oneOf` of its members with a `type`
  discriminator, even when it has only one, see
  [polymorphic relations](#polymorphic-relations-with-one-type)). A to-one declared
  [`guaranteed()`](relations.md#a-to-one-that-is-always-set) drops the `null` from every read:
  its relationship object, its relationship document and its related document's `data`.
  Its writes still take `null` where `nullable()` allows it, so its create and update bodies
  reference `<Type><Rel>WriteRelationship` and its relationship mutations
  `<Type><Rel>RelationshipRequest`, the request shapes a pivot relation has. A document with
  such a to-one declares the `GUARANTEED_LINKAGE` contract tier in its
  [`x-generator`](#the-generator-contract-x-generator) stamp. A write request lists
  only the relations settable in that write: a create leaves out a relation that is
  `readOnly()` or `readOnlyOnCreate()`, and an update one whose replacement is refused. An
  update can still clear a to-one that refuses replacement, so it lists one that allows
  removal and is not required without `nullable()`, with its `data` narrowed to `null`
  beside the relationship object in an `allOf`. The atomic `update` types that `data` as
  `null`, and the relation keeps its `PATCH` relationship endpoint, whose body is narrowed to
  `null` the same way and whose examples show `data: null`. A document with such a to-one declares the `CLEAR_ONLY_LINKAGE` contract tier in its
  [`x-generator`](#the-generator-contract-x-generator) stamp. A to-one an update may re-point but that refuses removal outright has its `data`
  typed without `null` the same way. A relation read-only only by a `when:` predicate stays listed, as such an
  attribute does. The request example follows the same rule, and leaves out a to-one an
  update can only clear. A write request marks a write-only relation's property
  `writeOnly: true`, so a generator can keep it on its input types and off its read types.
  A to-many relation's `minItems()` / `maxItems()` bound the linkage array of every write
  that sets the whole membership: the create and update requests, the atomic `add` and
  `update` resource objects, and the `PATCH` that replaces the relationship. Each takes the
  bounds declared for its context, beside the shared relationship object in an `allOf`,
  since that object is the read shape too. The `POST` and `DELETE` that add and remove
  members carry a delta, so they take none. A request example whose one member falls
  outside the bounds is left out. A relation required on create is listed in the create
  request's and the atomic `add`'s `relationships.required`, and `relationships` is then
  required of the resource object too. A required to-many takes `minItems: 1` in each
  write it is required in, as a required list attribute does, and a required to-one
  refuses `null` there unless it is also `nullable()`. Where the write references the
  shared relationship object, the narrowing sits beside the reference in an `allOf`,
  with the reference first.
  Endpoints are emitted per relation, gated by
  its endpoint-exposure and mutation flags — and a mutating verb on
  `/{type}/{id}/relationships/{rel}` additionally needs the *parent* type's allow-list to
  expose `Update`, since that is what it is. A read-only type's relation flags never open
  one. A relation's paths use its [URI field name](relations.md#conventional-links), the
  segment its links and routes use, so `withUriFieldName('by')` documents
  `/{type}/{id}/by`.
- **Linkage a parent always renders.** A relationship object may carry only its `links`:
  a lazy to-many that isn't loaded or included renders no `data`. A to-many's
  `<Type><Rel>Relationship` lists `data` in `required` when a parent's document renders the
  linkage every time it renders the relationship, so a generated client can type those
  members as present. That holds for a relation declared `withData()` and for a
  `MorphToMany` identified by `identifiedBy()` or `identifiedByRows()`, when the adapter
  declares through `DeclaresRelationDataWithholding` that no caller can be refused the
  relation's data, since a refused relationship keeps its `links` and drops `data`. It
  holds too for a to-many declared `withoutLinks()`, which never defers its linkage and is
  left out whole when refused. A `queriedBy()` relation never renders `data` on a parent,
  and a to-one is left as it is. A sparse fieldset or a `hidden(when:)` predicate drops the
  whole member, which the requirement doesn't cover. The projector reads these facts from
  the relation's definition among the type's fields, so a relation with no definition
  requires nothing. The object is shared with the write bodies, where JSON:API requires
  `data` anyway. A document with such an object declares the `RENDERED_LINKAGE` contract
  tier in its [`x-generator`](#the-generator-contract-x-generator) stamp.
- **Pivot data, per direction.** A `belongsToMany` relation's linkage identifiers type
  their `meta.pivot` with one of two components. `<Type><Rel>Pivot` is what a response
  renders: every pivot field except a write-only one, each `required` unless its read
  visibility is request-conditional, and `null` admitted unless the value is guaranteed,
  as for an attribute. `<Type><Rel>WritePivot` is what a request may send: only the fields
  a write can set, with the ones every attach must supply in `required`. The response
  linkage reaches the first through `<Type><Rel>Relationship` and
  `<Type><Rel>RelationshipDocument`; the create, update and atomic bodies reach the second
  through `<Type><Rel>WriteRelationship`, and the relationship `PATCH` / `POST` / `DELETE`
  bodies through `<Type><Rel>RelationshipRequest`. Both are closed with
  `additionalProperties: false`, unless an `AdditionalProperties` entry among the pivot
  fields opens them, to any value or to the schema of its `of()` field. A host renders
  `meta.pivot` on every member of the response linkage, `{}` when the request hides every
  pivot field, so each response identifier lists `meta` in `required` and its `meta` lists
  `pivot`. A request identifier may leave both out. A relation declared with
  [`inverseOf()`](relations.md#listing-the-owners-of-link-rows-with-inverseof) is documented
  as the read-only `belongsToMany` that declares the same pivot fields and filters itself:
  the pivot schema, filters and sorts it inherits, and no relationship mutation.
- **Declared identifier meta.** A relation whose `identifierMeta()` declares its members
  (`fields:`) gets a `<Type><Rel>IdentifierMeta` component, projected under the read rules
  `<Type><Rel>Pivot` follows, and each response linkage identifier's `meta` references it.
  The object is closed unless an `AdditionalProperties` entry opens it. With a pivot too,
  `pivot` is one of its required properties, referencing `<Type><Rel>Pivot`. A polymorphic
  relation narrows its whole identifier union the same way. Requests never carry these
  members: they are read-only. A relation that declares none keeps an open `meta`. When a
  declared member is `required()` or `guaranteed()`, each response identifier lists `meta`
  in `required`, and since a request carries no such `meta`, the relation's create and
  update bodies take a `<Type><Rel>WriteRelationship` and its relationship mutations a
  `<Type><Rel>RelationshipRequest`, as a pivot relation's do. A relation whose
  `identifierMeta()` passes `component: 'Name'` references the named
  `#/components/schemas/Name` instead, which every relation naming it shares. Two
  different shapes under one name, or a name the document already generates, fail the
  projection. A pivot relation keeps its own `<Type><Rel>IdentifierMeta` either way, since
  its `pivot` differs per relation and the closed object lists it. A document whose
  identifiers require their `meta` declares the `REQUIRED_IDENTIFIER_META` contract tier,
  and one with a named identifier meta component the `NAMED_IDENTIFIER_META` tier, in its
  [`x-generator`](#the-generator-contract-x-generator) stamp.
- **Links, per context.** Each place a link renders has one shared component listing the
  members the server can put there: `ResourceLinks`, `DocumentLinks`, `CollectionLinks`,
  `RelationshipLinks`, `RelationshipDocumentLinks` and `RelatedDocumentLinks`. A type whose
  resources carry [declared links or action links](#links-and-describedby) gets its own
  `<Type>ResourceLinks`, extending `ResourceLinks` with them. A type whose resources carry
  no `self`, because it serves no fetch-one, is related-only or [opted out](links-and-meta.md#auto-emitted-links-you-dont-set-by-hand), gets its own
  too, listing its named links and no `self`. See
  [links and `describedby`](#links-and-describedby).
- **A typed `included`.** A compound document's `included` is an array whose items are a
  `oneOf` over the `<Type>Resource` of every type its `?include` paths reach, with a
  `type` discriminator mapping each type to its component. The reach is the one the
  operation's `include` enum and `fields[<type>]` parameters use: every type a listed path
  ends at, walked through the relation graph and through each member of a polymorphic
  segment, leaving out a type the server does not register. A related endpoint's
  `included` is rooted at the related type. A document whose paths reach nothing has no
  `included` member.
- **Atomic operations by kind.** With the [Atomic Operations](atomic-operations.md)
  extension on, `AtomicOperation` is a `oneOf` over one component per kind:
  `AtomicAddOperation`, `AtomicUpdateOperation` and `AtomicRemoveOperation` for a resource,
  and `AtomicRelationshipAddOperation`, `AtomicRelationshipUpdateOperation` and
  `AtomicRelationshipRemoveOperation` for a relationship. Each pins its `op` as a `const`,
  and a relationship kind needs a target that names the relationship, a `ref` with
  `relationship` or an `href` ending in `relationships/<name>`, which a resource kind
  refuses, so a valid operation matches exactly one kind. An add or update carries a
  `oneOf` over `<Type>AtomicAdd` or `<Type>AtomicUpdate`, discriminated by `type`. A
  relationship kind references `AtomicIdentifier`, the `oneOf` over each
  `<Type>AtomicIdentifier` discriminated by `type`, or `AtomicIdentifiers`, its array: the
  update takes an identifier, `null` or the array, and the add and remove take the array.
  Each `<Type>AtomicIdentifier` takes an `id` or a `lid`. A type the server gains adds a
  branch to `AtomicIdentifier` and leaves the operations unchanged, and the union keeps
  its `oneOf` and discriminator when the relations link to a single type.
  The relationships inside an add or update carry the same identifiers, so they can link
  a resource an earlier operation created.
  An `AtomicResult`'s `data` is the `anyOf` of the returned resource, discriminated over
  `<Type>Resource`, and the returned linkage, discriminated over
  `<Type>ResourceIdentifier`, since a resource with no attributes is also an identifier.
  A relation that types its identifiers' `meta`, with pivot fields or declared identifier
  meta, adds its own branch instead: the linkage its relationship endpoint returns, so a
  pivot relation's members require `meta.pivot` there too. A result does not name the
  operation that produced it, so each such relation is one more branch of the `anyOf`,
  emitted when one of its relationship operations can run. A type that only those
  relations link to is left out of the shared identifier union.
  Atomic metadata that implements `DeclaresAtomicTypes` names the types a batch may
  write. A type left off that list has no `<Type>AtomicAdd` or `<Type>AtomicUpdate`, no
  branch in the `AtomicAddOperation` or `AtomicUpdateOperation` union, no
  `<Type>Resource` branch in `AtomicResult`, and no kind of its own for declared `meta`.
  The shared remove and relationship kinds refuse a `ref` naming it with a `not` on its
  `type`, the same shape a declaring type's own kind uses. It keeps its
  `<Type>AtomicIdentifier`, because a listed type can still link to it. When the list is
  given and no listed type can take a kind, that kind is left out, and a list naming no
  type makes `AtomicOperation` a `not: {}` that accepts nothing. An operation addressing
  the type by `href` still matches the shared kind, and the adapter refuses it at runtime.
  The batch endpoint stops
  offering the error codes of that type's writes. A document whose metadata gives a list
  carries the `ATOMIC_TYPES` tier in its
  [`x-generator`](#the-generator-contract-x-generator) stamp. Returning `null` from `types()`
  leaves every type in, exactly as metadata without the interface does.
- **Pagination, filters, sorts, includes.** A collection `GET` advertises its `page[…]`
  parameters (per the resolved paginator kind), its declared `filter[…]` value schemas,
  its `sort` keys (and the patterns of its [sort families](#sort-families-x-sort-families)), and `include` — the last only when the type actually exposes an
  includable path, so `?include` is never advertised where the runtime would reject it.
  A to-many relation that declares a [default read order](relations.md#default-read-order)
  gives the `sort` parameter of its relationship and related endpoints that order as the
  schema's `default`, such as `["position", "-title"]`. Metadata reports it through
  `DeclaresRelationDefaultSort`. Every `sort` parameter carries an `example`, the
  [sort example](sorts.md#the-sort-example), and tables its
  [described keys](#sort-descriptions-x-sort-descriptions). A filter's declared
  [default](filters.md#default-values) is its `filter[<key>]` schema's `default`.
- **Attribute defaults.** A field's [`default()`](fields.md#default-on-create-default) is the
  `default` of its property in `<Type>CreateAttributes`, which the create request, an atomic
  add and an action taking the type as its request document share. The read and update
  schemas never carry one, and a [named shape](field-types.md) carries it in its create
  component alone. A document with one declares the `FIELD_DEFAULTS` contract tier in its
  [`x-generator`](#the-generator-contract-x-generator) stamp.
- **`?include` / `fields[…]` on writes.** These two shape the *rendered document*, not the
  query that selects it, so they belong to every operation that answers with a resource
  document — a `POST` create and a `PATCH` update as much as a `GET`, with the identical
  allowed-value enums, because the legal paths and members are a property of the type. A
  write that returns no such document takes neither: a `204` create or update, a delete
  (`204` or a meta-only `200`), and a relationship-endpoint mutation, whose echoed
  document is linkage and carries no `included` however the request is spelled. A custom
  action follows its declared body: one answering with a named type's document advertises
  **that** type's pair, even when it is mounted on another.
- **Filter values that carry a type.** A `filter[<key>]` gets its **container** shape from
  the filter kind — a set is an array, a range a `min`/`max` object, a presence-only filter
  a plain string whose description ends "Applied when present; value ignored." and whose
  example is `true` — and its **value** schema from
  the filter's declared [value constraints](filters.md#validating-filter-values). A filter
  that declared none falls back to the JSON type of the field it targets, matching the
  filter's column against the type's field inventory: a `Where` over an `Integer` documents
  as `{"type": "integer"}` where it used to document as `{}`. Only the type carries over —
  not the field's `format`, `enum` or length, which describe a document member rather than a
  comparison operand. Where the column resolves to no single scalar field — a relationship
  path, a group spanning several columns, a computed value, a composite — the value is
  `string`, which is what a query parameter is on the wire regardless.
- **Dates and times that mean it.** `format: date-time`, `date` and `time` are RFC 3339
  productions, so a [`DateTime` / `Date` / `Time`](field-types.md#datetime) field gets
  one only when its configured serialization format really writes that shape. A field
  that writes anything else is documented as a plain `string` and its shape is given by
  example in the `description`, so a generated client never coerces on a keyword the
  server does not honour. Note that `Time`'s `H:i:s` default carries no offset and so is
  not an RFC 3339 `full-time`.
- **Constraints, per representation.** Every built-in constraint with a JSON Schema
  keyword projects it: `minimum` / `maximum` / `exclusiveMinimum` / `exclusiveMaximum` /
  `multipleOf`, `minLength` / `maxLength` / `pattern`, `minItems` / `maxItems` /
  `uniqueItems`, `minProperties` / `maxProperties`, `enum`, `not`, and the `email` / `uri`
  / `uuid` / `ipv4` / `ipv6` formats. Which schema carries a keyword follows the context it
  is enforced in. The create shape takes the constraints that apply on create, and the
  update shape those that apply on update. The read shape takes only the constraints that
  apply on both writes. A constraint scoped to one write says what that write accepts, not
  what the server renders, so a create-only `maxLength(280)` narrows the create shape and
  nothing else, even on a field only a create can write (`readOnlyOnUpdate()`). A
  `readOnlyOnCreate()` enum with an `onUpdate()` subset reads as the whole enum, because
  the server may render cases no client is allowed to send. `null` goes the other way: the
  read shape admits it when any write that can set the field does. A
  filter value takes every constraint the filter declares, whatever its context, because
  the filter validator runs them all.
- **`null` on read unless guaranteed.** A response attribute admits `null` unless the
  server guarantees a value. A value is guaranteed when the closure producing it declares a
  non-null return type, or when the field declares
  [`guaranteed()`](fields.md#null-on-read-guaranteed). What a write requires doesn't count:
  a `required()` field a client can write still reads as nullable, since a create having to
  send a value says nothing about what the server renders later. Add `guaranteed()` to read
  it as non-null. Where no client write can set the value, `required()` can only be a
  promise about the response, so it drops `null` too: a read-only field, a member of a
  value no write sets, and a member of a document's, an action response's or a linkage
  identifier's declared `meta`.
  A read-only field and an
  [`on()`](fields.md#flattened-related-attributes-on) value admit `null` until asserted, and a
  field no write can set admits it whenever it declares `nullable()`, guaranteed or not. A
  nullable enum adds `null` to its `enum` list, or unions its `$ref` with `{"type":
  "null"}` and adds `null` to the `type` beside it; a nullable `OneOf` gains a `null` branch.
  Any other keyword that applies whatever the type and that `null` could fail, a `Shape`
  `oneOf` whose members carry no type, an `allOf`, a `not` other than `notIn()`'s or a
  `const`, moves into an `anyOf` beside `{"type": "null"}`, a `discriminator` moving with
  its `oneOf`, the way the compiled validation schema admits it. `Obj` and `Map` children, list
  elements' members and `OneOf` variants' members follow the same rule, each written only
  by the writes that can set the value around it, and the resource `id` is never null. So a client can trust a read type
  without `null`: that member always carries a value.
- **Presence is a separate promise.** The read shape's `required` lists every attribute a
  response without `fields[<type>]` always carries, `null` or not. A `hidden(when:)` or
  `writeOnly(when:)` member and a `sparseByDefault()` one are left out, since a response
  can omit them. A sparse fieldset can omit any member, so a client that sends one
  narrows the type itself. The rule recurses into `Map`, `Obj` and `OneOf` values: a
  nested object lists every child it renders, leaving out a write-only child (absent from
  the read `properties` too) and a `hidden(when:)` / `writeOnly(when:)` one, and a
  discriminated `OneOf` branch also requires its discriminator. An `extractUsing()` or
  `computedUsing()` value renders through those children like a stored one, so the same
  rule holds for it. A nested object whose `serializeUsing()` hook builds the value
  lists none, and a `OneOf` with such a hook stops requiring its discriminator, since
  the hook decides its shape. Its `properties` are still projected from the declared
  children, but the hook's return value goes out as it is, so keep it to the declared
  shape or the response won't match the documented one. A nullable nested
  object can still be `null`; when it is present, its required children are there.
- **`required()` means non-empty too.** A `Required` field must be present on create and
  may never be empty, so a required string carries `minLength: 1`, a required list
  `minItems: 1` and a required `ArrayHash` / `Map` / `Obj` `minProperties: 1`, in each
  shape the `Required` applies to (a larger declared minimum is kept). A required number
  or boolean gains nothing.
- **Conditional rules stay out of the keywords.** A constraint inside `when()` holds only
  for the requests its condition admits, so none of its keywords project. The schema gets
  a note in its `description` instead. A conditional `nullable()` does widen the type to
  admit `null`, since some requests may send it. An `Ip` that accepts either family has no
  `format`, because `ipv4` alone would reject its IPv6 addresses. An `anyOf` from
  `atLeastOneOf()` keeps every alternative whatever its context, since dropping one would
  reject values the server accepts.
- **Repeated constraints all hold.** Every `each()` that applies to a write adds to the
  list's `items`, whether declared directly or inside `sequentially()`: their `in()` values
  intersect, the first backed enum among them owns the reference, and their other keywords
  merge. A second `notIn()` adds its values to the first one's `not`, and a second
  `atLeastOneOf()` or `Shape` joins an `allOf` beside the first one's combinator. A bound
  declared twice keeps the stricter one, so `minLength(5)->minLength(2)` documents
  `minLength: 5`, and the same goes for `min()`, `max()`, the exclusive bounds and the
  length, item and property counts. Two integer `multipleOf()` values become their least
  common multiple; any other pair, and a second `pattern()` or `format`, joins the `allOf`
  beside the first. A write narrows only its own schema, so an `onUpdate()` `maxLength()`
  tightens updates and leaves reads and creates alone. The compiled validation schema
  follows the same rules. A value holding such a condition in its `allOf`, two of `oneOf`,
  `anyOf` and `allOf`, or an enum reference sharing its `allOf` with another condition
  raises the document's [`x-generator`](#the-generator-contract-x-generator) stamp, since a
  generator reading only the first condition accepts values the server refuses. So does a
  nullable value whose `oneOf`, `not` or `const` moves beside a `null` branch.

### Nested fieldsets

A `fields[<type>]` parameter's items are the enum of the type's members. When the type has
an attribute declaring a [nested fieldset](field-types.md#nested-fieldsets), the items become
an `anyOf` of that enum and one string `pattern` per path a member may select:
`<attribute>.<key>` for each such attribute, `<attribute>.<key>.<key>` for each object
inside it that declares a nested fieldset too, at any depth, and `<attribute>.*` and
`<attribute>.*.<key>` for a list whose element declares them, and for a `OneOf`, wherever
it sits, the paths of every variant that declares them:

```json
"items": {
  "anyOf": [
    { "type": "string", "enum": ["name", "address", "totals", "lines"] },
    { "type": "string", "pattern": "^address\\.(?:[a-z]+)$" },
    { "type": "string", "pattern": "^address\\.geo\\.(?:lat|lng)$" },
    { "type": "string", "pattern": "^totals\\.[^.,*]+$" },
    { "type": "string", "pattern": "^lines\\.\\*$" },
    { "type": "string", "pattern": "^lines\\.\\*\\.(?:sku|quantity|price)$" },
    { "type": "string", "pattern": "^lines\\.\\*\\.price\\.(?:amount|currency)$" }
  ]
}
```

Each pattern wraps the declared key pattern of its last object. A nested object reached
through a declared child names that child, so `geo` appears literally, and one reached
through the members of an open object repeats the open object's key pattern. A list's own
pattern ends in a literal `\.\*`, as a key pattern does for an object, and selects every
item whole, the same as listing the list; its element's paths follow that segment. A child the parent's
pattern doesn't match, or one that never renders, adds no pattern, nor does a list whose
element declares no nested fieldset. An object declaring only a predicate can't say which
keys it takes, so its pattern admits any key up to the next `.`, comma or `*`, and the
server still rejects one the predicate refuses. The parameter's description names the
attributes and the lists and the [Nested Fieldsets profile](profiles/nested-fieldsets.md),
which the server applies to a narrowed response, and mentions nested keys and nested
lists when the type has any. The `JsonApi` component
lists the profile with the others when the server registers it. The attribute's own schema
is unchanged. A document with such a parameter declares the `NESTED_FIELDSETS` contract tier
in its [`x-generator`](#the-generator-contract-x-generator) stamp.

### Polymorphic relations with one type

A `MorphTo` or `MorphToMany` is projected as a union of its member types even when it
declares only one. `MorphTo::make('subject', ['people'])` gets the same shape a
`MorphTo` over two types gets, with one member, where a `BelongsTo` to `people` gets a
plain `$ref`:

- its linkage identifier is
  `{"oneOf": [{"$ref": "#/components/schemas/PeopleResourceIdentifier"}], "discriminator": {"propertyName": "type", "mapping": {"people": "#/components/schemas/PeopleResourceIdentifier"}}}`,
  in the relationship object, the relationship document and the write bodies;
- the `data` of its related document or related collection is the same `oneOf` over the
  member resources, its discriminator mapping each type to its `<Type>Resource`;
- its related and relationship endpoints take no `filter`, `sort` or `page` parameters
  from the related type. Its related `?withCount` offers every relation that any of its
  related types counts, since each member renders its own total
  ([counting on a mixed-type response](relations.md#counting-on-a-mixed-type-response)).
  A relation's own filters and sorts, and the `fields[<type>]` parameters, are unchanged.

A `MorphToMany` declared with [`identifiedByRows()` or `identifiedBy()`](relations.md#identifying-the-members-without-loading-them)
is the one exception, projected the same whichever it uses: its relationship endpoint pages its stored pairs, so it takes the
same `page` and `withCount` parameters as its related endpoint. With
[pivot fields](relations.md#pivot-fields-on-the-link-rows) on its link rows, both its
endpoints also take the `filter[<key>]` and `sort` parameters of the relation's own
filters and sorts, which metadata reports as the pivot ones, and its linkage identifiers
type `meta.pivot` with the `<Type><Rel>Pivot` and `<Type><Rel>WritePivot` components a
`BelongsToMany` gets, joined to the member union by an `allOf`. A document holding such a
relation declares the `IDENTIFIED_PIVOTS` contract tier. Metadata says the relation
is identified through `DeclaresIdentifiedMembers`; metadata that doesn't implement it
projects the endpoint with no parameters.

A relation declared with [`queriedBy()`](relations.md#querying-the-members-with-a-closure)
projects the same endpoint, its `filter[<key>]` and `sort` parameters being every filter and
sort the relation declares, which metadata reports from `filters()` and `sorts()`. Its
relationship object in a parent's document carries no example and says that it renders no
`data`, and a parent's example document shows its links only. Its relationship and related reads carry
[`x-mcp: {"parentLinkage": false}`](#queried-linkage-for-mcp-servers-x-mcp). Metadata says so
through `DeclaresQueriedMembers`.

So a generated client already types the relation as polymorphic, and adding a second type
later adds a member rather than changing every input that carries the relation. The
projector learns that a relation is polymorphic from `DeclaresPolymorphicRelation` on its
[metadata](#the-metadata-contract); metadata that doesn't implement it decides by the
number of types, as before.

### The error-code catalogue

Every [typed exception](errors-and-exceptions.md) core raises carries a stable `code`, a
fixed HTTP status, a default title and, usually, a known `source` member. The projection
groups the codes into **shapes**: the codes at one status that fill the same `source`
member and declare the same `meta` share one schema component, and each code is a `const`
branch of that component's `code`. A generated client still offers a typed exception per
code, and a new code usually adds one branch rather than a component:

```yaml
components:
  schemas:
    Error400Parameter:
      title: A 400 error caused by a query parameter
      description: A `400` error. Its `code` is one of the branches below, … `source.parameter` names the query parameter at fault.
      allOf:
        - $ref: '#/components/schemas/Error'
        - type: object
          properties:
            code:
              anyOf:
                - type: string
                  const: FIELDSET_MEMBER_UNRECOGNIZED
                  title: Fieldset member is unrecognized
                  description: A `fields[TYPE]` parameter names a member that type does not have. Request only the attributes and relationships the type declares.
                - type: string
                  const: QUERY_PARAM_UNRECOGNIZED
                  title: Query parameter is unrecognized
                  description: …
                - …
            status: { type: string, const: '400' }
            source: { type: object, required: [parameter] }
          required: [code, status, source]
```

A shape **narrows** the shared `Error` rather than restating it, so the member vocabulary
lives in one place. `code` and `status` are pinned, the code to one of its branches and the
status to a `const`: they are the machine and HTTP contract and no
[message resolver](errors-and-exceptions.md#localizing-and-overriding-error-copy) can change
them. `title` stays a plain string, because a resolver replaces it per locale; core's
default is the `title` annotation on the code's branch. `source` names the member every code
in the shape always fills, so a client can read `source.parameter` without a null check on
the codes that guarantee it. The `code` is an `anyOf` even when the shape holds one code, so
adding a code is always one more branch.

A shape is named for its status, then its `source` member, then, when it declares `meta` or
only some operations offer it, its first code: `Error400Parameter`, `Error406Header`,
`Error404ResourceNotFound`, `Error403InsufficientScope`, `Error400ParameterCursorMalformed`.

Each branch's `description` says what its code means and what a client should do about it,
which a generator can carry onto the typed exception it emits. Every code core ships has a
description; your own codes get one from the
[descriptor](errors-and-exceptions.md#telling-api-consumers-what-a-code-means), and a code
without one projects its branch without it. A code's example `detail`, `source` and `meta`
are in its entry of the error responses' [examples](#operation-examples), not on the schema.

**Meta.** A code whose descriptor [declares its `meta`](errors-and-exceptions.md#declaring-what-an-error-puts-in-meta)
gets a closed `meta` object built from those members, with the same field builders and the
same projection an attribute uses, so a backed enum or a named shape in it references the
component the rest of the document uses. `meta` is required when a member is declared
`required()` and optional otherwise. `INSUFFICIENT_SCOPE` shows both kinds:

```yaml
    Error403InsufficientScope:
      title: Insufficient scope
      allOf:
        - $ref: '#/components/schemas/Error'
        - type: object
          properties:
            code: { anyOf: [ { type: string, const: INSUFFICIENT_SCOPE, title: Insufficient scope, description: … } ] }
            status: { type: string, const: '403' }
            meta:
              type: object
              properties:
                requiredScopes: { type: array, items: { type: string }, description: Every scope the request needs. }
                missingScopes:  { type: array, items: { type: string }, description: The required scopes the access token does not grant. }
                include:        { type: string, description: … }
              required: [requiredScopes, missingScopes]
              additionalProperties: false
          required: [code, status, meta]
```

What a shape does **not** carry is the error's interpolation context. The
`{placeholder}` tokens core fills into `title` and `detail` are resolved before the
response leaves, so the context itself never reaches a client. Describing its shape in a
document a client reads would describe something it can never receive. Those tokens are a
PHP-side API and live on the
[descriptor](errors-and-exceptions.md#which-placeholders-a-code-offers), where whoever
writes a replacement template is already working.

`ErrorDocument.errors.items` then offers the catalogue:

```yaml
items:
  anyOf:
    - $ref: '#/components/schemas/Error'          # the open branch
    - $ref: '#/components/schemas/Error400Parameter'
    - …
```

**The first branch is the generic `Error`, and it is load-bearing.** Your application
throws error codes this projection has never heard of, and a closed `oneOf` would make
those documents fail your own published schema. The `anyOf` is a **catalogue, not a
constraint**: it constrains nothing, and that is the point. A generator reads the named
shapes for the codes it can type and falls back to a status-based exception, raw code
intact, for anything else.

The catalogue is registration-aware, like the rest of the document: a code that depends
on a capability your server does not offer is left out entirely. The atomic and local-id
codes need the [Atomic Operations](atomic-operations.md) extension; `CURSOR_MALFORMED` /
`CURSOR_STALE` need a cursor-paginated collection; `PAGINATION_KIND_UNKNOWN` needs a
`MultiPaginator` menu; `RELATIONSHIP_COUNT_NOT_ALLOWED` needs the Countable profile;
the client-id codes need a type that permits one; and the whole request-document family
(bad JSON, missing `data`, an unacceptable `type`, …) needs a server that accepts a
request body somewhere — a CRUD write, a mutable relationship endpoint, an action taking a
document, or the atomic batch.

Past that gate, each of core's codes is offered only on the operations whose runtime can
raise it, the way a [scoped code](#scoping-a-code-to-the-operations-that-raise-it) is.
What a type, relation or action declares narrows that further, and a code no operation can
raise is left out, such as `FILTER_VALUE_INVALID` on a server that declares no filter:

| Codes | Offered on |
| --- | --- |
| `QUERY_PARAM_UNRECOGNIZED`, `QUERY_PARAM_MALFORMED`, `MEDIA_TYPE_UNACCEPTABLE`, `MEDIA_TYPE_UNSUPPORTED`, `METHOD_NOT_ALLOWED`, `APPLICATION_ERROR` and `NO_RESOURCE_REGISTERED` | every operation |
| `ACCESS_DENIED`, `AUTHENTICATION_REQUIRED` | the operations the adapter says its security layer can refuse, and the batch when it can be refused or runs a write that can; every operation when it does not say |
| `FIELDSET_MEMBER_UNRECOGNIZED` | every operation, on a strict server with a type declaring its fields |
| `RESPONSE_BODY_INVALID_JSON`, `RESPONSE_BODY_INVALID_JSON_API` | every operation, on a server that validates its responses |
| `SORTING_UNSUPPORTED` | a collection read, or a to-many's related or relationship read, whose sort vocabulary is empty |
| `SORTING_UNRECOGNIZED` | a collection read, or a to-many's related or relationship read, that declares a sort |
| `FILTERING_UNRECOGNIZED` | a collection read, a related or relationship read, and a collection action that takes filters |
| `FILTER_VALUE_INVALID` | those of the reads and actions above that declare a filter |
| the four above, with the [Relationship Queries](profiles/relationship-queries.md) profile | also every operation documenting `relatedQuery`, by the vocabulary of the relations it addresses: `SORTING_UNSUPPORTED` where an addressed to-many sorts by nothing, `SORTING_UNRECOGNIZED` where one sorts by something, `FILTERING_UNRECOGNIZED` always, and `FILTER_VALUE_INVALID` where an addressed relation declares a filter |
| `INCLUSION_UNRECOGNIZED` | a collection or single read, a create, an update, a related or relationship read, a relationship mutation echoing its linkage, an action answering with a resource, and the atomic batch |
| `INCLUSION_UNSUPPORTED` | only the operations whose type declares that its handler refuses `include` |
| `INCLUSION_NOT_ALLOWED` | the same operations as `INCLUSION_UNRECOGNIZED`, where the document's root has an allow-list or excluded paths, or the include tree reaches a relation that cannot be included or is gated by `cannotBeIncluded(when:)` |
| `INCLUSION_DEPTH_EXCEEDED` | the same operations, where the root's maximum include depth, its own or else the server's, is set |
| `RELATIONSHIP_COUNT_NOT_ALLOWED` | every operation rendering a document: the reads, a create or update answering with its resource, a relationship mutation echoing its linkage, an action answering with a resource, and the atomic batch |
| `CURSOR_MALFORMED`, `CURSOR_STALE` | a collection read, or a to-many's related or relationship read, whose `page` pages by cursor, bare or as a menu arm |
| `PAGINATION_KIND_UNKNOWN` | the reads whose `page` is a `MultiPaginator` menu |
| `INSUFFICIENT_SCOPE` | an operation needing scopes of its own, a read, create, update or related read with a path to include, and the batch when it or a write it runs needs scopes |
| `RESOURCE_NOT_FOUND` | every operation addressing a resource, a create of a type with a relation it may set whose linkage can name a missing resource, and an action on a resource or taking a document; never a collection read |
| `RELATIONSHIP_NOT_EXISTS` | the relationship mutations, and the related and relationship reads of a relation that a `hidden(when:)` or `writeOnly(when:)` predicate can hide, or, on the relationship read, that renders only when `fields[<type>]` names it |
| `REQUEST_BODY_INVALID_JSON` | a create, an update, a relationship mutation, an action taking a document, and the atomic batch |
| `REQUEST_BODY_INVALID_JSON_API` | the same on a server validating request documents; otherwise only a create or update, and the batch, on a server checking a resource object's members |
| `REQUIRED_TOP_LEVEL_MEMBERS_MISSING`, `TOP_LEVEL_MEMBERS_INCOMPATIBLE`, `TOP_LEVEL_MEMBER_NOT_ALLOWED`, `LOCAL_ID_NOT_SUPPORTED` | the same, except the atomic batch |
| `DATA_MEMBER_MISSING`, `RESOURCE_TYPE_MISSING`, `RESOURCE_ID_INVALID`, `ATTRIBUTE_MEMBER_UNRECOGNIZED` | a create, an update, and an action taking a document |
| `RESOURCE_TYPE_UNACCEPTABLE` | the same, and a relationship mutation |
| the `RESOURCE_IDENTIFIER_*` codes | a relationship mutation, and a create, update or document action whose type declares a relation |
| `RELATIONSHIP_TYPE_INAPPROPRIATE` | a relationship mutation, and a write of a type with no field inventory whose hydrator checks cardinality |
| `ATTRIBUTE_VALUE_INVALID` | a create, an update, an action taking a document, and a mutation of a relation with pivot fields |
| `ATTRIBUTE_WRITE_PROHIBITED` | a create, an update, and an action taking a document, of a type declaring an attribute that is read-only for that write, unconditionally or by a `readOnly(when:)` predicate |
| `RELATIONSHIP_WRITE_PROHIBITED` | a create, an update, and an action taking a document, of a type declaring a relationship that is read-only for that write, unconditionally or by a `readOnly(when:)` predicate, and not hidden |
| `RELATED_ATTRIBUTE_OWNER_MISSING` | the same, of a type with an attribute flattened `on()` a relation |
| `RESOURCE_ID_MISSING` | an update |
| `RESOURCE_ID_CONFLICT` | an update, but not inside the atomic batch |
| `CLIENT_GENERATED_ID_NOT_SUPPORTED` | the create of a type that refuses a client id, and an action whose document input is such a type |
| `CLIENT_GENERATED_ID_REQUIRED` | the create of a type that requires a client id, and such an action |
| `CLIENT_GENERATED_ID_ALREADY_EXISTS` | the create of a type that permits a client id and whose data layer detects a taken one, and such an action |
| `RESOURCE_ID_UNDECODABLE` | the create of a type that permits a client id and encodes its ids, and such an action |
| `FULL_REPLACEMENT_PROHIBITED` | a relationship replacement the relation does not always allow or whose data layer can refuse to detach a member, and the update of a type with such a relation, where a relation read-only on update, always or by a `readOnly(when:)` predicate alone, does not count |
| `ADDITION_PROHIBITED` | a relationship addition the relation does not always allow |
| `REMOVAL_PROHIBITED` | a relationship removal, or the replacement of a to-one, which `null` clears, that the relation does not always allow or whose data layer can refuse, and the update of a type with such a to-one, where a to-one read-only on update, always or by a `readOnly(when:)` predicate alone, does not count |
| `MEMBERSHIP_CHANGE_PROHIBITED` | the relationship replacement of a relation declared `cannotChangeMembership()`, and the update of its type |
| `MEMBER_MOVE_PROHIBITED` | the relationship addition and replacement of a relation whose metadata says it can refuse a member move, the create of its type unless the relation is read-only on create, and the update of its type unless the relation refuses replacement |
| the atomic and local-id codes | the atomic batch |

The batch offers a code when it can perform a write that does, since a batch entry runs that
write through the same handler, unless the batch skips that check: its document has no
top-level `data`, its entries may carry a `lid`, and nothing checks an entry's `id` against
its `ref`. It also offers `ADDITION_PROHIBITED`, `FULL_REPLACEMENT_PROHIBITED` or
`REMOVAL_PROHIBITED` when a relation refuses that mutation outright, since a batch entry can
still target one. A code the batch raises itself, such as a
malformed body, is always offered there.

A delete, a single read, a write or a relationship mutation never reads `sort` or `filter`,
so those codes stay off them, and a cursor-paged collection leaves your deletes and
single-resource reads untouched.

Some of these facts core reads from your definitions, through the fields a type reports: a
`readOnly(when:)`, `hidden(when:)` or `writeOnly(when:)` predicate, a relation's
`cannotReplace(when:)`, `cannotAdd(when:)`, `cannotRemove(when:)` or
`cannotBeIncluded(when:)`, and whether the `Id` field has an encoder. The rest only an
adapter knows, and it says so through an opt-in interface on its metadata:

| Interface | On | Decides |
| --- | --- | --- |
| `DeclaresOperationSecurity` | the server | `ACCESS_DENIED` and `AUTHENTICATION_REQUIRED`, per operation |
| `DeclaresStrictQueryParameters` | the server | `FIELDSET_MEMBER_UNRECOGNIZED` |
| `DeclaresDocumentValidation` | the server | `REQUEST_BODY_INVALID_JSON_API` and the `RESPONSE_BODY_INVALID_*` codes |
| `DeclaresMaxIncludeDepth` | the server | `INCLUSION_DEPTH_EXCEEDED`, for a root with no depth of its own |
| `DeclaresIncludeSafeguards` | a type | `INCLUSION_NOT_ALLOWED` and `INCLUSION_DEPTH_EXCEEDED` where it is the root |
| `DeclaresInclusionUnsupported` | a type | `INCLUSION_UNSUPPORTED` |
| `DeclaresClientIdCollisions` | a type | `CLIENT_GENERATED_ID_ALREADY_EXISTS` |
| `DeclaresHydratorCardinality` | a type with no field inventory | `RELATIONSHIP_TYPE_INAPPROPRIATE` on its writes |
| `DeclaresDetachmentRefusal` | a relation | `FULL_REPLACEMENT_PROHIBITED` and `REMOVAL_PROHIBITED` from the data layer |
| `DeclaresLinkageResolution` | a relation | `RESOURCE_NOT_FOUND` on a create |
| `DeclaresMemberMoveRefusal` | a relation | `MEMBER_MOVE_PROHIBITED`, never offered when undeclared |

Where neither tells, the code is offered, because a missing code hurts a client more than a
spare one: metadata implementing none of these documents what it did before, except
`INCLUSION_UNSUPPORTED` and `MEMBER_MOVE_PROHIBITED`, which nothing raises unless a type or
relation declares it.

Each rule's codes form shapes of their own, so `Error400ParameterCursorMalformed` keeps
its name when another collection starts paging by cursor, and never takes in a code of
another rule that happens to reach the same operations. A status every operation shares
no code at still gets its `ErrorDocument<status>`, offering only the generic `Error`, for the
operations outside every scope at that status.

### Scoping a code to the operations that raise it

Most codes can arrive on any operation, but an application's own codes are often endpoint
specific: a lock on an update, a payment check on one action. An error names the operations
it can arrive on with a `scope` on its descriptor:

```php
use haddowg\JsonApi\Exception\ErrorScope;

new ErrorDescriptor(
    code: 'ARTICLE_LOCKED',
    status: 409,
    title: 'Article locked',
    scope: ErrorScope::on('articles', 'update', 'delete'),
);
```

`ErrorScope::on()` names operations of one type in the grammar operation examples and
scopes are keyed by (`update`, `fetchRelated.author`, `action.publish.post`), or every
operation of the type when it names none. `ErrorScope::kinds()` covers operations of a kind
on every type, for an error that is not one type's, and `and()` combines scopes. The Atomic
Operations endpoint offers a code whose scope names `OperationKind::Atomic`, and one whose
scope covers a create, update, delete or relationship write, since a batch entry runs that
write through the same handler. A code scoped to reads stays off the batch. For an
error you do not own, catalogue it through a `ScopedErrorSource`, whose scope replaces the
descriptor's, and for one of core's codes the operations its rule reaches:

```php
new ScopedErrorSource(ErrorScope::on('articles', 'action.purchase.post'), PaymentRequired::class)
```

A scoped code is catalogued like any other, in a shape of its own scope named after its first
code (`Error409ArticleLocked`), and only the operations it is declared for offer it. Each of
them answers the code's status with an error document of its own, offering the codes every
operation raises at that status plus its scoped ones, and gains that status if it did not
advertise it already. The rest keep the shared response. A name that is not an operation
name fails when the scope is built, and a scope naming a type the server does not register
covers nothing on it.

```yaml
paths:
  /articles/{id}:
    patch:
      responses:
        '409':
          description: Conflict — the request conflicts with the resource state (e.g. a type or id mismatch).
          content:
            application/vnd.api+json:
              schema: { $ref: '#/components/schemas/ArticlesUpdate409' }
              examples:
                RESOURCE_TYPE_UNACCEPTABLE: { $ref: '#/components/examples/RESOURCE_TYPE_UNACCEPTABLE' }
                ARTICLE_LOCKED: { $ref: '#/components/examples/ARTICLE_LOCKED' }

components:
  schemas:
    ArticlesUpdate409:
      type: object
      properties:
        errors:
          type: array
          minItems: 1
          items:
            anyOf:
              - { $ref: '#/components/schemas/Error' }
              - { $ref: '#/components/schemas/Error409PointerResourceIdConflict' }
              - { $ref: '#/components/schemas/Error409ArticleLocked' }
        links: { $ref: '#/components/schemas/Links' }
        meta: { $ref: '#/components/schemas/Meta' }
        jsonapi: { $ref: '#/components/schemas/JsonApi' }
      required: [errors]
```

The document is named for the operation and the status, never for the codes it offers, so a
scoped code joining or leaving an operation changes what its document offers and leaves its
name, and the type a generated client imports for it, alone. The name is the type's
PascalCase base followed by the operation:

| Operation | Error document at `409` |
|---|---|
| `update` of `campaign-template-bindings` | `CampaignTemplateBindingsUpdate409` |
| `fetchCollection`, `fetchOne`, `create`, `delete` of `articles` | `ArticlesFetchCollection409`, `ArticlesFetchOne409`, `ArticlesCreate409`, `ArticlesDelete409` |
| `fetchRelated.author`, `updateRelationship.author` of `articles` | `ArticlesAuthorFetchRelated409`, `ArticlesAuthorUpdateRelationship409` |
| `fetchRelationship.tags`, `addRelationship.tags`, `removeRelationship.tags` of `articles` | `ArticlesTagsFetchRelationship409`, `ArticlesTagsAddRelationship409`, `ArticlesTagsRemoveRelationship409` |
| the `publish` action of `articles` | `ArticlesPublishAction409` |
| the `POST` of an `export` action answering `GET` and `POST` | `ArticlesExportActionPost409` |
| the Atomic Operations endpoint | `AtomicOperations409` |

An action takes its method in the name only when it answers to several, as its `operationId`
does. A relation is named by its member name, as in its `operationId`. Two operations whose
names come out the same, or a name another component already holds, fail the projection
with an exception naming both, as any other clashing generated name does. Rename the type,
relation or action.

An operation's own document references the shared shapes, `Error` and the `Links`, `Meta`
and `JsonApi` members, and copies none of them. It carries no description: the explanation
of why the list stays open lives once, on the shared `ErrorDocument<status>`, and applies to
it unchanged. Its response sits inline in the operation, so there is one set of
per-operation names, the documents, and no response component beside each.

Each code's example is one `components.examples` entry, keyed by the code, which every
response offering the code references, so an operation's own response adds a reference per
code rather than a copy.

One example per code means one `source.pointer` per code. `FULL_REPLACEMENT_PROHIBITED`,
`ADDITION_PROHIBITED`, `REMOVAL_PROHIBITED`, `MEMBERSHIP_CHANGE_PROHIBITED` and
`RELATIONSHIP_TYPE_INAPPROPRIATE` show the pointer a create or update returns,
`/data/relationships/<name>`. On a relationship operation and on the Atomic Operations
endpoint the example's pointer is therefore not the one that operation returns. The table
under [where a refusal points](relationship-mutation.md#where-a-refusal-points) lists the
pointer each path returns.

### The shared error responses

An operation does not describe its error bodies. Unless it raises a scoped code at that
status, it `$ref`s one of the shared responses under `components.responses`, named for the
HTTP status:

```yaml
paths:
  /articles/{id}:
    get:
      responses:
        '200': { … }
        '406': { $ref: '#/components/responses/NotAcceptable' }

components:
  responses:
    NotAcceptable:
      description: Not Acceptable — the `Accept` header could not be satisfied.
      content:
        application/vnd.api+json:
          schema: { $ref: '#/components/schemas/ErrorDocument406' }
```

One response component per status your server advertises — nothing more, in keeping with
the rest of the document. Each is named for its status's reason phrase (`UnprocessableEntity`,
`PaymentRequired`, `TooManyRequests`, …); a status without one is named `Status<code>`. An endpoint that phrases a status its own way keeps its wording
on the `$ref` as an OAS 3.1 Reference Object `description`, which overrides the
component's; the [Atomic Operations](atomic-operations.md) batch does this for the six it
describes in terms of an operation within the batch rather than the request as a whole.

**Each response carries the narrowest error document its status supports.** Every
catalogued shape pins its `status` to a `const`, so `ErrorDocument406` is the error document
whose `errors.items.anyOf` offers only the shapes whose codes can arrive with a `406` on any
operation — and the open generic `Error` still leads it. Since nearly every operation offers
`400` and `404` codes of its own, those statuses usually answer with an operation's own
document, and a status no operation answers from a shared response has no component. A status the catalogue claims no
code for keeps the generic `ErrorDocument`, such as a status whose codes your feature set
gated out. `401` and `403` narrow like the rest: core catalogues `AUTHENTICATION_REQUIRED`
and `ACCESS_DENIED` for the adapters to render when the framework's security layer refuses a
request, so `ErrorDocument401` offers the one and `ErrorDocument403` offers the other. The
write-side `403` codes are the writes' own.

Two things follow, and the second is easy to miss. The `anyOf` is still a catalogue and
still not a constraint — your own `422` code validates against `ErrorDocument422` for the
same reason it validates against `ErrorDocument`. And a document's status is the status
*class* its errors share: a response that collects a `422` and a `409` goes out as a `400`
([errors and exceptions](errors-and-exceptions.md)), so a `400`
body can carry an error object whose own `status` member reads `"422"`. The generic branch
absorbs that and validation passes. Read the per-status list as the codes that status
usually carries, not the codes it can only carry.

**Adding your own codes to the catalogue.** Implement `DescribedErrorInterface` on your
exception and build its errors through the descriptor:

```php
use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorContextType;
use haddowg\JsonApi\Exception\ErrorDescriptor;
use haddowg\JsonApi\Exception\ErrorSourceShape;
use haddowg\JsonApi\Schema\Error\ErrorSource;

final class SeatsSoldOut extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct(public readonly string $performance)
    {
        parent::__construct("No seats remain for '$performance'.", self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'SEATS_SOLD_OUT',
            status: 409,
            title: 'Seats are sold out',
            context: ['performance' => ErrorContextType::Str],
            source: ErrorSourceShape::Pointer,
        );
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(
            detail: "No seats remain for '{performance}'.",
            context: ['performance' => $this->performance],
            source: ErrorSource::fromPointer('/data/relationships/performance'),
        )];
    }
}
```

Then point the server at it. The catalogue is assembled from
[sources](errors-and-exceptions.md#contributing-your-codes-to-the-catalogue): core's own
always, plus whatever the server's metadata contributes through `ContributesErrorCodes`.
Contribution is per server, so `SEATS_SOLD_OUT` is documented on the servers that can
raise it and nowhere else, and two classes claiming one `code` are refused rather than
silently merged. The Symfony and Laravel integrations wire a source from their own
discovery, so in those apps the exception above is catalogued by writing it.

### Links and `describedby`

The server renders the links it builds as [link objects](links-and-meta.md#built-links-are-link-objects),
and the links components describe exactly that. There is one per context, shared by every
type and relation:

| Component | Used by | Members |
|---|---|---|
| `ResourceLinks` | each `<Type>Resource` without named links | `self` |
| `DocumentLinks` | each `<Type>Document` | `self`, `describedby` |
| `CollectionLinks` | each `<Type>Collection` | `self`, `describedby`, `first`, `prev`, `next`, `last` |
| `RelationshipLinks` | each `<Type><Rel>Relationship` | `self`, `related`, `first`, `prev`, `next`, `last` |
| `RelationshipDocumentLinks` | each `<Type><Rel>RelationshipDocument` | `self`, `related`, `first`, `prev`, `next`, `last`, `describedby` |
| `RelatedDocumentLinks` | each `<Type><Rel>RelatedDocument` and `<Type><Rel>RelatedCollection` | `self`, `describedby`, `first`, `prev`, `next`, `last` |

Each member points at `RenderedLink`, the object form the server renders (`href`, plus
`describedby` and `meta` when present), and none is required. `describedby` is listed only
when the metadata names the document's URL. A member is listed when some response in that
context can render it, so a to-one relationship's links admit pagination members it never
renders, and a relationship object whose relationship endpoint isn't exposed admits a
`self` it never renders; each component's description says when each member is present.
A component is emitted only when something references it, so a server without relations
has no `RelationshipLinks`. Error documents keep the generic `Links`.

```json
"CollectionLinks": {
  "type": "object",
  "description": "The top-level `links` of a document whose primary data is a collection. The pages are present when the collection is paginated.",
  "properties": {
    "self": { "$ref": "#/components/schemas/RenderedLink", "description": "The URL that produced the document." },
    "describedby": { "$ref": "#/components/schemas/RenderedLink", "description": "The OpenAPI operation that describes the document." },
    "first": { "$ref": "#/components/schemas/RenderedLink", "description": "The `first` page of the collection, when there is one." },
    "prev": { "…": "…" },
    "next": { "…": "…" },
    "last": { "…": "…" }
  },
  "additionalProperties": { "$ref": "#/components/schemas/LinkObject" }
}
```

`additionalProperties` stays the open `LinkObject` (a string, a link object or `null`),
because a `getLinks()` override can add any link in any shape. `RenderedLink`'s description
says once that a response's `href` is absolute to the request host unless the server pins
its links to a configured base URI.

The link schemas carry no examples. The [operation examples](#operation-examples) show
every document whole, links included: each link built from the document's first server
URL plus its path, with the type's `Id` example in place of `{id}`, and the pagination
links of page two under the paginator's configured keys. That is where a type's own URLs
appear. The `describedby` in an example is present only when the metadata names the
document's URL and the document carries the operation; it is built from the same path
templates the projector keys `paths` by, so the two can't drift.

`LinkObject` keeps an example of its own: the resource URL of the first registered type that has a `self`, with its
example id (else `1`), plus a `describedby` pointing at that type's fetch-one operation when
the server renders link objects and names its document URL. The generic `Links` that error
documents use keeps a one-link example, and the free-form `Meta` component an empty `{}`,
because a sampler would otherwise fill those open objects with invented members.

A type whose resources carry [declared links](links-and-meta.md#declared-links) or
[action links](links-and-meta.md#action-links) gets its own `<Type>ResourceLinks`: an
`allOf` of the shared `ResourceLinks` and an object holding one property per named link,
none of them required, since a link whose href resolves to `null` is left out. Its
`<Type>Resource` points there instead of at `ResourceLinks`. Each named link still
satisfies `ResourceLinks`' `additionalProperties`, since every link shape is a
`LinkObject`. A link with `meta` members or a static member, one of `rel`, `title`, `type`,
`hreflang` and `describedby`, gets its own object schema: `href`, each static member as a
`const`, and a `meta` object whose properties are the declared members, each projected the
way an attribute is on a read, with its type, constraints, description and example. `meta`
lists as required every member a request cannot hide, and the link lists `meta` when
there is one. A link with neither takes the open `LinkObject` union, as an author-supplied
link does:

```json
"FilesResourceLinks": {
  "description": "The `links` of a resource object of type `files`.",
  "allOf": [
    { "$ref": "#/components/schemas/ResourceLinks" },
    {
      "type": "object",
      "properties": {
        "upload": {
          "type": "object",
          "description": "Where to PUT the file's bytes.",
          "properties": {
            "href": { "type": "string", "format": "uri-reference" },
            "meta": {
              "type": "object",
              "properties": {
                "method": { "type": "string", "enum": ["PUT"], "examples": ["PUT"] },
                "headers": { "type": "object", "additionalProperties": {}, "examples": [{ "Content-Type": "image/png" }] },
                "expiresAt": { "type": "string", "format": "date-time", "examples": ["2026-10-26T12:00:00+00:00"] }
              },
              "required": ["method", "headers", "expiresAt"]
            }
          },
          "required": ["href", "meta"]
        },
        "complete": {
          "$ref": "#/components/schemas/RenderedLink",
          "description": "Present while the file is PENDING_UPLOAD."
        }
      }
    }
  ]
}
```

A type's resources carry a `self` link only when the type serves fetch-one, the route the
link names, is not [related-only](server.md#related-only-types), and its resource doesn't
return `false` from `emitsSelfLink()`. A type that can only be created, or only listed, has
none. Such a type can't extend `ResourceLinks`, which lists `self`. Its
`<Type>ResourceLinks` is an object of its own instead, holding its named links and the same
open `additionalProperties`, and it gets one even with no named link:

```json
"CommentsResourceLinks": {
  "type": "object",
  "description": "The `links` of a resource object of type `comments`. Its resource objects carry no `self` link.",
  "additionalProperties": { "$ref": "#/components/schemas/LinkObject" }
}
```

`LinkObject`'s example skips such a type and shows the first one that has a `self`.

A declared link may not share its name with an action's link, the one
[`DeclaresActionLink`](#the-metadata-contract) names. The projection fails rather than
describing one of them wrongly.

A type whose resource declares [action links](links-and-meta.md#action-links) reports them
through the opt-in `DeclaresActionLinks` type metadata. Each names a resource-scope action
whose link the type's `<Type>ResourceLinks` then lists as a `RenderedLink`, whether or not the action's own
metadata names a link, and its `describedAs()` replaces the generic action-link
description. An action link naming no resource-scope action of the type on the document's
server is left out of it.

`LinkObject` itself allows every JSON:API 1.1 member: `href`, `rel`, `describedby` (a
URI-reference or a link object), `title`, `type`, `hreflang` (a string or a list of
strings) and `meta`. A server that [opts out](links-and-meta.md#built-links-are-link-objects)
to strings gets no `RenderedLink`; its members point at `LinkObject`, which then carries the
note about absolute `href`s, and the links in its operation examples are plain strings.

#### A `$ref` with a type or an example is wrapped in `allOf`

Wherever a schema `$ref`s a component and also carries `type`, `examples` or a `default`,
the document writes the `$ref` as the single entry of an `allOf`, with the other keywords
beside it: `{"type": "string", "description": …, "allOf": [{"$ref": …}], "examples": […]}`.
OAS 3.1 allows siblings next to a `$ref`, but tools that read OAS 3.0 semantics, ReDoc's
example sampler and oasdiff among them, ignore them, so they would never see the type or
the example. Every typed reference below is written this way, as is any other `$ref` with
an example or a default. A `$ref` with no such sibling is written plainly. A code generator
should read a single-entry `allOf` holding only a `$ref` as that `$ref`.

#### A reference carries its component's type

A field whose value is a component, a [backed enum](#backed-enums-x-enum-varnames--x-enum-descriptions)
or a [named shape](field-types.md#sharing-a-shape-component), carries that component's JSON
`type` beside its `$ref`, the `type` the field would carry inline. So moving a field between
an inline enum and an enum component, or between an inline shape and `component()`, leaves
its `type` where a diff tool or a generator reads it, and only the `allOf` wrapper differs:

- a string-backed enum is `{"type": "string", "allOf": [{"$ref": "#/components/schemas/Status"}]}`,
  an int-backed one `integer`;
- a named object or map is `object`, a named list `array`, and a named union the list of its
  members' types, such as `["string", "number", "boolean"]`;
- a use that admits `null` keeps its `anyOf` of the `$ref` and `{"type": "null"}` and adds
  `null` to the type beside it, `{"type": ["string", "null"], "anyOf": [{"$ref": …}, {"type": "null"}]}`.
  The `$ref` inside the `anyOf` stays bare.

The same holds wherever such a reference sits: an attribute, a nested child, a list's items
and `each()` items, a union member declared with `enum()`, a pivot or identifier `meta`
field, a declared link's `meta`, a `filter[<key>]` value or list item, and an action's
raw request or response body declared with a `DescribesRawBody` class
([raw action responses](#raw-action-responses)), which takes the top-level `type` of its
`jsonSchema()`. The `type` restates the component's, so nothing
validates differently, and a reference gains no `minLength` from `required()` that the
component does not have.

A reference whose component has no single type carries none, as the inline form has none:
a named `OneOf`, whose variants sit in a `oneOf`, and a named `Union` that projects a
`oneOf` because a member carries an enum or another keyword not scoped to its type. A
reference to a raw body schema with no top-level `type` carries none either. The `$ref`s
core uses for its own document structure, the resource objects, documents, identifiers,
relationships, links, meta, errors and responses, never carry a `type`.

### Operation examples

Every operation's request body and success responses carry a whole worked `example` on
their `application/vnd.api+json` media type, and each shared error response carries named
`examples`, one per code. The projector builds them from the examples you already declare:
the `example()` on each field, and the `exampleDetail`, `exampleSource` and meta members'
`example()` on each error descriptor. They follow the fields as they change and nobody
maintains a second copy. A code generator or an MCP tool
description can quote one as is.

The examples show what the server sends and accepts:

- A create or update request carries the members that write can set. A read-only field is
  left out and a write-only one is in. A create carries `id` only when the type's
  [id policy](resources.md) allows or requires a client id; an update always carries it.
  Each relationship the write can set is there too.
- A response resource carries what a read renders without a sparse fieldset: no write-only
  or sparse-by-default member. Its `id` is the `Id` field's example. Its `links`, and each
  relationship's `self` and `related`, are the URLs the server builds under the document's
  first server URL, in the server's link form, with their `describedby` when the server
  [describes its links](#links-and-describedby).
- A nested `Obj` or `Map` with no example of its own is built from its children's
  examples, and a `OneOf` from its first variant. That holds for a nullable or computed
  one too, since a `computedUsing()` or `extractUsing()` value still renders through the
  children; a `serializeUsing()` hook shapes the value itself, so that field needs its own
  example. A structured `ArrayList` shows one element built the same way from its `Obj`
  or `OneOf`. A scalar `ArrayList` or an `ArrayHash` has no children and needs its own
  example. A declared `null` example stays `null`. A declared empty array follows the
  field's schema: `[]` on an `ArrayList`, `{}` on an `Obj`, `Map`, `ArrayHash` or `OneOf`,
  member by member inside an object's or a list's own example.
- Linkage is built from the relation's own [`exampleId()`](relations.md#example-ids-for-linkage),
  else the related type's `Id` example. The related endpoint's example renders the related
  resource with that same id. A polymorphic relation shows its first related type. A relation to an unregistered type
  that declares no `exampleId()` shows its links and no `data` in a read, and is left out of
  a write; its relationship endpoints report the relation as missing an example.
  A relation declaring [`exampleNull()` or `exampleEmpty()`](relations.md#showing-a-relation-empty)
  shows `data: null` or `data: []` in every read instead, its relationship endpoint read
  included, and is left out of a create or update.
- A collection holds one resource and shows page two of a larger set: the `self`, `first`,
  `prev` and `next` links its paginator renders, and its `meta.page`. A collection whose
  paginator always counts, which type or relation metadata reports through
  `DeclaresAlwaysCounted`, shows `last`, `meta.total` and `meta.page.total`, as every
  request gets them. A menu counts when its default strategy does, which is what its
  `wantsCount()` reports, and a cursor paginator never counts every request. Otherwise a countable
  collection on a server that registers the Countable profile shows what a
  `withCount=_self_` request gets, the parameter and the profile included. On a cursor
  page that is `meta.total` alone, with no `last` and no `meta.page.total`. Any other
  collection shows the count-free
  page. An unpaginated collection carries `meta.total`,
  which the server always renders for one.
- A resource's [declared links](links-and-meta.md#declared-links) are in its `links`,
  each built from its `href` example and its meta members' examples. A declared link is
  part of what a read renders by default, the way an attribute is, so a link with no `href`
  example, or a rendered meta member with no example, is a miss like any other: the
  operation gets no example and the `MissingExample` names `links.<name>` or
  `links.<name>.meta.<member>`.
- A relationship endpoint carries the linkage document, and a relationship mutation the
  linkage it writes.
- A custom action's response is built from the type its `ActionResource` or `ActionCreated` names, and its
  request body from its input type's create request document when the input is a
  resource document. A `RawResult`
  keeps its own `example`.
- An error response carries one named example per code it offers, keyed by the code and
  referencing the code's entry in `components.examples`, summarised by its title. Each is a document holding that code's one error, with
  its `status`, `code`, `title`, `exampleDetail`, `source` and declared `meta`. A viewer shows
  the first entry by default, so the map leads with the code a reader most likely meets on
  the operations sharing the response: `QUERY_PARAM_MALFORMED` (else
  `REQUEST_BODY_INVALID_JSON_API`) for a `400`, `ACCESS_DENIED` for a `403`,
  `RESOURCE_NOT_FOUND` for a `404`, `RESOURCE_TYPE_UNACCEPTABLE` for a `409` and
  `ATTRIBUTE_VALUE_INVALID` for a `422`. The rest follow in catalogue order. A code whose
  example needs a value nothing declares, such as a `source` with no `exampleSource` or a
  required meta member with no `example()`, is left out of the map and reported.

Nothing is invented. When any value an operation's examples need has no declared example,
that operation gets none, and the projector says which field was missing:

```php
$projection = (new OpenApiProjector())->projectWithDiagnostics($metadata);

$projection->document;        // the OpenApi document
$projection->missingExamples; // list<MissingExample>
```

Each `MissingExample` names the `operation` (its `operationId`, or the response component
for an error response), the `type` and the `field`, such as `address.street` or
`tags.pivot.position`, and `message()` reads as a sentence. An export command can print
them as warnings, or fail on any under a strict flag. `project()` returns the document
alone.

To replace or switch off an operation's example, type metadata implements
`DeclaresOperationExamples` and returns a map keyed by operation name: `fetchCollection`,
`fetchOne`, `create`, `update`, `delete`, and for a relation `fetchRelated.<relation>`,
`fetchRelationship.<relation>`, `updateRelationship.<relation>`,
`addRelationship.<relation>` and `removeRelationship.<relation>`. A `false` or `null` value
switches that operation's example off. An `OperationExample` replaces the parts it names
and leaves the rest generated. Only the parts left generated need declared examples, so a
`MissingExample` is never reported for a part the override replaces or removes, and an
operation whose override covers every part reports nothing:

```php
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;

public function operationExamples(): array
{
    return [
        'delete' => new OperationExample(responses: [200 => ['meta' => ['deleted' => true]]]),
        'update' => false,
    ];
}
```

`request` takes the request document, or `false` for none. `responses` maps a success
status to its document, or to `false`. The documents encode as `json_encode()` would, so an
empty array is `[]`; write `new \stdClass()` for an empty object. A name the type does not expose, or a status the
operation does not answer with a JSON:API document, fails the projection. These names are
the ones `OperationKey::fromName()` parses, so an integration that checks its own override
keys at boot can call it, or `OperationKey::tryFromName()` for `null` instead of a
`\InvalidArgumentException`. The key it returns carries the `OperationKind`, the relation
name and the HTTP method. Action metadata
implements `DeclaresActionExample` instead, whose `example()` returns one
`OperationExample`, `false`, or `null` to keep the generated one. Server metadata that
implements `DeclaresExampleGeneration` and returns `false` from `generatesExamples()`
switches generation off for the whole document.

## Operation ids

Every operation carries an `operationId` built from the type name, and from the relation or
action name where there is one:

| Operation | `operationId` |
|---|---|
| fetch collection, fetch one, create, update, delete | `fetchCollection.<type>`, `fetchOne.<type>`, `create.<type>`, `update.<type>`, `delete.<type>` |
| related read | `fetchRelated.<type>.<relation>` |
| relationship read, replace, add, remove | `fetchRelationship.<type>.<relation>`, `updateRelationship.…`, `addRelationship.…`, `removeRelationship.…` |
| custom action | `action.<type>.<path>`, or `action.<type>.<path>.<method>` when the action answers to more than one method |
| Atomic Operations | `atomic.operations` |

A [singleton type](resources.md#singleton-types) keeps these ids on its `/{uriType}` paths.

So the ids stay unique, even for a consumer that flattens them into names by dropping
case and punctuation, `ActionDeclarations` rejects with a `\LogicException`:

- one action path declared at both the resource and the collection scope, which would give
  both the same id;
- an action path that flattens to one of the words above (`ActionDeclarations::RESERVED_NAMES`),
  so `fetch-one` and `Delete` are refused. A relation's name is not reserved, so an `owner`
  action can sit beside an `owner` relation;
- two actions whose ids differ only in case or punctuation, such as `export-all` and
  `exportAll`.

The projector checks every type it projects. A framework integration should also call
`ActionDeclarations::validate($type, $actions)` when it registers a type's
actions, so the mistake fails at boot rather than when the document is first generated.

## The metadata contract

Core owns the JSON:API→OAS *semantics*, but most of the *data* — the API title and base
URLs, server assignment, tag definitions, security schemes, and the type/relation/action
inventory — is app- and framework-side. So the projector reads its input through a small
family of **read-only interfaces** in `haddowg\JsonApi\OpenApi\Metadata`. A framework
integration implements these from its compiled registry; core projects purely against
them.

| Interface | Describes |
|---|---|
| `ServerMetadataInterface` | one server: `info` (title / version / description / contact / license), `servers` (base URLs), the JSON:API version, tag definitions, security schemes + document-level default security, external docs, the type list, and the optional Atomic Operations endpoint |
| `TypeMetadataInterface` | one type: `type` / `uriType`, the field inventory (may be absent for a standalone serializer), relations, the operation allow-list (+ which operations are secured / public), the id policy (`allowsClientId` / `requiresClientId` / `idPattern`), the `page` value schema (`pageSchema`) + countability, filters, sorts, actions, tags, description (+ per-operation description overrides), includable paths, and per-operation response declarations (`responsesFor`) |
| `RelationMetadataInterface` | one relation: name, related type(s), cardinality, endpoint exposure + mutation flags, per-relation security, the `page` value schema (`pageSchema`), filters/sorts (for a queryable to-many), pivot fields, and description |
| `ActionMetadataInterface` | one custom action: path, methods, scope, input mode + type, its `responds` response set, whether it is secured, tags, summary, description |

The `pageSchema()` accessors carry the resolved paginator's self-described `page[…]`
object schema (a `oneOf` menu for a `MultiPaginator`), or `null` when the collection is
unpaginated — so the projector emits the whole `page` family as one `deepObject`
parameter without a central paginator switch. Discriminator enums (`OperationType`,
`ActionScope`, `ActionInputMode`) round out the contract. The accessors that return
OAS value objects (`servers()`, `tags()`, `securitySchemes()`) hand the projector
ready-made VOs — that data is config-shaped, with no JSON:API semantics to interpret —
while type / relation / action data, which *does* carry semantics the projector must
interpret, flows through the interface family above.

One optional contract sits beside the family: `ContributesErrorCodes` extends
`ServerMetadataInterface` with `errorSources(): iterable`, and the projector checks for it
when it assembles that server's [error catalogue](#the-error-code-catalogue). Metadata
that does not implement it publishes core's codes and nothing else.

`DeclaresMethodNotAllowed` is another. Its `rendersMethodNotAllowed(): bool` says whether the
adapter answers a method a path does not accept with a JSON:API error, which adds
`METHOD_NOT_ALLOWED` to the catalogue. No operation lists a `405` response, since an
operation is one method on one path.

A second sits beside `TypeMetadataInterface`: `DeclaresOperationExtensions` adds
`extensions(): array` and `operationExtensions(OperationType): array`, the vendor
extensions for a type's operations. `DeclaresNamedOperationExtensions` adds
`namedOperationExtensions(): array`, extensions for single operations keyed by operation
name. See
[your own extensions](#your-own-extensions-on-operations-paths-parameters-and-responses).

A third sits beside `RelationMetadataInterface`: `DeclaresWriteOnlyRelation` adds
`isWriteOnly(): bool`. A relation that reports `true` is projected the way a
[write-only attribute](fields.md#write-only-members) is. It stays in the create and update
request schemas, where its property carries `writeOnly: true`, and keeps its relationship `PATCH`/`POST`/`DELETE`, each documented as a
`204`. It is left out of the read resource schema, the `fields[type]` and `?withCount`
enums, and it has no related endpoint and no relationship `GET`. Report `true` only for an
unconditional `writeOnly()`; a relation write-only by predicate stays in the superset, as
an attribute does. Metadata that doesn't implement the interface projects every relation
as readable.

A fourth sits beside it: `DeclaresRelationUriFieldName` adds `uriFieldName(): string`, the
segment the relation's related and relationship endpoints are served under. Return the
core relation's `uriFieldName()`, which is the name unless `withUriFieldName()` set one.
Metadata that doesn't implement it keys every relation's paths by its name.

Another sits beside `RelationMetadataInterface`: `DeclaresIdentifierMeta` adds
`identifierMetaFields(): list<FieldInterface>`, the members a relation's identifier meta
resolver produces. Return the core relation's `identifierMetaFields()`. Metadata that
doesn't implement it leaves each linkage identifier's `meta` open except for a pivot.

`DeclaresRelationDataWithholding` sits beside `ServerMetadataInterface`. Its
`canWithholdRelationData(TypeMetadataInterface, RelationMetadataInterface): bool` says
whether the adapter's `RelationAuthorizerInterface` can refuse some caller the relation's
data on a parent's document. Answer `false` only when no caller can be refused it, such as
a relation with no read permission of its own whose related types gate no collection read.
Metadata that doesn't implement it lets a relationship object that renders links require
no `data`. See [linkage a parent always renders](#what-the-schemas-capture).

Another sits beside `RelationMetadataInterface`: `DeclaresPolymorphicRelation` adds
`isPolymorphic(): bool`. Return `true` when the core relation is a
`PolymorphicRelationInterface`, which `MorphTo` and `MorphToMany` are. Metadata that
doesn't implement it is polymorphic only when it lists more than one type. See
[polymorphic relations](#polymorphic-relations-with-one-type).

A fifth sits beside `TypeMetadataInterface`: `DeclaresSingularName` adds
`singularName(): ?string`, the noun the [generated prose](#how-generated-prose-names-a-type)
uses for one resource of the type. Mirror the resource's `getSingularName()`. Metadata that
doesn't implement it, or returns `null`, gets the inflected singular of the type name.

Three more shape the [operation examples](#operation-examples): `DeclaresOperationExamples`
beside `TypeMetadataInterface`, `DeclaresActionExample` beside `ActionMetadataInterface`, and
`DeclaresExampleGeneration` beside `ServerMetadataInterface`. Metadata that implements none
of them gets every example the projector can build.

Two more feed the examples facts the rest of the contract does not carry.
`DeclaresAlwaysCounted` adds `alwaysCounts(): bool` to type or relation metadata: return the
collection paginator's `wantsCount()`. `DeclaresRelationExampleId` extends
`RelationMetadataInterface` with `exampleId(): ?string`: return the core relation's
`exampleId()`.

`DeclaresRelationWriteDescription` extends `RelationMetadataInterface` with
`writeDescription(): ?string`: return the core relation's `getWriteDescription()`, which
`WriteDescribedRelationInterface` declares. Metadata that does not implement it shows the
relation's `description()` wherever the relation is written.

Two more shape the [sort example](sorts.md#the-sort-example). `DeclaresDefaultSort` extends
`TypeMetadataInterface` with `defaultSort(): list<SortDirective>`: return the resource's
`defaultSort()`. `DeclaresSortExample` extends it with `sortExample(): ?list<string>`: return
the resource's `sortExample()`. Metadata that implements neither shows the first exact sort
as the example.

`DeclaresDroppedFilterDefaults` extends `RelationMetadataInterface` with
`dropsAllFilterDefaults(): bool` and `droppedFilterDefaults(): list<string>`: return the core
relation's, from `DropsFilterDefaultsInterface`. The projector leaves a dropped default off
the relation's related and relationship endpoints. Metadata that doesn't implement it shows
every related default there.

Four more describe links. `DeclaresLinkObjects` extends `ServerMetadataInterface` with
`rendersLinkObjects(): bool` (mirror `Server::withLinkObjects()`) and
`documentUrl(): ?string`, the URI-reference the document is served at, which every
`describedby` points into. Metadata that doesn't implement it projects link objects without
`describedby`, which is what a server renders by default. `DeclaresActionLink` extends
`ActionMetadataInterface` with `linkName(): ?string`: a resource-scope action that returns a
name is listed under it in its type's `<Type>ResourceLinks`, described by its first declared
method. `DeclaresResourceLinks` extends `TypeMetadataInterface` with
`declaredLinks(): list<DeclaredLink>`: return the resource's `allLinks()`. Metadata that
doesn't implement it projects no declared links. `DeclaresActionLinks` extends
`TypeMetadataInterface` with `actionLinks(): list<ActionLink>`: return the resource's
`allActionLinks()`. Metadata that doesn't implement it projects only the action links
`DeclaresActionLink` names.

`DeclaresRelatedOnly` extends `TypeMetadataInterface` with `isRelatedOnly(): bool`. Return
`true` for a type the server marks [related-only](server.md#related-only-types). Its
resource objects then `$ref` a `<Type>ResourceLinks` of their own that lists the type's
declared links and no `self`, and its examples show no `self`. The metadata of such a type
must expose no operations, no actions and no relationship or related endpoint, and the
projector refuses it with a `\LogicException` otherwise. It still gets the create
components when an action takes it as its request document. A document with a related-only
type declares the `RELATED_ONLY` contract tier in its
[`x-generator`](#the-generator-contract-x-generator) stamp. Metadata that doesn't implement
it projects every type with a `self`.

`DeclaresSelfLink` extends `TypeMetadataInterface` with `emitsSelfLink(): bool`. Return the
resource's `emitsSelfLink()`, which `SelfLinkAwareInterface` declares, and `true` for a
serializer that doesn't implement it. A type returning `false` keeps its paths and its
relationship links. Its resource objects `$ref` a `<Type>ResourceLinks` of their own that
lists the type's declared links and action links and no `self`, and the examples that show
one of its resource objects, such as its create response and another type's related
documents, show no `self`. Metadata that doesn't implement it leaves the link to the other
two rules: a type whose `operations()` leave out fetch-one is projected without a `self`,
with nothing to declare, and so is a related-only type, whatever this returns. A document
with a type that serves an endpoint of its own and has no `self` declares the
`SELF_LINK_OPT_OUT` contract tier in its
[`x-generator`](#the-generator-contract-x-generator) stamp.

`DeclaresSingleton` extends `TypeMetadataInterface` with `isSingleton(): bool`. Return
`true` for a [singleton type](resources.md#singleton-types). Its fetch and update are
projected at `/{uriType}`, its relationship and related endpoints at
`/{uriType}/relationships/{rel}` and `/{uriType}/{rel}`, and its actions at
`/{uriType}/-actions/{name}`, none of them with an `{id}` path parameter. Its operation ids
stay `fetchOne.<type>`, `update.<type>` and so on, so operation scopes, `operationExtensions`
and `x-mcp` keyed by operation name, error documents (`InboxesUpdate409`), examples and
`describedby` all follow it to those paths. Its `<Type>Resource` component carries
[`x-singleton`](#singleton-types-x-singleton). The metadata of a singleton must expose no
`FetchCollection`, `Create` or `Delete` and no collection-scope action, and the projector
refuses it with a `Resource\SingletonMisdeclared` otherwise. A document with a singleton
declares the `SINGLETONS` contract tier in its
[`x-generator`](#the-generator-contract-x-generator) stamp. Metadata that doesn't implement
it projects every type at `/{uriType}/{id}`.

`DeclaresDocumentMeta` extends `TypeMetadataInterface` with
`documentMeta(OperationType $operation, ?string $relation = null): iterable`, the members of
the top-level `meta` of the document that operation answers with. Delegate to the type's own
[`documentMeta()`](links-and-meta.md#typed-document-meta). Each operation returning members,
and each related endpoint serving the type, answers with a
[typed-meta document](#typed-document-meta-x-document-meta). A document with one declares the
`TYPED_DOCUMENT_META` contract tier in its
[`x-generator`](#the-generator-contract-x-generator) stamp. Metadata that doesn't implement
it keeps the shared documents.

Two more sit beside `ActionMetadataInterface`. `DeclaresActionSafety` adds `readOnly()`,
`destructive()` and `idempotent()`, each `?bool`, which project as
[`x-safety`](#action-safety-x-safety). `DeclaresActionExtensions` adds `extensions(): array`,
the action's own vendor extensions. Action metadata that implements neither projects as
before.

`DeclaresActionFilters` extends `ActionMetadataInterface` with `filters(): bool|array`,
the [filters a collection action takes](#filters-on-a-collection-action) from its type:
`true` for all of them, a list of filter keys, or `false` for none.

Three more carry [deprecation](#deprecation). `DeclaresDeprecation` extends
`TypeMetadataInterface` with `isDeprecated(): bool`, `sunset(): ?\DateTimeInterface` and
`deprecatedOperations(): list<string>`; fill it from the declaration behind the type's
`Deprecation` and `Sunset` response headers. `DeclaresActionDeprecation` extends
`ActionMetadataInterface` with `isDeprecated(): bool`. `DeclaresDeprecatedRelation` extends
`RelationMetadataInterface` with `isDeprecated(): bool`: return the relation field's
`isDeprecated()`. Metadata that implements none of them projects no deprecation markers.

A **standalone serializer** with no declared field inventory is tolerated
(`hasFields()` is `false`, `fields()` is empty): it projects to a permissive
resource-object schema and no attribute components, exactly mirroring the runtime's
"serializer but no fields" case. Where it can be created, or an action takes it as its
request document, its `<Type>CreateRequest` is still a request document: `data` with the
`type` const, the `id` its client-id policy allows and an open `attributes` object. Where it
can be updated, its `<Type>UpdateRequest` is the same document with a required `id`.

## Response declarations

By default every operation advertises the single success response it has always emitted — a
create `201` (with the created document, and `Location` when the type serves fetch-one), an update `200`, a delete `204`, a
fetch `200`, a collection `200`. A type may **override** the success set an operation
advertises, and a custom action **declares** its own, through a small family of immutable
response objects in `haddowg\JsonApi\OpenApi\Metadata`. This is how a spec-valid `204`, an
asynchronous `202`, or a `303` completion enters the contract.

### The response objects

Each object names one HTTP status an operation may return; a declaration is a **list** of
them (a set). They are typed per operation so an illegal combination is unrepresentable:

| Object | Status | Body / headers | Valid on |
|---|---|---|---|
| `new Created()` | `201` | created resource document, + `Location` when the type serves fetch-one | create |
| `new Ok()` | `200` | resource / collection document | update, fetch-one, fetch-collection |
| `new NoContent()` | `204` | no body | create, update, delete, actions |
| `new Accepted(string $jobType)` | `202` | the **job** type's document + `Content-Location` + `Retry-After` | create, update, actions |
| `new SeeOther(?string $description, ?string $mediaType)` | `303` | `Location` only, no body; on an action with a `mediaType` also a `200` [location document](#actions-that-answer-with-a-url) | fetch-one, actions |
| `new MetaResult(array $meta = [])` | `200` | a meta-only document | delete, actions |
| `new ActionResource(string $type, array $meta = [])` | `200` | the named type's document | actions |
| `new ActionCreated(string $type, array $meta = [])` | `201` | the named type's document + optional `Location` | actions |
| `new RawResult(string $mediaType, …)` | `200` by default | a body that is not JSON:API, beside the JSON:API one | actions |

Each implements a per-operation **marker interface** — `CreateResponse`, `UpdateResponse`,
`DeleteResponse`, `FetchOneResponse`, `FetchCollectionResponse` for CRUD, and
`ActionResponse` for custom actions — so a value only type-checks where it is spec-valid
(`new SeeOther()` is a `FetchOneResponse`, never a `CreateResponse`). The helpers
`OperationResponses` (`defaultFor()` / `validate()`) and `ActionResponses` (`validate()`)
supply the default set and reject a malformed one: empty, a duplicate status, more than one
job-bearing `202`, or a status outside the operation's spec-valid range.

The metadata contract carries the resolved sets:
`TypeMetadataInterface::responsesFor(OperationType)` returns a type's success set for a
CRUD/read operation (its declared override, else `OperationResponses::defaultFor()`), and
`ActionMetadataInterface::responds()` returns an action's. The `OperationProjector` emits
one `Response` per element, keyed by status — and the unoverridden default reproduces the
exact response the document has always carried, so an existing contract is byte-for-byte
unchanged.

### Raw action responses

An action that answers with something other than a JSON:API document, such as a CSV
export, a PDF or an image, declares a `RawResult` per media type. Several sit beside the
action's JSON:API response at the same status, and the request's `Accept` header picks
between them:

```php
use haddowg\JsonApi\OpenApi\Metadata\{MetaResult, RawResult};

$responds = [
    new MetaResult(),
    new RawResult('text/csv', schema: ['type' => 'string'], headers: [
        'Content-Disposition' => 'Names the downloaded file.',
    ], example: "id,title\n1,Hello\n"),
    new RawResult('application/pdf', binary: true),
    new RawResult('application/json', schema: ChartSummary::class),
];
```

`schema` is an inline JSON Schema array, or the class name of a `DescribesRawBody`, whose
static `jsonSchema()` the projector emits once as `#/components/schemas/<ShortClassName>`
and `$ref`s from each use, with the schema's top-level `type` beside the `$ref`. A class whose short name another component already holds is
refused. `binary: true` projects `{type: string, format: binary}`. `headers` maps a header
name to its description, or to a `Header` object, and joins the response's headers.
`example` becomes the media type's example. Each media type lands under the status's
`content`, next to `application/vnd.api+json` when the action declares a JSON:API response
there too. `ActionResponses::validate()` allows any number of raw results per status, one
per media type; the media type must be concrete, never JSON:API, and the status a `2xx`
with a body.

At runtime the integration picks the media type with
`Negotiation\AcceptNegotiator::negotiate($accept, ActionResponses::mediaTypes($responds))`.
Each media type takes the `q` of the most specific `Accept` range that matches it, the
highest wins, and a tie goes to JSON:API, so a client that accepts JSON:API as readily as
anything else gets it. Nothing acceptable is a `406` `MediaTypeUnacceptable`, and every
error renders as a JSON:API document whatever was negotiated. A handler answers a raw pick
with a [`RawResponse`](responses.md#raw-responses).

A document whose actions declare no `RawResult` is byte-for-byte unchanged.

### Actions that create a resource

An action that creates the resource it answers with, such as
`POST /orders/{id}/-actions/duplicate`, declares **`new ActionCreated('orders')`**. The
projection documents a `201` whose body is the named type's document, with an optional
`Location` header, and offers the type's `include` and `fields[<type>]` parameters, as an
`ActionResource` does. It can sit beside a `200` `ActionResource` for an action that
sometimes creates and sometimes returns an existing resource.

The handler returns a `DataResponse` as usual. `Server::dispatch()` renders it as `201`
when the action declares an `ActionCreated` and no `ActionResource`
(`ActionResponses::dataStatus()`), so the declared status and the sent one cannot drift.
When the action declares both, the response stays `200` unless the handler calls
`withStatus(201)`, and a status the handler set always wins. Setting the `Location` header
is the handler's choice, with `withHeader('Location', …)`.

### Actions that answer with a URL

An action that hands out a URL, such as a short-lived download link, declares `SeeOther`
with a `mediaType`, the media type the URL serves. A download whose type varies or isn't
known in advance declares `application/octet-stream`. `description` replaces the generated wording. The
`mediaType` is the opt-in: a bare `new SeeOther()`, or one with only a description, stays
the plain `303` it always was, at runtime and in the projection.

```php
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;

$responds = [new SeeOther('A short-lived link to the export.', 'text/csv')];
```

The handler returns `SeeOtherResponse::to($url, $expiresAt)` (see
[location responses](responses.md#location-responses)), and the request's `Accept` decides
the shape. A request that names `application/vnd.api+json`, with nothing else it lists
weighing more, gets a `200` location document. Any other request gets the `303`: no
`Accept`, `*/*`, a browser's navigation, a link click or `curl`. The document exists
because a browser cannot read a `303`'s `Location` from `fetch()`, which with
`redirect: 'manual'` returns an opaque response:

```json
{
  "links": {
    "self": { "href": "https://api.example.com/files/1/-actions/download" },
    "location": {
      "href": "https://storage.example.com/1.csv?signature=abc",
      "type": "text/csv",
      "meta": { "expiresAt": "2026-10-27T12:00:00+00:00" }
    }
  },
  "meta": { "expiresAt": "2026-10-27T12:00:00+00:00" },
  "jsonapi": { "version": "1.1" }
}
```

`self` is the action's own URL. `location.type` is the declared media type unless the
handler sets its own with `withType()`, and `location.meta` appears when the URL expires.
An action declaring `application/octet-stream` may set any type, such as `application/pdf`
for one file and `image/png` for the next. Any other declaration fixes the type: the handler
may add or change parameters, such as `text/csv; charset=utf-8`, but `Server::dispatch()`
throws a `LogicException` naming the declared type when the handler sends a different one,
because the published document allows only that type. JSON:API needs a
`meta`, `data` or `errors` member at the top level, so the top-level `meta.expiresAt` is
always there, `null` for a URL that does not expire. The expiry is written in the
server's output timezone, as a `DateTime` attribute is. Both shapes send
`Cache-Control: no-store` and `Vary: Accept` unless the handler set its own. Errors stay
JSON:API documents.

The projection documents both responses. The `200` references a shared
`LocationDocument` component, whose `links.location` is a `LocationLink` with `href`,
`type` and `meta.expiresAt`, narrowed in an `allOf` so `type` is a `const` of the declared
media type. For `application/octet-stream` the narrowing leaves `type` any string, with
the declared type as its example, and the document declares the `VARYING_LOCATION_TYPE`
contract tier in its [`x-generator`](#the-generator-contract-x-generator) stamp. The
`303` documents `Location` as a `uri-reference`, and both document `Cache-Control`. When the action also declares a `200` JSON:API body, such as an
`ActionResource`, the `200` is a `oneOf` of that document and the location document. The
operation's example is the location document with a fixed example URL and expiry, typed
with the declared media type.

An integration negotiates such an action with
`AcceptNegotiator::negotiateAction($accept, $responds)`, which returns `null` instead of
throwing a `406` when no declared media type is acceptable, because the action can still
answer with its `303`. An action with a bare `SeeOther` keeps the `406`, since it may
answer with a JSON:API body instead. It passes the declared responses to `CustomActionOperation`
(`responds:`), so `Server::dispatch()` can type the location link from the declared
media type. `SeeOther` on a fetch-one is unchanged: always the bare `303`.

### Accepted request bodies

An action's input mode projects one request body: none, its JSON:API document, or an
open `application/octet-stream` body for raw input. The document is its input type's
`<Type>CreateRequest`, since the action parses, validates and hydrates the body as a
create: `data` with the `type` const, an `id` only as the type's client-id policy allows,
the create attributes and the relationships a create may set. The request example is
that create document, with no links. An action that takes several media
types, or a raw body with a known shape, also implements `DeclaresAcceptedBodies` on its
metadata, and each `AcceptedBody` becomes one `requestBody.content` entry:

```php
use haddowg\JsonApi\OpenApi\Metadata\AcceptedBody;

public function accepts(): array
{
    return [
        new AcceptedBody('text/csv', schema: ['type' => 'string']),
        new AcceptedBody('image/*', binary: true),
        new AcceptedBody('multipart/form-data'),
        new AcceptedBody('application/json', schema: ImportRows::class),
    ];
}
```

The media type may end in a wildcard, such as `image/*`, and parameters are dropped from
the key. A JSON:API entry, `application/vnd.api+json` by default or any entry declared with
`document: true`, carries the action's request document. `binary: true` gives a binary
string, `schema` takes an inline array or a `DescribesRawBody` class emitted as a component
the way a raw response's is. An entry with none of them takes a default from its media
type: a string for `text/*`, any JSON value (`{}`) for `application/json` and any `+json`
type, an open object for `multipart/form-data` and `application/x-www-form-urlencoded`,
and a binary string for anything else, such as `image/*` or `application/pdf`. A wildcard
follows its family, so `text/*` is a string. The body is required only when the
action's input mode is `Document`, and the operation lists the `415` a `Content-Type` it
does not accept gets.

An action that returns no accepted bodies, or whose metadata does not implement the
interface, projects as before.

### Filters on a collection action

A collection-scope action, such as `POST /articles/-actions/archive`, often works on the
same rows a collection fetch would list. Its metadata can implement `DeclaresActionFilters`
to take the mount type's declared filters, so a client narrows the rows with the
`filter[<key>]` parameters it already uses on `GET /articles`. `filters()` returns `true`
for every filter the type declares, a list of filter keys for some of them, or `false` for
none:

```php
public function filters(): bool|array
{
    return ['status', 'publishedAt'];
}
```

The action's operation lists one `filter[<key>]` parameter per filter it takes, in the order
the type declares them, built the same way the collection fetch builds them. A `Range` keeps
its `deepObject` style, a set filter its delimited array, and a declared example, description
or deprecation comes along unchanged. The operation already lists the `400` an invalid
filter value gets.

Only a collection-scope action may take filters, and every key in the list must be one the
type declares. `ActionDeclarations::validate()` rejects either mistake with a
`\LogicException` naming the action and the type, and the projector runs the same check.
`ActionDeclarations::filters()` resolves the filters an action takes from its type's
metadata. An adapter parses, validates and applies exactly that list, the way it does for
the collection fetch, and rejects any other `filter[<key>]` with the same `400`.

Such an action also needs the type's `fetchCollection` scopes beside its own. The
[scope table](scopes.md) adds them, so the operation's `security`, the enforcer and the
operation catalogue all list the same union.

A document with at least one action taking a filter declares the `ACTION_FILTERS` contract
tier in its [`x-generator`](#the-generator-contract-x-generator) stamp. Action metadata that
does not implement the interface, or returns `false`, projects as before.

### The asynchronous-write lifecycle

Together the objects reflect the JSON:API
[asynchronous processing](https://jsonapi.org/recommendations/#asynchronous-processing)
recommendation in the generated document:

- A write accepted for background processing advertises **`new Accepted('jobs')`** — a
  `202` whose body is the `jobs` type's document, plus a `Content-Location` header (the
  job URL to poll) and a `Retry-After` hint. Register the job type so the body references
  its `JobsDocument` component; for a type the server doesn't describe, the projector
  inlines an open document whose `data.type` is the job type instead of naming a
  component it never defines. An `ActionResource` or `ActionCreated` body type works the same way.
- The client polls the job resource; **completion** is a `303 See Other` to the produced
  resource. Model it either as a **fetch-one** on the job type declaring
  `[new Ok(), new SeeOther()]` (the spec-canonical shape: `200` with the job's status while
  it runs, `303` when done) or as a **custom action** declaring
  `[new Accepted('jobs'), new SeeOther()]`.

Because the `303` is a **runtime** decision, a fetch-one that may redirect implements the
read seam **`haddowg\JsonApi\Resource\ResolvesCompletionRedirect`**:
`completionLocation(object $entity): ?string` returns the produced resource's URL when the
work is complete (the handler then renders a `303`) or `null` for the normal `200`. The
declaration documents the `303`; the seam performs it.

### Authoring them

Core defines and projects these objects; the **framework integrations** let you declare
them on a resource or action — see the response-declaration sections of the
[Symfony bundle](https://github.com/haddowg/json-api-symfony) and
[Laravel package](https://github.com/haddowg/json-api-laravel) documentation.

## Authoring the schemas: `describedAs()` and `example()`

Two [field](fields.md) builder methods shape a field's projected schema. They are
render-neutral (the runtime ignores them) — they exist purely so the generated document
reads well:

```php
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Integer;

public function fields(): array
{
    return [
        Id::make(),
        Str::make('title')
            ->describedAs('The human-readable track title.')
            ->example('Paranoid Android'),
        Integer::make('duration')
            ->describedAs('The track length, in seconds.')
            ->example(383),
    ];
}
```

- **`describedAs(string)`** sets the schema `description`. (The setter is named to match
  the filters' `describedAs()`; the read-back getter is `getDescription()`.)
- **`example(mixed)`** sets the schema's `examples` to a list holding the value, the OAS
  3.1 keyword; the singular Schema Object `example` is deprecated there. A declared `null`
  is honoured and is distinct from "no example".

Filters take both too. A filter's `describedAs()` overrides the generated default every
convenience filter ships with, and its `example()` becomes the `filter[<key>]` parameter's
own `example`. That puts it on the Parameter Object rather than the value schema, because
OAS 3.1 deprecates the Schema Object's `example`. Give it the
parameter's whole value, in the shape the schema describes:

```php
Where::make('name')->describedAs('Match the artist name.')->example('Radiohead'),
WhereIn::make('genre')->example(['rock', 'jazz']),
Range::make('rating')->example(['min' => 3, 'max' => 5]),
```

The projector emits the example as declared and does not check it against the schema. A
filter without one is unchanged, and a custom filter opts in by implementing
`ExemplifiedFilter`. Neither the description nor the example is copied into the parameter's
schema. Some filters are documented by rule rather than as declared:

- A [presence filter](filters.md#documenting-presence-filters) ends its description with
  "Applied when present; value ignored." and always has the example `true`.
  `WhereNull`, `WhereNotNull`, `WhereHas` and `WhereDoesntHave` take `describedAs()` too.
- A [list filter's](filters.md#declaring-a-list-acceptslist) example and default are shown
  as the same members on `filter[<key>]` and `filter[<key>][]`, split or joined on the
  delimiter to fit each schema.
- A [`WhereSet`'s](filters.md#whether-a-column-is-set-whereset) example and default are
  lists of booleans, shown as `[true, false]` on both of its array parameters whichever
  form you declared them in.
- A [`WhereMorph`](filters.md#filtering-by-a-polymorphic-relation-wheremorph) is a
  `deepObject` whose `type` is an enum of its relation's types and whose `id` is a
  comma-separated string or an array of ids. Give its example as an object:
  `WhereMorph::make('subject')->example(['type' => 'rfps', 'id' => ['812']])`.
- A [filter family's](filters.md#filter-families-keys-matched-by-prefix) description and
  example go in its [`x-filter-families`](#filter-families-x-filter-families) entry and on
  the shared `filter` parameter.
- A [group](filters.md#filter-groups-whereall--whereany) is one parameter, so a child
  declaring its own description or example fails when the group is built.

[Sorts](sorts.md#describing-a-sort) take `describedAs()` as well, and a sortable field's
sort carries the field's description.

[Relations](relations.md) take `describedAs()` as well, and
[`describedAsOnWrite()`](relations.md#describing-a-relation) for a text shown only where the
relation is written. Their relationship object's
schema is exemplified from [`exampleId()`](relations.md#example-ids-for-linkage), else the
related type's id, or shows the empty linkage a relation declaring
[`exampleNull()` or `exampleEmpty()`](relations.md#showing-a-relation-empty) has; a relation
builder refuses `example()`. A pivot relation's example member also carries its
`meta.pivot`, and a relation declaring identifier meta its members, each built from the
field's example as the operation examples build them, so it has no example when one of
those fields has none. Beyond fields, every documentable element
gets a **generated default description** the author may override declaratively: a type's
resource object via its `description()`, and each CRUD / related / relationship operation
via a per-operation description override — the projector emits the author's value when
present, a short generated sentence otherwise, never a blank. A relationship `PATCH`, `POST`
or `DELETE` is the exception: it keeps its generated sentence and the relation's
[write text](relations.md#describing-a-relation) follows it. Because a request-time,
per-caller condition cannot be baked into a cached schema, a *conditionally* hidden or
prohibited field/verb is documented as the **superset** — the union of what any caller
may see or do (see the [request-aware predicates](fields.md) note).

### How generated prose names a type

A generated summary or description that means one resource names it in the singular, with
its article: `GET /advertisers/{id}` reads "Fetch an advertiser", and its related endpoint
"Fetch the related agencies of an advertiser". A collection keeps the plural: "List
advertisers". Wording that names the type itself, such as "a resource object of type
`advertisers`", keeps the type name as declared.

The type name renders as lower-case words, split at `-`, `_` and camelCase boundaries, so
`export-jobs` and `exportJobs` both read "export jobs" and "an export job". An all-caps
word keeps its case. The singular inflects the last word with `doctrine/inflector`, which
handles the common irregulars (`people` reads "person").

The article is "an" before a vowel letter and "a" otherwise, with three exceptions: a word
that starts with a consonant sound takes "a" ("a user", "a unique code", "a one-off
charge"), a silent `h` takes "an" ("an hour"), and an all-caps acronym follows the spoken
name of its first letter ("an SDK release", "a URL alias").

When the inflection is wrong or reads badly, override `getSingularName()` on the resource:

```php
final class MediaResource extends AbstractResource
{
    protected static string $type = 'media';

    public function getSingularName(): ?string
    {
        return 'media item';
    }
}
```

Return the noun as words, without an article; the projector picks "a" or "an" from it. The
framework integration reads it through `DeclaresSingularName`.

Generated parameter descriptions also leave out what the parameter's schema already says.
The allowed `sort` tokens, `include` paths, `fields[TYPE]` members and `withCount` tokens
are each the `items` enum, so the prose explains the encoding (a comma-separated list, `-`
for descending, the profile that must be negotiated, where a count lands) and stops there.
A backed enum's `value → description` table stays, because it carries what each value
means, which an `enum` cannot.

## Deprecation

A type, a single operation, an action, a field, a relation, a filter and a sort can each be
marked deprecated. Every marker is documentation only. The server keeps serving whatever is
marked exactly as before; the document just tells clients to move off it.

A **type** whose metadata implements `DeclaresDeprecation` and reports `isDeprecated()`
marks every operation the document emits for it `deprecated: true`: its CRUD operations,
its related and relationship endpoints and its custom actions. A declared `sunset()` adds a
sentence naming the date to the end of each of those operations' descriptions, after any
description an author declared:

```json
"/articles": {
  "get": {
    "description": "…\n\nThis operation may stop responding on or after 2027-06-30, its sunset date.",
    "deprecated": true
  }
}
```

A sunset is a date rather than a flag, so it marks nothing deprecated on its own.

**Single operations** are listed by name in `deprecatedOperations()`, in the grammar
[operation examples](#operation-examples) and scopes are keyed by: `fetchCollection`,
`fetchOne`, `create`, `update`, `delete`, or `fetchRelated`, `fetchRelationship`,
`updateRelationship`, `addRelationship` or `removeRelationship` with a dot and the relation
name. A name the type does not expose fails the projection with an
`\InvalidArgumentException`. `OperationKey::tryFromName()` checks a name earlier. An
**action** is not named there; its metadata implements `DeclaresActionDeprecation`
instead.

A **field** declared [`deprecated()`](fields.md#deprecation-deprecated) carries
`deprecated: true` on its property in the read, create and update attribute schemas, at
whatever depth it sits. A **relation** carries it on its property under `relationships` in
the read resource and the write requests, beside the `$ref`:

```json
"relationships": {
  "type": "object",
  "properties": {
    "author": { "$ref": "#/components/schemas/ArticlesAuthorRelationship", "deprecated": true }
  }
}
```

A **filter** marks its `filter[<key>]` parameter `deprecated: true`. A **sort** cannot be
marked inside the `sort` enum, so its key is listed under
[`x-deprecated-sorts`](#deprecated-sorts-x-deprecated-sorts), and a deprecated sort family's
entry in [`x-sort-families`](#sort-families-x-sort-families) carries `deprecated: true`.

A document that carries any of these markers declares the `DEPRECATION` contract tier in
its [`x-generator`](#the-generator-contract-x-generator) stamp, so an older generator is
warned that it may drop them. A document with none of them, including one whose only
declaration is a sunset, keeps the lower stamp.

## Vendor extensions

The projection emits a few OpenAPI **vendor extensions** (`x-…` keywords) to carry
information the base OAS vocabulary cannot.

### The generator contract: `x-generator`

Every projected document stamps its `info` with one integer:

```json
"info": {
  "title": "Music API",
  "version": "1.2.0",
  "x-generator": { "contract": 22 }
}
```

`contract` is the version of the **emitted structure**, for the code generators that read
the document ([`json-api-client-codegen`](https://github.com/haddowg/json-api-client-codegen)
and [`@haddowg/json-api-codegen`](https://github.com/haddowg/json-api-ts)). It is not the
package version and moves only when the structure does. A generator declares the range it
understands: it **errors** on a document below that range and **warns** on one above it,
since a newer server describes capabilities the generator would otherwise silently leave
out. A document with no `x-generator` predates the field and reads as contract 1. What
each release added is in the [changelog](https://github.com/haddowg/json-api/blob/main/CHANGELOG.md).

#### Diffing documents across releases

A `$ref` that carries an `example` or `default` is written as a single-entry `allOf`
holding the `$ref`, with the example beside it. That means the same schema, but
`oasdiff breaking` compares the `allOf` wrapper with a bare `$ref` and reports false
"required property removed" findings against a document from an older release. Pass
`--flatten-allof` so oasdiff merges each `allOf` before comparing. A field moving between an
inline enum or shape and a component then compares as the same `type`, since the
[reference carries it](#a-reference-carries-its-components-type):

```bash
oasdiff breaking --flatten-allof old.json new.json
```

### Singleton types: `x-singleton`

A [singleton type](resources.md#singleton-types) has no collection or create endpoint for a
generator to find it from, and its fetch and update paths carry no `{id}`. Its
`<Type>Resource` component names its path instead:

```json
"InboxesResource": {
  "type": "object",
  "x-singleton": "/inbox",
  "properties": { "type": { "const": "inboxes" }, "id": { "type": "string" } }
}
```

The value is the path key of its `fetchOne.<type>` and `update.<type>` operations. Its
related, relationship and action paths are that path followed by `/{rel}`,
`/relationships/{rel}` and `/-actions/{name}`. A generator calls them without an id, while
the resource object it reads back still carries one.

### Typed document meta: `x-document-meta`

An operation whose document [declares its top-level `meta`](links-and-meta.md#typed-document-meta)
answers with a document component of its own. It is an `allOf` of the shared document and an
object narrowing `meta` to the declared members, marked `x-document-meta: true`:

```json
"InboxItemsMarkAsReadActionDocument": {
  "allOf": [
    { "$ref": "#/components/schemas/InboxesDocument" },
    {
      "type": "object",
      "required": ["meta"],
      "properties": {
        "meta": {
          "type": "object",
          "additionalProperties": false,
          "required": ["marked"],
          "properties": { "marked": { "type": "integer", "description": "How many items this call marked read." } }
        }
      }
    }
  ],
  "x-document-meta": true
}
```

The first `allOf` entry is the shared document: `<Type>Collection` for a collection fetch,
`<Type>Document` for a fetch, create, update or document action, the relation's
`RelatedCollection` or `RelatedDocument` for a related endpoint, and `MetaDocument` for a
meta-only result. The second carries `meta`, closed with `additionalProperties: false` and
required when any member is. A collection's `meta` also lists `page` and `total`, which core
writes there.

The component is named for the operation, as its error documents are, followed by
`Document`: `InboxItemsFetchCollectionDocument`, `InboxItemsFetchOneDocument`,
`BoardsNotesFetchRelatedDocument`, `InboxItemsDeleteDocument`. An action's is
`<Type><Path>ActionDocument` for its `200` and `<Type><Path>ActionCreatedDocument` for its
`201`, one per action whatever methods it answers to. An operation that declares nothing
keeps the shared component, so its document does not change. A name another component
already holds throws.

A relationship write declaring its [meta-only document](links-and-meta.md#a-relationship-writes-meta-only-document)
answers `200` with `<Type><Rel><Kind>Document`, such as `PlaylistsTracksAddRelationshipDocument`,
narrowing `MetaDocument`, in place of its linkage. A `202` whose job document declares its
`meta` answers `<Type><Operation>AcceptedDocument`, such as `ImportsCreateAcceptedDocument`, or
`<Type><Path>ActionAcceptedDocument` for an action, narrowing the job type's `<Job>Document`.
An `AdditionalProperties` entry in any of these declarations opens `meta`, to any value or to
its `of()` field's schema.

### Typed request meta: `x-request-meta`

A write whose request [declares its top-level `meta`](links-and-meta.md#typed-request-meta)
takes a request document of its own, named for the operation and followed by
`RequestDocument`: `ImportsCreateRequestDocument`, `ImportsUpdateRequestDocument`,
`ImportsDeleteRequestDocument`, `PlaylistsTracksAddRelationshipRequestDocument`, and
`<Type><Path>ActionRequestDocument` for an action, with the method too,
`<Type><Path>ActionPostRequestDocument`, for an action mounted on several methods. It is an
`allOf` of the shared request document and an object narrowing `meta` to the declared object,
marked `x-request-meta: true`:

```json
"ImportsCreateRequestDocument": {
  "allOf": [
    { "$ref": "#/components/schemas/ImportsCreateRequest" },
    {
      "type": "object",
      "properties": {
        "meta": {
          "type": "object",
          "properties": { "idempotencyKey": { "type": "string", "minLength": 1 } },
          "required": ["idempotencyKey"],
          "additionalProperties": false
        }
      },
      "required": ["meta"]
    }
  ],
  "x-request-meta": true
}
```

The shared request document is `<Type>CreateRequest` or `<Type>UpdateRequest`, the relation's
`RelationshipRequest` for a pivot-backed relation or its `RelationshipDocument` otherwise, and
for an action the request document its input mode takes. A write with no shared document, a
delete or an action taking no input, takes a meta-only object instead, with `meta` and
`jsonapi`; a delete declaring request meta takes a request body, and advertises `415` and
`422`. `meta` is required when a member is. The shared `<Type>CreateRequest` keeps its
open top-level `meta`, so an action taking the type's document is unaffected by its create's
declaration.

### Typed resource meta: `x-resource-meta`

A type declaring its [resource objects' `meta`](links-and-meta.md#typed-resource-meta) gets one
object per direction, each marked `x-resource-meta: true`. `<Type>ResourceMeta` is what a
response renders, and `<Type>Resource` references it in place of the shared `Meta`.
`<Type>CreateResourceMeta` and `<Type>UpdateResourceMeta` are what a write may send, and the
`data` of `<Type>CreateRequest` and `<Type>UpdateRequest` references them. The atomic
`<Type>AtomicAdd` and `<Type>AtomicUpdate` carry the atomic declaration inline. Each is closed
unless an `AdditionalProperties` entry opens it. A type some pivot-backed relation points at
lists an optional, open `pivot` in `<Type>ResourceMeta`, which its related endpoint renders
beside the declared members. A type declaring nothing keeps the shared
`Meta`.

An adapter's standalone per-type JSON Schema, one self-contained resource object per type,
builds on [`StandaloneResourceObject::project()`](../src/OpenApi/StandaloneResourceObject.php)
and types the same objects inline: `meta` as `<Type>ResourceMeta`, and under
`relationships.<name>.data` each identifier's `meta` as `<Type><Rel>IdentifierMeta`, or as a
`pivot` of `<Type><Rel>Pivot` alone. A pivot relation's identifiers require `meta` and its
`pivot`, as in the document, and a relation's identifiers require `meta` when a declared
member is `required()` or `guaranteed()`. A type or relation declaring none keeps an open object.
A request's top-level `meta` and a write's `data.meta` belong to request documents, which
that export does not describe.

### Atomic operations of a declaring type

When a type declares the `meta` of an atomic operation, that operation takes a kind of its
own beside the shared ones in the `AtomicOperation` union, marked `x-request-meta: true`. An
`add` or `update` is `<Type>AtomicAddOperation` or `<Type>AtomicUpdateOperation`, its `data`
the type's resource object, and the shared kind's `data` union leaves the type out. A `remove`
is `<Type>AtomicRemoveOperation` and a relationship operation
`<Type><Rel>AtomicRelationshipAddOperation` and its update and remove siblings. These name
their target by a `ref` whose `type`, and `relationship`, are `const`, and the shared kind
refuses such a `ref` with a `not`. A declaring operation addressed by `href` matches the
shared kind, so its `meta` is typed only when addressed by `ref`. The batch's own top-level
`meta` stays open, and so does each `AtomicResult`'s.

### Backed enums: `x-enum-varnames` / `x-enum-descriptions`

When a field constrains its value to a PHP **backed enum** (via `In` with an enum
class-string, e.g. the `enum()` field builder), the projected `enum` schema is hoisted
into a **reusable named component** (`#/components/schemas/<Enum>`) and `$ref`'d — so the
same enum shared by several fields is one component, not a repeated inline list. A
filter declared with [`enum()`](filters.md#backed-enums) references the same component
from its `filter[<key>]` value, or from each item of a list filter's value. Each reference
carries the enum's backing type, `string` or `integer`, beside the `$ref`, with `null`
added for a nullable field, so a field reads the same `type` inline and hoisted
([typed references](#a-reference-carries-its-components-type)). The component lists every
case of the enum, whichever use the projector reaches first. A use that allows only some
cases, `in()` over a subset or an `In` scoped to one write with `onCreate()` or `onUpdate()`,
references the same component and narrows it with an `enum` of its values, in the order it
declares them, beside the `$ref`. OAS 3.1 reads the two as an intersection:

```json
"status": { "type": "string", "enum": ["processing", "applied"], "allOf": [{ "$ref": "#/components/schemas/Status" }] }
```

A use listing every case, in any order, is the bare typed reference. A nullable use keeps its
`enum` on the `$ref` inside the `anyOf`. When a field declares two `In` constraints, say an
`in()` and one scoped to a write, that write's `enum` lists the values both allow, in the
order of the first one listing only some of them. Declaring them the other way round gives
the same schema, hoisted or inline, and the compiled validation schema allows the same values.
The same holds when the two don't share an enum: two enums, or an enum and plain values,
reference the component of the first enum declared, which is the one a write hydrates to,
narrowed to the values both allow. An `In` inside `sequentially()` takes the place of the
`sequentially()`, for the component and for hydration alike. A field declaring
`enum(Status::class)` and then `enum(Visibility::class)` references `Status` with an `enum`
of the values the two have in common.
Every other keyword the field's constraints set, such as a length, a `pattern`, a `format` or
a numeric bound, sits beside the `$ref` the same way, whether it was declared before or after
the `in()` or `enum()`, and the component holds only the enum. A narrowed reference raises
the document's [`x-generator`](#the-generator-contract-x-generator) stamp, since a generator reading only
the `$ref` would accept values the server refuses. That component carries:

- **`x-enum-varnames`** — the enum **case names**, aligned to the `enum` values, so a code
  generator can emit a typed enum with meaningful member names rather than raw values.
- **`x-enum-descriptions`** — present when the enum implements `DescribedEnum`: a
  per-case description list (and a markdown `value → description` table folded into the
  schema `description`), so each case documents its meaning.

An `EnumDescriptionMode` controls whether the projector emits the markdown table, the
structured `x-enum-*` extensions, or both (the default).

### Profile-gated parameters: `x-profile`

Some query parameters are recognised by the runtime **only when a JSON:API
[profile](profiles.md) is negotiated**. The `withCount` parameter is the built-in case:
it is honoured only under the [Countable profile](profiles/countable.md). Rather than
advertise such a parameter unconditionally (which would mislead a client that has not
negotiated the profile), the projector marks it with **`x-profile: <profile-URI>`** —
naming the profile whose negotiation activates it. A tool that understands the extension
can surface the parameter conditionally; a tool that does not simply ignores an unknown
`x-` keyword. The parameter's `description` also states the profile requirement in prose,
so the constraint is never hidden behind the extension alone.

The description also says where each requested total lands. On an endpoint that accepts
`_self_` it reads "Request `withCount=_self_` to receive the collection total in the
top-level `meta.total` (also in `meta.page.total` when the collection is paginated)". On
one that accepts relation tokens it names the first, e.g. "Request a relation name, e.g.
`withCount=comments`, to receive that relation's total on each resource in
`relationships.comments.meta.total`".

`withCount` appears on every operation that renders resources and has something to count.
A collection read and a to-many's related read take `_self_` when the collection is
countable, plus the countable relations of the type they render. A to-many's relationship
read takes `_self_` alone. An operation rendering one resource takes that resource's
countable relations and never `_self_`, since there is no collection to total: a fetch-one,
a create or update answering with the resource, a to-one related read, and an action
answering with a resource. A to-one relationship read renders an identifier and takes none.

`relatedQuery`, under the [Relationship Queries profile](profiles/relationship-queries.md),
is marked the same way. It appears on every operation that renders resources of one type
with a relation it can address: a collection or single read, a create or update answering
with its resource, a related read over one type, and an action answering with a resource.
Its addressable relations are the type's relations over one type that a read renders, so
a polymorphic relation and a write-only one are left out, and a type with no other
relation takes no `relatedQuery`. A polymorphic related read renders several types and
takes none either. Delete, relationship reads and mutations, and actions answering
without a resource never take it.

Each type has one parameter component, `#/components/parameters/<Type>RelatedQuery`,
which every operation rendering that type references. Its `deepObject` schema is closed
and keyed by the addressable relations' names. A to-many's entry takes a `sort`, a string
whose `pattern` admits a comma-separated list of its related endpoint's sort keys, each
optionally prefixed with `-`, and defaults to that endpoint's declared order. A to-one's
takes no `sort`. Each entry's `filter` is a closed object whose members are the values its
related endpoint's `filter[<key>]` parameters take, with that endpoint's filter families
under `patternProperties`. An entry leaves out a `sort` or `filter` its relation has no
vocabulary for. The `rQ` shorthand is not documented.
`RELATIONSHIP_COUNT_NOT_ALLOWED` is offered on exactly those operations.

### Sort families: `x-sort-families`

A [sort family](sorts.md#sort-families-keys-matched-by-prefix) accepts keys that
can't be listed, so its keys can't join the `sort` enum. When an endpoint's sort
vocabulary has a family, the `sort` array's `items` become an `anyOf`: the enum of
fixed keys and their `-` forms, then one string `pattern` per family. The pattern
is `^-?`, the escaped prefix, a dot and the family's suffix pattern. The array
schema also lists each family under `x-sort-families`, so a generator can offer a
typed helper rather than parse the pattern back:

```json
"schema": {
  "type": "array",
  "items": {
    "anyOf": [
      { "type": "string", "enum": ["title", "-title"] },
      { "type": "string", "pattern": "^-?value\\.(?:[a-z_]+)$" }
    ]
  },
  "x-sort-families": [
    { "prefix": "value", "suffixPattern": "[a-z_]+" }
  ]
}
```

An endpoint with no family keeps the plain enum, and a document whose endpoints
declare none carries no `x-sort-families` and keeps the lower contract stamp.

A [deprecated](sorts.md#deprecating-a-sort) family's entry adds `"deprecated": true` beside
its `prefix` and `suffixPattern`, and a [described](sorts.md#describing-a-sort) one its
`"description"`. Both sit in the family's own entry so a prefix is never mistaken for an
exact key.

### Sort descriptions: `x-sort-descriptions`

A [described sort](sorts.md#describing-a-sort) is documented the way a described enum value
is, as the projector's `EnumDescriptionMode` says. With `Both`, the default, the `sort`
parameter's description gains a markdown table of every key, families as
`<prefix>.<suffix>`, and the array schema maps each described exact key to its description
under `x-sort-descriptions`. `Extensions` emits only the map and `Description` only the
table:

```json
{
  "name": "sort",
  "in": "query",
  "description": "A comma-separated list of sort fields. Prefix a field with `-` for descending order.\n\n| Sort | Description |\n| --- | --- |\n| `title` | Alphabetical by title. |\n| `budget` |  |",
  "schema": {
    "type": "array",
    "items": { "type": "string", "enum": ["title", "-title", "budget", "-budget"] },
    "x-sort-descriptions": { "title": "Alphabetical by title." }
  },
  "style": "form",
  "explode": false,
  "example": ["title"]
}
```

The map holds exact keys without the `-`, and only the described ones. A family's
description is in its `x-sort-families` entry. A `sort` parameter with no described key
carries neither.

### List filters: `x-filter-list`

A filter declared with [`acceptsList()`](filters.md#declaring-a-list-acceptslist) takes
its list as `filter[<key>][]=a&filter[<key>][]=b`. OAS has no way to say that a
parameter's name gains a `[]` suffix per member, so the array form is its own parameter,
named `filter[<key>][]`, an `array` of the value schema with `style: form` and
`explode: true`, which is exactly the repeated pair a client sends. It carries
`x-filter-list`, naming the filter's key and whether the delimited form is accepted too:

```json
{
  "name": "filter[columns][]",
  "in": "query",
  "schema": { "type": "array", "items": { "type": "string" } },
  "style": "form",
  "explode": true,
  "x-filter-list": { "key": "columns", "delimited": false }
}
```

A delimited list keeps its `filter[<key>]` parameter beside this one, shaped as before:
an array with the OAS style its delimiter spells and `explode: false`. An array-only list
has no `filter[<key>]` parameter, since a single string is refused. A generator should
read the two parameters as one filter keyed by the `x-filter-list` key and send the array
form, which works whether or not the list is delimited. A set filter without
`acceptsList()` documents only its delimited parameter.
[`WhereThroughIn`](filters.md#matching-a-list-through-a-path-wherethroughin) always takes a
list, so it documents both parameters the same way with no `acceptsList()` call. When its
path ends on a relationship, the items take the related id's type or format.

### Filter families: `x-filter-families`

A [filter family](filters.md#filter-families-keys-matched-by-prefix) accepts keys that
can't be listed, so it can't have a `filter[<key>]` parameter of its own. The families an
endpoint accepts share one `filter` parameter in `deepObject` style, whose object schema
holds one `patternProperties` entry per family: the escaped prefix, a dot and the family's
suffix pattern, matched to a string, or to a list of strings for a family that takes a
list. The object is left open, because the exact filters travel in their own parameters.
The schema lists each family under `x-filter-families` with its `prefix`, `suffixPattern`,
whether it takes a `list` and, for a list, whether it is `delimited`:

```json
"schema": {
  "type": "object",
  "patternProperties": {
    "^value\\.(?:.+)$": {
      "anyOf": [
        { "type": "string" },
        { "type": "array", "items": { "type": "string" } }
      ]
    }
  },
  "x-filter-families": [
    { "prefix": "value", "suffixPattern": ".+", "list": true, "delimited": true }
  ]
}
```

OAS does not define how `deepObject` carries an array, so `x-filter-families` is what a
generator should read: a list family takes `filter[<prefix>.<suffix>][]` once per member,
and a delimited one a single comma-separated string as well. A deprecated family's entry
adds `"deprecated": true`.

A [described or exemplified](filters.md#filter-families-keys-matched-by-prefix) family's
entry carries its `description` and its `example`, one full key and the value sent with it.
The parameter's description gains one line per described family, and its `example` holds
every family's example together:

```json
"x-filter-families": [
  {
    "prefix": "value", "suffixPattern": "[a-z_]+", "list": false,
    "description": "Matches a placeholder value.",
    "example": { "value.cap": "10" }
  }
]
```

An endpoint with no family has no `filter` parameter.

### Deprecated sorts: `x-deprecated-sorts`

The `sort` array schema lists the exact keys declared [deprecated](sorts.md#deprecating-a-sort)
under `x-deprecated-sorts`, without the `-`. Each key stays in the `items` enum in both
directions, because a deprecated sort still works:

```json
"schema": {
  "type": "array",
  "items": { "type": "string", "enum": ["name", "-name", "rank", "-rank"] },
  "x-deprecated-sorts": ["name"]
}
```

A `sort` parameter with no deprecated key carries no `x-deprecated-sorts`, and a deprecated
family is flagged in `x-sort-families` rather than listed here.

### Action safety: `x-safety`

A custom action's method doesn't say whether it changes anything. A search sent as `POST`
reads like a write. Action metadata that implements `DeclaresActionSafety` declares it
instead, through three methods that each return `?bool`: `readOnly()`, `destructive()` and
`idempotent()`. The projector stamps the declared flags on the action's operation, one
object per operation, and leaves out any flag that returns `null`:

```json
"/files/{id}/-actions/purge": {
  "post": {
    "operationId": "action.files.purge",
    "x-safety": { "destructive": true, "idempotent": true }
  }
}
```

An action that declares none of the three gets no `x-safety`, and CRUD operations never
get one. An action declared both read-only and destructive fails with a `\LogicException`.

### Pagination strategy: `x-paginator`

Every key a paginator reads can be renamed (`PagePaginator::make()->withPageKey('p')`), and
so can its `kind()`. Key names alone therefore can't tell a client which strategy a
collection uses. Each built-in paginator stamps its page schema with the strategy and the
key that fills each of its roles:

```json
"schema": {
  "type": "object",
  "properties": { "p": { "type": "integer" }, "size": { "type": "integer" } },
  "x-paginator": { "strategy": "page", "keys": { "number": "p", "size": "size" } }
}
```

| `strategy` | `keys` roles |
| --- | --- |
| `page` | `number`, `size` |
| `offset` | `offset`, `limit` |
| `cursor` | `after`, `before`, `size` |
| `fixed` | `number` |

A [`MultiPaginator`](pagination.md#offering-a-menu-of-strategies) menu stamps its `oneOf` with
`{"strategy": "multi", "default": "<kind>"}`, where `default` is the `kind` the server
picks when a request names none. Each arm carries its child's own `x-paginator` beside the
`kind` const that selects it. A custom paginator that stamps nothing is left to whatever a
generator infers from its key names.

Each built-in member also carries the paginator's `default` and, for the page size, its cap
as `maximum`. See [In OpenAPI](pagination.md#in-openapi) on the pagination page.

### Queried linkage for MCP servers: `x-mcp`

A [`queriedBy()`](relations.md#querying-the-members-with-a-closure) relation renders its
linkage only on its own endpoints, never as `data` in a parent's document. Its relationship
read, `GET /{type}/{id}/relationships/{rel}`, and its related read, `GET /{type}/{id}/{rel}`,
each say so to an MCP server built from the document:

```json
"x-mcp": { "parentLinkage": false }
```

[json-api-mcp](https://haddowg.github.io/json-api-ts/mcp/) reads it to point the parent read
tool's slot for the relation at whichever of the two reads the relation exposes, rather
than at a `data` member that never arrives. No other operation carries it, and a relation
without `queriedBy()` never does.

An `x-mcp` your adapter declares for either read, keyed `fetchRelationship.<rel>` or
`fetchRelated.<rel>` among the operation extensions, merges with it:

- an object keeps its members and gains `parentLinkage: false`, unless it sets
  `parentLinkage` itself, which wins;
- `false`, which leaves the operation out of the tools, and any other value that isn't an
  object stay as declared.

### Your own extensions on operations, paths, parameters and responses

`Operation`, `PathItem`, `Parameter` and `Response` each carry a map of vendor extensions,
emitted after their standard members. `withExtension()` sets one, `withExtensions()`
merges several, and `extension()` reads one back. A name without the prefix gets it, the
way `Schema::withExtension()` does it, so `withExtension('feature', 'agency')` emits
`x-feature: agency`. A map passed to a constructor's `extensions:` argument must already
use `x-` keys. The `x-oai-` and `x-oas-` prefixes are reserved by the OpenAPI Initiative,
and both forms throw an `\InvalidArgumentException` for them.
`extensions()` returns the whole map, keyed `x-…`. `Info` and `Schema` have it too.

A document decorator can tag a feature-gated operation directly:

```php
$item = $document->paths->items['/agencies'];
$item = $item->withOperation('get', $item->operations['get']->withExtension('feature', 'agency'));
$document = $document->withPaths($document->paths->with('/agencies', $item));
```

To declare them on the type instead, have its metadata implement
`DeclaresOperationExtensions`. The projector stamps `extensions()` on every operation it
emits for the type: the CRUD operations, its related and relationship endpoints, and its
custom actions. It then merges `operationExtensions($operation)` over that for each CRUD
operation, so the operation's value wins on a shared key. Metadata that doesn't implement
the interface projects as before. A framework integration builds the two maps from its
own resource configuration.

To target one operation that is not CRUD, such as a single related endpoint, implement
`DeclaresNamedOperationExtensions` as well or instead. Its `namedOperationExtensions()`
returns a map keyed by operation name, the same names
[`operationExamples()`](#operation-examples) and `operationScopes()` use: `fetchCollection`,
`fetchOne`, `create`, `update`, `delete`, or `fetchRelated`, `fetchRelationship`,
`updateRelationship`, `addRelationship` or `removeRelationship` followed by a dot and the
relation name.

```php
public function namedOperationExtensions(): array
{
    return [
        'fetchRelated.agencies' => ['feature' => 'agency'],
        'fetchRelationship.agencies' => ['feature' => 'agency'],
    ];
}
```

The projector layers the sets for each operation in this order, a later one winning on a
shared key: the type-wide `extensions()`, then `operationExtensions()` for a CRUD
operation, then the set named for the operation. Every layer is normalised to `x-` keys
before the merge, so `feature` and `x-feature` are the same key. A name the type does not
expose fails the projection with an `\InvalidArgumentException`. Actions have no name in
this map, since they declare their own as below. `OperationKey::tryFromName()` parses a
name, so an integration can check its configuration before it projects.

An action declares its own with action metadata that implements `DeclaresActionExtensions`,
whose `extensions()` returns the map. It lands on that action's operation only, merged over
the type-wide set, so the action's value wins on a shared key. A link to an
[Arazzo](https://spec.openapis.org/arazzo/latest.html) workflow is the usual case:

```php
public function extensions(): array
{
    return ['workflows' => ['source' => 'workflows.arazzo.yaml', 'workflowId' => 'purgeFile']];
}
```

A declared [`x-safety`](#action-safety-x-safety) wins over an extension of the same name.

### Changing one member without losing the rest

Change a generated value object through its withers rather than rebuilding it with
`new`. Every member of `Operation`, `PathItem`, `Response` and `Parameter` has a
`with<Member>()` wither (`withDescription()`, `withResponses()`, `withParameters()`,
`withDeprecated()` and so on), and each returns a copy with every other member intact,
extensions included. A `new Operation(...)` copies only the arguments you pass, so it drops
whatever an earlier decorator set.

The collection members also take one item at a time:

| Value object | Single-item wither | Replaces |
|---|---|---|
| `Operation` | `withResponse($status, $response)` | the response for that status |
| `Operation`, `PathItem` | `withParameter($parameter)` | the parameter with the same `name` and `in`, in place (a `Reference` is appended) |
| `PathItem` | `withOperation($method, $operation)` | the operation for that method |
| `Response`, `RequestBody` | `withMediaType($mediaType, $media)` | that media type's body |
| `Response` | `withHeader($name, $header)` | that header |
| `Components` | `withSchema()`, `withResponse()`, `withParameter()`, `withRequestBody()`, `withHeader()`, `withSecurityScheme()` | the component with that name |
| `OpenApi` | `withPath($path, $item)` | that path |

A decorator that documents rate limiting on an operation another decorator already tagged:

```php
$item = $document->paths->items['/agencies'];
$operation = $item->operations['get']
    ->withResponse('429', Reference::to('responses', 'TooManyRequests'))
    ->withDescription('Limited to 60 requests a minute.');

$document = $document
    ->withPath('/agencies', $item->withOperation('get', $operation))
    ->withComponents($document->components->withResponse('TooManyRequests', new Response('Too Many Requests')));
```

`x-feature` survives both steps. `Info`, `MediaType`, `RequestBody`, `Tag`, `Server` and
the `OpenApi` document carry withers for the members a decorator usually changes.

## Serving a decorated document (for adapter authors)

An adapter that lets applications change the served document per request (a `servers`
entry per host, operations hidden for one tenant) builds on four classes in
`haddowg\JsonApi\OpenApi\Serve`. They take strings and `stdClass` trees and know nothing
about HTTP messages, so the decorator interfaces, the controller and the cache location
stay in the adapter. Using them keeps every adapter pruning and tagging the same way.

At warm-up, wrap the built document in a `ServeArtifact` and encode it beside the JSON:

```php
$artifact = ServeArtifact::of($document);
$codec = new ServeArtifactCodec(['acme/json-api-adapter']);

file_put_contents("$dir/default.json", $json = $document->toJsonString(true));
file_put_contents("$dir/default.hash", EntityTag::hash($json));
file_put_contents("$dir/default.serve", $codec->encode($artifact));
```

On a request, decode it, run the decorators, then prune:

```php
$artifact = $codec->decode($bytes) ?? ServeArtifact::of($factory->build());
$document = $artifact->document;
foreach ($decorators as $decorator) {
    $document = $decorator->decorate($document, $request);
}
$body = json_encode($artifact->prune($document), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
```

`decode()` returns `null` when the bytes are unreadable or were written by another
installed version of this package or of a package named in the codec's first argument,
so stale artifacts left behind by a deploy fall back to a fresh build. Decoding allows
only the OpenAPI value objects, `stdClass` and enums. If an `example()`, a default or an
extension value holds another object, `encode()` throws `UnserializableValue` unless its
class is passed in the second argument, `allowedClasses`. It's a `LogicException` whose
`$class` names the rejected class, so an adapter can report it without parsing the message.

`prune()` drops what the decorators orphaned: path items with no operations left, tags no
remaining operation uses, and components the undecorated paths reached that nothing
reaches now, following `$ref`s and discriminator mappings. A component the undecorated
document never referenced, or one a decorator added, is kept along with everything it
references. The stored document was already pruned when it was built, so a serve-time
decorator that references a generated schema no operation uses adds that schema itself.
Security schemes are never pruned. A relationship whose related type lost
its endpoints keeps its schema, since the parent still renders that linkage.

`EntityTag` builds the `ETag`:

- `EntityTag::hash($bytes)` for the stored artifact when no decorator runs, or for the
  final body.
- `EntityTag::keyed($artifactHash, $keys)` when every decorator can give a cache key
  for the request. `$keys` lists `[decorator class, key]` pairs in the order the
  decorators run, and the tag can be checked before anything is decoded. If any
  decorator has no key, fall back to the body hash, because a partial key would let two
  different bodies share a tag.
- `EntityTag::matches($etag, $ifNoneMatch)` compares against the raw `If-None-Match`
  header value. It matches weakly, so a `W/` tag from a compressing CDN still matches,
  and `*` matches anything.

## Related pages

- [Fields](fields.md) / [field types](field-types.md) — the builder surface
  `describedAs()` / `example()` extend, and how each field type projects.
- [Constraints](constraints.md) — the validation vocabulary the `SchemaProjector` maps to
  JSON Schema keywords (and the lossy-degradation cases).
- [Filters](filters.md) — a filter's value schema, its generated description, the
  `Range` / `DateRange` `deepObject` parameter, and `DescribesQueryParameter` for a
  custom filter's own structured parameter shape.
- [Profiles](profiles.md) / [Countable profile](profiles/countable.md) — the profile
  mechanism behind the `x-profile` extension.
- [Atomic Operations](atomic-operations.md) — the extension whose request/result
  components and `POST` path the projector adds when it is enabled.
- The **Symfony bundle**'s OpenAPI docs — serving the document, configuration, the UI,
  and decorating the generated document.
