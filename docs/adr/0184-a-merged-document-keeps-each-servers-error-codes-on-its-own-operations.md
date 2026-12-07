# A merged document keeps each server's error codes on that server's operations

`openapi:merge` requires each component two documents share to match once normalised, which is what catches a stale remote type descriptor. The error catalogue can't follow that rule: each server projects its `Error<status>…` shapes, `ErrorDocument<status>` narrowings and shared error responses from the codes it can raise, so they differ when only one server has an unscoped application code, strict fieldsets, response validation, security on every operation or an `ErrorFeature`. So the merged copy of each of these keeps only what every server's copy has. A server whose copy has more codes gets a shape of its own for them, named as the projector names a scoped shape (`Error409OrderLocked`), and each of its operations that answered through a shared response that lost them answers with a document of its own, named per [ADR 0114](0114-an-operations-scoped-error-document-is-named-for-the-operation.md). Every operation of the merged document then advertises the codes its own document did. The generic `ErrorDocument` stays a union, since it is the API-wide catalogue and no operation references it, and so do the `JsonApi` `ext` and `profile` enums.

The merge sees only the documents, so it takes an operation's document name from the operation's own error document at another status when it has one, and otherwise from its `operationId`, which the projector builds from the same type, relation, action and kind (`updateRelationship.orders.lines` gives `OrdersLinesUpdateRelationship409`). An `operationId` of another form is put into PascalCase, and an operation without one is named from its path and method. A name another component already has fails the merge.

A schema component's own top-level `example` and `examples` are left out of the comparison: core's `LinkObject` illustrates a link to the server's first type.

## Considered options

- Unioning the catalogue: every operation of the merged document would advertise codes its server never sends.
- Always emitting per-operation documents: [ADR 0114](0114-an-operations-scoped-error-document-is-named-for-the-operation.md)'s size cost on every operation of every document, to protect generators outside the suite. json-api-ts types errors by operation id through `ErrorCodeByOperation`, so a document moving from shared to per-operation changes nothing it emits.

## Consequences

A generator that turns every component into a named type, such as openapi-generator, sees an operation's error type renamed when its server gains an unscoped code another server lacks.
