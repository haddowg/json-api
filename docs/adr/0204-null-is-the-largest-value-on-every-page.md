# Null is the largest value on every page

Null is the largest value on every sort, offset and cursor pages alike, in core's in-memory handling and in every data layer: last when ascending, first when descending. Cursor pages already had to fix one order so a boundary's strictly-after comparison works, and an offset page left to each database's own null order put the same rows in a different place depending on the platform and on the kind of page, so the cursor order now holds everywhere and a data layer forces it rather than inheriting it.
