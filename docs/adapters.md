# Writing a data-layer adapter

This page is for anyone wiring filters, sorts, and constraints up to a real
store. You will learn how the library keeps itself storage-agnostic — it ships
typed metadata that *describes* a query but never *runs* it — and how to write
the handlers and translators that do the running, narrowing the abstract query
to your own data layer (a `QueryBuilder`, a PHP array, a search request).

## The core principle: metadata describes, adapters execute

The library draws a deliberate line between **metadata** and **execution**. The
core ships typed value objects describing intent — [constraints](constraints.md)
(`->required()`, `->maxLength()`), [filters](filters.md) (`Where`, `WhereIn`),
[sorts](sorts.md) (`SortByField`) — and a [resource class](resources.md)
declares which it accepts. But the core **never runs any of them** against your
data. Execution lives in **handlers** and **translators** an adapter provides: a
filter handler turns a `FilterInterface` into a query predicate, a sort handler
turns a `SortInterface` into an ordering, a constraint translator turns a
`ConstraintInterface` into your validator's native rule.

The reason for the split is decoupling — the core knows nothing about your
storage. There is deliberately **no generic `Query` interface**: a handler's
query parameter is `mixed`, so a Doctrine handler narrows it to a
`QueryBuilder`, an in-memory handler to an array, a search adapter to its own
request object, and the core couples to none of them.

