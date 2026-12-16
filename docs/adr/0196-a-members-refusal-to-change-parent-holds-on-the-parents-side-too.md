# A member's refusal to change parent holds on the parent's side too

Where each member has one parent, a to-many addition or replacement naming another parent's member re-points it, which the member's own `cannotReplace()` to-one refused only on the member's endpoints. A write that would move such a member is now refused with `403 MEMBER_MOVE_PROHIBITED`, one error per member at its identifier, so the declaration means the same on every path. Core supplies the exception and its coverage rule, and an adapter raises it, since only a data layer knows a member's current parent.

## Consequences

`DeclaresMemberMoveRefusal` reads as false when relation metadata does not implement it, unlike the other coverage facts, which offer a code nobody rules out. Only a data layer that tracks single-parent members can raise this one, and offering it by default would add a `403` to every write of every document built from metadata that predates it.
