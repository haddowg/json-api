# A to-many that always renders its linkage requires `data`

A client can't tell a to-many whose relationship object always carries `data` from a lazy one
that may carry only `links`, so it either types every member list as present and reads
`undefined`, or types none and checks every eager one. The relationship object lists `data` in
`required` when the relation's definition never defers its linkage and the adapter declares no
caller can be refused it, read from the definition and an opt-in server fact so an unstated
fact leaves `data` optional. Standard `required` says it without a vendor keyword, and only a
document with such a relation carries the scoped `RENDERED_LINKAGE` contract tier; to-ones are
left out because nearly every `BelongsTo` would qualify and put the tier on almost every
document for a slot a client already reads as optional.
