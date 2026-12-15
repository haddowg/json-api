# An update offers a to-one it may only clear, with null linkage

An update gates a to-one sent as `null` as a removal, so `cannotReplace()` alone does not refuse it, yet the update request left out every relation whose replacement is refused. The request and the atomic `update` now list a to-one that refuses replacement, allows removal and takes `null` on update, with its `data` narrowed to `null`, so the document offers exactly the linkage the server accepts. The example leaves it out, because showing it would show every update clearing the relation.
