# A remote type is registered from a descriptor that vendors the owner's schema

A server renders a type another server owns by registering it with `Server::withRemoteType()` from a committed descriptor that `bin/json-api remote:import` reads out of the owner's OpenAPI document, holding the components the type's resource object references copied verbatim, its relations, list filters, paginator stamp and read scopes. Registration alone gives the type a serializer and the include, scope and path walks its relations, and the projector copies its components stamped `x-remote`, so a document still describes only shapes a server can back: this server's own types and the owner's, never one the projector invents, which keeps ADR 0054 intact.

## Considered Options

- Generating an `AbstractResource` subclass with field builders from the owner's schema. Going from JSON Schema back to field builders loses information, and every lossy step would show up as a byte difference from the owner's document, so the projection would drift from the owner.
- An external `$ref` to the owner's document. No generator in the suite reads one, and every consumer's generated client would depend on fetching a second document at build time.

## Consequences

The descriptor is a snapshot, so it can go stale; `remote:verify` re-imports it and fails when the owner's document has moved. The importer's contract floor is the baseline every remote-aware release shares rather than the remote types tier, because a document's stamp is the highest scoped structure it uses and an owner holding no remote type still stamps its baseline.
