# Federation: remote types

Several services can each own some resource types and still look like one API. A server
renders a type another server owns as a **remote type**: it links to and includes that
type's resources, and loads them from their **owner** with the caller's own credentials.
The owner's access rules apply to every resource it serves, and nothing about the remote
type is guessed or regenerated: its schema is copied from the owner's OpenAPI document.

This page covers what core provides. Core ships no HTTP client and no production loader.
The Symfony bundle and the Laravel package supply the remote data provider and an HTTP
transport; core supplies the registration, rendering, validation, scope checks and the
seams they plug into.

Writes across servers are out of scope. A relation to a remote type is read-only, and
Atomic Operations can't reach one.

## Words

- **Owner**: the server that registers a type as an ordinary resource and serves its
  endpoints.
- **Remote type**: a type a server renders but doesn't own. It has no endpoints there and is
  loaded from its owner.
- **Remote type descriptor**: the committed snapshot of what a server needs to know about a
  remote type, read from the owner's OpenAPI document.
- **Boundary hop**: an `include` segment whose related type is a remote type.

## Importing a descriptor

`bin/json-api remote:import` reads the owner's OpenAPI document, from a URL or a file, and
writes one descriptor per type:

```bash
vendor/bin/json-api remote:import https://contacts.internal/openapi.json \
    --types=contacts,organisations --owner=crm --out=config/remote/
```

`--owner` is a label, not a URL. Your transport maps it to the owner's base URI. Each
descriptor holds:

- the type and its owner
- every component schema the type's `<Type>Resource` and `<Type>ResourceIdentifier`
  reference, followed through each `$ref` and copied as the owner emits it
- each relation: its name, whether it is to-one or to-many, its related types, whether the
  owner lets it be included, and which related types the owner serves itself rather than
  holding as remote types of its own
- the `filter[id]` filter when the collection takes it, every filter key and which of them
  take a list, the sort fields its `sort` enum offers, and the partition keys the owner's
  page parameter accepts. Filter and sort families, which a pattern describes, are not
  recorded.
- the owner's collection path and the path template of one resource, so a read follows the
  owner's own URLs
- the owner's `x-paginator` stamp for the collection, and for a pagination menu each
  strategy's own stamp by its `page[kind]`
- the owner's `fields[<type>]` parameter schema
- the scopes the owner's `fetchOne` and `fetchCollection` operations require, from their
  `security`

The importer refuses a type the owner doesn't serve itself, a type with no collection
endpoint, since a remote type is loaded through it, and a document from a release older
than the importer reads.

Commit the descriptors. In CI, check them against the owner's current document:

```bash
vendor/bin/json-api remote:verify https://contacts.internal/openapi.json config/remote/
```

`remote:verify` imports each descriptor's type again and exits `1`, naming what changed,
when the result differs from the committed file. Import again and review the diff.

The file is JSON with `descriptorVersion: 1`:

```json
{
    "descriptorVersion": 1,
    "type": "contacts",
    "owner": "crm",
    "relations": [
        { "name": "organisation", "toMany": false, "relatedTypes": ["organisations"], "includable": true, "ownerServes": ["organisations"] },
        { "name": "campaign", "toMany": false, "relatedTypes": ["campaigns"], "includable": true, "ownerServes": [] }
    ],
    "idFilter": "id",
    "listFilters": ["id", "targetedBy"],
    "filters": ["id", "targetedBy"],
    "sorts": ["name"],
    "partitions": [],
    "paths": { "collection": "/contacts", "resource": "/contacts/{id}" },
    "paginator": { "strategy": "page", "keys": { "number": "number", "size": "size" } },
    "paginatorArms": {},
    "scopes": { "fetchOne": ["contacts:read"], "fetchCollection": ["contacts:list"] },
    "fieldset": { "type": "array", "items": { "type": "string", "enum": ["name", "email", "organisation", "campaign"] } },
    "components": { "ContactsResource": { "...": "..." } }
}
```

