# A type that opts out of its self link is described without one

A resource returning `false` from `emitsSelfLink()` renders no `links.self`, but the OpenAPI document kept giving its resource objects the shared `ResourceLinks`, which lists `self`, and a `self` in every generated example, pointing at a path the document may not have. The type's metadata now says so through the opt-in `DeclaresSelfLink`, and such a type is described the way [ADR 0098](0098-a-related-only-type-renders-no-links-to-endpoints-it-doesnt-serve.md) describes a related-only one: a `<Type>ResourceLinks` of its own with no `self`, and examples without it. The opt-out drops only the resource `self`, as it does at runtime, so the type keeps its paths and its relationship links.

The state is declared, never inferred from a missing `FetchOne`, for the reason ADR 0098 gives: a type with no read route renders its `self` today. A related-only type has no `self` whatever `DeclaresSelfLink` says.

## Consequences

A type with paths of its own whose `<Type>ResourceLinks` has no `self` is a structure only those documents use, so they carry the `SELF_LINK_OPT_OUT` contract tier and every other document keeps its stamp. A related-only type that also opts out is described exactly as a related-only type is, so it does not raise the stamp.