Note the asymmetry up front: filters and sorts execute through core *handler
interfaces*, but constraints translate through an interface *you define* — the
core ships no `ConstraintTranslatorInterface` (see
[Constraints follow the same split](#constraints-follow-the-same-split) below).

## The metadata contracts

Each metadata kind is a one-method interface; the concrete value objects add
public readonly fields a handler reads.

```php
// Resource\Constraint\ConstraintInterface
public function context(): Context;   // create / update / both

// Resource\Filter\FilterInterface
public function key(): string;        // the filter[<key>] this responds to

// Resource\Sort\SortInterface
public function key(): string;        // the sort key (no leading '-')
```

A resource declares which it accepts: field [constraints](constraints.md) inline
on each field, [`filters()`](filters.md) for the filter list, and field
`->sortable()` / [`sorts()`](sorts.md) for the sort list. None of those
declarations execute on their own — they are inert until an adapter reads them.

## The handler contracts

Filters and sorts are executed by handlers, both templated on the query type so
no data layer leaks into the core:

```php
/** @template TQuery */
interface FilterHandlerInterface
{
    /** @param TQuery $query @return TQuery */
    public function apply(FilterInterface $filter, mixed $query, mixed $value): mixed;
}

/** @template TQuery */
interface SortHandlerInterface
{
    /** @param list<SortDirective> $sorts @param TQuery $query @return TQuery */
    public function apply(array $sorts, mixed $query): mixed;
}
```

The two shapes differ for a reason. A filter handler receives **one** filter,
its request-supplied `$value`, and the query; you call it once per requested
filter, folding each predicate onto the query. A sort handler receives the
**whole ordered list** of [`SortDirective`](sorts.md)s — most significant first
— in a single call, never directive by directive. Sorting does not compose
commutatively, and the correct way to combine keys differs per data layer: SQL
appends `ORDER BY` terms in significance order, while an in-memory re-sort must
compare keys in one cascading comparator. Handing the handler the full list lets
each adapter compose natively and keeps the request's first sort field the
primary key everywhere, as the spec requires.

A handler matches on the concrete metadata type and produces the native query
operation. When it meets a value object it does not recognise it **throws** —
`Resource\Filter\UnsupportedFilter` or `Resource\Sort\UnsupportedSort`. Both are
**server-configuration errors**, not client errors, so they render as a `500`: a
filter or sort was declared (or routed through) with no handler wired to execute
it. They are `AbstractJsonApiException`s, so the [error-handler
middleware](middleware.md) renders them as JSON:API error documents
automatically, and each exposes the offending VO (`$filter` / `$sort`).

## The reference handlers

The core ships two worked handlers operating on a PHP `list<array|object>`:
[`ArrayFilterHandler`](../src/Resource/Filter/InMemory/ArrayFilterHandler.php)
and [`ArraySortHandler`](../src/Resource/Sort/InMemory/ArraySortHandler.php).
They power the package's own integration tests and serve as the canonical
example for adapter authors. They are **not** a production query layer — they
filter and sort in memory with no indexing; a real adapter pushes the predicate
and the ordering down to its store.

Both read model values through [`Accessor::get`](../src/Resource/Field/Accessor.php),
a framework-agnostic reader that works on an array key, a public property, or a
conventional `getXxx()` / `isXxx()` accessor — so the same handler reads a plain
array row or a domain object.

Both handlers take an optional list of **arms** for value objects they do not
recognise: an `ArrayFilterArmInterface` (`supports()` plus a row `predicate()`) or an
`ArraySortArmInterface` (`supports()` plus a per-row sort `value()`). An arm is consulted
only after the built-in arms decline, before `UnsupportedFilter` / `UnsupportedSort` is
raised, so a portable custom filter or sort ships an in-memory arm here and a push-down
arm in your data layer. A sort arm contributes a key to the one lexicographic cascade, so
a custom directive can be primary, secondary or a tie-breaker like any field sort.
`UnsupportedFilter` / `UnsupportedSort` accept an optional `hint` the raising handler
fills with its own remediation (core never does, since it knows no data layer).

### ArrayFilterHandler — the operator semantics

`ArrayFilterHandler::apply` builds an `array_filter` predicate from the matched
value object's fields and `array_values`-reindexes the survivors. The `match`
arm is the reference for what each built-in filter means:

```php
private function predicate(FilterInterface $filter, mixed $value): \Closure
{
    return match (true) {
        $filter instanceof Where => $this->where($filter, $value),
        $filter instanceof WhereIn => $this->whereIn($filter->column, $this->toList($value, $filter->delimiter), false),
        $filter instanceof WhereNotIn => $this->whereIn($filter->column, $this->toList($value, $filter->delimiter), true),
        // … WhereIdIn / WhereIdNotIn / WhereNull / WhereNotNull …
        $filter instanceof WhereHas => fn(mixed $row): bool => $this->hasRelation($row, $filter->relationship),
        $filter instanceof WhereDoesntHave => fn(mixed $row): bool => !$this->hasRelation($row, $filter->relationship),
        default => throw new UnsupportedFilter($filter),
    };
}
```

The `Where` arm covers the comparison operators. Most are the obvious PHP
comparison; two are worth pinning down:

| `Where::$operator` | semantics |
| --- | --- |
| `=`, `==` | loose equality (`==`) |
| `===` | strict equality (`===`) |
| `!=`, `<>` | loose inequality |
| `>` `>=` `<` `<=` | the ordered comparisons |
| `like` | case-insensitive ASCII substring (`\stripos(...) !== false`) — the `LIKE '%…%'` reference behaviour a SQL adapter should match |

Before comparing, `Where`'s optional `deserialize` closure transforms the
incoming value — that is how `->asBoolean()` coerces `filter[explicit]=true` to a
real `bool`. The set filters (`WhereIn` and friends) split the value into a list
with `toList()`: an array passes through, a string splits on the filter's
`delimiter` (defaulting to a comma) with spaces and tabs trimmed from each element
([`ListValue::split()`](../src/Resource/Filter/ListValue.php)). A newline stays part of the element. `WhereHas` /
`WhereDoesntHave` are pure existence tests via `hasRelation()` — a non-empty
related collection or a non-null to-one — and ignore the request value entirely.
`WhereSet` compares the column with `null` as `WhereSet::match()` says, and `WhereMorph`
reads the pair a `MorphTo`'s `identifiedByColumns()` declare, or looks for a member among
the link rows a `MorphToMany`'s `identifiedByRows()` declare, throwing a `\LogicException`
for a relation that declares neither. A data layer that scopes a type hands
`withMorphAdmission()` a closure returning the storage keys of that type the caller may
read, so a hidden target never matches; ask the gate about
`ThroughReadAccess::hopsOfRequested()` first, which refuses a type the caller may not read
at all.

`WhereColumn` compares its two columns through `WhereColumn::compares()`: either being
null never matches, a number against a numeric string compares numerically, and values of
other different kinds only ever differ. `leftOf()` and `rightOf()` read a row's values,
turning a related object into its identity once a `ThroughPathResolver` has resolved which
columns hold a to-one relation (`columnRelated`, `otherRelated`). Through a path it
compares the row's first column with the second column of each reached row the admission
closure lets through. `WhereMatches` reads its value with `matches()`, given the key of the
filter the client sent, and keeps the rows its children all match for `true`, or every
other row for `false`. A SQL data layer builds the `false` side as
`CASE WHEN (<children>) THEN 1 ELSE 0 END = 0`, so a row whose condition is unknown falls
under it, as the reference negation puts it.

A filter that compares ids matches a uuid-shaped id in either case, because a column may
keep a uuid in capitals while its wire id is lower case. That covers `WhereIdIn` and
`WhereIdNotIn`, a `WhereThrough` or `WhereThroughIn` whose path ends on a relationship,
and any filter declared with `->through()` whose leaf is the reached type's id. Every
other id still compares exactly. An equality filter on a plain column, `Where` with `=` or
`!=` and `WhereIn` or `WhereNotIn`, matches a uuid-shaped value in either case as well, and
every other value and operator compares exactly
([A uuid value matches in either case](filters.md#a-uuid-value-matches-in-either-case)). A
database adapter matches the same way by binding both cases of a uuid-shaped value, with
`StoredIdForms::forms(null, [$value])` giving the forms to bind, and never by lower-casing
the column.

`WhereIdIn` and `WhereIdNotIn` decode each requested id through the type's id encoder
before comparing, through the filter's own `storageIds()`, so a type whose `Id` is encoded,
an alternate key or the primary key, matches the value its column holds.

### ArraySortHandler — one cascading comparator

`ArraySortHandler::apply` honours the single-call ordered-list contract with one
`usort` whose comparator walks the directives in significance order, returning at
the first non-zero comparison:

```php
public function apply(array $sorts, mixed $query): mixed
{
    /** @var list<array{string, bool}> $columns */
    $columns = [];
    foreach ($sorts as $directive) {
        $sort = $directive->sort;
        if (!$sort instanceof SortByField) {
            throw new UnsupportedSort($sort);
        }
        $columns[] = [$sort->column, $directive->descending];
    }
    // …
    \usort($query, static function (mixed $a, mixed $b) use ($columns): int {
        foreach ($columns as [$column, $descending]) {
            $cmp = Accessor::get($a, $column) <=> Accessor::get($b, $column);
            if ($cmp !== 0) {
                return $descending ? -$cmp : $cmp;
            }
        }
        return 0;
    });

    return $query;
}
```

It understands only `SortByField` — the value object every `->sortable()` field
auto-derives — and throws `UnsupportedSort` for anything else, which is exactly
the seam a computed sort hooks into (below). Its comparator treats null as the largest
value, as the next section requires.

### Null is the largest value on every page

Every sort orders null as the [largest value](sorts.md#null-is-the-largest-value): last when
ascending, first when descending, on offset pages as on cursor pages. A database's own null
order differs by platform, so a data layer forces it: put a null flag before each column,
in the column's own direction,

    ORDER BY CASE WHEN c IS NULL THEN 1 ELSE 0 END ASC, c ASC
    ORDER BY CASE WHEN c IS NULL THEN 1 ELSE 0 END DESC, c DESC

and keep the cursor path's ordering the same, as `InMemoryKeyset` does. A sort that applies
itself, through a self-applying interface or a data layer's arm, owns its own SQL and so its
own null order: build the same flag into it.

### Filters and sorts that reach through relations

A filter declared with [`->through()`](filters.md#reaching-through-relations-with-through)
implements [`FiltersThrough`](../src/Resource/Through/FiltersThrough.php), and a
`SortByField` declared with it a [`SortsThrough`](../src/Resource/Through/SortsThrough.php).
Resolve either against the type it runs against with `ThroughPathResolver::resolve()` or
`resolveSort()` first, passing the relation it runs under on a relation's reads as a `RelationHop` of the relation and the type declaring it, and the name of the type it runs against as `type:`, which a `pivot` after the path's first relation asks your `PivotRowRelations` about; an unresolved
one is refused. Then:

- a filter is one `EXISTS` over `resolvedThrough()->storageSegments()`, whose leaf applies
  `atLeaf()` with `leafValue($value)` through the handler's existing arm for that filter, so
  the leaf needs no arm of its own. The value is already decoded, so the leaf must not decode
  ids again;
- a sort joins each to-one hop, keeping a row whose relation holds nothing, and orders by the
  leaf's storage column. On a cursor page its level reads the boundary value from the row the
  joins reach.

A path may reach a pivot row. Each `RelationHop` marked `pivot` reaches the pivot rows of its
relation: from the row before it when it is mid-path, each linking to a member, and the pivot
row of the relation the filter or sort runs under when `RelationPath::startsWithPivot()`, so
apply that one from the pivot row the relation's query joins. A hop after it walks a relation
your [`PivotRowRelations`](../src/Resource/Through/PivotRowRelations.php) named, and
`endsOnPivot()` says the leaf is a pivot field. Pass your `PivotRowRelations` to
`ThroughPathResolver` and `ThroughReadAccess`, and implement it on your server metadata so the
OpenAPI projection resolves the same paths; without it, a path that goes on past `pivot` fails
resolution. Refuse at warm-up any pivot path your data layer can't run.

The reference handlers walk the path with `RelationPath::reach()`, which refuses a path that
reaches a pivot row, since an in-memory row holds none. `withRowAdmission()` on
either handler returns a copy that narrows the rows each hop reaches to the ones the reached
type's scope admits, given the storage path walked so far, the rows, and the relation the hop
walks, so a hidden row never matches a filter and sorts as `null`. Before applying one, list
its hops with `ThroughReadAccess::hopsOfRequested()` or `hopsOfSort()` and ask the gate, as for any
filter that reaches through a relation; see
[read access through a path](filters.md#read-access-through-a-path).

### Inverse link rows

A `BelongsToMany` declared with
[`inverseOf()`](relations.md#listing-the-owners-of-link-rows-with-inverseof) has no pivot rows
of its own. It reads those of a `MorphToMany` on its related type, which only a server can
look up, so a Resource hands it out **bound**: `allFields()`, `relationNamed()` and every
lookup built on them return one copy per server that carries the forward relation's pivot
fields, `pivot.` filters and `pivotThrough()` class. Read the relation from the server's
Resource, never from a resource you built yourself, and `RelationSorts`, `RelationFilters`,
`storedPivotFields()` and the OpenAPI projection need nothing more.

For a type with no Resource whose relations your adapter keeps elsewhere, tell the server
where they are with `Server::withStandaloneRelations()`, and pass each list you read through
`Server::bindRelations($type, $relations)`. A bare serializer that renders its own relation
list does the same through its resolver, which is a `BindsInverseRelationsInterface`.

Branch on `isInverse()` before treating the relation as an ordinary `BelongsToMany`.
`inverseLinkRows()` returns an [`InverseLinkRows`](../src/Resource/Field/InverseLinkRows.php):

| Step | From the relation |
| --- | --- |
| select rows of the class | `through()` |
| that point at the member | `typeField()` holds one of `storedTypes()`, and `idField()` one of `keyForms($key)` |
| joined to the owner | `ownerField()`; a row with no owner drops out |
| one row per owner | the one with the lowest id; pivot filters and sorts read only that row |
| ordered | the requested sort, else `RelationSorts::defaultFor()` |

`$key` is the member's primary key, or its alternate key when `storesAlternateKeys()`. Apply
the owner type's scope in the query, before a page is cut or counted.

Supply the owners as `IdentifiedMember` values of the related type, each with its row,
through the relationship linkage seam. Core never reads an inverse off its parent: without a
supplied linkage a lazy one renders its links, and one that must render `data`, or
`readValue()`, throws a `\LogicException`. Give each member its target when it is included or
when a pivot field reads through a hook, since the hook's `PivotEdge` holds the owner.

`pivotValues($member, $parent, $request)` returns a member's `meta.pivot`, for the resource
object on the related endpoint. A host that renders the fields itself passes the resource
declaring the relation as `$parent` and the one it lists as `$related`, as for any pivot
relation, to `hookedPivotValues()` and `readablePivotFieldsBetween()`, and core puts the edge
in the forward direction. `readablePivotFieldsFor()` isn't given the parent, so it refuses an
inverse with a `hidden(when:)` pivot field.

[`InMemoryInverseLinkRows`](../src/Collection/LinkRows/InMemoryInverseLinkRows.php) is the
reference. `members($relation, $keys)` scans the stored owners once for a batch of keys, and
`relationReader($type, $keyOf)` returns the reader `ArrayFilterHandler::withRelationReader()`
takes, so an in-memory filter can cross the inverse.

Run [`RelationInverseValidator`](../src/Serializer/RelationInverseValidator.php) at warm-up for
each type on each server, before `RelationOrderValidator`, and its `validateRelations()` for
relations kept outside a Resource. It counts a `security(read:)` string on the forward
relation as an enforced permission. When your authorization layer takes one from elsewhere,
such as a policy method, say so with its second argument:

```php
new RelationInverseValidator(
    $server,
    static fn(string $type, RelationInterface $forward): bool => $policies->guardsRead($type, $forward->name()),
);
```

## Folding the request over the query

An adapter ties the metadata to the request: read the requested `filter[…]`
keys, match each against the resource's declared filters, and hand the matches to
the handler. The worked
[`CriteriaApplier`](../examples/music-catalog/src/Data/CriteriaApplier.php) in the
music-catalog example does exactly this. Filters first, indexed by `key()` so a
requested parameter finds its declared VO:

```php
/** @var array<string, FilterInterface> $declared */
$declared = [];
foreach ($resource->filters() as $filter) {
    $declared[$filter->key()] ??= $filter;   // first declared wins for a shared key
}

foreach ($requested as $key => $value) {
    $filter = $declared[$key] ?? null;
    if ($filter === null) {
        continue;   // an undeclared filter[…] key is silently ignored
    }
    $rows = $filter instanceof WithinRadius
        ? $this->withinRadius($rows, $filter, $value)   // the custom arm
        : $this->delegateFilter($filter, $rows, $value);
}
```

Sorts are gathered into the single ordered list the handler contract demands.
`$resource->allSorts()` returns every declared and `->sortable()`-derived sort,
keyed for lookup; the requested `sort=a,-b` is split into directives, each
carrying its `-`-derived direction:

```php
foreach ($resource->allSorts() as $sort) {
    $allSorts[$sort->key()] = $sort;
}

$directives = [];
foreach ($requested as $entry) {
    $descending = \str_starts_with($entry, '-');
    $key = $descending ? \substr($entry, 1) : $entry;
    if (($sort = $allSorts[$key] ?? null) !== null) {
        $directives[] = new SortDirective($sort, $descending);   // an unknown key is skipped
    }
}

$sorted = $this->sorts->apply($directives, $rows);   // one call, full ordered list
```

The keyed lookups only find exact keys. Swap them for
`FilterMatcher::match($resource->allFilters(), $key, $request)` and
`SortMatcher::match($resource->allSorts(), $key, $request)` and the same loops also
answer [filter families](filters.md#filter-families-keys-matched-by-prefix) and
[sort families](sorts.md#sort-families-keys-matched-by-prefix).
`FilterMatcher::directives()` goes further: it rejects an unknown key and reads a
[list filter's](filters.md#declaring-a-list-acceptslist) value as its list of members.

This loop skips a `filter[…]` key or `sort` field that matches no declared metadata,
so an undeclared parameter cannot narrow or reorder the collection. Core never
applies either itself, so skipping or rejecting is the adapter's call: throw
`FilterParamUnrecognized` or `SortParamUnrecognized`, both a `400`, to reject.
`SortMatcher::directives()` rejects an unknown sort key for you. (See
[`FiltersTest`](../examples/music-catalog/tests/FiltersTest.php) and
[`SortsTest`](../examples/music-catalog/tests/SortsTest.php) for these run as
real requests.)

## Extending the vocabulary

Extending the filter or sort vocabulary is one move on both sides of the split:
define a custom value object carrying whatever fields the handler needs, list it
in the resource, and write the handler arm that understands it — **always
together**, because a handler that meets an unrecognised VO throws `Unsupported…`.

The music catalog ships both. A custom **filter**,
[`WithinRadius`](../examples/music-catalog/src/Filter/WithinRadius.php), names the
latitude/longitude columns to read — pure metadata, no execution:

```php
final readonly class WithinRadius implements DescribesQueryParameter
{
    public function __construct(
        public string $key,
        public string $latColumn,
        public string $lngColumn,
    ) {}

    public function key(): string { return $this->key; }

    public function constraints(): array { return []; }

    // The {lat, lng, km} value is keyed, so the filter declares it; a filter without a
    // keyed shape takes one value and core refuses an array before the arm sees it.
    public function describeQueryParameter(Schema $valueSchema): QueryParameterShape { /* … */ }
}
```

The `CriteriaApplier` carries the matching execution arm — the same move a
Doctrine adapter makes, except it would push a spatial predicate down rather than
filtering an array:

```php
$rows = $filter instanceof WithinRadius
    ? $this->withinRadius($rows, $filter, $value)
    : $this->delegateFilter($filter, $rows, $value);
```

A custom **sort**,
[`TrackCountSort`](../examples/music-catalog/src/Sort/TrackCountSort.php), orders
by a computed `trackCount` that is not a `SortByField`. The reference
`ArraySortHandler` understands only `SortByField`, so the applier executes a
computed-sort **pre-arm** before delegating — the handler never sees it:

```php
foreach ($directives as $directive) {
    if ($directive->sort instanceof TrackCountSort) {
        return $this->sortByTrackCount($rows, $directive->sort, $directive->descending);
    }
}
$sorted = $this->sorts->apply($directives, $rows);   // only SortByField reaches the handler
```

See [filters](filters.md#writing-a-custom-filter) and
[sorts](sorts.md#computed-and-multi-column-sorts) for the value-object side of this in full.

## Writing a handler for a real store

A production adapter implements the same interfaces, narrowing the query to its
own object and matching on the built-in vocabulary:

```php
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterHandlerInterface;
use haddowg\JsonApi\Resource\Filter\UnsupportedFilter;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIn;

/** @implements FilterHandlerInterface<QueryBuilder> */
final class DoctrineFilterHandler implements FilterHandlerInterface
{
    public function apply(FilterInterface $filter, mixed $query, mixed $value): mixed
    {
        \assert($query instanceof QueryBuilder);

        return match (true) {
            $filter instanceof Where => $query->andWhere(/* $filter->column, $filter->operator, $value */),
            $filter instanceof WhereIn => $query->andWhere(/* $filter->column IN (…) */),
            // … the rest of the built-in vocabulary …
            default => throw new UnsupportedFilter($filter),
        };
    }
}
```

The reference handlers are the behavioural spec to match: a `like` should be a
case-insensitive substring, a set filter should split on the VO's delimiter, and
an unrecognised VO must throw the typed `Unsupported…` rather than silently
no-op.

### Where the handler runs

The handler is inert until something invokes it for a request. On a bare
framework that something is your [operation handler](operations.md#operationhandlerinterface-the-one-seam):
it resolves the resource, reads `JsonApiRequestInterface::getFiltering()` /
`getSorting()` off the request, matches each requested key against the resource's
declared filters/sorts, and calls your handler — exactly the fold the
[`CriteriaApplier`](../examples/music-catalog/src/Data/CriteriaApplier.php)
performs in [Folding the request over the query](#folding-the-request-over-the-query)
above. The companion Symfony bundle does this wiring for you.

## Constraints follow the same split

Constraints are metadata too, with the same describe/execute separation — but
unlike filters and sorts, the core ships **one** built-in consumer. The
[JSON Schema compiler](schema-validation.md) translates the *structural subset*
of constraints (`Required`, `Min`/`Max`, `Pattern`, formats, …) into a per-type
schema for request validation. That subset is all the core executes itself.

A framework adapter translates the **full** constraint set into its native
validator rules (Symfony Validator, Laravel rules, …) for complete create/update
validation, matching each constraint by its **class**. There is no core
`ConstraintTranslatorInterface` — the translator contract is the adapter's own;
the core's only obligation is to expose the typed constraint VOs off each field.

For a rule the core does not model, define your own `ConstraintInterface` value
object carrying whatever config the rule needs (e.g. a `CouponRedeemable` with a
`$campaign` property) and attach it to a field with `constrain()`:

```php
public function constrain(ConstraintInterface ...$constraints): static
```

A custom constraint is **not round-tripped to JSON Schema** — the schema compiler
skips constraints it doesn't recognise, leaving it for your adapter's translator
to interpret by matching on its class and reading its typed properties. The same
is true of `When`, which gates a constraint set on a closure the JSON Schema
vocabulary cannot express. See [validation](constraints.md) for the constraint
contexts and the structural subset the compiler covers.

### Defaults go in before validation

`AbstractResource::hydrate()` fills a create's missing attributes from their
[`default()`](fields.md#default-on-create-default). An adapter that validates first calls
`$request = $resource->withCreateDefaults($request)` itself, on a create only, so its rules,
its storage conversions and the write's hooks see the values the create stores. Call it after
refusing the read-only attributes the request sent, and keep the request it returns: an
attribute the caller may not write is in its body as the server's own value, which hydration
stores. Applying it twice changes nothing.

## Declared meta follows the same split

A type's declared `meta` objects, [request, resource object and document
meta](links-and-meta.md#typed-request-meta), are metadata too. Core reads each declaration
into a [`MetaShape`](../src/Resource/MetaShape.php), the one rule every `meta` object follows,
pivots and identifier meta included: closed by default, open when an `AdditionalProperties`
entry is present. An adapter executes it:

- **Read the declaration.** `RequestMeta::forOperation($hydrator, $context, $type)` for a
  write's top-level `meta`, `RequestMeta::forAction($handler, $context)` for an action's,
  `ResourceMeta::forType($serializer, MetaContext::write(...))` for `data.meta`, and a relation's
  `pivotMetaShape()` for `meta.pivot`. Each answers an empty shape when nothing is declared, and
  throws `MetaMisdeclared` for a member declared twice or a second entry, so an adapter reads
  every declaration when it warms up.
- **Validate a write.** Normalize the object first with `normalize($values)`, which puts each
  number in the type its member documents as `WireNumbers` does for attributes, so a whole
  `5.0` written to an `Integer` validates as `5`. `Server::dispatch()` already normalizes a
  dispatched write's top-level `meta` and `data.meta` through `WireNumbers::operation()`, and
  an adapter dispatching an atomic operation itself passes `atomic: true` to it. It also sets
  `MetaContext::ATOMIC_ATTRIBUTE` to `true` on each atomic operation's request, so a resource
  hydrating that operation's `data.meta` fills it through the atomic declaration.
  `undeclared($values, $pointer)` lists the pointers of members the shape
  does not name, at any depth; `mismatches($values, $pointer, $creating, $request)` the values
  of the wrong JSON type. Report both as the adapter's validation `422`, beside each writable
  member's constraints, run as the adapter runs an attribute's. An atomic operation's `meta` is
  on its [`OperationDescriptor`](../src/Atomic/OperationDescriptor.php) as `$meta`.
- **Hand the values on.** `values($values, $creating, $request)` gives the typed values;
  carry them, the top-level and the `data.meta` ones, as a
  [`WrittenMeta`](../src/Resource/WrittenMeta.php) on the request the hydrator and the write's
  hooks receive (`$written->on($request)`). `AbstractResource` applies `data.meta`'s
  `fillUsing()` hooks itself during hydration; a composed hydrator calls `fill()`.
- **Render.** The engine renders a resource object's declared members through
  [`ResourceMeta::render()`](../src/Resource/ResourceMeta.php). A serializer that wraps or picks
  another implements `RendersResourceMetaInterface` and forwards to it, as
  `PolymorphicSerializer` does.
- **Check in debug.** [`RenderedMeta::assertConforms()`](../src/Resource/RenderedMeta.php) walks
  a rendered document's resource objects and linkage identifiers and throws
  `ResourceMetaMismatch` for a member the declarations do not allow. Run it in debug only.
  A declared member replaces an `AdditionalProperties` entry's member of the same name as it
  renders, so the document cannot show that clash: in debug, mark the request with
  `RenderedMeta::checking()` before rendering, and rendering refuses the clash itself.

## ORM-backed adapters live outside the core

The core ships only the in-memory reference handlers; production handlers for an
ORM or query builder are a separate concern. A dedicated framework bundle —
shipping `FilterHandlerInterface` / `SortHandlerInterface` implementations and a
constraint translator wired into the request lifecycle — belongs outside this
package, so the core stays framework- and storage-agnostic. The companion
Symfony bundle is that adapter: a Doctrine ORM data layer composing exactly these
contracts.

One execution concern the core *does* ship, because getting it wrong corrupts
pagination rather than merely diverging in style: the cursor (keyset) machinery
under `Collection\Keyset` — see
[the keyset execution toolkit](pagination.md#the-keyset-execution-toolkit). An
adapter adding cursor pagination consumes `KeysetResolver`, `InMemoryKeyset` and
`CursorTokenMinter` rather than reimplementing the column resolution, the
NULL=largest order, the staleness check, or the token minting. A sort arm that
should also order cursor pages pairs with a sort implementing `KeysetSortInterface`
and supplies the keyset comparison for it; the toolkit section lists what that
comparison must do.

Match requested sort keys with
[`SortMatcher`](sorts.md#reading-the-requested-sorts), and filter keys with
[`FilterMatcher`](filters.md#matching-requested-filters-filtermatcher), rather than a
loop of your own. They are the one place that knows exact keys win over
[sort families](sorts.md#sort-families-keys-matched-by-prefix) and
[filter families](filters.md#filter-families-keys-matched-by-prefix), so every adapter
accepts and rejects the same keys. Validate a list filter's value member by member, the
members `FilterMatcher::directives()` reads.

A relation declared with a
[foreign key](relations.md#reading-through-a-foreign-key) is read by the related
type's data layer, never off the parent. Resolve it with `ForeignKey::of()`, take each
parent's key from `ForeignKey::parentKey()`, and push the whole page down as one
`WHERE <column> IN (<parent keys>)` query with the related type's own scope and query
extensions, then partition the rows by their foreign key and cut each parent's window
as its related endpoint would. A to-one foreign key's column holds a reference to the
parent, so compare the referenced id rather than the column itself.

## Next / see also

- [Filters](filters.md) — the filter value objects and their fields.
- [Sorts](sorts.md) — the sort value objects and `->sortable()` derivation.
- [Validation](constraints.md) — the constraint vocabulary and contexts.
- [Schema validation](schema-validation.md) — the one built-in constraint consumer.
- [Resource classes](resources.md) — declaring filters, sorts, and constraints on a type.
- [Middleware](middleware.md) — where `Unsupported…` errors are rendered.
