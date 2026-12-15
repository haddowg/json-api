# A document drops the schema components nothing reaches

The projector emitted each type's `<Type>Resource`, `<Type>Document`, `<Type>Collection` and `<Type>ResourceIdentifier` whether or not an operation, a relation or a union referenced them, so a document carried schemas for resources the server never renders, and a consumer that wants an example for every resource schema had to invent one. The projection now ends with a reachability pass over the finished document that drops every schema component nothing references, walking from everything outside `components.schemas` through `$ref`s, discriminator mappings and vendor extensions. A type with an operation of its own (a CRUD, relationship or related operation on its paths, or an action mounted on it) keeps its `<Type>Resource` as a root, because a delete or a relationship endpoint names the type in no other component and a generator reads the type and its relations from the resource object. A type with none, such as an action's document input or a type relations only link to, loses it and reads as input-only or as an unserved related type.

## Considered options

- Gating each emission on what references it, as the write components are gated: every emitting site would need to know what the path projection references, and a component reached only through a dropped one (a hoisted enum, a links component) would still slip through.
- Keeping every registered type's `<Type>Resource` as a root: that kept the resource object of a type nobody can fetch, write or address.
- Keeping none as a root: a delete-only type and a type serving only relationship endpoints would leave no component carrying their `type`, and the second would lose its relationship objects too.

## Consequences

`ErrorDocument` stays as a root, because it is the one component listing every documented error shape, including a code no operation offers, and generators read it by name. The JSON Schema bundle still describes every registered type, so it can hold a type the document has no resource object for. A decorator that runs after the projection and adds a `$ref` to a generated component only finds it when a generated operation already references it; otherwise it adds the component itself.
