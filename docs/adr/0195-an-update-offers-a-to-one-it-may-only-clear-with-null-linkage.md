# An update offers a to-one it may only clear, with null linkage

An update gates a to-one sent as `null` as a removal, so `cannotReplace()` alone does not refuse it, yet the update request left out every relation whose replacement is refused. The request and the atomic `update` now list a to-one that refuses replacement, allows removal and takes `null` on update, with its `data` narrowed to `null`, so the document offers exactly the linkage the server accepts. A to-one that allows replacement and refuses removal outright is the mirror case, and its `data` is typed without `null`. The example leaves a clear-only to-one out, because showing it would show every update clearing the relation.

The relation's `PATCH` relationship endpoint is listed on the same terms, with a body narrowed to `null`, because that endpoint clears a to-one too and both adapters route it. [ADR 0031](0031-projected-paths-operations-and-components-follow-the-exposed-surface-exactly.md) still holds: the verb needs the parent type's `Update`, and `cannotReplace()` narrows it to the one body the server accepts where it used to remove it. The verb goes only when the relation can be neither re-pointed nor cleared.

## Consequences

A generator that reads a to-one's `PATCH` as "this relation can be set" has to read the body's narrowing too, so documents with such a relation carry the `CLEAR_ONLY_LINKAGE` contract tier.
