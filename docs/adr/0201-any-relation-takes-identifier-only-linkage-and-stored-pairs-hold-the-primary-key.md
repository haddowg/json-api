# Any relation takes identifier-only linkage, and stored pairs hold the primary key

A type whose `Id` reads an alternate key needs its related ids translated from the primary key the foreign keys hold, and loading every related row just to render an identifier is the cost the translation exists to avoid. So every relation's linkage seam accepts `IdentifiedMember` values, the shape identified morphs already use, and core renders the linkage from their type and id; where it needs the object, for `included`, an `identifierMeta()` resolver or an `on()` hop, it takes the member's target or the matching object on the parent, and throws when it finds neither rather than render a document that silently drops a resource. A stored polymorphic pair holds the target's primary key unless its relation declares `storesAlternateKeys()`, so a pair column works as a polymorphic foreign key and a data layer translates it like any other.

## Considered options

- A second seam for identifier-only linkage: it would duplicate the existing seams' lookup and precedence for a difference that fits in the value they already return.
- Leaving a member whose object can't be found out of `included`, as a dangling stored pair is: a host that supplied the member claimed the row exists, so a missing object is a host bug, and an incomplete compound document would hide it.
- Pairs holding the wire id by default: they would stop working as foreign keys, and an existing pair column that holds primary keys would render wrong ids.

## Amendment: identifier meta follows the object rule

A member without a target renders its pivot from its row on any relation that declares pivot fields, since the row carries the values and loading the related row adds nothing. A related type whose serializer reads its identifier meta off the object, by overriding the deprecated `getMeta()`, needs the object like `included` does, so core finds it or throws rather than drop that meta silently; core decides this itself rather than asking each adapter to predict it.

## Amendment: a parent object matches a member on its own type

Wherever core looks a member's object up on the parent, for a supplied member or a stored pair, the object matches only when its own type is the member's: the one declared type whose serializer reports it. When several do, its class serves several of the relation's types and only the member's type can say which, so that type decides; the first declared type deciding would render one class backing several types under the wrong one.
