# A document drops the schema components nothing reaches

The projector emitted each type's `<Type>Document`, `<Type>Collection` and `<Type>ResourceIdentifier` whether or not an operation, a relation or a union referenced them, so a document carried schemas for responses the server never sends. The projection now ends with a reachability pass over the finished document that drops every schema component nothing references, walking from everything outside `components.schemas` through `$ref`s, discriminator mappings and vendor extensions. Each registered type's `<Type>Resource` and the generic `ErrorDocument` are kept as roots, because the code generators and the JSON Schema bundle find the described types and the error catalogue by those names rather than by reference.

## Considered options

- Gating each emission on what references it, as the write components are gated: every emitting site would need to know what the path projection references, and a component reached only through a dropped one (a hoisted enum, a links component) would still slip through.
- Dropping an unreferenced `<Type>Resource` and `ErrorDocument` too: the generators would lose the type or the codes without any signal, so that waits for generators that find them another way.

## Consequences

A decorator that runs after the projection and adds a `$ref` to a generated component only finds it when a generated operation already references it; otherwise it adds the component itself.
