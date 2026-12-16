# Mutating relationships

The relationship endpoints let a client change a resource's linkage without
touching its attributes: add a track to an album, swap an album's artist, drop a
member from a set. This page covers the three verbs that drive those endpoints,
the gates that reject a forbidden mutation with a `403`, and how the same write
path runs whether the linkage arrives at `/relationships/{rel}` or embedded in a
whole-resource write.

If you only need to *read* a relationship, see [related endpoints](related-endpoints.md);
to declare a relation in the first place, see [relations](relations.md).

## The verb trio

A JSON:API relationship endpoint accepts three verbs, and each maps to a
[`Mode`](../src/Resource/Field/Mode.php):

| Verb | Operation | Mode | Meaning |
| --- | --- | --- | --- |
| `PATCH /{type}/{id}/relationships/{rel}` | `UpdateRelationshipOperation` | `Mode::Replace` | replace the whole linkage with the supplied set |
| `POST /{type}/{id}/relationships/{rel}` | `AddToRelationshipOperation` | `Mode::Add` | append the supplied members to the existing set (to-many only) |
| `DELETE /{type}/{id}/relationships/{rel}` | `RemoveFromRelationshipOperation` | `Mode::Remove` | subtract the supplied members from the existing set (to-many only) |

The router builds one of those three [operation](operations.md) value objects and
hands it to your handler. Each carries `target()` (the parent type, id, and
relationship name), `queryParameters()`, `context()`, and `body()` (the linkage
document). The [`Mode`](../src/Resource/Field/Mode.php)
enum is the single vocabulary the apply path speaks — `Replace`, `Add`, `Remove`
— so a handler routes all three verbs through one method by passing the matching
mode:

```php
// MusicCatalogHandler::handle()
$operation instanceof UpdateRelationshipOperation => $this->mutateRelationship($operation, $operation->body(), Mode::Replace),
$operation instanceof AddToRelationshipOperation => $this->mutateRelationship($operation, $operation->body(), Mode::Add),
$operation instanceof RemoveFromRelationshipOperation => $this->mutateRelationship($operation, $operation->body(), Mode::Remove),
```

## The replace / add / remove trio, worked

These run against `albums → tracks`, a to-many declared on
[`AlbumResource`](../examples/music-catalog/src/Resource/AlbumResource.php) with
no mutability flags — so every verb is open. Album 1 is seeded with tracks 1, 2,
and 3. Each endpoint returns the relationship's *linkage* (resource identifiers
only) on success.

**`PATCH` replaces the whole set.** The body's linkage becomes the entire
relationship; everything not in it is dropped.

```php
// RelationshipMutationTest::patchReplacesTheWholeToManyLinkage()
$response = $this->patch('/albums/1/relationships/tracks', [
    'data' => [
        ['type' => 'tracks', 'id' => '4'],
    ],
]);

self::assertSame(200, $response->getStatusCode());
self::assertSame(['4'], $this->linkageIds($response)); // replace swaps the entire set
```

**`POST` adds without duplicating.** New members join the existing set; re-adding
a member already present is a no-op, so the id set stays deduplicated.

```php
// RelationshipMutationTest::postAddsToTheToManyLinkageWithoutDuplicating()
$response = $this->post('/albums/1/relationships/tracks', [
    'data' => [
        ['type' => 'tracks', 'id' => '4'],
        ['type' => 'tracks', 'id' => '1'], // already present — not duplicated
    ],
]);

self::assertSame(['1', '2', '3', '4'], $this->linkageIds($response));
```

**`DELETE` removes from the set.** The body names the members to drop; the rest
remain.

```php
// RelationshipMutationTest::deleteRemovesFromTheToManyLinkage()
$response = $this->delete('/albums/1/relationships/tracks', [
    'data' => [
        ['type' => 'tracks', 'id' => '1'],
    ],
]);

self::assertSame(['2', '3'], $this->linkageIds($response));
```

