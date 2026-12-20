# A type that opts out of its self link is described without one

A resource returning `false` from `emitsSelfLink()` renders no `links.self`, but the OpenAPI document kept giving its resource objects the shared `ResourceLinks`, which lists `self`, and a `self` in every generated example, pointing at a path the document may not have. The type's metadata now says so through the opt-in `DeclaresSelfLink`, and such a type is described the way [ADR 0098](0098-a-related-only-type-renders-no-links-to-endpoints-it-doesnt-serve.md) describes a related-only one: a `<Type>ResourceLinks` of its own with no `self`, and examples without it. The opt-out drops only the resource `self`, as it does at runtime, so the type keeps its paths and its relationship links.

A resource's `self` names its fetch-one route, so a type that serves none has no `self` either, with nothing for the author to declare. The document reads that from the type's operations. The runtime can't: core never sees an operation allow-list, so the server carries the set of types without fetch-one (`Server::withoutFetchOne()`), which the transformer reads through `DeclaresFetchOneTypesInterface` off the resource's resolver and the server, the way it reads the related-only set. A type renders a resource `self` only when it serves fetch-one, is not related-only and has not opted out. Its relationship links are not affected, and a related-only type has no `self` whatever else is declared.

This narrows ADR 0098, which left a type with no read routes of its own rendering its links: that still holds for its relationship links, and no longer for its resource `self`.

## Consequences

A type with paths of its own whose `<Type>ResourceLinks` has no `self` is a structure only those documents use, so they carry the `SELF_LINK_OPT_OUT` contract tier and every other document keeps its stamp. A type that serves no endpoint, related-only or only ever an action's request document, has no path a `self` could be expected to name, so it does not raise the stamp.

An adapter has to name the types without fetch-one on the server, or the runtime keeps rendering a `self` the document no longer describes.
