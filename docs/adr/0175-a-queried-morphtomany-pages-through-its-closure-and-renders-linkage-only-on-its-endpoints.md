# A queried MorphToMany pages through its closure and renders linkage only on its endpoints

`MorphToManyBuilder::queriedBy()` hands each `LinkRowQuery` to an application closure that filters, sorts and pages the members itself, so a relation whose members are computed in SQL never loads every row into memory the way an `identifiedBy()` closure does. Its vocabulary is every filter and sort the relation declares, because the closure gives each one its meaning, and a parent's document renders the relationship's links only: putting `data` there would run the closure once per parent, which is what the relation exists to avoid.

## Considered options

- Accepting only `pivot.` filters, as for the other identified relations: a filter naming the context the members are computed for has no column on any row, so the request would answer `400`.
- Requiring `cannotBeIncluded()` beside `queriedBy()`: the relation can't render linkage on a parent at all, so including it means nothing; `queriedBy()` implies it, and only a predicate that would sometimes allow it fails the build.
- Narrowing the query by each guarded member type's admitted ids first: that reads every key through the closure, the cost the relation avoids, so the closure decides visibility instead.

## Amendment: a queried relation pages by offset only

The closure is only ever handed an `OffsetWindow` or no window, so a relation whose effective paginator can page by cursor is refused: its own paginator at build, the server's fallback at warm-up through `LinkRowQuery::assertOffsetPaginated()`. A cursor would make every application closure implement keyset paging and mint cursors, which nothing in the use case needs.
