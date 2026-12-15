# A document drops the schema components nothing reaches

The projector emitted each type's `<Type>Resource`, `<Type>Document`, `<Type>Collection` and `<Type>ResourceIdentifier` whether or not an operation, a relation or a union referenced them, so a document carried schemas for resources the server never renders, and a consumer that wants an example for every resource schema had to invent one. The projection now ends with a reachability pass over the finished document that drops every schema component nothing references, walking from everything outside `components.schemas` through `$ref`s, discriminator mappings and vendor extensions. A type with an operation of its own (a CRUD, relationship or related operation on its paths, or an action mounted on it) keeps its `<Type>Resource` as a root, because a delete or a relationship endpoint names the type in no other component and a generator reads the type and its relations from the resource object. A type with none, such as an action's document input or a type relations only link to, loses it and reads as input-only or as an unserved related type.

## Considered options

- Gating each emission on what references it, as the write components are gated: every emitting site would need to know what the path projection references, and a component reached only through a dropped one (a hoisted enum, a links component) would still slip through.
- Keeping every registered type's `<Type>Resource` as a root: that kept the resource object of a type nobody can fetch, write or address.
- Keeping none as a root: a delete-only type and a type serving only relationship endpoints would leave no component carrying their `type`, and the second would lose its relationship objects too.

## Consequences

`ErrorDocument` stays as a root. It is the catalogue of every error the server can return, including a code no operation documents, and the code generators read it by name. `ProjectedTypes::forServer()` reads the described types off the projected document, before any decorator, so the JSON Schema bundle keyed from it has an entry for exactly the types the document keeps a `<Type>Resource` for. A caller that decorates the document projects it unpruned and prunes after its decorators (`OpenApiProjector::projectUnpruned()`, then `UnprunedProjection::prune()`), so a decorator's `$ref` keeps a generated schema; the unpruned projection is a separate type from the finished one so the step is not skipped by accident.
