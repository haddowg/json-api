# A relationship write's generated sentence comes first and the authored text follows

A relation's `describedAs()` text used to replace the generated description of its relationship `PATCH`, `POST` and `DELETE`, so three operations that do different things read identically and none said whether it replaces, adds or removes. Each now keeps its generated sentence and appends the relation's write text, its `describedAsOnWrite()` or else its `describedAs()`, so the operation always says what it does and the author adds what only they know. The same write text describes the relation in create and update bodies and on the components only writes use, while the related and relationship reads, the shared relationship object and the resource schema keep `describedAs()` alone.

In a request body the text is a `description` beside the relation's `$ref`, or beside the `allOf` where the write already narrows the linkage. A bare `$ref` is never wrapped in an `allOf` to carry it, because generators read that `$ref` directly.

## Considered options

- Letting `describedAsOnWrite()` replace the generated sentence, as `describedAs()` did: an author who describes the relation and not the verb leaves the operation undescribed.
- A text per verb: three more methods for a difference the generated sentence already states.
