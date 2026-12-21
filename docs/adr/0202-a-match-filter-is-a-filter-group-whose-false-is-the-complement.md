# A match filter is a filter group whose false is the complement

`WhereMatches` toggles a server-composed condition with one boolean, and it extends `WhereGroup` because core, both adapters and their warm-up checks walk filter trees with `instanceof WhereGroup`: a wrapper of any other kind would hide its children, and their `through()` paths, from every one of those walks. Its `false` is the complement of `true`, built as `CASE WHEN (condition) THEN 1 ELSE 0 END = 0` in SQL and a plain negation in memory, so true and false always split the collection, and a row whose condition is unknown in SQL falls under false. Its children must each apply without a value, since the value is the toggle, and that rule follows `PresenceTriggeredFilter` rather than a list of filter classes, so an application's own value-less filter qualifies.

## Considered options

- `NOT (condition)` for false: a row whose condition is unknown would match neither side.
- A generic negation wrapper that isn't a group: every group walk in three packages would have to learn it.
- A list value with `true,false` meaning both, as `WhereSet` takes: leaving the key out already means both, so a second spelling only invites a default the client can't escape.

## Consequences

`WhereColumn`, its usual child, compares the outer row's column with one a `through()` path reaches, so it resolves through `ThroughPathResolver` but is no `FiltersThrough`: the shared `EXISTS`-at-the-leaf application would lose the outer column, and each data layer applies it in its own arm. The read-access gate follows every `ReachesThrough` filter's path, so its hops are still asked about. A group is rebuilt through `WhereGroup::withChildren()`, so a subclass with state of its own, such as a match filter's default, keeps it through resolution.
