# CLAUDE.md — executor playbook

Operating instructions and orientation for `haddowg/json-api`, read by future Claude Code
sessions (including after compaction or restart). What to run, what not to break, where
each component lives.

Four artefacts own everything else, and this file points at them instead of restating them:

- [`docs/`](docs/index.md) owns the public API and consumer-facing behaviour.
- [`docs/adr/`](docs/adr/) owns *why* a decision was made and what was rejected.
- [`CONTEXT.md`](CONTEXT.md) owns the domain language.
- Git history owns what changed and when.

So keep this file minimal. A paragraph explaining why, recounting what went wrong, or
narrating how something came to be belongs in one of those four, even when it is true and
interesting. When recording a new ADR, follow
[`docs/adr/ADR-FORMAT.md`](docs/adr/ADR-FORMAT.md): a short title stating the decision,
then 1–3 sentences of *why*.

## Project orientation

`haddowg/json-api` is a modern, server-side JSON:API 1.1 library for PHP 8.3+. It is a
**derivative work** based on [woohoolabs/yin](https://github.com/woohoolabs/yin) (MIT) but
**not a fork**: no upstream tracking, no commitment to yin's public API. Always credit yin
as the original; never call this package a "fork"
([ADR 0001](docs/adr/0001-derived-from-woohoolabs-yin-not-forked.md)).

- Spec: [JSON:API 1.1](https://jsonapi.org/format/1.1/) · Namespace: `haddowg\JsonApi\…` · Min PHP 8.3
- Consumer docs: [`docs/index.md`](docs/index.md) · Domain language: [`CONTEXT.md`](CONTEXT.md) · Decision records: [`docs/adr/`](docs/adr/)
- The library is **feature-complete** across the surface documented under `docs/`.
  Attribute-driven hydrators are the one deliberately unbuilt piece on the roadmap.

### Companion Symfony bundle (sibling repo)

[`haddowg/json-api-symfony`](https://github.com/haddowg/json-api-symfony) is built in a
**sibling checkout** at `../json-api-symfony` and depends on this package. The core surface
is **semver-bound**, so an integration-driven core change lands **here** first as a core PR
with an ADR (marked breaking when it is), ahead of the bundle change that consumes it.
Prefer fixing core over working around it in the bundle, weighed against the compatibility
cost.

## Git conventions

Follow `~/.claude/references/commits.md` and `~/.claude/references/pull-requests.md`.
Project-specific points that drive automated versioning via
[release-please](https://github.com/googleapis/release-please):

- Every commit message and **PR title** MUST be a valid
  [Conventional Commit](https://www.conventionalcommits.org/) (imperative mood). PRs
  are **squash-merged**, so the PR title becomes the single commit on `main` — a
  non-conforming title breaks versioning.
- Mark a breaking change with `!` or a `BREAKING CHANGE:` footer; release-please
  derives the version bump and changelog entry from the commit type.
- The PR description reads as natural prose pitched by an external contributor — no
  "What"/"Why" headings, no reference to internal planning or this playbook (a
  public reader has no context for them).
- When rebasing, use `git push --force-with-lease`.

## Release passes

A release ships only when its work is complete across every repo it touches: core
(`haddowg/json-api`), the Symfony bundle, the Laravel adapter and json-api-ts. A feature,
enhancement or fix is not released while it has open questions, known bugs or follow-up tasks.
Related work found while building it, in any of those repos, belongs to the same pass. Separate
PRs keep each change small and reviewable and merge when green, but the release PRs wait until
the whole pass is polished.

- Before releasing, every caveat, edge case and deferred item from the pass is either done or
  decided. Each new rule has its consumers in step: documented parameters and the error codes
  they cause, runtime behaviour in both adapters, the TS client types and the MCP.
- Build the adapters against unreleased core locally, so Laravel parity and byte-compatibility
  hold before core releases.
- A generator contract bump ships with codegen and MCP already accepting it, released ahead of
  the documents that carry it.
- Release core, then the bundle, then Laravel, then json-api-ts, approving each release PR's
  workflow runs and reviewing its generated output.
- A released regression that blocks a consumer is fixed as a patch straight away, and it is complete
  too: related bugs or gaps found while fixing it go into the same patch pass across every repo.
- No release PR merges without the maintainer's explicit sign-off, patches and hotfixes included.
  Feature and fix PRs still merge when green; only releases wait.
- Keep an open-items ledger through the pass. Every caveat, open item or "left as is" from an
  agent's report goes on it, and each is either done, with its PR, or decided by the maintainer.
  An item is never closed by accepting it in a reply to an agent: the reply either asks for the fix
  or carries the item to the maintainer.
- Before release, point a real application that consumes the packages at the unreleased versions
  through a path repository, in a worktree and never its main checkout. Boot it, warm its cache,
  and run its static analysis and test suite. When no such application is available, use the
  example applications. A failure blocks the release.
- Every public closure or callable a user implements has a PHPStan fixture analysed with default
  settings, as a user's project would.
- A pull request that changes behaviour for an existing application says so in a sentence the
  changelog keeps.
- When the pass looks complete, bring the maintainer one summary with enough context to decide each
  item: the open-items ledger, the behaviour changes, and the consumer check's results. Nothing
  ships until the maintainer says the pass is done.

## Tooling

Run before pushing (CI enforces all three across PHP 8.3/8.4/8.5 × lowest/highest):

```bash
composer test       # PHPUnit (attributes only, no annotations)
composer phpstan    # PHPStan level 9
composer cs-check   # PHP-CS-Fixer, PER-CS 2.0
```

Spec-requirement tests are tagged `#[Group('spec:<section>')]` — see
[`tests/README.md`](tests/README.md). The CS config disables
`global_namespace_import`, so reference global classes inline (`\Exception`,
`\json_decode`), never imported.

## Porting workflow (yin reference)

A read-only checkout of yin lives at `/tmp/yin` (re-clone with
`git clone --depth 1 https://github.com/woohoolabs/yin.git /tmp/yin` if absent).
Map yin paths to ours by dropping the `JsonApi` path segment (already in our
namespace prefix): `WoohooLabs\Yin\JsonApi\Schema\Link\Link` → `haddowg\JsonApi\Schema\Link\Link`.
Port source **and its test together** — the source is not "done" until its test is
green under the new API. Rewrite (don't skip) tests whose yin behaviour the
modernised API replaces.

## Type system principles

Default to PHPStan generics (`@template`) on **consumer-visible** types whose type
parameter actually **survives to the use site** — `PageInterface<T>` (the page holds its
items) and the registry lookups (`class-string<T>` → narrowed return). Skip generics on
internal types, on PSR-* boundary types, and where `instanceof`/`match` already narrows.
Apply at port time, not as a retroactive sweep.

Three types are **deliberately not generic** because the parameter erases at a boundary.
Do not add a `@template` to any of them:

- **`DataResponse`** — `SerializerInterface` is intentionally non-generic and the rendered
  `data` is `mixed`, so `T` would thread `<mixed>` through every frozen signature that
  returns one (`OperationHandlerInterface`, `Server`).
- **`OperationHandlerInterface`** — a handler dispatches over the **whole** operation union,
  so `TOperation` is always the `JsonApiOperationInterface` base.
- **`FieldInterface`** — `AbstractResource::fields()` is a **heterogeneous**
  `list<FieldInterface|FieldBuilderInterface>` and a field's `serialize()`/
  `deserializeValue()` are `mixed → mixed` by design.

## Modernisation conventions (shared)

These apply across every component; the per-component notes below only record
deviations and component-specific gotchas.

- **Leaf value objects** (`JsonApiObject`, `ErrorSource`, `Link`, identifiers,
  output VOs): `final readonly class`, public **promoted** properties, **no getters**
  (the readonly property *is* the accessor), **named constructors** for alternate
  forms. **Construct-only** — yin's mutating setters (`setMeta`/`setLink`/…) are
  dropped; the fluent `with…` surface lives on the response VOs, not here. `meta`
  is a plain `array<string, mixed>` (`[]` = omit); other absent structured members
  are nullable. A VO that appears in output carries an `@internal transform():
  array<…>` the engine calls. `final` unless yin subclasses it (e.g. `Link` is
  extended by `LinkObject`).
- **Clone-then-assign, not readonly** — the request and response layers are the
  *deliberate* exception to readonly-everywhere. Withers do
  `$self = clone $this; $self->x = $this->x->with…(); return $self;`; the classes
  are **not** `readonly` because clone-then-assign and the lazy per-group caches
  both forbid it. Immutability still holds at the use site.
- **yin's collaborators are gone** — `ExceptionFactory` → throw the typed exception
  directly; `Deserializer` / engine `SerializerInterface` → inline
  `\json_decode`/`\json_encode` with `\JSON_THROW_ON_ERROR` passed **inline** (lets
  PHPStan narrow to `string`, never a `(string)` cast).
- **yin is inspiration, not a contract** — there is no compatibility with or upgrade
  path from yin, so its error surface (`code`, `title`, `detail`, `source`/`meta`) and
  any other design choice is kept only where it is still the best reading of the spec.
  Improve on it freely.
- **`@internal` machinery is never consumer surface** — `Transformer\*`,
  `Schema\Document\*`, `Response\Internal\*`, and every `…\Internal\…` helper.

## Component notes

Each entry: where it lives → the consumer doc → executor-only notes.

### Value objects & links containers
`src/Schema/…` (`JsonApiObject`, `ErrorSource`, `Link`, `ResourceIdentifier`) →
[architecture](docs/architecture.md), [concepts](docs/concepts.md). Follow the
leaf-VO convention. **Links containers** (`AbstractLinks` + `ErrorLinks`/
`DocumentLinks`/`ResourceLinks`/`RelationshipLinks`): base is `abstract readonly`,
every subclass `final readonly` (PHPStan `class.nonReadOnly` enforces it — even
anonymous test subclasses must be `new readonly class … extends AbstractLinks`).
Construct-only; `null` entries filtered out; arbitrary relation keys allowed. In
`transform()`, build any nested list separately and assign once (avoids
`offsetAccess.nonOffsetAccessible` at L9).

### Exceptions
`src/Exception` → [errors & exceptions](docs/errors-and-exceptions.md).
Typed hierarchy replaces yin's `ExceptionFactory`. `JsonApiExceptionInterface` (`extends
\Throwable`) is the contract: `getErrors(): list<Error>` + `getStatusCode(): int`
— exceptions carry **data**, never a built document. `AbstractJsonApiException(string
$message, int $statusCode)` forwards both to `parent::__construct()` so `getCode()`
mirrors the status. Body-invalid exceptions take the already-extracted data
(raw/decoded body, validation-error list) — **decoupled** from the request layer.

`DescribedErrorInterface` (`static describe(): ErrorDescriptor`) is a second, **opt-in**
contract; keep it opt-in, never fold it into `JsonApiExceptionInterface`. Core's exceptions
implement it **and** build through `ErrorDescriptor::toError()`, and their constructors pass
`self::describe()->status`, so `code`/`status`/`title` live in exactly one place per class.
`ErrorCatalog` is a composite over `ErrorCatalogSourceInterface`: it merges sources in
order, dedupes by class, and **throws** when two classes claim one `code`. `CoreErrorSource`
discovers core's own from `src/Exception` (`scandir`, **not** `glob` — glob returns empty
under `phar://`), memoised per process. Never add a roster. A server contributes its own
via `OpenApi\Metadata\ContributesErrorCodes`, assembled per server in
`ErrorCatalogProjector::catalog()`; `ErrorFeature` stays a **closed** enum and a contributed
code is ungated. **Never** enumerate the catalogue by constructing exceptions with
placeholder arguments — `getErrors()` interpolates constructor state, so the result would be
fiction ([ADR 0053](docs/adr/0053-the-projected-error-code-catalogue-is-open.md)).

### Requests
`src/Request` → [content-negotiation](docs/content-negotiation.md),
[concepts](docs/concepts.md). Clone-then-assign / not-readonly (see shared notes).
`JsonApiRequestInterface extends ServerRequestInterface`; the interface is declared
on `AbstractRequest` (the base, not only the concrete) so PSR-7 withers covariantly
return `static`. `AbstractRequest` **composes** a wrapped `ServerRequestInterface`
and delegates every PSR-7 method. `JsonApiRequest` lazily memoizes each query-param
group (`fields`/`include`/`sort`/`page`/`filter`/`profile`) and **nulls the cache**
when the corresponding header/param is replaced. `getParsedBody()` prefers the PSR-7
parsed body, else inline-decodes and wraps `\JsonException` in `RequestBodyInvalidJson`.
The media-type-parameter rule (`application/vnd.api+json` may carry only `profile`/
`ext`) lives once in `@internal Request\MediaType::isValid()`, consumed by request
validation and `ResponseValidator`. Tests build requests with `nyholm/psr7`.

### Hydrators
`src/Hydrator` → [hydrators](docs/hydrators.md). `AbstractHydrator` composes three
**instance-method** traits and dispatches on HTTP method (POST → create, PATCH →
update) then runs `validateDomainObject()`. Relationship cardinality is checked by
**reflecting the hydrator callable's 2nd-parameter type-hint** and comparing
to-one/to-many; mismatch throws `RelationshipTypeInappropriate`. Decoded-JSON
boundary: body members arrive as `mixed` — guard with `\is_string`/`\is_array`
before use. The input relationship VOs (`src/Hydrator/Relationship/{ToOne,ToMany}Relationship`)
are **leaf VOs** (distinct from the mutable output relationships); `null`/`[]` data = clear
the relationship. **`lid`** (1.1 local IDs) is supported at the data-model level beyond yin
(`ResourceIdentifier` carries `?id` + `?lid`, `fromArray()` requires `type` +
at-least-one-of); cross-document `lid` *resolution* lives in the Atomic Operations
extension (`Atomic\LocalIdRegistry`, within a batch) — outside a batch a `lid` is rejected
`400 LOCAL_ID_NOT_SUPPORTED`.

### Serializers & output relationships
`src/Serializer`, `src/Schema/Relationship` → [serializers](docs/serializers.md).
`SerializerInterface` (yin's `Schema\Resource\ResourceInterface`, renamed to free
`Resource` for the DSL) is **not generic** (the serialized value is `mixed`) and
**stateless** — yin's `initializeTransformation()`/`clearTransformation()` are dropped, a
single instance serializes many objects. `AbstractSerializer` is a thin base that `use`s
the **public, composable** `Serializer\TransformerTrait` (date/decimal formatting helpers),
so a consumer can compose the trait onto a bare `SerializerInterface` impl instead of
extending the base. The trait lives in `Serializer\` (**not** `Transformer\`, which stays
wholly `@internal`). The **output** relationships
(`Schema\Relationship\{AbstractRelationship,ToOne,ToMany}Relationship`) are the one
**mutable** Schema VO (a resource builds them per request); `transform()` is
`@internal` and carries yin's inclusion/dedup decision tree verbatim.

### Serialization engine & internal documents (`@internal`)
`src/Transformer`, `src/Schema/Document` → [architecture](docs/architecture.md).
Per-pass state lives **only** on the mutable `*Transformation` objects; the document
classes are **stateless** (no `initialize`/`clear` lifecycle). The engine is
**serializer-free** — transformations return PHP **arrays**, encoding lives in the
response layer. Spec-sensitive logic (compound `included`, sparse fieldsets, dedup)
is ported verbatim, guarded by `ResourceTransformerTest`/`DocumentTransformerTest`.
yin's root `Utils` was **not ported** except `@internal Transformer\Utils::getUri`;
`AbstractSimpleResourceDocument` was intentionally **not ported**.

### Responses & ServerInterface
`src/Response`, `src/Server` → [responses](docs/responses.md), [server](docs/server.md).
Clone-then-assign / not-readonly. Construction via **named constructors** (single vs
collection is **explicit** — `fromResource()`/`fromCollection()` — never inferred
from `is_iterable`). `render()` builds the body array via the engine and returns an
`@internal RenderedDocument`; `final toPsrResponse()` wraps a non-JSON:API request in
`JsonApiRequest` and encodes with `\JSON_THROW_ON_ERROR` inline. **Profile application
and `ext` negotiation live here** (not on the profile): `appliedProfiles()` intersects
the request's requested/required URIs with the server's registered profiles, then
`toPsrResponse()` runs each `finalizeDocument()`, records `jsonapi.profile`, echoes the
`profile` media-type parameter, and sets `Vary: Accept`.

### Operations
`src/Operation` → [server](docs/server.md). One `final readonly` class **per verb**
(each carries exactly its fields; the five with a body expose `body()`). Shared VOs:
`Target`, `QueryParameters` (`fromRequest()`), `OperationContext` (public `server`;
**nullable** `httpRequest()` — `null` for programmatic dispatch, so handlers must
null-check). `OperationHandlerInterface` is PSR-7-free. `Psr7ToOperationHandlerAdapter` reads
the `Target` from the `Target::class` request attribute (a missing Target renders a
500, not a throw) and picks the operation by a fixed HTTP-method × target-shape `match`.

### Profiles
`src/Schema/Profile` → [profiles](docs/profiles.md). **Advisory** — the spec says a
server MUST *ignore* an unrecognized profile, so it is never an error (contrast
extensions). `ProfileRegistry` is a per-instance injected map keyed by URI;
duplicate-URI registration throws `ProfileAlreadyRegistered`, a `\LogicException`
(**not** a `JsonApiExceptionInterface` — a wiring bug, never an error document).

### Pagination
`src/Pagination` → [pagination](docs/pagination.md). **Replaced** yin's
`PaginationLinkProviderInterface` and the separate request-side paginator classes
(both **deleted** — there is no `Request\Pagination`). Every strategy implements
`PaginatorInterface`, `CursorPaginator` included: its window is a `CursorWindow` and its real
render path is `fromBoundaries()`, since a cursor page has no total and only the provider can
mint its boundaries. The four built-ins and `MultiPaginator` also implement
`PartitionablePaginatorInterface`: partitioning is a capability of a strategy, never a
`page[kind]` of its own, and a partitioned page's `data` is the deduplicated union with
membership in `meta.partitions`
([ADR 0178](docs/adr/0178-a-partitioned-page-is-a-capability-of-the-existing-strategies.md),
[ADR 0179](docs/adr/0179-a-partitioned-pages-data-is-the-deduplicated-union-and-membership-lives-in-meta.md)).
`Page` VOs are `final readonly`, **generic** (`@template T`), iterable via
`AbstractPage`. `CursorBasedPage` **omits `last` by design** and returns the cursor
profile from `profile()` so the response advertises it. `@internal QueryParam::int`
is the inlined yin silent-default rule (absent/non-numeric `page[…]` → default,
never throws).

### Middleware
`src/Middleware` → [middleware](docs/middleware.md).
Constructor injection only (no service location, no select-server middleware). **The
parsed request flows by swapping it down the chain, not via an attribute** — the
first middleware to need it does `$r = $request instanceof JsonApiRequestInterface ?
$request : new JsonApiRequest($request);` (idempotent) and passes `$r` to the handler,
so the whole chain shares one memoized parse. The only request **attribute** read
anywhere is `Operation\Target::class`. Negotiation is **request-side only**.
`ErrorHandlerMiddleware` is **outermost**: it catches throwables → `ErrorResponse`,
**passes successful responses through unchanged**, and does **not** render consumer
VOs (the adapter does). Its debug-gated 500 puts `{exception, file, line, trace}` in
the **error object's `meta`** (the spec-faithful home — `source` is for request
locations).

### Validation (JSON Schema, optional/dev)
`src/Validation` → [schema validation](docs/schema-validation.md). Backed by the **optional**
`opis/json-schema` (`require-dev` + `suggest`, **never** `require`). `DocumentValidator`
builds **one reusable** opis validator and validates against a synthetic composite
root `{ "allOf": [ {"$ref": <root>}, …$additionalSchemas ], "unevaluatedProperties":
false }`. `allOf` is the single extension point — profile fragments and per-resource
compiled schemas are both just entries in `$additionalSchemas`. Keep
`unevaluatedProperties` on the composite, not the base root; moving it back stops a
fragment extending the allowed top-level members. Violations map to the **existing**
`Request`/`ResponseBodyInvalidJsonApi` exceptions — no new exception type.
The two middleware are **per-server opt-in** (the injected `DocumentValidator` makes
DI fail fast if opis is absent). **`SchemaCompiler`** turns a resource's field+
constraint metadata into a draft-2020-12 `stdClass` that **tightens** the base for one
type/context and drops into the same `$additionalSchemas` list (no validator API
change); `When`/`CompareField` constraints are **skipped** (don't round-trip). Build nested
arrays and convert to `stdClass` once at the boundary (analysable at L9).

### Fluent schema — fields, constraints, relations
`src/Resource` → [resources](docs/resources.md), [fields](docs/fields.md),
[constraints](docs/constraints.md). An `AbstractResource` subclass satisfies **both**
`SerializerInterface` and `HydratorInterface` from one `fields()` list. Each `make()`
returns a **mutable field builder** (methods mutate and return `$this`, so a field reads
as one fluent expression); the resource **builds** each builder into a `final readonly`
**Field** value object (`allFields()`) before use — authoring surface on the builder,
consumption surface on the built Field. **`ConstraintInterface` is
metadata only — the core never executes it** (each is a `final readonly` VO with a
create/update `Context`); execution belongs to the JSON Schema compiler or an adapter.
A framework-agnostic `@internal Accessor` reads/writes arrays and plain objects.
**Relations**: `RelationInterface extends FieldInterface`; serializes via the related type's serializer
(resolved through the injected `SerializerResolverInterface`), hydrates from the parsed
`Hydrator\Relationship\*` VOs. `BelongsToMany` pivot fields are **declare-only**;
`MorphTo` picks the serializer by the related object's `getType()`, unless declared
`identifiedBy()`, when its linkage comes from a stored `[type, id]` pair with no load
([ADR 0078](docs/adr/0078-an-identified-morphto-renders-linkage-from-its-stored-pair.md)).
An identified `MorphToMany` does the same from a list of pairs, narrowed by the
`IdentifiedMember` values a host supplies through the to-many linkage seam
([ADR 0079](docs/adr/0079-an-identified-morphtomany-renders-linkage-from-its-stored-pairs.md)).

### Filters & sorts
`src/Resource/Filter`, `src/Resource/Sort` → [filters](docs/filters.md),
[sorts](docs/sorts.md), [adapters](docs/adapters.md). **VO metadata** (`FilterInterface`/`SortInterface`
are just `key()` + accessors — **no `apply()`**); execution lives in adapter-provided
`FilterHandlerInterface`/`SortHandlerInterface` whose `query` arg is a templated `mixed` (no data layer
coupled in core). Mirrors the `ConstraintInterface` + translator split; there is **no generic
`Query` interface**. An unrecognised VO at a handler throws the typed
`UnsupportedFilter`/`UnsupportedSort` (a server-config error → **500**). Core ships
reference `InMemory\Array{Filter,Sort}Handler` for its own tests and as worked
examples — **not** a production query layer. Two opt-in seams feed the OpenAPI
projection and nothing else: `DescribesQueryParameter` (the parameter envelope) and
`TargetsColumn` (the one column a filter compares). A filter that compares no single
column implements neither. Sort and filter keys are matched only through the public `SortMatcher` and `FilterMatcher`
(exact keys, then families), which share `Resource\Internal\KeyFamilyMatcher` and which adapters
call too; never add another key-matching loop.

### Server & resource registry
`src/Server` → [server](docs/server.md). `Server` is an **immutable value** (`make()`
+ `with…()`/`register()` clone, and the cloned `ResourceRegistry`/`ProfileRegistry`
are cloned too so registration never leaks). Keeps the base `ServerInterface`
render contract **unchanged**. It implements PSR-15 `RequestHandlerInterface`
(`handle()` folds the middleware list over the inner handler via `@internal
MiddlewareDecorator`; an `OperationHandlerInterface` is auto-wrapped in the adapter) **and**
`SerializerResolverInterface`. `ResourceRegistry` **is** the `SerializerResolverInterface` injected into
resources; a missing type throws `NoResourceRegistered` (500), a duplicate type is a
`\LogicException` (wiring bug). `dispatch(JsonApiOperation)` invokes the handler
directly (no PSR-15 chain).

### Remote types
`src/Remote` → [federation](docs/federation.md). A remote type is a registry entry holding a
`RemoteTypeDescriptor`, rendered by `RemoteSerializer`; `IncludePathGuard`, `ScopeEnforcer`,
`ScopeTableBuilder` and `ThroughPathResolver` read its relations and scopes from the
descriptor. Core ships the seams, not a loader or an HTTP client: the remote data provider
and HTTP transport are the adapters'
([ADR 0180](docs/adr/0180-a-remote-type-is-registered-from-a-descriptor-that-vendors-the-owners-schema.md)–[0183](docs/adr/0183-include-push-down-stops-at-the-first-type-the-owner-does-not-serve.md)).
`OpenApi\DocumentMerger` (`openapi:merge`) combines the servers' documents: the error catalogue
unions and every other shared component must match
([ADR 0184](docs/adr/0184-a-merged-document-unions-the-error-catalogue-and-requires-every-other-shared-component-to-match.md)).

### OpenAPI projection & the generator contract
`src/OpenApi` → [openapi](docs/openapi.md). A **pure** projector: `ServerMetadataInterface`
in, an immutable `OpenApi` VO tree out, no I/O and no framework.

Every emitted document stamps `info.x-generator: {contract: N}` from
`GeneratorContract::CONTRACT`, a monotonic integer bumped **by hand** when the emitted
structure moves. It is **release-scoped**: the first change in a release cycle that moves
the structure bumps it by one, and every later change in that cycle leaves it alone. Never
renumber ([ADR 0051](docs/adr/0051-generated-documents-carry-a-release-scoped-monotonic-contract-integer.md)).

A bump can be scoped to a structure only some documents use: `CONTRACT` is the highest
stamp, `BASELINE` the stamp of a document using no scoped structure (raw action responses
are the one scoped structure, `RAW_CONTENT`). A change that moves every document raises
`BASELINE` to `CONTRACT`; `contract-witness-baseline.json`, the witness server without its
raw results, is how the guard tells the two apart.

The witness is **published, not committed**: `bin/export-contract-witness.php` writes it
(to `build/contract-witness` by default), each release publishes it as
`@haddowg/json-api-witness` on GitHub Packages, and each pull request from this repository
publishes `0.0.0-pr.<n>.<sha>` under dist-tag `pr-<n>`, deleted when it closes
(`.github/workflows/witness.yml`). Never commit a witness again. Two checks enforce the
bump. Read what they tell you rather than silencing them:

1. The `Generated output` job diffs the pull request's witness against its base's and
   fails until the `generated-output` label acknowledges it. **Read that diff**: it is the
   change you are deciding about. Locally, export both sides and `diff` them. Widen
   `ContractWitnessServer` whenever the projector grows a branch the witness does not reach.
2. The `generator-contract` CI job runs `bin/contract-guard.php`, which compares the
   exported witness and the `CONTRACT` constant against **the last release's** published
   witness (or, for a release from before the package, the one committed at its tag), not
   the PR base. Its output names the verdict that fired and what to do about it.

The constant, the witness and the changelog are the only record of a bump. Describe what a
change does in `docs/` as current behaviour, and never write which contract or release
introduced it ("from contract 17…", "contract 16 adds…") in `docs/`, this file or a code
comment: the number is a compatibility check for the code generators, not a changelog.

Settled rules a change here must not quietly reopen. Each has an ADR:

- An exposed **related** endpoint pointing at an unregistered type is refused
  (`RelatedTypeNotRegistered`, thrown from `project()` before any component is built). Do
  not restore the synthesized permissive `<Type>Resource`
  ([ADR 0054](docs/adr/0054-a-document-describes-only-the-types-its-server-registers.md)).
- A relationship **mutation** verb is gated by the parent type's `Update` allow-list, which
  the relation's mutation flags narrow and never widen; relationship and related **reads**
  stay ungated ([ADR 0031](docs/adr/0031-projected-paths-operations-and-components-follow-the-exposed-surface-exactly.md)).
- The error catalogue's `anyOf` is **led by the generic `Error`** and stays open;
  `ErrorCatalogProjectionTest::anErrorCarryingAnUndocumentedCodeStillValidates` guards it,
  so do not "tighten" it. `Error::$context` is not projected in any spelling
  ([ADR 0053](docs/adr/0053-the-projected-error-code-catalogue-is-open.md)).
- The catalogue groups the codes at one status sharing a `source` member and a declared
  `meta` into one shape, each code a `const` branch of an `anyOf` `code` carrying its own
  `title` and `description`, even when the shape holds one code. Never go back to one
  component per code, and keep per-code examples in the responses' `examples`, not on the
  schema ([ADR 0090](docs/adr/0090-error-codes-are-grouped-into-shapes-per-status.md),
  [ADR 0091](docs/adr/0091-an-error-descriptor-declares-its-meta.md)). A code whose descriptor
  declares an `ErrorScope` (or a `ScopedErrorSource` gives it one) joins a shape of its own
  scope, and only the operations it covers offer it; scope lives with the error, never on
  the type. Each code's example is one `components.examples` entry the responses reference
  ([ADR 0093](docs/adr/0093-a-code-is-offered-only-by-the-operations-declared-to-raise-it.md)).
  Every core code with no scope of its own is scoped the same way by its rule in
  `OpenApi\ErrorCoverage::RULES`, in shapes grouped by rule, read from `OperationFacts`, which
  the operation projector reads too; never give either side its own copy of those rules, and
  give every new core exception a rule. `ErrorFeature` only gates
  ([ADR 0121](docs/adr/0121-a-feature-gated-code-is-offered-only-by-the-operations-that-can-raise-it.md),
  [ADR 0123](docs/adr/0123-each-core-error-code-is-offered-only-by-the-operations-whose-runtime-raises-it.md)).
  A rule reads a fact from the field and relation definitions when core holds it, else from an
  opt-in `Declares*` metadata interface, and a fact nobody states offers the code
  ([ADR 0124](docs/adr/0124-a-coverage-rule-reads-the-facts-that-decide-a-code.md)).
- Such an operation answers that status with an inline response and an error document of its
  own, named for the type, operation and status (`ArticlesUpdate409`) by
  `ErrorResponseProjector::operationDocument()`, never for the codes it offers. It references
  the shared shapes, carries no description, and a clashing name throws. Never go back to
  code-joined names or a per-operation response component
  ([ADR 0114](docs/adr/0114-an-operations-scoped-error-document-is-named-for-the-operation.md)).
- An operation's error responses are `$ref`s into `components.responses`, one component per
  advertised status, each carrying the `ErrorDocument<status>` narrowing when the catalogue
  claims that status and the generic `ErrorDocument` when it does not. The
  narrowings keep the leading generic `Error` too, and `ErrorResponseProjectionTest` guards
  both that and the mixed-status case (a document of mixed statuses takes their shared class)
  ([ADR 0056](docs/adr/0056-error-responses-are-shared-components-narrowed-per-status.md)).
- A `filter[<key>]` takes its container from the filter kind and its value from declared
  constraints, falling back to `TargetsColumn` matched against the type's own `fields()`
  **only** when the constraints produced nothing, and to `string` when that resolves no
  field. Never widen the column fallback to guess through a relationship path or a pivot
  prefix, and never let the `string` floor overwrite a derived or declared type
  ([ADR 0055](docs/adr/0055-a-filter-value-defaults-to-the-type-of-the-field-it-targets.md)).
  A path that `ThroughPathResolver` resolves to a relationship leaf is not that fallback: it
  takes the related id's format as constraints
  ([ADR 0113](docs/adr/0113-a-traversal-path-is-resolved-against-the-relation-graph-by-the-data-layer.md)).
- A link's `describedby` fragment and the projector's `paths` keys both come from
  `PathTemplate`; never spell a path template inline on either side. A relation's segment
  in both is its URI field name, never its member name
  ([ADR 0064](docs/adr/0064-a-relations-paths-are-keyed-by-its-uri-field-name.md)). A built link renders
  through `Schema\Link\Internal\LinkRendering`; an author-supplied link container never
  does, so it keeps its own shape
  ([ADR 0062](docs/adr/0062-built-links-are-link-objects-described-by-their-openapi-operation.md)).
- An operation example is built only from declared field and error-descriptor examples. A
  value with no declared example drops that operation's example and records a
  `MissingExample`; never fill it with a type-derived placeholder
  ([ADR 0070](docs/adr/0070-operation-examples-are-built-from-declared-examples-and-never-invented.md)).
- A temporal `format` keyword is emitted only when `DateTime::schemaFormat()` confirms the
  field's configured format writes RFC 3339; the projector and `Validation\SchemaCompiler`
  both defer to it rather than switching on the field class. Never derive a `pattern` from a
  PHP format string
  ([ADR 0052](docs/adr/0052-a-temporal-format-keyword-is-emitted-only-when-the-field-really-writes-rfc-3339.md)).
- The attributes object and every object a field declares are closed
  (`additionalProperties: false`), and hydration refuses an undeclared member with
  `ATTRIBUTE_MEMBER_UNRECOGNIZED` through `UndeclaredAttributeMembers`. Only a
  `serializeUsing()` hook opens one, on a read; an `extractUsing()` value renders through the
  declared shape; a declared read-only member stays ignored
  ([ADR 0088](docs/adr/0088-declared-objects-are-closed.md),
  [ADR 0110](docs/adr/0110-an-extract-hook-supplies-a-value-and-the-declared-shape-renders-it.md)).
- A `OneOf` has no default discriminator. An undiscriminated one selects its variant by a
  required, always-rendered signature member only that variant declares, rejects a variant
  without one at build, and is written whole on every write; adapters select through
  `OneOf::variantOf()`, never by reading a discriminator key themselves
  ([ADR 0089](docs/adr/0089-an-undiscriminated-oneof-is-selected-by-a-required-signature-and-written-whole.md)).
- A custom action's document input is its type's `<Type>CreateRequest`, emitted with
  `<Type>CreateAttributes` for every type an action takes that way, whether or not the type
  exposes create. Never fall back to the bare `<Type>Resource`
  ([ADR 0096](docs/adr/0096-an-action-document-input-gets-its-types-create-request.md)).
- A polymorphic relation's linkage and related resource, and a compound document's
  `included`, are a `oneOf` discriminated by `type`. `included` reaches what the `include`
  enum and `fields[<type>]` reach, all three through `IncludeReachability`; never give one
  its own walk
  ([ADR 0080](docs/adr/0080-resource-unions-are-discriminated-by-type-and-included-is-typed.md)).
  The atomic relationship operations `$ref` the `AtomicIdentifier` union and its
  `AtomicIdentifiers` array, never an inline copy, and a single type keeps a one-branch union
  ([ADR 0120](docs/adr/0120-atomic-relationship-operations-reference-named-identifier-components.md)).
- A filter's description and example live on its Parameter Object, never its schema; its
  default is the schema's `default`. A presence filter's example is always the string `true`,
  and a group child's or a relation builder's own example fails at build. Schema examples
  are the `examples` list, never the singular keyword. A sort's example is the default
  order, else the first exact key
  ([ADR 0117](docs/adr/0117-a-filters-documentation-lives-on-its-parameter-and-a-presence-filter-shows-true.md),
  [ADR 0118](docs/adr/0118-a-sort-reuses-its-fields-description-and-its-example-is-the-default-order.md)).
- A named shape's component holds the shape and its own constraints, never a use's `null`,
  description, example, deprecation or non-empty keyword, and splits into `<Name>Create` /
  `<Name>Update` only where a write differs from the read. A clashing or reused-but-different
  name throws; never rename it
  ([ADR 0111](docs/adr/0111-a-named-shape-is-one-component-per-differing-representation-and-each-use-keeps-its-own-null.md)).
  Every field-level reference to it, or to a hoisted enum or a raw body class, carries the
  `type` the inline form would, with the `$ref` inside a single-entry `allOf`; never type
  core's structural `$ref`s
  ([ADR 0127](docs/adr/0127-a-reference-to-a-named-value-shape-carries-its-type-inside-an-allof.md)).

### Testing utilities & escape hatches
`src/Testing` → [testing](docs/testing.md). Shipped in the package autoload (**not**
dev-only — useful in consumer suites). Assertions + builders only; **no**
factories/fixtures/DB traits/HTTP clients. **Escape hatches**
([serializers](docs/serializers.md) / [hydrators](docs/hydrators.md)): drop to a
hand-written `Serializer`/`Hydrator` when field-walking isn't enough; register the
override alongside the Resource class (the registry resolves the override first,
falls back to the Resource for the other concern). A bare serializer+hydrator pair
with no Resource class still works exactly as the bare contracts do on their own.
