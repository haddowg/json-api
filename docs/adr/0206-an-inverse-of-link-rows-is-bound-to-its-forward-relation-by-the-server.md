# An inverse of link rows is bound to its forward relation by the server

A type linked through another type's `identifiedByRows()` had no way back to its owners, and repeating the rows' class, fields and type map on the member's side would let the two drift. `inverseOf()` names the forward relation and declares nothing about the rows. A built relation can't see another type, and the accessors every consumer reads, `storedPivotFields()` and `RelationSorts::pivotSorts()` among them, take no resolver, so each server's Resource hands out a copy of the inverse already bound to that server's forward relation, carrying its pivot fields, pivot filters and row class.

The inverse is read-only, since writing it from the member's side would change an owner without that owner's authorization, validation or positions. A `PivotEdge` and a pivot field's `hidden(when:)` keep the forward direction on both sides, so one row renders one `meta.pivot`.

The forward relation's read permission is not inherited, because its subject is an owner and the inverse's is a member. Warm-up fails when the forward relation is restricted and the inverse says nothing, rather than choosing for the author.

## Considered options

- Passing a resolver to every pivot accessor: it changes public interfaces, and each existing caller that forgot it would read no pivot.
- Checking the forward permission for each owner after the query: pages would come back short and counts wrong.
- Writing through the inverse: the owner's rules would have to run for every owner a request names.