All three return `200` with the new linkage in the example, because the handler
re-reads and renders the mutated relationship; a handler that returns no body
would render `204` instead (see [responses](responses.md)). A
[write-only relation](relations.md#write-only-relations) always answers `204`: the
`IdentifierResponse` the handler returns renders no body, since its linkage is never
shown.

A mutation answering with the linkage checks `?include` before it loads the parent,
exactly as the relationship read does: the paths start at the parent, and an unknown
one is a `400 INCLUSION_UNRECOGNIZED`. A write-only relation's mutation ignores
`include`, since its `204` has no document. See
[include paths](sparse-fieldsets-and-includes.md#include-paths-are-checked-before-any-data).

A mutation persists —
re-reading the relationship endpoint afterwards shows the change stuck:

```php
// RelationshipMutationTest::aMutatedLinkagePersistsAndIsReadableBack()
$this->patch('/albums/1/relationships/tracks', [
    'data' => [
        ['type' => 'tracks', 'id' => '4'],
        ['type' => 'tracks', 'id' => '2'],
    ],
]);

$read = $this->get('/albums/1/relationships/tracks');
self::assertSame(['4', '2'], $this->linkageIds($read));
```

## How linkage applies

The body of a relationship request is a *linkage* document — resource identifiers
(`type` + `id`), never full resources. Core parses it for you off the request:
`getRelationshipDataToMany($name)` yields a `ToManyRelationship`,
`getRelationshipDataToOne($name)` a `ToOneRelationship`. These read the
**top-level** `data` of a relationship-endpoint body (where `data` *is* the
linkage); they are distinct from `getToManyRelationship($name)` /
`getToOneRelationship($name)`, the pair a whole-resource write uses to read a
named relationship out of the `data.relationships.{name}.data` path. What you do
with that linkage is storage-specific, so it is the handler's (or a
[hydrator](hydrators.md)'s) job to turn the supplied ids into the parent's stored
relationship.

In the object-graph example app, the store holds related *objects*, so the
handler resolves each linkage id back to the stored object and sets the parent's
reference property:

```php
// MusicCatalogHandler::applyRelationship() — the single apply seam
if ($linkage instanceof ToOneRelationship) {
    $parent->{$property} = $linkage->resourceIdentifier?->id !== null
        ? $this->repository->fetchOne($relatedType, $linkage->resourceIdentifier->id)
        : null;

    return;
}

$parent->{$property} = $this->applyToMany($parent, $property, $relatedType, $linkage, $mode);
```

The crucial property is that **this is one seam, reused.** A relationship embedded
in a whole-resource write (`PATCH /albums/1` with a `relationships` member) lands
on exactly the same `applyRelationship()` call — the only difference is the mode
is always `Replace` for an embedded relationship:

```php
// RelationshipMutationTest::aRelationshipEmbeddedInAWholeResourceWriteIsApplied()
$response = $this->patch('/albums/1', [
    'data' => [
        'type' => 'albums',
        'id' => '1',
        'relationships' => [
            'artist' => ['data' => ['type' => 'artists', 'id' => '2']],
        ],
    ],
]);

JsonApiDocument::of($response)->assertHasRelationship('artist', 'artists', '2');
```

For how a whole-resource write strips, collects, and re-applies its relationships
around the attribute hydrator, see [hydrators (whole-resource writes)](hydrators.md).

## Mutation gates and their 403s

A relation can forbid any of the three mutations. You declare the restriction
fluently when building the relation field; core checks it before any apply runs
and throws a typed `403`. The example marks `tracks → playlists` non-replaceable
on [`TrackResource`](../examples/music-catalog/src/Resource/TrackResource.php):

```php
// TrackResource::fields()
BelongsToMany::make('playlists', 'playlists')
    ->fields(
        Integer::make('position')->min(1),
        DateTime::make('addedAt')->readOnly(),
    )
    ->cannotReplace();
```

| Fluent setter | Predicate | Mode gated | Exception (all `403`) | Error `code` |
| --- | --- | --- | --- | --- |
| `cannotReplace()` | `allowsReplace()` | `Replace` | `FullReplacementProhibited` | `FULL_REPLACEMENT_PROHIBITED` |
| `cannotAdd()` | `allowsAdd()` | `Add` | `AdditionProhibited` | `ADDITION_PROHIBITED` |
| `cannotRemove()` | `allowsRemove()` | `Remove` | `RemovalProhibited` | `REMOVAL_PROHIBITED` |
| `cannotChangeMembership()` | `allowsMembershipChange()` | `Replace` that changes the members | `MembershipChangeProhibited` | `MEMBERSHIP_CHANGE_PROHIBITED` |

The OpenAPI error catalogue offers `MEMBERSHIP_CHANGE_PROHIBITED`, and the document carries the
`FIXED_MEMBERSHIP` contract tier, only when some relation declares `cannotChangeMembership()`.
Relation metadata reports it through the opt-in `DeclaresFixedMembership` interface, from the
relation's `fixesMembership()`.

A relation marked `readOnly()` or `readOnlyOnUpdate()` fails all three gates, since a
relationship mutation is an update of the parent. A `readOnly($when)` predicate fails
them for the requests it matches. `readOnlyOnCreate()` leaves them open.

A `PATCH` to the prohibited relation is rejected; the other two verbs still work:

```php
// RelationshipMutationTest::replaceIsProhibitedOnACannotReplaceRelation()
$response = $this->patch('/tracks/1/relationships/playlists', [
    'data' => [['type' => 'playlists', 'id' => '00000000-0000-4000-8000-000000000001']],
]);

self::assertSame(403, $response->getStatusCode());
JsonApiErrors::of($response)
    ->assertHasError(status: '403', code: 'FULL_REPLACEMENT_PROHIBITED');
```

```php
// RelationshipMutationTest::addIsStillAllowedOnACannotReplaceRelation()
$response = $this->post('/tracks/3/relationships/playlists', [
    'data' => [['type' => 'playlists', 'id' => '00000000-0000-4000-8000-000000000001']],
]);

self::assertSame(200, $response->getStatusCode()); // cannotReplace() gates only Replace
```

**A to-one clear counts as a removal.** On a to-one relationship, `PATCH` with a
non-null linkage is a *replacement* (gated by `cannotReplace()`), while `PATCH`
with `data: null` clears the relationship — and clearing is a *removal* (gated by
`cannotRemove()`). So a to-one with `cannotRemove()` rejects `data: null` with
`RemovalProhibited`, while still accepting a re-point.

The OpenAPI document follows the same split. A to-one declared `cannotReplace()` that can
still be cleared keeps its `PATCH` relationship endpoint, with a body that takes only
`data: null`. A to-one that also refuses removal, or is required without `nullable()`,
has no `PATCH` there.

These gates are applied by [`AbstractResource::hydrateRelationship()`](../src/Resource/AbstractResource.php) —
the single-named-relationship path the relationship endpoints drive — so if you mutate
through it rather than owning the object-graph write yourself, those `403`s come for
free. Note the scope: a relationship **embedded in a whole-resource write**
(`hydrateRelationships()`) silently skips a read-only relation, unless the server
[rejects read-only relationships](server.md#rejecting-read-only-relationships), and applies **no**
replace/add/remove gate, only the [fixed membership](#fixed-membership) check, so re-gating an embedded full replacement is the framework adapter's job — the
Symfony bundle enforces `cannotReplace()` on an embedded `PATCH`. See [hydrators](hydrators.md).

### Where a refusal points

`FullReplacementProhibited`, `AdditionProhibited`, `RemovalProhibited`,
`MembershipChangeProhibited` and `RelationshipTypeInappropriate` point at the linkage
they refuse, and where that is depends on the body:

| Raised for | Built with | `source.pointer` |
| --- | --- | --- |
| linkage in a create or update body | `::inResource($name)`, or `new` | `/data/relationships/<name>` |
| the body of the relationship's own endpoint | `::atRelationship($name)` | `/data` |
| a relationship operation in an Atomic Operations batch | `::atRelationship($name)` | `/atomic:operations/<n>/data` |

A relationship endpoint's body is `{"data": <linkage>}` with no `relationships` member, so
the resource form would point at nothing there. `AbstractResource::hydrateRelationship()`
raises the endpoint form and `hydrate()` the resource form. A handler that applies the
gates itself picks the constructor for the path it is on. Each constructor keeps pointing
at `/data/relationships/<name>`, and `RelationshipTypeInappropriate`'s two named
constructors take the same three arguments its constructor does. The batch loop adds the
operation's prefix to whichever pointer the exception carries.

The OpenAPI document has one shared example per error code, and for these five it shows
the resource-body pointer. On a relationship operation and on the Atomic Operations
endpoint that example's `source.pointer` is not the one the operation returns. The table
above is.

`assertMembershipUnchanged()` raises the resource form, since a relation cannot tell which
body it is checking. At a relationship endpoint, catch it and throw
`MembershipChangeProhibited::atRelationship()` with its `relationshipName`, as
`AbstractResource` does.

### Fixed membership

`cannotChangeMembership()` keeps a to-many's members as they are while still letting
a client reorder them. A replacement must list exactly the current members. Order
and repeats don't matter, a member is its `type` and `id`, and one sent with only a
`lid` is new. Anything else is `MembershipChangeProhibited`, a `403` at the
[linkage it refuses](#where-a-refusal-points):

```php
HasMany::make('tracks', 'tracks')->cannotChangeMembership(),
```

The rule covers a `PATCH` to the relationship endpoint and the relation's linkage in
a whole-resource `PATCH`. A create sets the members freely. A fixed relation can't
grow or shrink either, so `allowsAdd()` and `allowsRemove()` report `false` and a
`POST` or `DELETE` to its relationship endpoint gets `AdditionProhibited` or
`RemovalProhibited`. The OpenAPI document drops those two verbs, the way it does for
`cannotAdd()` and `cannotRemove()`, and keeps `PATCH`. A closure,
`cannotChangeMembership(fn (mixed $model, JsonApiRequestInterface $request): bool => ...)`,
fixes the members only for the requests it returns `true` for, and leaves every verb
in the document. Declaring it on a to-one fails the relation's build with a
`\LogicException`.

Core can't see a data layer's members, so the check needs the current set. Every
core relation implements `GuardsMembershipInterface`.
`allowsMembershipChangeFor($request, $model)` says whether this request may change
the members, and `assertMembershipUnchanged($request, $model, $current, $incoming)`
throws the `403` when it may not and the set differs. `$current` lists identifiers
or `[type, id]` pairs with wire ids. `Membership::differs()` is the comparison on its
own. `AbstractResource` applies the check on both paths through its overridable
`currentMembers()`. That method reads the relation's value off the model, taking an
identifier or a pair as it is, a scalar as an id of the single related type and an
object through its serializer, and it reads an identified `MorphToMany`'s stored
pairs. A data layer that writes the association itself, outside
`hydrateRelationship()` and `hydrateRelationships()`, calls
`assertMembershipUnchanged()` with the members it holds before it writes.

### Moving a member between parents

On a relation where each member has one parent, such as comments stored with a foreign
key to their article, naming a member of another parent in an addition or a replacement
moves it. The member's own to-one back to its parent can be declared `cannotReplace()`,
and that declaration holds on every path. A write through the parent's relation that
would give such a member a new parent is refused with `MemberMoveProhibited`, a
`403 MEMBER_MOVE_PROHIBITED`:

```php
// CommentResource::fields()
BelongsTo::make('article', 'articles')->cannotReplace(),
```

With that declared, `POST /articles/2/relationships/comments` naming a comment of article
`1` answers `403`, as the comment's own `PATCH` would. A `cannotReplace(when:)` predicate
is asked about the request and the member. A member with no parent is refused too,
because the member's own endpoint also refuses to set that to-one. A removal never moves
a member, and a member the parent already holds is not a move.

The exception carries one error per offending member, each pointing at the member's
identifier in the body: `/data/relationships/<name>/data/<index>` in a create or update,
built with `MemberMoveProhibited::inResource()`, and `/data/<index>` at the relationship
endpoint, built with `MemberMoveProhibited::atRelationship()`. A to-one's linkage has no
index. Both take the members keyed by their position in the linkage. Inside an Atomic
Operations batch the pointer gains the operation's prefix like any other.

Core never raises it, because only a data layer knows which parent holds a member. An
adapter that tracks that raises it from its relationship addition and replacement, and
from the relationships a create or update body sets. For the OpenAPI document its
relation metadata implements `DeclaresMemberMoveRefusal`, whose `canRefuseMemberMove()`
is true when the member type's to-one back to the parent refuses replacement outright or
by predicate. Metadata that does not implement it never lists the code. An adapter applies
the rule only where it can identify the member's own to-one back to its parent, and leaves
other moves to its authorization check and move hook.

## Cardinality enforcement

Two more rejections protect the shape of the request, both checked before any
gate or apply:

- **Add or remove against a to-one** is a cardinality error. `POST` and `DELETE`
  on a relationship endpoint are *to-many* operations (append to / subtract from a
  set), so directing them at a to-one relation — even an open one — is a `400`
  [`RelationshipTypeInappropriate`](../src/Exception/RelationshipTypeInappropriate.php).

  ```php
  // RelationshipMutationTest::addToAToOneRelationshipEndpointIsACardinalityError()
  $response = $this->post('/albums/1/relationships/artist', [
      'data' => ['type' => 'artists', 'id' => '2'],
  ]);

  self::assertSame(400, $response->getStatusCode());
  ```

  `PATCH` *is* allowed on a to-one — that is how you re-point it:

  ```php
  // RelationshipMutationTest::patchReplacesAToOneRelationship()
  $response = $this->patch('/albums/1/relationships/artist', [
      'data' => ['type' => 'artists', 'id' => '2'],
  ]);

  self::assertSame(200, $response->getStatusCode());
  // the linkage now points at artist 2
  ```

- **An unknown relation** is a `404` `RelationshipNotExists` — there is no such
  relationship to mutate. (A to-many *body* against a to-one relation, by
  contrast, surfaces as the same cardinality `RelationshipTypeInappropriate`.)

## Empty linkage clears

An empty linkage means "set the relationship to nothing", in both cardinalities:

- a to-one with `data: null` clears the single reference (and counts as a
  removal, per the gate above);
- a to-many `PATCH` with `data: []` replaces the set with the empty set,
  emptying the relationship.

In the apply seam this falls out naturally — a null to-one identifier sets the
parent's property to `null`, and a `Replace` over an empty linkage resolves to an
empty list.

## Where the write lands

There are two places the mutation can actually happen, and you pick one per type:

1. **Through the resource / a hydrator.** `AbstractResource::hydrateRelationship($relationship, $request, $domainObject)`
   maps the verb to a `Mode`, enforces cardinality and the mutability gates, then
   applies the storage-agnostic baseline. A type with a hand-written
   [hydrator](hydrators.md) (the `UpdateRelationshipHydratorInterface` path)
   overrides the apply to mutate the real association. This is the path to take
   when the relationship write is expressible without reaching outside the domain
   object.

2. **In the handler.** When applying the linkage needs something the hydrator
   has no access to — in the example, resolving a linkage id to a stored related
   *object* needs the store — the handler owns the apply. The
   [`PlaylistHydrator`](../examples/music-catalog/src/Hydrator/PlaylistHydrator.php)
   declares no relationship hydrator (`getRelationshipHydrator()` returns `[]`)
   for exactly this reason, and the [`MusicCatalogHandler`](../examples/music-catalog/src/Handler/MusicCatalogHandler.php)
   re-applies the same cardinality and gate checks before its own object-graph
   write. Either way the typed exceptions propagate to the error handler, so you
   never catch them yourself.

A relation positioned with [`positionedBy()`](relations.md#positioned-members) also needs
its positions written on every membership change, in two passes when the position
column is unique per owner. Whichever place the write lands, compute them with
`Positions`.

## Next

- [Related endpoints](related-endpoints.md) — reading the related resources and
  linkage these verbs mutate.
- [Hydrators](hydrators.md) — the resource / hydrator apply path and the
  `UpdateRelationshipHydratorInterface` seam.
- [Hydrators (whole-resource writes)](hydrators.md) — relationships embedded in a whole-resource create/update.
- [Errors and exceptions](errors-and-exceptions.md) — the full typed-exception
  catalogue, including the `403`/`400`/`404` raised here.
