# An enum component lists every case and a subset narrows its reference

The projector hoists a backed enum into one component per class, so the component has to be
the same whichever use reaches it first: it always lists every case, with every varname and
description. A use allowing only some cases, an `in()` over a subset or an `In` scoped to one
write, references that component with an `enum` of its own values beside the `$ref`, which
OAS 3.1 reads as an intersection, so every use of the enum still shares one generated type.
The narrowing is a scoped contract tier, since only a document carrying one changes and a
generator reading only the `$ref` would accept values the server refuses.
