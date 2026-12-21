# A sort ordering by a query expression is a core marker with no row value

A sort such as a correlated count has no value of its own on a row, so `QueryKeysetSortInterface` declares nothing: each data layer extends it with the method building the expression from its own query, and reads a cursor token's value back from the query rather than from `keysetValue()`. It lives in core so `KeysetResolver` can accept it as a keyset level and both adapters share one name for it; `KeysetColumn::$sort` widens to carry it, and its `valueOf()` reads such a level through the data layer's reader. Core's in-memory sort handler and keyset refuse it with `UnsupportedSort`, a 500, before any arm, because nothing in memory can evaluate the expression and a silently different order would be worse than a configuration error.

## Considered options

- Extending `KeysetSortInterface`: every implementation would carry a `keysetValue()` it can't answer.
- Letting an in-memory arm support it: the sort would then have two definitions that could disagree, which is what ordering offset and cursor pages by one expression exists to prevent.
