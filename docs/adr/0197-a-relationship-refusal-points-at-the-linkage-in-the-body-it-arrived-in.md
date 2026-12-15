# A relationship refusal points at the linkage in the body it arrived in

The relationship guards and the cardinality check always pointed at `/data/relationships/<name>`, which exists in a create or update body but not in a relationship endpoint's, where the body is the linkage itself, so the pointer resolved to nothing there and in a batch's relationship operations. Each of the five exceptions now has `inResource()` and `atRelationship()` constructors, the second pointing at `/data`, matching where linkage validation errors and `MemberMoveProhibited` already point. The public constructors keep the resource form, so code that builds one today is unchanged until it opts into the endpoint form.

## Consequences

The OpenAPI example for each of these codes is one shared `components.examples` entry, so it still shows the resource form on every operation, and on a relationship operation or the Atomic Operations endpoint the example's pointer is not the one returned. Showing each operation's own pointer needs an example per form, which is new document structure, so the examples stay as they are and the docs say which pointer each path returns.