A descriptor written before `paths` and `paginatorArms` existed reads as `/{type}` and
`/{type}/{id}` with no menu arms; import it again to record them. `RemoteTypeDescriptor::fromFile()` reads it, and throws `Remote\RemoteDescriptorInvalid`
for a file it can't read, a version it doesn't know or a member of the wrong shape.

## Registering a remote type

```php
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;

$server = $server
    ->withRemoteType(RemoteTypeDescriptor::fromFile('config/remote/contacts.json'))
    ->withRemoteType(RemoteTypeDescriptor::fromFile('config/remote/organisations.json'))
    ->withRemoteTargetLoader($remoteProvider);
```

Once registered, the type:

- has a serializer, a `Remote\RemoteSerializer`, so a local relation to it renders linkage
- has no Resource class and no hydrator
- counts as [related-only](server.md#related-only-types), so it serves no endpoint and no
  link points at one of its own
- feeds the [`include` checks](sparse-fieldsets-and-includes.md) and the
  [scope checks](scopes.md#remote-types) with its descriptor's relations
- can end a [relationship leaf](filters.md) path: a filter may compare a remote related id,
  though a path can't continue past the remote type

Registering a type that is already registered, locally or remotely, throws a
`\LogicException`.

A local relation to a remote type must be read-only:

```php
HasMany::make('contacts', 'contacts')->readOnly(),
BelongsTo::make('lead', 'contacts')->readOnly(),
```

A to-many read through a foreign key names one of the owner's list filters, which the
descriptor lists, and the remote provider reads it as the owner's rows filtered by the
parents' ids:

```php
HasMany::make('contacts', 'contacts', 'campaign')->readOnly(),
```

`Remote\RemoteRelationValidator` refuses a writable one with a `\LogicException`, and a
foreign key that names none of the owner's list filters. Run it at
boot or container warm-up beside the other relation validators, or over a whole server with
`RemoteRelationValidator::validateServer($server)`. The OpenAPI projection refuses one too.

Linkage can disclose an id: a `BelongsTo` to a remote type renders the stored key whether
or not the caller may read the resource it names. When that matters, declare
`admitsLinkage()` on the relation. The remote provider then asks the owner which of the ids
the caller may read before the linkage renders, which costs a remote call even when nothing
is included. The validator refuses `admitsLinkage()` on a relation to no remote type.

## How a remote resource renders

A remote resource is held as a `Remote\RemoteResourceObject`: the raw resource object the
owner sent, and the `IncludedIndex` of everything that owner response carried. A loader
builds them from a `RemoteDocument`; a stored key that was never loaded is
`RemoteResourceObject::identifier('contacts', 'c1')`.

`RemoteSerializer` renders one through the ordinary transformer, so local sparse
fieldsets, deduplication and the include depth cap apply:

- attributes and `meta` come from the raw object
- the owner's `links` render as given, and no convention `self` is added. Under one host
  routing by type the owner's `self` is already the right URL.
- each relation renders the owner's linkage, links and meta as given. A relation the owner
  doesn't let be included is refused when a request names it.
- `fields[<type>]` members are checked against the attribute names in the descriptor's
  components and its relation names

A relation's targets resolve by type and id. A target of a remote type that the owner's
response included comes from that response. Any other target is loaded through the
server's `Remote\TargetLoaderInterface`, once per owner response, relation and related
type, for every id that response links to there:

```php
interface TargetLoaderInterface
{
    /** @return array<string, mixed> the loaded objects keyed by id */
    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array;
}
```

A target of a local type always goes through the loader, which is how a path that leaves
the owner and comes back works: for `campaigns.contacts.campaign` read from the server that
owns `campaigns`, the contacts owner returns contact linkage to `campaigns`, and the caller
loads those campaigns through its own provider. With no loader the linkage still renders
and nothing is included for it. An id the loader was asked for and left out, because the
caller may not read that row, is left out of the linkage too, as a local relation leaves out
a row the caller can't read: a to-one renders `null` and a to-many drops the member. The
linkage is decided after the target is read, so this holds for every resource of the
response, the first one rendered included, whether the host loads the targets before
rendering or leaves them to the loader.

## Reading from the owner

The adapters' remote provider builds each read from the descriptor, sends it through a
transport and hands the resources it gets back to the transformer. Core provides the
pieces:

- `Remote\RemoteRequest`: a `GET` of the descriptor's collection or resource path under
  the owner's base URI, its query and the forwarded headers. `RemoteRequest::collection($descriptor, ['id' => $ids], $pushDown,
  $context, includePath: 'contacts')` reads by id or by any list filter;
  `RemoteRequest::one()` reads one resource.
- `Remote\RemoteTransportInterface::send(list<RemoteRequest>): list<RemoteDocument>`: a
  list in and a list out, in the same order, so a transport may send them concurrently. A
  timeout or refused connection is a document with status `0`.
- `Remote\RemoteDocument`: the owner's status and decoded body. `resources()` returns its
  primary data, sharing one `IncludedIndex`, and `orFail()` turns a failure into an error.
- `Remote\InProcessTransport`: hands each read to the owner's own `Server` in the same
  process. A read built from a descriptor becomes the request's `Target` by its type and
  id, whatever path the owner serves; any other read routes `/{type}`, `/{type}/{id}` and the
  relationship paths onto it. Tests and the example applications use it.

```php
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\IncludePushDown;
use haddowg\JsonApi\Remote\InProcessTransport;
use haddowg\JsonApi\Remote\RemoteRequest;

$transport = new InProcessTransport(['crm' => $crmServer], $psr17);
$descriptor = $server->resources()->remoteType('contacts');

$pushDown = IncludePushDown::forServer($server)->split($descriptor, ['organisation', 'campaign'], $request);
[$document] = $transport->send([
    RemoteRequest::collection($descriptor, ['targetedBy' => ['1']], $pushDown, FederationContext::fromRequest($request), includePath: 'contacts'),
]);

$contacts = $document->orFail()->resources();
```

### Credentials are forwarded

`FederationContext::fromRequest()` keeps the inbound headers a remote read forwards:
`Authorization`, `traceparent`, `tracestate` and `Accept-Language`. Nothing else goes
along. A remote read always carries the caller's own credentials and never a service
credential, so the owner applies its own access and tenant rules and returns exactly what
the caller could read directly. Capture the context once per request; that also covers
reads made where no request is passed.

### Include push-down

`IncludePushDown::split()` takes the include paths that continue past a boundary hop,
relative to the remote type, and splits them:

- `include` holds the longest prefix of each path that stays on the owner: segments whose
  related types the owner serves itself, with a descriptor on the caller from the same
  owner.
- `kept` holds the paths the owner can't finish. The caller loads their first unserved
  segment from the linkage the owner returned.
- `fields` holds the caller's `fields[<type>]` for each type in the pushed part, widened by
  the relations the paths walk from that type, so the linkage the caller needs comes back.

For `?include=contacts.organisation,contacts.campaign` read from the campaigns server, the
owner of `contacts` is sent `include=organisation`, and the caller loads `campaign` itself.
No owner calls back into the caller to finish a path.

## Checks before any remote read

The checks that run before the handler walk a remote type's descriptor, so a bad request
fails without a remote call:

- an `include` segment the descriptor doesn't declare is `400 INCLUSION_UNRECOGNIZED`
- one the owner doesn't let be included is `400 INCLUSION_NOT_ALLOWED`
- with [scope enforcement](scopes.md#remote-types) on, a boundary hop the token can't read is
  `403 INSUFFICIENT_SCOPE`, against the scopes the descriptor copied from the owner. Hops
  past the boundary are checked the same way.

The owner checks the forwarded token again on its side.

## Failure

A federated read fails closed. `RemoteDocument::orFail()` maps an owner's answer:

| Owner answered | The caller answers |
|---|---|
| nothing, a timeout, or a `5xx` | `502 REMOTE_UNAVAILABLE` |
| `401` | `401 AUTHENTICATION_REQUIRED`, as the owner did |
| any other `4xx` | `502 REMOTE_CONTRACT_MISMATCH` |

When the request's `RemoteRequest` names the include path it loads, the error carries
`source.parameter` `include` and the path in `meta.include`. Neither error document names
the owner; `RemoteUnavailable::$owner` and `$ownerStatus`, and
`RemoteContractMismatch::$ownerErrors`, keep it for your logs. A contract mismatch means
the descriptor no longer matches the owner, so log it at error level and run
`remote:verify`.

## The OpenAPI document

Server metadata implementing `OpenApi\Metadata\DeclaresRemoteTypes` lists the remote
types. The projector then:

- copies each one's components into the document stamped
  [`x-remote: <owner>`](openapi.md#remote-types-x-remote), unless the document already has a
  component of that name
- projects no operation for a remote type
- projects relations to it as relations to a related-only type, so `included` unions and
  `fields[<type>]` parameters reach it
- offers `REMOTE_UNAVAILABLE` and `REMOTE_CONTRACT_MISMATCH` on the operations whose
  `include` paths, or related reads, reach a remote type

## Merging documents

Each server's document describes only its own endpoints. Clients generate from one
document for the whole API, so combine every server's with `bin/json-api openapi:merge`:

```bash
vendor/bin/json-api openapi:merge crm.json https://marketing.internal/openapi.json \
    --out=public/openapi.json --title="Acme API" --version=2.4.0 --server=https://api.acme.test
```

Each document is a file or a URL. `--out` is required; `--title`, `--version`,
`--server` and `--strict` are optional. When two documents conflict, the command writes
nothing and exits `1` with a message naming both.

In code, `OpenApi\DocumentMerger` does the same. It takes each document's JSON keyed by
the name its errors use, and returns the merged JSON:

```php
use haddowg\JsonApi\OpenApi\DocumentMerger;

$merged = (new DocumentMerger(title: 'Acme API', version: '2.4.0', serverUrl: 'https://api.acme.test'))
    ->merge(['crm' => $crmJson, 'marketing' => $marketingJson], pretty: true);
```

A conflict throws `OpenApi\DocumentMergeConflict`. Its `$first` and `$second` name the two
documents, and `$subject` what they disagree on, such as `paths./contacts` or
`components.schemas.ContactsResource`. A document that isn't valid JSON or has no `openapi`
version throws `OpenApi\DocumentMergeInputInvalid`. Both extend
`OpenApi\DocumentMergeFailed`.

### A missing server

The merge can't tell whether you gave it every server's document. Say crm imports
marketing's `campaigns`, and marketing imports `vouchers` from a third server. Merging crm
and marketing alone leaves `vouchers` as marketing's `x-remote` copy, with no paths. So the
merge looks for two gaps:

- a type whose `<Type>Resource` schema is present only as copies stamped `x-remote`. Its
  owner's document is missing.
- a type a relation targets that no document describes with a `<Type>Resource` schema at
  all

`openapi:merge` writes the document anyway and prints a warning to stderr for each gap,
naming the type and the documents it came from:

```text
Warning: Type "vouchers" is described only by copies stamped x-remote in "marketing.json". Its owner "rewards" is missing from the merge.
```

With `--strict` it writes nothing and exits `1` instead, which suits a CI job that builds
the published document.

In code, `$merger->gaps($documents)` returns the gaps as a list of
`OpenApi\DocumentMergeGap`, each with the `$type`, the `$sources` it came from, the
`$owner` the copies name (`null` for a relation target) and a `$message`. A merger
constructed with `strict: true` throws `OpenApi\DocumentMergeIncomplete` from `merge()`
when there is any gap. Its `$gaps` lists them, and it extends `OpenApi\DocumentMergeFailed`.
A conflict still wins over a gap.

### Paths and operations

The merged `paths` hold every document's paths. Two documents with the same path conflict,
comparing templates with parameter names ignored, so `/contacts/{id}` and
`/contacts/{contact}` are the same path. So do two operations with the same `operationId`.
Every path belongs to exactly one server.

### Components

Each `components` section (`schemas`, `responses`, `parameters`, `examples`,
`securitySchemes` and the rest) holds one copy of each name. When several documents hold a
component of one name, the copies must match after normalisation:

- objects compare with their members in any order, and lists in order
- a schema component's own top-level `example` and `examples` aren't compared, because a
  server illustrates a shared component from its own types. Core's `LinkObject` shows a
  link to the server's first type, for one. The kept copy keeps its own.
- everything else counts, descriptions and titles included. A copy with a different
  description is a stale copy.

A copy stamped [`x-remote`](openapi.md#remote-types-x-remote) is dropped when another
document holds the unstamped definition, its owner's. It must still match that definition,
stamp aside. A difference fails as a stale descriptor: import it again with `remote:import`
and review the change. When only stamped copies of a component are present, because its
owner isn't in the merge, the first is kept, and the others must match it, stamp included.

The merged document carries no `x-remote` stamp. It would tell anyone reading the public
document which server owns each type, and the merged document describes one API. The
[missing-server warnings](#merging-documents) still name the owner, since they come from the
input documents.

Security schemes follow the same rule, so two servers can share an `oauth2` scheme only
when they describe it the same way.

### Error codes

The error catalogue is the one exception to matching, because each server projects its
error components from the codes it can raise. Two servers' copies of `Error409` differ
when only one registers an unscoped `409` of its own, and their `Error400Parameter` differ
when only one rejects unknown fieldset members. The merge keeps each server's codes on that
server's operations:

- a shared `Error<status>…` shape keeps the codes every copy has. Each server whose copy
  has more gets a shape of its own for them, named as a scoped shape is named after its
  first code, such as `Error409OrderLocked`. When the copies share no code, the shared
  shape is dropped and each server gets its own.
- a shared `ErrorDocument<status>` keeps the shapes every copy references
- a shared error response, such as `Conflict`, keeps the narrowing when every copy
  references it. When one server points it at the generic `ErrorDocument`, because that
  server raises no `409` code, the merged response does too. Its `examples` keep the codes
  it still offers.
- an operation whose shared response lost codes of its server answers with an error
  document of its own, as the projector writes one for scoped codes, named for its type
  and operation: `OrdersUpdate409`. An operation that already has its own document at that
  status gains its server's new shapes there.

So every operation advertises the codes its own server's document did, and no other
server's. The merge names an operation's document after the operation's own error
document at another status, or else from its `operationId`. Two servers producing a shape
of one name with different codes, or an operation's document taking a name another
component already has, is a conflict.

The generic `ErrorDocument`, the API-wide catalogue no operation references, lists every
server's shapes, and `JsonApi` unions its `ext` and `profile` enums. A server that lists
none leaves the merged enum open. Anything else in these components must still match.

### Info, servers, security and tags

- `info` is the first document's, with `title` and `version` replaced when you pass them.
  Its `x-generator` contract is the highest of the inputs', since the merged document holds
  every structure any of them uses. An input without a stamp counts as contract 1, and when
  no input has a stamp the merged document has none.
- `servers` is the one `--server` URL when you pass it. Without it, every document must
  list the same servers, and the merged document keeps them.
- top-level `security` stays when every document has the same. Otherwise each document's
  is copied onto its own operations that declare none, and the merged document has no
  top-level `security`.
- `tags` are unioned by name. Two tags with one name must match.
- `externalDocs` is the first document's that has one. Any other top-level member, such as
  `jsonSchemaDialect` or an extension, must match wherever two documents have it.

The merge adds no structure the projector doesn't already emit, so a generator reads the
merged document under the same contract as its inputs.

### Routing

A merged document has one base URL, so the API works only when one host routes each request
by type. `/{type}` and every path under it go to the server that owns that type. Build the
edge's route table from the `paths`. The merged document lists every path the API serves,
each server's own document lists the ones it owns, and the merge has already refused a
path two servers claim. Routed this way, every `self`,
`related` and pagination link any server renders is valid as given, which is why a remote
resource keeps its owner's links and renders no `self` of its own.

## Related pages

- [Server](server.md): registration and related-only types
- [OAuth scopes](scopes.md#remote-types): boundary hops
- [OpenAPI generation](openapi.md#remote-types-x-remote): `x-remote`
- [Related endpoints](related-endpoints.md#relations-to-a-remote-type)
- [Errors](errors-and-exceptions.md#remote-types)
