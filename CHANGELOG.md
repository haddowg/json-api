# Changelog

## [2.38.1](https://github.com/haddowg/json-api/compare/v2.38.0...v2.38.1) (2026-12-24)


### Bug Fixes

* walk in-memory cursor pages sorted by an interval ([#536](https://github.com/haddowg/json-api/issues/536)) ([cc445d2](https://github.com/haddowg/json-api/commit/cc445d2f9f6ce1c6d4ef573e1d236f7b9586f437))

## [2.38.0](https://github.com/haddowg/json-api/compare/v2.37.0...v2.38.0) (2026-12-23)


### Features

* apply and document a field's default on create ([#534](https://github.com/haddowg/json-api/issues/534)) ([6f1d46b](https://github.com/haddowg/json-api/commit/6f1d46b59d24b34ded1ef83adc83fc1cd9e413b4))


### Miscellaneous Chores

* note identifier-only linkage in the contributor guide ([#532](https://github.com/haddowg/json-api/issues/532)) ([217ebe6](https://github.com/haddowg/json-api/commit/217ebe6b0769c3622a6a23424bf8383430cd3811))

## [2.37.0](https://github.com/haddowg/json-api/compare/v2.36.0...v2.37.0) (2026-12-21)


### Features

* add WhereMatches, WhereColumn and a query keyset sort marker ([#526](https://github.com/haddowg/json-api/issues/526)) ([dfeb2ba](https://github.com/haddowg/json-api/commit/dfeb2ba1a255c21be97d22166d4b394928884452))
* let any relation render linkage from identifier-only members ([#525](https://github.com/haddowg/json-api/issues/525)) ([488c7ff](https://github.com/haddowg/json-api/commit/488c7ff915de20860eae89d1f2b9261087ad0204))


### Bug Fixes

* compare WhereColumn values in memory as SQL compares the columns ([#530](https://github.com/haddowg/json-api/issues/530)) ([94c3f67](https://github.com/haddowg/json-api/commit/94c3f6751d475bad3670fcb24174994d5e3e15ca))
* sort null last on offset pages served in memory ([#529](https://github.com/haddowg/json-api/issues/529)) ([d8dc35b](https://github.com/haddowg/json-api/commit/d8dc35b6e4a3ddd858dd7b7bca3ee2e13e789ce8))


### Miscellaneous Chores

* keep new examples out of real applications' domains ([#527](https://github.com/haddowg/json-api/issues/527)) ([4b23976](https://github.com/haddowg/json-api/commit/4b239760d20c9cb76ee109324c8578310ac325e8))

## [2.36.0](https://github.com/haddowg/json-api/compare/v2.35.0...v2.36.0) (2026-12-20)


### Features

* describe a relation for the clients that write it ([#520](https://github.com/haddowg/json-api/issues/520)) ([fca1286](https://github.com/haddowg/json-api/commit/fca12869f21a43ae47857ab0118e2e9c34c8ed9f))
* describe a type that opts out of its self link without one ([#521](https://github.com/haddowg/json-api/issues/521)) ([3e421f3](https://github.com/haddowg/json-api/commit/3e421f3e3d0bd654b0ba3264ac5b4b5e203b8803))
* render a resource self link only for a type that serves fetch-one ([#524](https://github.com/haddowg/json-api/issues/524)) ([327f270](https://github.com/haddowg/json-api/commit/327f270b0c2541eb25ddb99008543254c1e0ba93))


### Bug Fixes

* document a create's Location only for a type that serves fetch-one ([#523](https://github.com/haddowg/json-api/issues/523)) ([60d881f](https://github.com/haddowg/json-api/commit/60d881f3c2308f561c5b35b1a08a60e7f7e365de))

## [2.35.0](https://github.com/haddowg/json-api/compare/v2.34.0...v2.35.0) (2026-12-16)


### Features

* add MEMBER_MOVE_PROHIBITED for a member that may not change parent ([#516](https://github.com/haddowg/json-api/issues/516)) ([abae034](https://github.com/haddowg/json-api/commit/abae0347d80f2183e0e0f75b2ac031d8c8377791))
* drop the schema components nothing references ([#518](https://github.com/haddowg/json-api/issues/518)) ([e6e6813](https://github.com/haddowg/json-api/commit/e6e681346bfc0593313957786c832f4d20110b5e))
* let a server reject a read-only relationship in a write body ([#514](https://github.com/haddowg/json-api/issues/514)) ([41d8621](https://github.com/haddowg/json-api/commit/41d86215881a50cf4ba60da3cbafd93963c7a37a))


### Bug Fixes

* document the relationship guards on every update that can raise them ([#512](https://github.com/haddowg/json-api/issues/512)) ([a2d65c2](https://github.com/haddowg/json-api/commit/a2d65c238c57fa03edf97a35c735620e81bf2548))
* offer a to-one an update may only clear with null linkage ([#515](https://github.com/haddowg/json-api/issues/515)) ([526cb7a](https://github.com/haddowg/json-api/commit/526cb7a0e376f05c31dc98e0d09d7a28cd89501b))
* point a relationship refusal at the linkage in a relationship endpoint's body ([#517](https://github.com/haddowg/json-api/issues/517)) ([27165a1](https://github.com/haddowg/json-api/commit/27165a1bb5d4855ceee3bd300bb24eddd42d9f27))

## [2.34.0](https://github.com/haddowg/json-api/compare/v2.33.0...v2.34.0) (2026-12-14)


### Features

* leave types a batch can't write out of the Atomic Operations schemas; when the atomic metadata lists the types a batch may write, the other types drop out of the add and update unions and AtomicResult, their removes and relationship operations are excluded by ref.type, and their write errors no longer appear on the batch endpoint ([8f5612f](https://github.com/haddowg/json-api/commit/8f5612f077d4b947eb534b89ab879ca5566babb2))
* let fillUsing() write a MorphToMany declared with identifiedByRows(); the hook then owns every write while the rows still drive reads, its typeMap may map several stored values to a type, and a to-many fill hook now receives Mode::Replace in $data['mode'] on a whole-resource write ([a24a4a0](https://github.com/haddowg/json-api/commit/a24a4a0a10a98eb0a2d1c69df900be820227cc34))


### Bug Fixes

* decide includes below a polymorphic relation from its types, not the page; a nested include that only some of a polymorphic relation's types declare now answers 200 and objects of the other types render without it, while a segment any of those types makes non-includable is refused even when the page holds none of them, and a polymorphic related page now applies every one of the relation's types' allowed and excluded include paths and the smallest of their maximum include depths ([4127f04](https://github.com/haddowg/json-api/commit/4127f04d6be96c3cef914322c253fb0703a9e0f0))
* refuse an array for a filter that takes a single value; such a filter now answers 400 FILTER_VALUE_INVALID for any array, list or keyed, instead of filtering on it, a group refuses a value it would fan out to a single-value child, and a custom filter that reads a keyed value must declare that shape through DescribesQueryParameter ([d1c2a00](https://github.com/haddowg/json-api/commit/d1c2a007b9fefd021122378fb581fa81e1ed6a6a))
* stop write constraints shaping read schemas; a writable field required on create, or constrained only through onCreate()/onUpdate(), now reads as nullable and without those keywords, so generated read types gain `| null` there, and guaranteed() keeps a field non-null; required() still keeps a read-only or response-only member non-null, and every document is stamped generator contract 53 ([535f74f](https://github.com/haddowg/json-api/commit/535f74f7447d295f72ea3e871a064a74de2eccce))

## [2.33.0](https://github.com/haddowg/json-api/compare/v2.32.2...v2.33.0) (2026-12-13)


### Features

* let an exception keep the batch pointers it chose ([#503](https://github.com/haddowg/json-api/issues/503)) ([9f5cdb6](https://github.com/haddowg/json-api/commit/9f5cdb68eb222b307f2c5a276de7012ade8bceea))

## [2.32.2](https://github.com/haddowg/json-api/compare/v2.32.1...v2.32.2) (2026-12-11)


### Bug Fixes

* document a UUID's version as a pattern ([#501](https://github.com/haddowg/json-api/issues/501)) ([2739b5f](https://github.com/haddowg/json-api/commit/2739b5f4f6093a59fec1300fb968c2c7d3d0222f))

## [2.32.1](https://github.com/haddowg/json-api/compare/v2.32.0...v2.32.1) (2026-12-10)


### Bug Fixes

* let a relation's exampleId() win over the related type's Id example ([#497](https://github.com/haddowg/json-api/issues/497)) ([5596eb4](https://github.com/haddowg/json-api/commit/5596eb43659039d72c386cc2ef0d178d77628c13)), closes [#496](https://github.com/haddowg/json-api/issues/496)
* render a relation's related example with its declared example id ([#499](https://github.com/haddowg/json-api/issues/499)) ([165e349](https://github.com/haddowg/json-api/commit/165e349e03b3ff95c602856814bf6fd962936816)), closes [#496](https://github.com/haddowg/json-api/issues/496)

## [2.32.0](https://github.com/haddowg/json-api/compare/v2.31.0...v2.32.0) (2026-12-08)


### Features

* let a relation show empty linkage in generated examples ([#491](https://github.com/haddowg/json-api/issues/491)) ([25772a3](https://github.com/haddowg/json-api/commit/25772a302f303211450953f9b7696af0dfcf1a72)), closes [#486](https://github.com/haddowg/json-api/issues/486)
* report a relation's extractUsing(), fillUsing() and identifierMeta() hooks ([#481](https://github.com/haddowg/json-api/issues/481)) ([269e482](https://github.com/haddowg/json-api/commit/269e482fe5a697b3a63ae0676b9938e678c0e7de))
* share identifier meta components and require meta a resolver promises; identifier meta that declares required() or guaranteed() members now makes the linkage identifier's meta required, and those relations gain WriteRelationship and RelationshipRequest components that their write bodies reference ([fda878b](https://github.com/haddowg/json-api/commit/fda878bf9f1f4574388578d5d018e64d9d56909b))
* type a guaranteed to-one's read linkage without null; guaranteed() on a to-many relation now throws when the relation is built ([e7de44f](https://github.com/haddowg/json-api/commit/e7de44f00f1950d58e9f7aa7358a0ccd5f7264c3))


### Bug Fixes

* let writeOnly() combine with read-only on a single write context; a predicate restriction with writeOnly(), such as writeOnly()-&gt;readOnly(fn), now builds in either call order instead of throwing ([fa24fe6](https://github.com/haddowg/json-api/commit/fa24fe668e1fff0d934ad1aea9e68bfc3db95486))
* reference hoisted enum and named components from error meta; a backed enum or named component in an error descriptor's meta now references its shared component, so generated clients type it with the attribute's enum instead of an inline copy ([bab8ced](https://github.com/haddowg/json-api/commit/bab8ced08f2c553e5c6acbf190c561ddcd48d504))
* render an empty list in an operation example as a list; an empty array inside a hand-written operationExamples() or action example() document now renders as [] rather than {}, so write new \stdClass() for an empty object ([4ed548f](https://github.com/haddowg/json-api/commit/4ed548ff53cdbb861b1e83efbc8e3fdd64aa253a))
* show declared identifier meta in the relationship component example ([#489](https://github.com/haddowg/json-api/issues/489)) ([d9cadcc](https://github.com/haddowg/json-api/commit/d9cadcc09a4ccc4bf0b8a138229f5023e12dae19))
* trim only spaces and tabs from delimited filter members; a set filter member with a newline is now refused rather than trimmed ([7c0b0d2](https://github.com/haddowg/json-api/commit/7c0b0d2888b72fec58c6b8b893abc29d3fdb3c8f))

## [2.31.0](https://github.com/haddowg/json-api/compare/v2.30.0...v2.31.0) (2026-12-03)


### Features

* run identifierMeta() on a MorphTo's stored-pair linkage ([#476](https://github.com/haddowg/json-api/issues/476)) ([63bb283](https://github.com/haddowg/json-api/commit/63bb28322a38cc1bf7e4324c847acdbe8c7ae6a8))

## [2.30.0](https://github.com/haddowg/json-api/compare/v2.29.0...v2.30.0) (2026-12-02)


### Features

* mark a queried relation's related read for MCP servers too ([#475](https://github.com/haddowg/json-api/issues/475)) ([7442bd1](https://github.com/haddowg/json-api/commit/7442bd19bbd9ccfb26a66af976920f9ca6e8aebd))
* mark a to-many relationship object that always renders its data with required data (generator contract 50); a document with a withData() or identified to-many relation that no caller can be refused now declares contract 50 and needs a code generator that accepts it, and that relation's write body requires data ([fba063d](https://github.com/haddowg/json-api/commit/fba063d463e8f44dd3b45a2b5465a4fdafafc67d))
* page a polymorphic to-many through a queriedBy() closure ([#469](https://github.com/haddowg/json-api/issues/469)) ([7f93243](https://github.com/haddowg/json-api/commit/7f93243726a7de15ad574bc554f625a0f35c965f))
* tell an MCP server a queried relation's parent never renders data ([#474](https://github.com/haddowg/json-api/issues/474)) ([3b6d9e3](https://github.com/haddowg/json-api/commit/3b6d9e3d911b1fc308bd178fdcb02f9b0586857f))


### Bug Fixes

* ask the linkage seam for a queried relation only on its own document ([#471](https://github.com/haddowg/json-api/issues/471)) ([92a9fa3](https://github.com/haddowg/json-api/commit/92a9fa310be99c27d57aa4916c248d82dc9b804d))
* refuse a cursor paginator on a queriedBy() relation ([#472](https://github.com/haddowg/json-api/issues/472)) ([a3bb394](https://github.com/haddowg/json-api/commit/a3bb394db96d6e98cc0b59a865a09db83ac9bbed))

## [2.29.0](https://github.com/haddowg/json-api/compare/v2.28.0...v2.29.0) (2026-12-01)


### Bug Fixes

* accept null in the compiled validation schema of a nullable value that declares an in or enum, a Shape, an atLeastOneOf, a not or a const, so a request sending null to such a field, which the compiled schema refused although the server accepts it, now passes schema validation ([0b4ff5b](https://github.com/haddowg/json-api/commit/0b4ff5b067187f2e59507319c5e59c0450b98879))
* admit null in the OpenAPI schema of a nullable value whose oneOf members carry no type, or that declares a not or a non-null const, by moving that condition into an anyOf beside the null type with its discriminator, so a document that refused a null the server accepts now admits it, and a document carrying such a value now stamps generator contract 49 instead of 48 ([41ccc6e](https://github.com/haddowg/json-api/commit/41ccc6e9aecd2e24d65bc6d7bf8cfd6787ceca08))
* apply every each on a list to its items, so a list declaring each more than once now documents and validates only the values all of them allow, referencing the first enum among them, which is the one a write hydrates to, a second notIn adds its values to the first one's not, a second atLeastOneOf or Shape joins an allOf beside the first instead of replacing it, and a structured list or list of unions declaring each inside sequentially now fails at build ([9b6ef76](https://github.com/haddowg/json-api/commit/9b6ef761f12948ef4b9fb31ad0420e8610bfb0bc))
* build a hoisted enum component from every case of the enum, so a document whose enum component came from an `in` over a subset now lists every case, and the subset field narrows the reference with an `enum` of its values beside it, raising that document to generator contract 49 ([d9e4fd2](https://github.com/haddowg/json-api/commit/d9e4fd2b9ae173b20b41e6f4789dcb022ba91092))
* fail at build with a LogicException when a field, an each item, an atLeastOneOf alternative or a filter declares an in with no values, so a resource declaring an empty in, which every write refused while the document showed no enum, now fails at boot or cache warm-up ([896bb5a](https://github.com/haddowg/json-api/commit/896bb5a912b6e82f679b08b40db534c884cc1ea6))
* fail at build with a LogicException when a lower bound sits above the upper bound of its kind on one write, so a resource declaring a min above its max, a minLength above its maxLength, or the same for item or property counts, now fails at boot or cache warm-up instead of refusing every write ([2ffd2b7](https://github.com/haddowg/json-api/commit/2ffd2b7305d2b7c1bb59c453e06471d0d0906f20))
* fail at build with a LogicException when an Integer's bounds leave no whole number, such as exclusiveMin(1) with exclusiveMax(2), or when fixed after, before or between date bounds leave no instant, so a resource declaring such a field, a list item or a filter with them now fails at boot or cache warm-up instead of refusing every write ([a4636f8](https://github.com/haddowg/json-api/commit/a4636f8798c6b5686a34202c8475fef315724998))
* fail at build with a LogicException when two in or enum constraints that apply to the same write share no value, so a resource that declared such a field, or a filter carrying two such constraints, now fails at boot or cache warm-up instead of documenting the later constraint's values and refusing every write ([b99516f](https://github.com/haddowg/json-api/commit/b99516f1a8b9a224f66241633660ced351ee3f98))
* hydrate a backed enum declared by an in inside sequentially, so a field whose only enum sits in a sequentially now hydrates the case instead of the scalar, and one with a sequentially enum declared before another enum hydrates the first, matching the component its OpenAPI schema references ([667e158](https://github.com/haddowg/json-api/commit/667e158420b1890103fd49a6ab3c71d9b7f99495))
* keep a keyword declared before an in or enum beside the enum's reference, so a document whose field set a length, pattern, format or bound before its in or enum now carries that keyword beside the reference, where it was missing ([6a48b69](https://github.com/haddowg/json-api/commit/6a48b69ed77c422d0666d359ac2c1c6b9ce51b96))
* keep the strictest of a repeated bound in the OpenAPI document and the compiled validation schema, merge two integer multipleOf values into their least common multiple and keep every other repeated multipleOf, pattern or format through allOf, so a field that documented the later, looser bound now documents the one the server enforces ([2ffd2b7](https://github.com/haddowg/json-api/commit/2ffd2b7305d2b7c1bb59c453e06471d0d0906f20))
* list only the values both in constraints allow when they draw on different enums or on an enum and plain values, so a field declaring two overlapping enums, or an enum beside a plain in, now references the first enum's component narrowed to the shared values instead of documenting the later list ([ed159cc](https://github.com/haddowg/json-api/commit/ed159ccc005d06e3c5bf6e3802c4f63be1f43afd))
* list only the values both in constraints on a field allow, whichever was declared first, so a standalone inline schema that listed the whole enum on a write narrowed by an earlier scoped in now lists the narrowed values, a plain in beside a hoisted enum reference raises that document to generator contract 49, and the compiled validation schema rejects a value either constraint refuses ([f356484](https://github.com/haddowg/json-api/commit/f3564841a112951f832e4cac7c6fe704eb4fb211))
* raise a document to generator contract 49 when a value holds its repeated constraints through more than one condition, so a document whose field joins a second atLeastOneOf, Shape, pattern, format or fractional multipleOf to an allOf, carries two of oneOf, anyOf and allOf, or shares an enum reference's allOf with another condition now carries 49 instead of 48 ([7ba4fdc](https://github.com/haddowg/json-api/commit/7ba4fdc8ad1acc9ef202a780b3be2ae086199230))

## [2.28.0](https://github.com/haddowg/json-api/compare/v2.27.0...v2.28.0) (2026-11-28)


### Features

* give a pivot relation's relationship object an example carrying its meta.pivot, built from each pivot field's example ([fe7a883](https://github.com/haddowg/json-api/commit/fe7a8838269efde550bd37a79a424bc1bbe56e58))
* require meta and meta.pivot on every response linkage identifier of a relation declaring pivot fields, raising every document to generator contract 48 ([fe7a883](https://github.com/haddowg/json-api/commit/fe7a8838269efde550bd37a79a424bc1bbe56e58))
* type a relationship operation's atomic result with its relation's response linkage, requiring meta.pivot on a pivot relation's members ([3ba8aab](https://github.com/haddowg/json-api/commit/3ba8aabd0a044674df8092f5873b32c3b03bc9ff))


### Bug Fixes

* leave rows whose column is null out of !=, &lt;&gt;, WhereNotIn and WhereIdNotIn in the in-memory filter handler, as SQL does ([7b21276](https://github.com/haddowg/json-api/commit/7b21276305c412c984a5d876a280e8a7bb2e4103))
* match a uuid-shaped value in either case on an equality filter in the in-memory filter handler ([41903f3](https://github.com/haddowg/json-api/commit/41903f3f8691f6dd5c2434ebd14293f876c35c8f))
* render an identified MorphToMany's empty meta.pivot as an object rather than an empty list ([fe7a883](https://github.com/haddowg/json-api/commit/fe7a8838269efde550bd37a79a424bc1bbe56e58))
* stop the rendered meta check reporting a required member that is write-only or hidden for the request as missing ([fe7a883](https://github.com/haddowg/json-api/commit/fe7a8838269efde550bd37a79a424bc1bbe56e58))

## [2.27.0](https://github.com/haddowg/json-api/compare/v2.26.0...v2.27.0) (2026-11-27)


### Features

* let an adapter re-render a response through another serializer ([#443](https://github.com/haddowg/json-api/issues/443)) ([c4f2806](https://github.com/haddowg/json-api/commit/c4f2806ca162e8271d5373d102976ad2a1861adf))
* name the parent and related sides of a through class ([#448](https://github.com/haddowg/json-api/issues/448)) ([a420d10](https://github.com/haddowg/json-api/commit/a420d10b600d9f60f6e8f13bf7017464b489ee3e))


### Bug Fixes

* keep a decorated target serializer's id encoder on the stored linkage and included members of an identified relation ([7147466](https://github.com/haddowg/json-api/commit/714746618f9b0e5bef21a0f42620c127b14ae790))
* lower-case a uuid-shaped stored id when the target serializer has no resource behind it, as the stored id of any other target is ([7147466](https://github.com/haddowg/json-api/commit/714746618f9b0e5bef21a0f42620c127b14ae790))
* match uuid ids in either case in the in-memory filters ([#447](https://github.com/haddowg/json-api/issues/447)) ([8ae1550](https://github.com/haddowg/json-api/commit/8ae15506454d58329d139619dc817f273960ca13))
* read a foreign key parent key off the parent as stored when it differs from the wire id only in case ([49455d3](https://github.com/haddowg/json-api/commit/49455d3545faeb71050dbb60245598fc3daa8973))
* render a uuid-shaped id with no id encoder in lower case on the resource itself, as linkage already does ([49455d3](https://github.com/haddowg/json-api/commit/49455d3545faeb71050dbb60245598fc3daa8973))

## [2.26.0](https://github.com/haddowg/json-api/compare/v2.25.1...v2.26.0) (2026-11-24)


### Features

* add MorphMany and MorphOne for the inverse of a polymorphic relation ([43ae7f7](https://github.com/haddowg/json-api/commit/43ae7f7e4ffaf2113941da4ebf283ff1d5b75a95))
* let the in-memory filter and sort handlers read a relation through a foreign key ([43ae7f7](https://github.com/haddowg/json-api/commit/43ae7f7e4ffaf2113941da4ebf283ff1d5b75a95))


### Bug Fixes

* read a polymorphic foreign key through both its type and id fields ([43ae7f7](https://github.com/haddowg/json-api/commit/43ae7f7e4ffaf2113941da4ebf283ff1d5b75a95))
* refuse at warm-up a foreign key naming the bare id or type field of a polymorphic relation, which existing applications must change to name the MorphTo ([43ae7f7](https://github.com/haddowg/json-api/commit/43ae7f7e4ffaf2113941da4ebf283ff1d5b75a95))
* render a uuid-shaped stored polymorphic id in lower case and match it in either case ([43ae7f7](https://github.com/haddowg/json-api/commit/43ae7f7e4ffaf2113941da4ebf283ff1d5b75a95))

## [2.25.1](https://github.com/haddowg/json-api/compare/v2.25.0...v2.25.1) (2026-11-24)


### Bug Fixes

* accept a stored polymorphic id in its wire form as well as its storage key ([#438](https://github.com/haddowg/json-api/issues/438)) ([1b27bc4](https://github.com/haddowg/json-api/commit/1b27bc4c40302a3ca529796aba07528b4a74ced7))
* let only an octet-stream location vary its type ([#440](https://github.com/haddowg/json-api/issues/440)) ([7b763a7](https://github.com/haddowg/json-api/commit/7b763a76bfc615c4d2666ad23d0c8b718fae88fa))

## [2.25.0](https://github.com/haddowg/json-api/compare/v2.24.1...v2.25.0) (2026-11-24)


### Features

* list the other gates an operation enforces in the catalogue ([#436](https://github.com/haddowg/json-api/issues/436)) ([3ee6ac3](https://github.com/haddowg/json-api/commit/3ee6ac3a91349946a643c653b15d70df2e50ddf6))

## [2.24.1](https://github.com/haddowg/json-api/compare/v2.24.0...v2.24.1) (2026-11-24)


### Bug Fixes

* list the relationships a create must send in its request schemas ([#433](https://github.com/haddowg/json-api/issues/433)) ([f563ffa](https://github.com/haddowg/json-api/commit/f563ffa521b6564c033c89c418e01df4459fb3e9))
* require a create's attributes and refuse a null required to-one ([#435](https://github.com/haddowg/json-api/issues/435)) ([a51766a](https://github.com/haddowg/json-api/commit/a51766ac49529ce0cddc6d986e4d8829c2f20337))

## [2.24.0](https://github.com/haddowg/json-api/compare/v2.23.0...v2.24.0) (2026-11-23)


### Features

* give each kind of date one message, built in core ([#431](https://github.com/haddowg/json-api/issues/431)) ([7d67378](https://github.com/haddowg/json-api/commit/7d673787548f98d4325eb62fc113b9a33afc40be))

## [2.23.0](https://github.com/haddowg/json-api/compare/v2.22.0...v2.23.0) (2026-11-23)


### Features

* give AbstractSerializer an empty getMeta() default ([#429](https://github.com/haddowg/json-api/issues/429)) ([965ffb2](https://github.com/haddowg/json-api/commit/965ffb22e1ce8f164342f9949fe1fa3c39645c7d))


### Bug Fixes

* close a range filter's parameter object to its bounds ([#430](https://github.com/haddowg/json-api/issues/430)) ([bde1b75](https://github.com/haddowg/json-api/commit/bde1b7532004892ea1a13bd70b419c49843c93a6))
* refuse a range filter value that is not an object of its bounds ([#427](https://github.com/haddowg/json-api/issues/427)) ([5a274e2](https://github.com/haddowg/json-api/commit/5a274e2622a8a626cccfa9d3bee52f14c7d0a93c))

## [2.22.0](https://github.com/haddowg/json-api/compare/v2.21.1...v2.22.0) (2026-11-20)


### Features

* declare every response document's meta in documentMeta ([#402](https://github.com/haddowg/json-api/issues/402)) ([a1cd83e](https://github.com/haddowg/json-api/commit/a1cd83eadf962329e5a852449371cfd9351bd1a1))
* declare typed request and resource object meta ([0137c19](https://github.com/haddowg/json-api/commit/0137c19673674ee26b3330ea67deae41eb20d63e))
* let a host cast a hydrated value for storage before it is assigned ([77ece43](https://github.com/haddowg/json-api/commit/77ece43a6cf148dbf6691ec8fb0867e236f45a4f))
* let a self-contained filter declare enum like the filter builders ([#413](https://github.com/haddowg/json-api/issues/413)) ([3122985](https://github.com/haddowg/json-api/commit/31229854b199948a298aaefd0b086b846f8c0ffa))
* let a union hold an Integer and a Decimal member ([#411](https://github.com/haddowg/json-api/issues/411)) ([57fde70](https://github.com/haddowg/json-api/commit/57fde706fd27789d2ccb5bcdbdc56e9705a40997))
* let WhereIn and WhereNotIn map the requested list before comparing ([#412](https://github.com/haddowg/json-api/issues/412)) ([f51ed93](https://github.com/haddowg/json-api/commit/f51ed93837e6b9a25c7a3aa621cc67968d930e76))
* name the relation to a relationship write's documentMeta ([#415](https://github.com/haddowg/json-api/issues/415)) ([13a4e0b](https://github.com/haddowg/json-api/commit/13a4e0b7298ab896797e5a49c7ad07feec617cda))
* narrow a serializer override's attributes by selected keys ([#399](https://github.com/haddowg/json-api/issues/399)) ([f89639b](https://github.com/haddowg/json-api/commit/f89639beffaba50b3f4fe970160f29797365d76c))
* pass the key selection to a selectable field's serializeUsing hook ([#401](https://github.com/haddowg/json-api/issues/401)) ([233b82b](https://github.com/haddowg/json-api/commit/233b82b2fc536a95d546dd8cffbfeccfd16a3fbd))
* reach pivot rows from a filter or sort declared with through ([#391](https://github.com/haddowg/json-api/issues/391)) ([b20e07f](https://github.com/haddowg/json-api/commit/b20e07f70fb9f7fbe0c6d375cfd64d86ccc0cfa0))
* reach through relations from any filter or sort ([#388](https://github.com/haddowg/json-api/issues/388)) ([2862957](https://github.com/haddowg/json-api/commit/2862957d10ef34eedd4bff2eae785a582f009883))
* refuse an extra meta member clashing with a declared one in debug ([#405](https://github.com/haddowg/json-api/issues/405)) ([d3a9240](https://github.com/haddowg/json-api/commit/d3a92405beda7b93b1d4d11883ba4a5e476e8dc6))
* select keys of a one-of wherever it appears and bind its discriminator to an enum ([#416](https://github.com/haddowg/json-api/issues/416)) ([2f93dba](https://github.com/haddowg/json-api/commit/2f93dba6163c248fc2d35627eb1c3972c2846d4b))
* select keys of every item of a list through fields ([#396](https://github.com/haddowg/json-api/issues/396)) ([7e2b475](https://github.com/haddowg/json-api/commit/7e2b475c90671f6979d4d5b991c5569b40bc9ae3))
* select keys of nested objects through fields ([#394](https://github.com/haddowg/json-api/issues/394)) ([eb68211](https://github.com/haddowg/json-api/commit/eb68211bd778b068fc6093ea5e0496910486671e))
* select single keys of an object attribute through fields ([#383](https://github.com/haddowg/json-api/issues/383)) ([4fec4a6](https://github.com/haddowg/json-api/commit/4fec4a6ffafe09f911371929906198ef3470bea0))
* type meta in a type's standalone resource object schema ([#407](https://github.com/haddowg/json-api/issues/407)) ([61d840a](https://github.com/haddowg/json-api/commit/61d840aea4e653f92fdf45dbc4b3910fc1531952))
* type the value a field's write hooks receive ([523241a](https://github.com/haddowg/json-api/commit/523241adbcd3c4dee0f37db7df27f5b1832818ad))


### Bug Fixes

* a custom PivotRelationInterface implementation must add pivotAdditionalProperties and pivotMetaShape ([0137c19](https://github.com/haddowg/json-api/commit/0137c19673674ee26b3330ea67deae41eb20d63e))
* a documentMeta override must declare the optional relation parameter ([259b0ef](https://github.com/haddowg/json-api/commit/259b0eff274641178ee756f430cae965e6045d84))
* accept the members to remove on a remove addressed by relationship href ([#406](https://github.com/haddowg/json-api/issues/406)) ([3688528](https://github.com/haddowg/json-api/commit/3688528a33c0191d3991cc6847476afa3293b8b4))
* ask for the pivot rows of the type a through path starts from ([#392](https://github.com/haddowg/json-api/issues/392)) ([3cac46c](https://github.com/haddowg/json-api/commit/3cac46c26e127f4a98b2ce2af85f0c4aa49b0210))
* close typed meta gaps for pivots, atomic fills and link rows ([#390](https://github.com/haddowg/json-api/issues/390)) ([c52db27](https://github.com/haddowg/json-api/commit/c52db27c2087349d8b3d2906ef757682d5847a6e))
* declare the relation parameter on documentMeta() ([259b0ef](https://github.com/haddowg/json-api/commit/259b0eff274641178ee756f430cae965e6045d84))
* drop the deserialize hook a relation and a meta entry never ran ([#410](https://github.com/haddowg/json-api/issues/410)) ([7d62959](https://github.com/haddowg/json-api/commit/7d629593f0b42484c8cebbc816ba4681d0701f5a))
* drop the write hooks an object, a map, a one-of and the id never ran ([#403](https://github.com/haddowg/json-api/issues/403)) ([f4b172e](https://github.com/haddowg/json-api/commit/f4b172e321d3d9e35f579eb5132403c635876c1d))
* gate a deprecated pivot path like its through form ([#400](https://github.com/haddowg/json-api/issues/400)) ([920596d](https://github.com/haddowg/json-api/commit/920596d8e365ee717378c89af91b9c4b621d51c1))
* keep the fraction of every whole float in a generated document ([#418](https://github.com/haddowg/json-api/issues/418)) ([8b4dd31](https://github.com/haddowg/json-api/commit/8b4dd315bcbcf8baba517dcf7ea96e56c5d9b6e6))
* put each written number in its field's type before validation ([523241a](https://github.com/haddowg/json-api/commit/523241adbcd3c4dee0f37db7df27f5b1832818ad))
* read a list named through a wildcard alone as the whole list ([#414](https://github.com/haddowg/json-api/issues/414)) ([1081334](https://github.com/haddowg/json-api/commit/1081334ecdf1310e75b6d334d6126e0b50189fdb))
* refuse a name declared twice among the attributes or the relationships ([#426](https://github.com/haddowg/json-api/issues/426)) ([155b9b3](https://github.com/haddowg/json-api/commit/155b9b39ef5174f4de4d73c0dd8e69eb724f4d00))
* refuse a name shared by an attribute and a relationship ([#424](https://github.com/haddowg/json-api/issues/424)) ([f7a3f13](https://github.com/haddowg/json-api/commit/f7a3f13d43df4d8339c7aab32fa37d21fcc00531))
* refuse a selectable key pattern that can match a comma or an asterisk ([#420](https://github.com/haddowg/json-api/issues/420)) ([c4bd5f9](https://github.com/haddowg/json-api/commit/c4bd5f91fdf49ab02a51740689cce51e01614413))
* refuse a selectable key pattern that can match a full stop ([#417](https://github.com/haddowg/json-api/issues/417)) ([f3c4bfd](https://github.com/haddowg/json-api/commit/f3c4bfd34472f2fc9eedaae230ff70e43b76b784))
* refuse a WhereMorph naming a type the caller cannot read ([#398](https://github.com/haddowg/json-api/issues/398)) ([387c2b2](https://github.com/haddowg/json-api/commit/387c2b2f534392a299e641854c802c7634f5a197))
* refuse filters that reach through relations the caller cannot read ([#386](https://github.com/haddowg/json-api/issues/386)) ([231e35b](https://github.com/haddowg/json-api/commit/231e35b3ad1f55986d83aaacf40d08167dab4880))
* refuse to install beside an adapter older than 2.22 ([#422](https://github.com/haddowg/json-api/issues/422)) ([4fcece3](https://github.com/haddowg/json-api/commit/4fcece3133a3a695c052f393e97a32f3e0a16227))
* render a notSparseField member whatever the fieldset lists ([#384](https://github.com/haddowg/json-api/issues/384)) ([dc8a635](https://github.com/haddowg/json-api/commit/dc8a635e9d3eddbae08df0b8a8e8493c0da9fca7))
* require a one-of's discriminator in its update branches ([#425](https://github.com/haddowg/json-api/issues/425)) ([45f49b9](https://github.com/haddowg/json-api/commit/45f49b9ffeb90b83893d4958d4f1eed19064ce49))
* send a whole Decimal with its fraction ([#397](https://github.com/haddowg/json-api/issues/397)) ([f33f5d3](https://github.com/haddowg/json-api/commit/f33f5d3811edb055cff25b8ea6398439aad782ab))
* type a hook's value from what a scope closure declares ([#393](https://github.com/haddowg/json-api/issues/393)) ([4e208f1](https://github.com/haddowg/json-api/commit/4e208f1d7773b4a484151d91c336eba432a21e88))

## [2.21.1](https://github.com/haddowg/json-api/compare/v2.21.0...v2.21.1) (2026-11-18)


### Bug Fixes

* accept a typed model parameter in every model hook ([#379](https://github.com/haddowg/json-api/issues/379)) ([f984821](https://github.com/haddowg/json-api/commit/f9848216da19054e1fda1a86fee4a6f5d78c208a))

## [2.21.0](https://github.com/haddowg/json-api/compare/v2.20.0...v2.21.0) (2026-11-18)


### Features

* declare typed top-level document meta per operation ([#376](https://github.com/haddowg/json-api/issues/376)) ([9cdc221](https://github.com/haddowg/json-api/commit/9cdc221dd8479d888706fc4cf1be0bb256000843))
* read a has-many or has-one through a foreign key on the related type ([#377](https://github.com/haddowg/json-api/issues/377)) ([81d0786](https://github.com/haddowg/json-api/commit/81d07863d21eb0d56a7109c493000ecd3edae5ee))


### Bug Fixes

* accept only the documented RFC 3339 shape for temporal attributes ([#375](https://github.com/haddowg/json-api/issues/375)) ([0fe46b9](https://github.com/haddowg/json-api/commit/0fe46b93f395f5356af78980519255ccf081c0de))

## [2.20.0](https://github.com/haddowg/json-api/compare/v2.19.0...v2.20.0) (2026-11-16)


### Features

* cut a rendered to-many to its first page ([81d8756](https://github.com/haddowg/json-api/commit/81d8756b9597abe8945537d82e2b074ae17ee5bf))
* read back a response's activated profiles ([81d8756](https://github.com/haddowg/json-api/commit/81d8756b9597abe8945537d82e2b074ae17ee5bf))


### Bug Fixes

* keep a counted page's links counted and page a polymorphic to-many at its related endpoint ([81d8756](https://github.com/haddowg/json-api/commit/81d8756b9597abe8945537d82e2b074ae17ee5bf))

## [2.19.0](https://github.com/haddowg/json-api/compare/v2.18.2...v2.19.0) (2026-11-16)


### Features

* add WhereMorph and WhereSet filters ([#371](https://github.com/haddowg/json-api/issues/371)) ([68442ea](https://github.com/haddowg/json-api/commit/68442eaca326923a2c8fbb0c1395f526dec7ce50))
* serve singleton resources at their type's path ([#369](https://github.com/haddowg/json-api/issues/369)) ([4e46195](https://github.com/haddowg/json-api/commit/4e46195b3e373e6b21cf5fb1cf47195c721587f6))


### Bug Fixes

* require an update's id and link decorated singletons at their path ([#372](https://github.com/haddowg/json-api/issues/372)) ([11dba9a](https://github.com/haddowg/json-api/commit/11dba9a9376a33ea40324b679548d8192b3045af))

## [2.18.2](https://github.com/haddowg/json-api/compare/v2.18.1...v2.18.2) (2026-11-16)


### Bug Fixes

* mark nested nullable members nullable in the OpenAPI schema ([#367](https://github.com/haddowg/json-api/issues/367)) ([6ba1638](https://github.com/haddowg/json-api/commit/6ba1638ff6c20c3f4bc6c2415bc01a9384eb5965))

## [2.18.1](https://github.com/haddowg/json-api/compare/v2.18.0...v2.18.1) (2026-11-13)


### Bug Fixes

* type the enum references inside relatedQuery parameter components ([#362](https://github.com/haddowg/json-api/issues/362)) ([fc3c469](https://github.com/haddowg/json-api/commit/fc3c4697ed1f94e65834ff4a2118418e4627cca4))

## [2.18.0](https://github.com/haddowg/json-api/compare/v2.17.0...v2.18.0) (2026-11-13)


### Features

* give every reference to a named value shape its component's type ([#360](https://github.com/haddowg/json-api/issues/360)) ([c4d692c](https://github.com/haddowg/json-api/commit/c4d692c65506e7724e7f74ef9198a59320bff53b))

## [2.17.0](https://github.com/haddowg/json-api/compare/v2.16.0...v2.17.0) (2026-11-12)


### Features

* document relatedQuery on every operation that reads it ([#358](https://github.com/haddowg/json-api/issues/358)) ([dcde2c4](https://github.com/haddowg/json-api/commit/dcde2c4a0afa45d22c35651830b8cc2e7307f699))

## [2.16.0](https://github.com/haddowg/json-api/compare/v2.15.0...v2.16.0) (2026-11-12)


### Features

* offer each error code only on the operations that raise it ([#354](https://github.com/haddowg/json-api/issues/354)) ([25f20ed](https://github.com/haddowg/json-api/commit/25f20ed02380e5c51d7ed465d2a7bae6a74ebd42))
* read the facts that decide whether an operation raises a code ([#356](https://github.com/haddowg/json-api/issues/356)) ([6c7e862](https://github.com/haddowg/json-api/commit/6c7e862acc46d9de31b23c91f25aab49c99a06d9))


### Bug Fixes

* check include on relationship endpoints before the parent loads ([#357](https://github.com/haddowg/json-api/issues/357)) ([0503e3a](https://github.com/haddowg/json-api/commit/0503e3a2900b47d721966d4be3250591c1fe86bf))

## [2.15.0](https://github.com/haddowg/json-api/compare/v2.14.0...v2.15.0) (2026-11-12)


### Features

* document withCount on single-resource operations ([#353](https://github.com/haddowg/json-api/issues/353)) ([15ffaa3](https://github.com/haddowg/json-api/commit/15ffaa3c672b680a88de30350053c5d8dcfb54a9))
* name the atomic relationship operations' identifier union ([#351](https://github.com/haddowg/json-api/issues/351)) ([7842ad2](https://github.com/haddowg/json-api/commit/7842ad2e8d48e8f1857d4e0c4c0b4dbc727db630))
* offer feature error codes only on the operations that raise them ([#350](https://github.com/haddowg/json-api/issues/350)) ([f5a39b2](https://github.com/haddowg/json-api/commit/f5a39b2b7ffbffa983618d034cab911461eb5ddc))

## [2.14.0](https://github.com/haddowg/json-api/compare/v2.13.0...v2.14.0) (2026-11-12)


### Features

* count a relation on a mixed-type response when any member type counts it ([#347](https://github.com/haddowg/json-api/issues/347)) ([7c5759a](https://github.com/haddowg/json-api/commit/7c5759ac609b16626bc89390fd3ea51e5700a64e))
* describe and exemplify every filter, sort and relation in the OpenAPI document ([#348](https://github.com/haddowg/json-api/issues/348)) ([352910e](https://github.com/haddowg/json-api/commit/352910ef049141d3b6bccba355219f79ab59a61e))

## [2.13.0](https://github.com/haddowg/json-api/compare/v2.12.0...v2.13.0) (2026-11-11)


### Features

* let a relation drop its related type's filter defaults ([#345](https://github.com/haddowg/json-api/issues/345)) ([dce5de9](https://github.com/haddowg/json-api/commit/dce5de95c4f0f90f4ec2bf0a379773958ce443f0))

## [2.12.0](https://github.com/haddowg/json-api/compare/v2.11.0...v2.12.0) (2026-11-10)


### Features

* read the resources a DataResponse renders ([#343](https://github.com/haddowg/json-api/issues/343)) ([9f77bd0](https://github.com/haddowg/json-api/commit/9f77bd026cdd37ec7eba8b63e1b088ca5fbfc61b))

## [2.11.0](https://github.com/haddowg/json-api/compare/v2.10.1...v2.11.0) (2026-11-10)


### ⚠ BREAKING CHANGES

* hydrate an enum field's backing value as its case

### Features

* hydrate an enum field's backing value as its case ([f9765bd](https://github.com/haddowg/json-api/commit/f9765bdf872689feaaa8192971f863f378cfc9bf))
* match a list through a relationship path and compare related ids ([#336](https://github.com/haddowg/json-api/issues/336)) ([1c2f999](https://github.com/haddowg/json-api/commit/1c2f999b9677504f654bc41c77053b54069679c8))
* name an operation's scoped error document for the operation ([#339](https://github.com/haddowg/json-api/issues/339)) ([781f60b](https://github.com/haddowg/json-api/commit/781f60b9f6cd684fec6bb47e20a8fc9cfa047ece))
* restrict a filter's value to a backed enum with enum ([#342](https://github.com/haddowg/json-api/issues/342)) ([4f3b68d](https://github.com/haddowg/json-api/commit/4f3b68d3d5e7057ca831e7e87e0b18c688fa4e94))


### Bug Fixes

* keep the named operations of a type only the second error scope names ([#338](https://github.com/haddowg/json-api/issues/338)) ([74708e1](https://github.com/haddowg/json-api/commit/74708e195d7852729bd8d8c94754966d43356a7a))
* type a filter value a string when its format is a string format ([#340](https://github.com/haddowg/json-api/issues/340)) ([aa96cf7](https://github.com/haddowg/json-api/commit/aa96cf77115b20166ff027e4ff0d4144371ee09e))

## [2.10.1](https://github.com/haddowg/json-api/compare/v2.10.0...v2.10.1) (2026-11-10)


### Bug Fixes

* count a cursor page's collection when a client asks ([#334](https://github.com/haddowg/json-api/issues/334)) ([d8ce0b1](https://github.com/haddowg/json-api/commit/d8ce0b13d33d8c8b830c55a5961c9db8a37550e0))

## [2.10.0](https://github.com/haddowg/json-api/compare/v2.9.0...v2.10.0) (2026-11-10)


### ⚠ BREAKING CHANGES

* render an extracted value through its field's declared shape

### Features

* project a field's shape once as a named schema component ([#332](https://github.com/haddowg/json-api/issues/332)) ([057af5f](https://github.com/haddowg/json-api/commit/057af5f4d3db4908d384b935fdba6819c14576b4))
* render an extracted value through its field's declared shape ([86d93c9](https://github.com/haddowg/json-api/commit/86d93c9ff64c933abfb9a0efae5e889c6cecadf6))

## [2.9.0](https://github.com/haddowg/json-api/compare/v2.8.0...v2.9.0) (2026-11-10)


### Features

* add a Union field for values of several primitive types ([#328](https://github.com/haddowg/json-api/issues/328)) ([a8d80b7](https://github.com/haddowg/json-api/commit/a8d80b7b263e612ced9b7d435f3a9fe5e2f64c0b))
* give data layers a JSON-safe stored form for union values ([758afec](https://github.com/haddowg/json-api/commit/758afec8b3d2f3674346dceac98bb3de2e1eff99))

## [2.8.0](https://github.com/haddowg/json-api/compare/v2.7.0...v2.8.0) (2026-11-10)


### Features

* give an identified MorphToMany pivot fields on its link rows ([#324](https://github.com/haddowg/json-api/issues/324)) ([277c21b](https://github.com/haddowg/json-api/commit/277c21b416c3dcba73bd57d93ff579ac7bf90d88))
* let a to-many relation declare its default read order ([#322](https://github.com/haddowg/json-api/issues/322)) ([5588f93](https://github.com/haddowg/json-api/commit/5588f93923e06f33576ba1f7ccf1635b47e3338c))
* let a to-many relation fix its members with cannotChangeMembership ([#323](https://github.com/haddowg/json-api/issues/323)) ([9fa9c00](https://github.com/haddowg/json-api/commit/9fa9c002d4d9ba5e3673de732633fd8ae9ca3d05))
* let a to-many relation keep its members in position order ([#325](https://github.com/haddowg/json-api/issues/325)) ([4745149](https://github.com/haddowg/json-api/commit/4745149df092646fe113902b6109daf26c4b473e))
* let an identified MorphToMany declare its link-row fields ([#327](https://github.com/haddowg/json-api/issues/327)) ([6f09696](https://github.com/haddowg/json-api/commit/6f09696eceba48273ca2df1785442ba49cc5ccd8))

## [2.7.0](https://github.com/haddowg/json-api/compare/v2.6.0...v2.7.0) (2026-11-09)


### ⚠ BREAKING CHANGES

* **validation:** reject write values whose JSON type does not match the field

### Bug Fixes

* **validation:** reject write values whose JSON type does not match the field ([2cb0778](https://github.com/haddowg/json-api/commit/2cb0778459f9f8bd2623744934f88b20f8f98493))

## [2.6.0](https://github.com/haddowg/json-api/compare/v2.5.0...v2.6.0) (2026-11-09)


### ⚠ BREAKING CHANGES

* **schema:** validate write-hooked values against their declared shape

### Bug Fixes

* **schema:** validate write-hooked values against their declared shape ([c9a86a3](https://github.com/haddowg/json-api/commit/c9a86a3301d3a666a3e35acb25a8f909f31e2297))

## [2.5.0](https://github.com/haddowg/json-api/compare/v2.4.1...v2.5.0) (2026-11-09)


### Features

* add list filters and filter families ([#313](https://github.com/haddowg/json-api/issues/313)) ([5d859c6](https://github.com/haddowg/json-api/commit/5d859c6cf0b16e1cdf2db0ea565620e877a0b8e8))
* let a server mark types as related-only ([#312](https://github.com/haddowg/json-api/issues/312)) ([c0349f6](https://github.com/haddowg/json-api/commit/c0349f6fe4e4055473b7998c0afc928191e7efbc))
* let an Obj declare open members ([#316](https://github.com/haddowg/json-api/issues/316)) ([ce39576](https://github.com/haddowg/json-api/commit/ce39576f91fb7a78a5db13f8a13386dc796df904))
* **openapi:** type the identifier meta a relation declares ([#314](https://github.com/haddowg/json-api/issues/314)) ([127c9f4](https://github.com/haddowg/json-api/commit/127c9f4252b580a8c348392ff75ddd6981d9e6c8))
* **resource:** compute pivot fields from the parent and related member ([#315](https://github.com/haddowg/json-api/issues/315)) ([d5a8686](https://github.com/haddowg/json-api/commit/d5a8686e393c40f7e78c949ec09406f06642a5eb))

## [2.4.1](https://github.com/haddowg/json-api/compare/v2.4.0...v2.4.1) (2026-11-09)


### Bug Fixes

* **openapi:** describe an action's document input as a create request ([#310](https://github.com/haddowg/json-api/issues/310)) ([4f493c9](https://github.com/haddowg/json-api/commit/4f493c974956d0c08e1d5b3af549a32ad0da2922))
* **openapi:** leave read-only nested children out of write schemas ([#308](https://github.com/haddowg/json-api/issues/308)) ([feff5dd](https://github.com/haddowg/json-api/commit/feff5ddf9abbff9e00a2f4f3dcc78acfef04c23a))
* **openapi:** leave read-only relations out of create requests ([#307](https://github.com/haddowg/json-api/issues/307)) ([3f24fe5](https://github.com/haddowg/json-api/commit/3f24fe5cb4a533c8b96789df521b4c0ab0d8901c))
* **openapi:** project to-many item bounds onto write linkage ([#309](https://github.com/haddowg/json-api/issues/309)) ([086c207](https://github.com/haddowg/json-api/commit/086c2070fe43747406d3304db1743d2926b1a0b6))

## [2.4.0](https://github.com/haddowg/json-api/compare/v2.3.0...v2.4.0) (2026-11-08)


### Features

* let a custom action declare that it answers 201 Created ([#305](https://github.com/haddowg/json-api/issues/305)) ([21d457b](https://github.com/haddowg/json-api/commit/21d457b88952df615fc900b1ef2b66f27e4c4b49))

## [2.3.0](https://github.com/haddowg/json-api/compare/v2.2.0...v2.3.0) (2026-11-08)


### Features

* let collection actions take their type's filters ([#303](https://github.com/haddowg/json-api/issues/303)) ([d8ca89d](https://github.com/haddowg/json-api/commit/d8ca89de0f93f1b936b86256c2748da36336dbc8))

## [2.2.0](https://github.com/haddowg/json-api/compare/v2.1.1...v2.2.0) (2026-11-07)


### Features

* offer a scoped write's error codes on the atomic endpoint ([#300](https://github.com/haddowg/json-api/issues/300)) ([4a367b0](https://github.com/haddowg/json-api/commit/4a367b0307eb36ad00562c514dfb84ccdac026a1))


### Bug Fixes

* type response status keys as int or string ([#301](https://github.com/haddowg/json-api/issues/301)) ([4ae22a5](https://github.com/haddowg/json-api/commit/4ae22a5b88745d86fe6518c7156e56072211e4d5))

## [2.1.1](https://github.com/haddowg/json-api/compare/v2.1.0...v2.1.1) (2026-11-07)


### Bug Fixes

* narrow the atomic endpoint's error responses for scopes that cover it ([#298](https://github.com/haddowg/json-api/issues/298)) ([c5554fa](https://github.com/haddowg/json-api/commit/c5554fab654bf08251cb375d0ea1ac568e7e7a18))

## [2.1.0](https://github.com/haddowg/json-api/compare/v2.0.0...v2.1.0) (2026-11-07)


### Features

* group error codes into shapes and scope them to the operations that raise them ([#295](https://github.com/haddowg/json-api/issues/295)) ([6f64908](https://github.com/haddowg/json-api/commit/6f6490872cf6a1252fbd70ada5b97759548e7e8a))

## [2.0.0](https://github.com/haddowg/json-api/compare/v1.27.0...v2.0.0) (2026-11-07)


### ⚠ BREAKING CHANGES

* a write body carrying an undeclared attribute, or an undeclared key inside an object attribute, is now rejected with a 400 ATTRIBUTE_MEMBER_UNRECOGNIZED. A OneOf that relied on the implicit `type` discriminator must call ->discriminator('type'), and OneOf::discriminatorName() now returns ?string.

### Features

* close declared objects and allow undiscriminated OneOf unions ([#293](https://github.com/haddowg/json-api/issues/293)) ([9df95e9](https://github.com/haddowg/json-api/commit/9df95e9a2c9c66cce61a14451578e0ccc29df134))

## [1.27.0](https://github.com/haddowg/json-api/compare/v1.26.0...v1.27.0) (2026-11-06)


### Features

* mark deprecated types, operations and members in openapi ([#291](https://github.com/haddowg/json-api/issues/291)) ([c8dcdf8](https://github.com/haddowg/json-api/commit/c8dcdf8f9b1a571c4b4dd83eb6caee7edadfffc8))

## [1.26.0](https://github.com/haddowg/json-api/compare/v1.25.2...v1.26.0) (2026-11-06)


### Features

* declare openapi extensions per operation name ([#288](https://github.com/haddowg/json-api/issues/288)) ([2bfe278](https://github.com/haddowg/json-api/commit/2bfe278497d9b10f4f5d80de2f4621fe3cb53e04))

## [1.25.2](https://github.com/haddowg/json-api/compare/v1.25.1...v1.25.2) (2026-11-03)


### Bug Fixes

* store nested dates as UTC strings ([#286](https://github.com/haddowg/json-api/issues/286)) ([b68b1d0](https://github.com/haddowg/json-api/commit/b68b1d055a5b50dd05e97d9a241987f6a383f4c8))

## [1.25.1](https://github.com/haddowg/json-api/compare/v1.25.0...v1.25.1) (2026-11-03)


### Bug Fixes

* render json-stored nested dates as formatted date-times ([#284](https://github.com/haddowg/json-api/issues/284)) ([c537cf7](https://github.com/haddowg/json-api/commit/c537cf7c7f38579151bd6f36fb0dae06c0828c75))

## [1.25.0](https://github.com/haddowg/json-api/compare/v1.24.0...v1.25.0) (2026-11-03)


### Features

* let an ArrayList hold Obj or OneOf elements ([#282](https://github.com/haddowg/json-api/issues/282)) ([a6fb27c](https://github.com/haddowg/json-api/commit/a6fb27c72007bc018c9c28e18f6197094704ee5a))

## [1.24.0](https://github.com/haddowg/json-api/compare/v1.23.0...v1.24.0) (2026-11-03)


### Features

* add sort families and cursor support for custom sorts ([#280](https://github.com/haddowg/json-api/issues/280)) ([82c0759](https://github.com/haddowg/json-api/commit/82c07591cf9e1290ef22fa8a383fc0ff515cc30b))

## [1.23.0](https://github.com/haddowg/json-api/compare/v1.22.1...v1.23.0) (2026-11-02)


### Features

* let a root resource exclude include paths ([#278](https://github.com/haddowg/json-api/issues/278)) ([2462bb5](https://github.com/haddowg/json-api/commit/2462bb5e9eb6ba7529a2f3de0c9beb31a9717142))

## [1.22.1](https://github.com/haddowg/json-api/compare/v1.22.0...v1.22.1) (2026-11-02)


### Bug Fixes

* reject client dates that PHP would roll over ([#276](https://github.com/haddowg/json-api/issues/276)) ([7eacd5a](https://github.com/haddowg/json-api/commit/7eacd5afea5655dee9aa95df67d21e822f9cad71))

## [1.22.0](https://github.com/haddowg/json-api/compare/v1.21.0...v1.22.0) (2026-10-31)


### Features

* discriminate resource unions by type and type the included member ([#271](https://github.com/haddowg/json-api/issues/271)) ([24dc767](https://github.com/haddowg/json-api/commit/24dc7675ed9292946277f6ded8a29b6629fc032f))
* project page parameters on an identified MorphToMany's relationship endpoint ([#274](https://github.com/haddowg/json-api/issues/274)) ([3d7aba1](https://github.com/haddowg/json-api/commit/3d7aba1f406938f87f93b40e8415105b7aa1ee91))
* render MorphToMany linkage from stored types and ids ([#272](https://github.com/haddowg/json-api/issues/272)) ([4dc0730](https://github.com/haddowg/json-api/commit/4dc0730421680e1654603a26610a1f5a07ef8e68))
* split atomic operations by kind with discriminated data unions ([#275](https://github.com/haddowg/json-api/issues/275)) ([fdd31ec](https://github.com/haddowg/json-api/commit/fdd31ec38fd7c0ee4c4be7cbc577111498f84bf5))

## [1.21.0](https://github.com/haddowg/json-api/compare/v1.20.0...v1.21.0) (2026-10-28)


### Features

* render error documents without a server ([#265](https://github.com/haddowg/json-api/issues/265)) ([b380216](https://github.com/haddowg/json-api/commit/b380216fde658d7cfb104a1c3b2f2d3ca1d91fbf))
* render MorphTo linkage from a stored type and id ([#266](https://github.com/haddowg/json-api/issues/266)) ([5b70e14](https://github.com/haddowg/json-api/commit/5b70e1404ec2e6e080c7219fdf4ba1f6577ebf07))


### Bug Fixes

* render an identified MorphTo target under its stored type ([#268](https://github.com/haddowg/json-api/issues/268)) ([ab47164](https://github.com/haddowg/json-api/commit/ab471644b9ea61f3f973eb11ca5d94228126ed3a))

## [1.20.0](https://github.com/haddowg/json-api/compare/v1.19.1...v1.20.0) (2026-10-27)


### Features

* share one links schema per context across the OpenAPI document ([#262](https://github.com/haddowg/json-api/issues/262)) ([6957a79](https://github.com/haddowg/json-api/commit/6957a79ba8ceb746acc2bfffa9e19a4d46fba60e))

## [1.19.1](https://github.com/haddowg/json-api/compare/v1.19.0...v1.19.1) (2026-10-27)


### Bug Fixes

* add a described 405 error for a method the path does not accept ([#260](https://github.com/haddowg/json-api/issues/260)) ([f3509cf](https://github.com/haddowg/json-api/commit/f3509cfe25a3fd891302ab0a0a371ef785b04e8e))

## [1.19.0](https://github.com/haddowg/json-api/compare/v1.18.0...v1.19.0) (2026-10-27)


### Features

* declare a conditional action link on the resource ([#258](https://github.com/haddowg/json-api/issues/258)) ([26bb106](https://github.com/haddowg/json-api/commit/26bb106d68113312989f1a784dc4d69352eed636))

## [1.18.0](https://github.com/haddowg/json-api/compare/v1.17.4...v1.18.0) (2026-10-27)


### Features

* let a custom action answer with a URL ([#256](https://github.com/haddowg/json-api/issues/256)) ([1b79ec2](https://github.com/haddowg/json-api/commit/1b79ec2f9ca5bd59a874731d853ea3cfc4dc368c))

## [1.17.4](https://github.com/haddowg/json-api/compare/v1.17.3...v1.17.4) (2026-10-27)


### Bug Fixes

* reject links and relationships nested in attribute values ([#254](https://github.com/haddowg/json-api/issues/254)) ([11debb8](https://github.com/haddowg/json-api/commit/11debb846e24db27d63f9c411c8babbd1a849a09))

## [1.17.3](https://github.com/haddowg/json-api/compare/v1.17.2...v1.17.3) (2026-10-27)


### Bug Fixes

* reject relationships and links members inside attribute values ([#252](https://github.com/haddowg/json-api/issues/252)) ([4968c60](https://github.com/haddowg/json-api/commit/4968c6094501022d7bae1d32190fc1ee3c495579))

## [1.17.2](https://github.com/haddowg/json-api/compare/v1.17.1...v1.17.2) (2026-10-27)


### Bug Fixes

* reject attributes and relationships named type or id ([#250](https://github.com/haddowg/json-api/issues/250)) ([bd0f9c7](https://github.com/haddowg/json-api/commit/bd0f9c737ac50f96365ca7f4f986495f5544368f))

## [1.17.1](https://github.com/haddowg/json-api/compare/v1.17.0...v1.17.1) (2026-10-27)


### Bug Fixes

* keep other security alternatives beside the scope scheme ([#248](https://github.com/haddowg/json-api/issues/248)) ([dcf8b1b](https://github.com/haddowg/json-api/commit/dcf8b1bab87a11a1f62f46a882613d19c67867db))

## [1.17.0](https://github.com/haddowg/json-api/compare/v1.16.0...v1.17.0) (2026-10-27)


### Features

* add an operation catalogue for listing what a caller can use ([#246](https://github.com/haddowg/json-api/issues/246)) ([1e171d4](https://github.com/haddowg/json-api/commit/1e171d401d02f22083ec2d07c06c42ef9ca4aff7))
* enforce OAuth scopes per operation ([#243](https://github.com/haddowg/json-api/issues/243)) ([93209a6](https://github.com/haddowg/json-api/commit/93209a6ffc068b619334d2f7221f28cc71eece43))
* project a polymorphic relation as a union whatever its type count ([#247](https://github.com/haddowg/json-api/issues/247)) ([4b299e0](https://github.com/haddowg/json-api/commit/4b299e0ab8d9eb7523e35b1e0667bcfb92187db1))
* project operation scopes into the OpenAPI document ([#245](https://github.com/haddowg/json-api/issues/245)) ([e93a2a2](https://github.com/haddowg/json-api/commit/e93a2a2f170ed5ee8517ce4daaef565a0ee449e7))

## [1.16.0](https://github.com/haddowg/json-api/compare/v1.15.2...v1.16.0) (2026-10-26)


### Features

* give actions unique operation ids and declared safety ([#240](https://github.com/haddowg/json-api/issues/240)) ([9e41d3e](https://github.com/haddowg/json-api/commit/9e41d3e2cf1b63b15cbab70da51ed6e330bb7b51))

## [1.15.2](https://github.com/haddowg/json-api/compare/v1.15.1...v1.15.2) (2026-10-26)


### Bug Fixes

* join a relative link href to the base URI with a slash ([#238](https://github.com/haddowg/json-api/issues/238)) ([df3b16d](https://github.com/haddowg/json-api/commit/df3b16d4a89eb588fc1fa7f1b1e530fb75486f76))

## [1.15.1](https://github.com/haddowg/json-api/compare/v1.15.0...v1.15.1) (2026-10-26)


### Bug Fixes

* let spec validation accept named resource links beside self ([#236](https://github.com/haddowg/json-api/issues/236)) ([633b3c2](https://github.com/haddowg/json-api/commit/633b3c28d52f3b7a49794fa22b61fc910574f247))

## [1.15.0](https://github.com/haddowg/json-api/compare/v1.14.0...v1.15.0) (2026-10-26)


### Features

* let resources declare named links the OpenAPI document describes ([#234](https://github.com/haddowg/json-api/issues/234)) ([2b57499](https://github.com/haddowg/json-api/commit/2b57499294bb93c2c3b31cc57dad81a3801b25e4))

## [1.14.0](https://github.com/haddowg/json-api/compare/v1.13.1...v1.14.0) (2026-10-26)


### Features

* let examples show always-counted pages and declared linkage ids ([#231](https://github.com/haddowg/json-api/issues/231)) ([1dae7fd](https://github.com/haddowg/json-api/commit/1dae7fd99c8806f0c26264d32f38a9146be31962))

## [1.13.1](https://github.com/haddowg/json-api/compare/v1.13.0...v1.13.1) (2026-10-26)


### Bug Fixes

* build computed composite examples and give every error code a detail ([#230](https://github.com/haddowg/json-api/issues/230)) ([43104f6](https://github.com/haddowg/json-api/commit/43104f65768db49c1570176e2b13792f3c57441b))

## [1.13.0](https://github.com/haddowg/json-api/compare/v1.12.1...v1.13.0) (2026-10-26)


### Features

* generate operation examples from declared field examples ([#227](https://github.com/haddowg/json-api/issues/227)) ([f9730d6](https://github.com/haddowg/json-api/commit/f9730d6369f1d0939d3046a41655c08f3424647a))


### Bug Fixes

* report missing examples only for parts an override leaves generated ([#229](https://github.com/haddowg/json-api/issues/229)) ([30b12a8](https://github.com/haddowg/json-api/commit/30b12a860acd5dd69eb609ce083b906150359c0d))

## [1.12.1](https://github.com/haddowg/json-api/compare/v1.12.0...v1.12.1) (2026-10-26)


### Bug Fixes

* default a schemaless accepted body by its media-type family ([#225](https://github.com/haddowg/json-api/issues/225)) ([3d1978f](https://github.com/haddowg/json-api/commit/3d1978f75d8d0e6ccd1669335b3e4eea66f57528))

## [1.12.0](https://github.com/haddowg/json-api/compare/v1.11.0...v1.12.0) (2026-10-26)


### Features

* let an action declare the request bodies it accepts ([#223](https://github.com/haddowg/json-api/issues/223)) ([18ee4bb](https://github.com/haddowg/json-api/commit/18ee4bb0465e856d35b3dec1d398f908adab164c))

## [1.11.0](https://github.com/haddowg/json-api/compare/v1.10.0...v1.11.0) (2026-10-26)


### Features

* let a custom action answer with a raw response body ([#221](https://github.com/haddowg/json-api/issues/221)) ([e14e969](https://github.com/haddowg/json-api/commit/e14e969bdb4a0928bf03d6c56a89caa12bad0d74))
* let a server reject read-only attributes in write bodies ([#218](https://github.com/haddowg/json-api/issues/218)) ([bd5478f](https://github.com/haddowg/json-api/commit/bd5478f2791ebbc4bdc3b376cf1f301a9a877cf5))


### Bug Fixes

* apply the field cast to a computed value ([#222](https://github.com/haddowg/json-api/issues/222)) ([5b01335](https://github.com/haddowg/json-api/commit/5b01335a6caf42e59ab145cb48147ac0b29c5a76))
* exempt a bodyless preflighted write from the content type rule ([#219](https://github.com/haddowg/json-api/issues/219)) ([33f6a2c](https://github.com/haddowg/json-api/commit/33f6a2c8151599ca07f050d549006b8af4246fe6))
* render a Stringable id as its string ([#220](https://github.com/haddowg/json-api/issues/220)) ([646b871](https://github.com/haddowg/json-api/commit/646b871ab247b5f8894d24cbef776df4fe41b5ef))
* require the JSON:API content type on writes ([#217](https://github.com/haddowg/json-api/issues/217)) ([5dfb2f1](https://github.com/haddowg/json-api/commit/5dfb2f17448962ac9e110ed2179e536ba3c693f3))
* run a computed Obj's declared children over its value ([#215](https://github.com/haddowg/json-api/issues/215)) ([96b8d33](https://github.com/haddowg/json-api/commit/96b8d33f1c7b4778dfe78f7d9c80c632efbf0dc4))

## [1.10.0](https://github.com/haddowg/json-api/compare/v1.9.0...v1.10.0) (2026-10-25)


### Features

* render a polymorphic to-many's members from the out-of-band linkage seam ([#213](https://github.com/haddowg/json-api/issues/213)) ([3bf0298](https://github.com/haddowg/json-api/commit/3bf0298aa102661575c6a817bdfa86ec7fa6898c))

## [1.9.0](https://github.com/haddowg/json-api/compare/v1.8.1...v1.9.0) (2026-10-24)


### Features

* add a read gate for a relation hidden from the caller ([#210](https://github.com/haddowg/json-api/issues/210)) ([80c8e9f](https://github.com/haddowg/json-api/commit/80c8e9f6997ce098b2e39964a0f26121930718fe))
* let a host authorize rendered relation data and flattened writes ([#212](https://github.com/haddowg/json-api/issues/212)) ([bbf979a](https://github.com/haddowg/json-api/commit/bbf979aac8a251cac5360aa31fe4a86532f24448))


### Bug Fixes

* refuse relationship mutations on a read-only relation ([#209](https://github.com/haddowg/json-api/issues/209)) ([4fda0c4](https://github.com/haddowg/json-api/commit/4fda0c46af77b5534c061b53cd62cd7528f4ef75))

## [1.8.1](https://github.com/haddowg/json-api/compare/v1.8.0...v1.8.1) (2026-10-24)


### Bug Fixes

* **openapi:** show a real resource link in the LinkObject example ([14eb462](https://github.com/haddowg/json-api/commit/14eb4623eea51b4c6c3b45daf0a2a7b390aa2ed6))

## [1.8.0](https://github.com/haddowg/json-api/compare/v1.7.0...v1.8.0) (2026-10-24)


### Features

* **openapi:** let a type declare the singular noun generated prose uses ([5d0af7d](https://github.com/haddowg/json-api/commit/5d0af7d4314a5b4710d10bff103d70b343a76a82))


### Bug Fixes

* **openapi:** give each endpoint document its own links with whole-object examples ([5d0af7d](https://github.com/haddowg/json-api/commit/5d0af7d4314a5b4710d10bff103d70b343a76a82))
* **openapi:** give the open Meta and Links components an example ([#206](https://github.com/haddowg/json-api/issues/206)) ([89ec950](https://github.com/haddowg/json-api/commit/89ec950d3551bc7918ef9da943f3b931dde8def7))
* **openapi:** name one resource in the singular and stop restating the schema in prose ([5d0af7d](https://github.com/haddowg/json-api/commit/5d0af7d4314a5b4710d10bff103d70b343a76a82))
* **openapi:** show link and enum examples in tools that ignore siblings of a ref ([5d0af7d](https://github.com/haddowg/json-api/commit/5d0af7d4314a5b4710d10bff103d70b343a76a82))

## [1.7.0](https://github.com/haddowg/json-api/compare/v1.6.0...v1.7.0) (2026-10-24)


### Features

* **openapi:** mark a write-only relation writeOnly in the write bodies ([aea9983](https://github.com/haddowg/json-api/commit/aea9983459a9d717a08bc47a760392c9eaffc303))
* **openapi:** split a pivot's meta.pivot into response and request schemas ([aea9983](https://github.com/haddowg/json-api/commit/aea9983459a9d717a08bc47a760392c9eaffc303))
* resolve a pivot member's readable fields per request ([#203](https://github.com/haddowg/json-api/issues/203)) ([3f5e0ff](https://github.com/haddowg/json-api/commit/3f5e0ffd1609c3a75c00a56a5ab7662ae8143e0f))


### Bug Fixes

* **openapi:** key a relation's paths by its URI field name so links resolve ([aea9983](https://github.com/haddowg/json-api/commit/aea9983459a9d717a08bc47a760392c9eaffc303))

## [1.6.0](https://github.com/haddowg/json-api/compare/v1.5.1...v1.6.0) (2026-10-24)


### Features

* describe atomic results by the atomic endpoint's operation ([af85bbe](https://github.com/haddowg/json-api/commit/af85bbe3c0ebb960612da19abda66cb15fee01cb))
* expose the operations map SpecDescribedByResolver is built from ([af85bbe](https://github.com/haddowg/json-api/commit/af85bbe3c0ebb960612da19abda66cb15fee01cb))
* **openapi:** add the serve-time helpers adapters share ([#197](https://github.com/haddowg/json-api/issues/197)) ([5015d4f](https://github.com/haddowg/json-api/commit/5015d4f52a9d20cab6150403c34f1a7cef436194))
* **openapi:** name the rejected class on a typed serve-artifact exception ([#199](https://github.com/haddowg/json-api/issues/199)) ([bb23a02](https://github.com/haddowg/json-api/commit/bb23a02b03abb0fa04539c489f076d2dfd7a27ac))
* render built links as link objects with an OpenAPI describedby ([#195](https://github.com/haddowg/json-api/issues/195)) ([2cb1324](https://github.com/haddowg/json-api/commit/2cb1324d432e83001aca74ea1c8f6813ca5b425f))


### Bug Fixes

* never reference a document component the projector doesn't define ([af85bbe](https://github.com/haddowg/json-api/commit/af85bbe3c0ebb960612da19abda66cb15fee01cb))

## [1.5.1](https://github.com/haddowg/json-api/compare/v1.5.0...v1.5.1) (2026-10-24)


### Bug Fixes

* apply a nested child's hidden and per-request visibility rules ([6a04259](https://github.com/haddowg/json-api/commit/6a042599d640d9682b115580213a5c1b45f4388d))
* list a nested object's always-rendered children as required on read ([6a04259](https://github.com/haddowg/json-api/commit/6a042599d640d9682b115580213a5c1b45f4388d))

## [1.5.0](https://github.com/haddowg/json-api/compare/v1.4.0...v1.5.0) (2026-10-23)


### Features

* complete withers on the OpenAPI value objects, preserving vendor extensions ([d18a587](https://github.com/haddowg/json-api/commit/d18a587f67f49c3f9ea7bbca93ada52dc29d5a17))
* project each paginator's defaults and page-size cap onto its page schema ([#190](https://github.com/haddowg/json-api/issues/190)) ([97c5748](https://github.com/haddowg/json-api/commit/97c57487f018126e0b80dcdc63147e9f9568a4d4))
* project every enforced constraint into the schema it holds for ([beb59e1](https://github.com/haddowg/json-api/commit/beb59e150ff6ed2b8add13badb4195b58bb7c328))


### Bug Fixes

* don't render a writeOnly() relation in a response ([d18a587](https://github.com/haddowg/json-api/commit/d18a587f67f49c3f9ea7bbca93ada52dc29d5a17))
* project a read attribute as nullable unless a value is guaranteed ([beb59e1](https://github.com/haddowg/json-api/commit/beb59e150ff6ed2b8add13badb4195b58bb7c328))

## [1.4.0](https://github.com/haddowg/json-api/compare/v1.3.0...v1.4.0) (2026-10-23)


### Features

* let an adapter supply a to-one relation's target out of band ([#187](https://github.com/haddowg/json-api/issues/187)) ([80aa5b8](https://github.com/haddowg/json-api/commit/80aa5b83bfcf74ed6eb78fd4a7c0501dbfddc291))
* vendor extensions on OpenAPI operations, path items, parameters and responses ([20bd8ec](https://github.com/haddowg/json-api/commit/20bd8ec6976c99a133f0da0229b6762f1717ae8a))


### Bug Fixes

* reject an unknown include path on an empty collection ([20bd8ec](https://github.com/haddowg/json-api/commit/20bd8ec6976c99a133f0da0229b6762f1717ae8a))

## [1.3.0](https://github.com/haddowg/json-api/compare/v1.2.1...v1.3.0) (2026-10-23)


### Features

* describe every core error code for API consumers ([6b7bc60](https://github.com/haddowg/json-api/commit/6b7bc60340a4ae89d8ce88eb6dd6da9e03646a71))
* describe what an error code means in its projected component ([6b7bc60](https://github.com/haddowg/json-api/commit/6b7bc60340a4ae89d8ce88eb6dd6da9e03646a71))


### Bug Fixes

* reject a JSON array sent for a map-shaped attribute ([#185](https://github.com/haddowg/json-api/issues/185)) ([75f7e16](https://github.com/haddowg/json-api/commit/75f7e168b572eec1f8fb5e4e1596d53605bf7c67))
* report a whole-value schema violation at the exact pointer prefix ([#183](https://github.com/haddowg/json-api/issues/183)) ([b3437a4](https://github.com/haddowg/json-api/commit/b3437a427534684db30dc810432a3db40a84bbcf))

## [1.2.1](https://github.com/haddowg/json-api/compare/v1.2.0...v1.2.1) (2026-10-22)


### Bug Fixes

* answer a scalar request body with 400 instead of a TypeError ([86ce1ef](https://github.com/haddowg/json-api/commit/86ce1ef56815cf81b53ccb777c859e8938b78568))
* render empty maps and empty object members as JSON objects ([86ce1ef](https://github.com/haddowg/json-api/commit/86ce1ef56815cf81b53ccb777c859e8938b78568))
* **validation:** validate documents decoded as objects so {} stays an object ([86ce1ef](https://github.com/haddowg/json-api/commit/86ce1ef56815cf81b53ccb777c859e8938b78568))

## [1.2.0](https://github.com/haddowg/json-api/compare/v1.1.1...v1.2.0) (2026-10-22)


### Features

* catalogue codes for authentication and authorization failures ([e8f785a](https://github.com/haddowg/json-api/commit/e8f785ad9ebcf6d33bac5d3c40ca3d1f369ead9d))
* convert date-time attributes to an output timezone ([#178](https://github.com/haddowg/json-api/issues/178)) ([1e8863f](https://github.com/haddowg/json-api/commit/1e8863f37a910b7236956c59dd7a8e410bd644ef))
* **openapi:** name each page schema's strategy and key roles ([#175](https://github.com/haddowg/json-api/issues/175)) ([5b43b1a](https://github.com/haddowg/json-api/commit/5b43b1a9722103d155bb12720f3901c89a7b8827))


### Bug Fixes

* build pagination links from the configured keys and keep a menu's selection ([#177](https://github.com/haddowg/json-api/issues/177)) ([fdbe02e](https://github.com/haddowg/json-api/commit/fdbe02e0648383e4b2dc6b88574fdd9d906b0f78))
* **openapi:** project a filter's example onto its query parameter ([e8f785a](https://github.com/haddowg/json-api/commit/e8f785ad9ebcf6d33bac5d3c40ca3d1f369ead9d))
* **validation:** accept any URI-reference as a link ([e8f785a](https://github.com/haddowg/json-api/commit/e8f785ad9ebcf6d33bac5d3c40ca3d1f369ead9d))

## [1.1.1](https://github.com/haddowg/json-api/compare/v1.1.0...v1.1.1) (2026-10-22)


### Bug Fixes

* link documents with the mount once when a server is routed under a prefix ([#173](https://github.com/haddowg/json-api/issues/173)) ([f3804a5](https://github.com/haddowg/json-api/commit/f3804a5e070c6e09715212a35d2a053e7cd92363))

## [1.1.0](https://github.com/haddowg/json-api/compare/v1.0.0...v1.1.0) (2026-10-21)


### Features

* **openapi:** assemble the error catalogue from contributed sources ([#168](https://github.com/haddowg/json-api/issues/168)) ([33f9a79](https://github.com/haddowg/json-api/commit/33f9a79d68a87c0fe93786b5a19092e047911b7b))
* **openapi:** catalogue error codes as named schema variants ([#162](https://github.com/haddowg/json-api/issues/162)) ([2fd4015](https://github.com/haddowg/json-api/commit/2fd40152d1ed79ea0f0043b3cc9bdd03c9be89a5))
* **openapi:** declare include and fields on the writes that honour them ([#161](https://github.com/haddowg/json-api/issues/161)) ([c3b0255](https://github.com/haddowg/json-api/commit/c3b0255877819e56d116f13ef6f811ad1a3b19c2))
* **openapi:** expose the type set a server's projection describes ([#158](https://github.com/haddowg/json-api/issues/158)) ([d57eca7](https://github.com/haddowg/json-api/commit/d57eca710bcf670399d9dc466bf0ead873d76b3d))
* **openapi:** floor an underivable filter value at string ([#169](https://github.com/haddowg/json-api/issues/169)) ([5d82857](https://github.com/haddowg/json-api/commit/5d82857e554af9996a1a9e148e0e8c5ad0d08abd))
* **openapi:** share error responses and narrow them per status ([#170](https://github.com/haddowg/json-api/issues/170)) ([adbd13d](https://github.com/haddowg/json-api/commit/adbd13ddd6f6a37530e2cbd0fbd7c2efed9d00c9))
* **openapi:** stamp a generator contract on every projected document ([#159](https://github.com/haddowg/json-api/issues/159)) ([7c24e9a](https://github.com/haddowg/json-api/commit/7c24e9ab862ceeebb5b08a21c85e5f48aa1b0f83))
* **openapi:** type a filter value from the field it targets ([#166](https://github.com/haddowg/json-api/issues/166)) ([432f26a](https://github.com/haddowg/json-api/commit/432f26a043e76175d5f981b7a6756b5345226ae4))


### Bug Fixes

* **openapi:** describe only what the server actually serves ([#163](https://github.com/haddowg/json-api/issues/163)) ([c579db8](https://github.com/haddowg/json-api/commit/c579db8b5d8a7d63be3ceb3fe5f9660e68fe99ab))
* **openapi:** emit a temporal format keyword only when the field writes RFC 3339 ([#160](https://github.com/haddowg/json-api/issues/160)) ([ad8990b](https://github.com/haddowg/json-api/commit/ad8990bbbfef848c08e2ee7e5cffac89b4a3f21e))
* **openapi:** release-scope the generator contract, drop x-error-context ([#165](https://github.com/haddowg/json-api/issues/165)) ([67fc1fd](https://github.com/haddowg/json-api/commit/67fc1fd73b8185ed18f0119956a3f971ca308cb4))


### Miscellaneous Chores

* add openapi and atomic-operations to composer keywords ([#156](https://github.com/haddowg/json-api/issues/156)) ([39208da](https://github.com/haddowg/json-api/commit/39208da3c71b54decd4e044ca8131cb0a01fbbbe))
* tag releases as v-prefixed versions for Packagist ([#154](https://github.com/haddowg/json-api/issues/154)) ([47de1fe](https://github.com/haddowg/json-api/commit/47de1fe54ec1950df14f6a1b18421248ffd532e9))

## 1.0.0 (2026-07-13)


### ⚠ BREAKING CHANGES

* `Relation::make()` returns a relation builder, not the value object; `RelationInterface` no longer declares `withoutPagination()` or `canEagerLoad()`; `AbstractField` / `AbstractRelation` are removed (extend `AbstractFieldBuilder` / `AbstractRelationBuilder`).
* `Filter::make()` returns a filter builder, not the value object; the fluent withers live on the builder. Code that reads a resource's or relation's filters must call `allFilters()` rather than the raw `filters()` list.
* `when()` / `onCreate()` / `onUpdate()` closures on these types now receive the builder (e.g. `\Closure(Integer $field)` -> `\Closure(IntegerBuilder $field)`); `AbstractAttribute` is removed (extend `AbstractFieldBuilder`).
* the `when()` / `onCreate()` / `onUpdate()` closures now receive the field builder, not the value object, so a closure type hint changes from e.g. `\Closure(Str $field)` to `\Closure(StrBuilder $field)`. Code that consumes a resource's fields must read them through `allFields()` rather than the raw `fields()` declaration list.
* render relationship endpoints as linkage-only (no compound included) ([#113](https://github.com/haddowg/json-api/issues/113))
* negotiate profiles via Accept only, not the query parameter ([#109](https://github.com/haddowg/json-api/issues/109))
* **openapi:** project the cursor paginator's real page[after]/page[before] params ([#105](https://github.com/haddowg/json-api/issues/105))
* **openapi:** declare a custom action's success-output mode ([#103](https://github.com/haddowg/json-api/issues/103))
* **openapi:** type the pivot linkage meta in the projection ([#101](https://github.com/haddowg/json-api/issues/101))
* **openapi:** derive auth statuses from effective security and support public operation overrides ([#99](https://github.com/haddowg/json-api/issues/99))
* **openapi:** align the projected document with the served runtime ([#98](https://github.com/haddowg/json-api/issues/98))
* generate and allow overriding a description on every OpenAPI element ([#89](https://github.com/haddowg/json-api/issues/89))
* advertise a type's id pattern on the OpenAPI {id} parameter ([#87](https://github.com/haddowg/json-api/issues/87))
* require the related resource type on every relationship ([#84](https://github.com/haddowg/json-api/issues/84))
* build absolute links from the request origin by default ([#82](https://github.com/haddowg/json-api/issues/82))
* align the public API surface for the 1.0 freeze ([#75](https://github.com/haddowg/json-api/issues/75))
* add a parent-aware identifier-meta hook to relations ([#74](https://github.com/haddowg/json-api/issues/74))
* reject unknown sparse-fieldset members under the strict gate ([#68](https://github.com/haddowg/json-api/issues/68))
* make field visibility, writability and relationship authz request-aware ([#67](https://github.com/haddowg/json-api/issues/67))
* FieldInterface gains getDescription(), hasExample() and getExample().
* opt-in counting and pagination as the single source of truth ([#61](https://github.com/haddowg/json-api/issues/61))
* make relationship linkage data lazy by default, per relation type ([#60](https://github.com/haddowg/json-api/issues/60))
* rename relationship linkage methods to data ([#59](https://github.com/haddowg/json-api/issues/59))
* gate ?withCount behind a Relationship Counts profile ([#58](https://github.com/haddowg/json-api/issues/58))
* type custom constraints, remove the Custom escape hatch ([#29](https://github.com/haddowg/json-api/issues/29))
* drop the Timezone date constraint ([#27](https://github.com/haddowg/json-api/issues/27))
* pagination window seam, composite sort execution, and filter-key error ([#22](https://github.com/haddowg/json-api/issues/22))
* name all public interfaces with the Interface suffix ([#15](https://github.com/haddowg/json-api/issues/15))
* ship the documentation set and refine the public serializer/resource API ([#12](https://github.com/haddowg/json-api/issues/12))

### Features

* a per-operation serving hook, relation-scoped querying, and writable pivot fields ([#44](https://github.com/haddowg/json-api/issues/44)) ([4a0e380](https://github.com/haddowg/json-api/commit/4a0e380d8f5646cebfa0a5ceeadae3fda56e27e7))
* add a client-selectable pagination strategy menu ([#143](https://github.com/haddowg/json-api/issues/143)) ([845be93](https://github.com/haddowg/json-api/commit/845be931a579eea656b228723006b0c6a6158eaf))
* add a first-class custom-action operation ([#62](https://github.com/haddowg/json-api/issues/62)) ([7856fec](https://github.com/haddowg/json-api/commit/7856fec4a2c486dc07223b7e6da0294ddbc382b4))
* add a parent-aware identifier-meta hook to relations ([#74](https://github.com/haddowg/json-api/issues/74)) ([a9060cc](https://github.com/haddowg/json-api/commit/a9060cc9070b863cbee173efdd1f58eac9cf7970))
* add a per-page shorthand for resource pagination ([#86](https://github.com/haddowg/json-api/issues/86)) ([faf0bba](https://github.com/haddowg/json-api/commit/faf0bbaa296d2de6f636a9335ed09c583b5c49fa))
* add a resource-object link contributor seam ([#88](https://github.com/haddowg/json-api/issues/88)) ([78e0050](https://github.com/haddowg/json-api/commit/78e0050e3247cef7adca313017286e0ae18b4d70))
* add a when() field builder for conditional constraints ([#28](https://github.com/haddowg/json-api/issues/28)) ([4e0f936](https://github.com/haddowg/json-api/commit/4e0f93673d832764120ae032c4e4209d37c4e99d))
* add a worked music-catalog example and a hasResourceFor presence check ([#41](https://github.com/haddowg/json-api/issues/41)) ([d57481b](https://github.com/haddowg/json-api/commit/d57481b00b674e8352d937a39193ab981295afeb))
* add an intent-named convenience filter library ([#65](https://github.com/haddowg/json-api/issues/65)) ([a4ebe64](https://github.com/haddowg/json-api/commit/a4ebe64e31a21b83929cad6158bd85ed2fa33630))
* add Atomic Operations extension support ([#80](https://github.com/haddowg/json-api/issues/80)) ([e4ec54b](https://github.com/haddowg/json-api/commit/e4ec54b9a9ced8f630f0e7ae7da7b26c7163f601))
* add WhereAll/WhereAny filter groups and Where::fixed() ([#142](https://github.com/haddowg/json-api/issues/142)) ([13cf9a1](https://github.com/haddowg/json-api/commit/13cf9a1ce8f61fa649435c753db77e8df8e8e89a))
* advertise a linkage page's profile via IdentifierResponse::withPage ([#137](https://github.com/haddowg/json-api/issues/137)) ([78c4a30](https://github.com/haddowg/json-api/commit/78c4a30633cf872a9954ba5d5743dd42e3b7335e))
* advertise a type's id pattern on the OpenAPI {id} parameter ([#87](https://github.com/haddowg/json-api/issues/87)) ([6cff535](https://github.com/haddowg/json-api/commit/6cff535590976935f2df8ade48f70ae71fae5ecc))
* advertise applied extensions in jsonapi.ext ([#114](https://github.com/haddowg/json-api/issues/114)) ([00ac4b2](https://github.com/haddowg/json-api/commit/00ac4b207a603d75918dc9ec5bb64d71fd78788c))
* advertise profiles activated by a nested render ([#144](https://github.com/haddowg/json-api/issues/144)) ([45295b9](https://github.com/haddowg/json-api/commit/45295b923d22dc176a533e3c8f68f278f9562f89))
* async response affordances (202 Accepted / 303 See Other) ([#125](https://github.com/haddowg/json-api/issues/125)) ([f9c26e9](https://github.com/haddowg/json-api/commit/f9c26e9d3317fd2a6d31f1ab398149df2ed7c242))
* authorize a relationship independently of its parent ([#100](https://github.com/haddowg/json-api/issues/100)) ([bdca949](https://github.com/haddowg/json-api/commit/bdca9496f18313ab0afdc6b8a2e9e6077b154844))
* build absolute links from the request origin by default ([#82](https://github.com/haddowg/json-api/issues/82)) ([d5d71f3](https://github.com/haddowg/json-api/commit/d5d71f35ffb6d3e5dba4af1b6beb590551912293))
* compose a resource from independent capabilities with relationships and polymorphism ([#39](https://github.com/haddowg/json-api/issues/39)) ([f92c9ea](https://github.com/haddowg/json-api/commit/f92c9ea3220aed1b5590e7b75edea271c3ef4f07))
* composition combinators Sequentially and AtLeastOneOf ([#30](https://github.com/haddowg/json-api/issues/30)) ([51af9af](https://github.com/haddowg/json-api/commit/51af9af2284203007d0c0c7cc66cbfc44448778f))
* constraints self-describe their JSON Schema via ProvidesJsonSchema ([#123](https://github.com/haddowg/json-api/issues/123)) ([11bdab8](https://github.com/haddowg/json-api/commit/11bdab8939f20ee81cb0949b9ab53860eeb56c88))
* core SchemaValueValidator for opis value validation ([#131](https://github.com/haddowg/json-api/issues/131)) ([f89aa55](https://github.com/haddowg/json-api/commit/f89aa550fe0fdd69c37c126d8e8719df8915415c))
* cross-field comparison constraint CompareField ([#31](https://github.com/haddowg/json-api/issues/31)) ([fc57f57](https://github.com/haddowg/json-api/commit/fc57f57349d758bf52b958e0948636a3e83da7b0))
* cursor pagination and constrained-existence relationship filtering ([#47](https://github.com/haddowg/json-api/issues/47)) ([9a8d1a3](https://github.com/haddowg/json-api/commit/9a8d1a30203de4e786b45ba6f2f38d7e7a573e76))
* custom resource-id encoding and an explicit id-sourcing model ([#43](https://github.com/haddowg/json-api/issues/43)) ([e1a1c54](https://github.com/haddowg/json-api/commit/e1a1c54319530f5a1dc88d9e00740601f9292054))
* default sort, a page-size cap, and compound-document include safeguards ([#42](https://github.com/haddowg/json-api/issues/42)) ([8e6d895](https://github.com/haddowg/json-api/commit/8e6d8950be1bd2c4eb2a473c1d0a8cef878e361f))
* document the Atomic Operations endpoint in the OpenAPI spec ([#81](https://github.com/haddowg/json-api/issues/81)) ([c819130](https://github.com/haddowg/json-api/commit/c81913095086d948e8d2a7838a5bc030823300cc))
* drop the Timezone date constraint ([#27](https://github.com/haddowg/json-api/issues/27)) ([4ef9872](https://github.com/haddowg/json-api/commit/4ef9872eb9dfb38813ef0ae5bd41bd103c307c02))
* execute relationship-existence filters in ArrayFilterHandler ([#37](https://github.com/haddowg/json-api/issues/37)) ([aafe51f](https://github.com/haddowg/json-api/commit/aafe51f651d7374fc0f28091a0319feb53df1971))
* expose related-value resolution for related endpoints ([#34](https://github.com/haddowg/json-api/issues/34)) ([a904182](https://github.com/haddowg/json-api/commit/a904182733268154f02ffdb9dcba793e7b1e2039))
* expose the field value cast as a public castWireValue API ([#134](https://github.com/haddowg/json-api/issues/134)) ([77e1880](https://github.com/haddowg/json-api/commit/77e188076e70b5c60b70e2c1a47458b3cdedf3db))
* **filter:** add overridable default values to value-carrying filters ([#23](https://github.com/haddowg/json-api/issues/23)) ([2803177](https://github.com/haddowg/json-api/commit/28031773c3d1ec1756ea4be364fd723b096fda95))
* filters describe their own OpenAPI query parameter via DescribesQueryParameter ([#124](https://github.com/haddowg/json-api/issues/124)) ([894d80c](https://github.com/haddowg/json-api/commit/894d80c0b49ebb199c978850d9eab051a7c6557f))
* fluent schema layer (resources, fields, constraints, filters, sorts) and the Server config root ([#11](https://github.com/haddowg/json-api/issues/11)) ([1ecfdf9](https://github.com/haddowg/json-api/commit/1ecfdf9d458c5ca5da39d2eadbd8bd284821e495))
* gate ?withCount behind a Relationship Counts profile ([#58](https://github.com/haddowg/json-api/issues/58)) ([8ff145c](https://github.com/haddowg/json-api/commit/8ff145c6e29ba728d717e787d98c10821963f9ce))
* generate and allow overriding a description on every OpenAPI element ([#89](https://github.com/haddowg/json-api/issues/89)) ([87163d0](https://github.com/haddowg/json-api/commit/87163d0778bf2cd457dae611b1bfc9e8a6f5e3cf))
* hoist the keyset cursor execution machinery into core ([#136](https://github.com/haddowg/json-api/issues/136)) ([f019a95](https://github.com/haddowg/json-api/commit/f019a9541c04e28d193cca4a3aceaf5fa0130503))
* JSON:API 1.1 server-side core (requests, serialization, responses, operations) ([#7](https://github.com/haddowg/json-api/issues/7)) ([747521c](https://github.com/haddowg/json-api/commit/747521cc0d5ac5004795889d1771b5ff1f708db5))
* let ArrayList declare a typed element, defaulting to string ([#120](https://github.com/haddowg/json-api/issues/120)) ([22f5b32](https://github.com/haddowg/json-api/commit/22f5b32f10d39c1311f85c7c801200924bf4e0e0))
* let custom filters and sorts run on the reference handlers ([#66](https://github.com/haddowg/json-api/issues/66)) ([1626d08](https://github.com/haddowg/json-api/commit/1626d089beffd185cf2395f6fe73f007206eed25))
* let UnsupportedFilter/UnsupportedSort carry a remediation hint ([#122](https://github.com/haddowg/json-api/issues/122)) ([729e6ed](https://github.com/haddowg/json-api/commit/729e6edfc7956048e0a0f00780bf1d35dfcb3f5c))
* load-aware relationship linkage via linkageOnlyWhenLoaded ([#33](https://github.com/haddowg/json-api/issues/33)) ([88c0537](https://github.com/haddowg/json-api/commit/88c0537cae9a3d04e82bff79303ce2c0d24b11b3))
* localizable, overridable error catalogue via a message resolver ([#141](https://github.com/haddowg/json-api/issues/141)) ([3feadd3](https://github.com/haddowg/json-api/commit/3feadd310cb330e4660b02453498af871b0327d7))
* make field visibility, writability and relationship authz request-aware ([#67](https://github.com/haddowg/json-api/issues/67)) ([bfa7afd](https://github.com/haddowg/json-api/commit/bfa7afd48b819d3405d5dd4d01368cd8dcbb73e9))
* make relationship linkage data lazy by default, per relation type ([#60](https://github.com/haddowg/json-api/issues/60)) ([f73e935](https://github.com/haddowg/json-api/commit/f73e93576dae1afa2c5cc8067894e241ba0bd5f3))
* make the OpenAPI projection registration-aware ([#145](https://github.com/haddowg/json-api/issues/145)) ([bf315a1](https://github.com/haddowg/json-api/commit/bf315a12a84271b4ede5184b5e77195cf8a850d6))
* make the top-level describedby link first-class ([#118](https://github.com/haddowg/json-api/issues/118)) ([3451318](https://github.com/haddowg/json-api/commit/34513181f42f859408968e72984f030a20dcc1d3))
* **middleware:** enforce request top-level members at the edge ([#18](https://github.com/haddowg/json-api/issues/18)) ([d7b1d9c](https://github.com/haddowg/json-api/commit/d7b1d9c803d8d7fa47ef9db6b5ef089edb1b7cbf))
* Obj typed-object field via a self-describing schema seam ([#128](https://github.com/haddowg/json-api/issues/128)) ([1b51c71](https://github.com/haddowg/json-api/commit/1b51c71765ab04f3f0d7980c02dd7fa12ec46eb6))
* OneOf discriminated-union field ([#129](https://github.com/haddowg/json-api/issues/129)) ([ed9de8d](https://github.com/haddowg/json-api/commit/ed9de8d8bb870836cb31f07f567c6d538eaca0b4))
* **openapi:** advertise a parameter's required profile via x-profile ([#102](https://github.com/haddowg/json-api/issues/102)) ([8f10107](https://github.com/haddowg/json-api/commit/8f10107edc939d80fae95bfb25cc24fdd9e75d2c))
* **openapi:** declare a custom action's success-output mode ([#103](https://github.com/haddowg/json-api/issues/103)) ([9a12037](https://github.com/haddowg/json-api/commit/9a12037a8e3a11d3bb5473297d78b22f1dd3d68b))
* **openapi:** derive auth statuses from effective security and support public operation overrides ([#99](https://github.com/haddowg/json-api/issues/99)) ([1291067](https://github.com/haddowg/json-api/commit/129106729df7c9506ef16efb3ef734d9183aed24))
* **openapi:** enumerate fieldset members and share links/meta components ([#115](https://github.com/haddowg/json-api/issues/115)) ([884d502](https://github.com/haddowg/json-api/commit/884d5022d7b6db1da75608816294507d82704b7b))
* **openapi:** give custom actions a generated summary/description default ([#108](https://github.com/haddowg/json-api/issues/108)) ([3954bc2](https://github.com/haddowg/json-api/commit/3954bc2cb3ed2860a1e2e82cef7242a750cabd9d))
* **openapi:** mark conditionally-present read attributes optional ([#119](https://github.com/haddowg/json-api/issues/119)) ([1bad0f1](https://github.com/haddowg/json-api/commit/1bad0f180e883e135ade2c784036bdf30ecd9c3e))
* **openapi:** type the pivot linkage meta in the projection ([#101](https://github.com/haddowg/json-api/issues/101)) ([6a80a3f](https://github.com/haddowg/json-api/commit/6a80a3fcdcc23c9e0ada014665222c291262eb38))
* **openapi:** type the write-request relationships per settable relation ([#112](https://github.com/haddowg/json-api/issues/112)) ([768e9ac](https://github.com/haddowg/json-api/commit/768e9ac7adc66c853b9cb021064aff1db180be9f))
* opt-in counting and pagination as the single source of truth ([#61](https://github.com/haddowg/json-api/issues/61)) ([b31ede7](https://github.com/haddowg/json-api/commit/b31ede744c59cbfb0eea2d6ba877d0f60ac51810))
* optional JSON Schema validation of request/response documents ([#10](https://github.com/haddowg/json-api/issues/10)) ([45af4c4](https://github.com/haddowg/json-api/commit/45af4c4bf67077ef2d05db50daa091c0a1784722))
* pagination window seam, composite sort execution, and filter-key error ([#22](https://github.com/haddowg/json-api/issues/22)) ([c5250d5](https://github.com/haddowg/json-api/commit/c5250d5ebd808fb2b1af49c130dea50c748e032a))
* per-operation OpenAPI response declarations ([#139](https://github.com/haddowg/json-api/issues/139)) ([973ad10](https://github.com/haddowg/json-api/commit/973ad1087c169fa0ea4b30eb295f793813d20331))
* profile infrastructure and a Paginator/Page rewrite ([#8](https://github.com/haddowg/json-api/issues/8)) ([f04dfc0](https://github.com/haddowg/json-api/commit/f04dfc0a993a6d9aea468bdd02cf7b1b7085b381))
* project OpenAPI 3.1 documents from JSON:API metadata ([#63](https://github.com/haddowg/json-api/issues/63)) ([d3691f3](https://github.com/haddowg/json-api/commit/d3691f369a0bfffda2e08f5c85cc988058fcd796))
* PSR-15 middleware suite for the JSON:API request lifecycle ([#9](https://github.com/haddowg/json-api/issues/9)) ([1c58569](https://github.com/haddowg/json-api/commit/1c58569282cf8a730ee1e54d15404b468a532a4a))
* reject unknown sparse-fieldset members under the strict gate ([#68](https://github.com/haddowg/json-api/issues/68)) ([7f71416](https://github.com/haddowg/json-api/commit/7f71416fb9a6ca88742b17f4a469532162552c62))
* relationship counts, the relationship-queries profile, and stricter query handling ([#46](https://github.com/haddowg/json-api/issues/46)) ([3aa606b](https://github.com/haddowg/json-api/commit/3aa606b71a59bf83dbc10c37f5aa176b0b79bec2))
* relationship-endpoint hydration with mutability gates ([#36](https://github.com/haddowg/json-api/issues/36)) ([abc4ee8](https://github.com/haddowg/json-api/commit/abc4ee8f15cc10e3d90bcf6ca390bf09db3d4260))
* render relationship self/related links by convention ([#32](https://github.com/haddowg/json-api/issues/32)) ([3d9896c](https://github.com/haddowg/json-api/commit/3d9896c9efc6a2c1d8b105f1fec237126a278d2d))
* require the related resource type on every relationship ([#84](https://github.com/haddowg/json-api/issues/84)) ([7bc3252](https://github.com/haddowg/json-api/commit/7bc3252a1b4f8bbc76e27c663581833e2d4ff977))
* resolve registry instances through an injectable container ([#20](https://github.com/haddowg/json-api/issues/20)) ([96a6d49](https://github.com/haddowg/json-api/commit/96a6d498b9a9470444ca1cce1336a0685cc4fc2a))
* **response:** add a meta getter and a merge wither to AbstractResponse ([#117](https://github.com/haddowg/json-api/issues/117)) ([8c6d6ea](https://github.com/haddowg/json-api/commit/8c6d6ea4fb7da6e253aca16209b922cb5355bf6e))
* self links by convention and declarable filter value constraints ([#45](https://github.com/haddowg/json-api/issues/45)) ([5b494f7](https://github.com/haddowg/json-api/commit/5b494f7416fde89bc99529e73019dc5fa470b1bf))
* serialize document top-level members in a canonical order ([#64](https://github.com/haddowg/json-api/issues/64)) ([0e08c85](https://github.com/haddowg/json-api/commit/0e08c85731570d273579e30dd36498f10fbcea38))
* **serializer:** expose TransformerTrait as a composable public trait ([#19](https://github.com/haddowg/json-api/issues/19)) ([e26cf75](https://github.com/haddowg/json-api/commit/e26cf757a1a1f698daacf1d172815c0be9ae8ee8))
* settable response status and a No Content response shape ([#26](https://github.com/haddowg/json-api/issues/26)) ([a808332](https://github.com/haddowg/json-api/commit/a8083325bf976b7ea6360d34c66080f69e131b4f))
* Shape composite-schema constraint ([#130](https://github.com/haddowg/json-api/issues/130)) ([dabee9e](https://github.com/haddowg/json-api/commit/dabee9e571f1120dbe2210571a5a52c1cd08e7f9))
* singular filters and the v1 public-surface hardening ([#40](https://github.com/haddowg/json-api/issues/40)) ([ec32e4b](https://github.com/haddowg/json-api/commit/ec32e4b17250758d508762cc491e979020e80f22))
* sparse-by-default fields (opt-in via fields[type]) ([#126](https://github.com/haddowg/json-api/issues/126)) ([93735d6](https://github.com/haddowg/json-api/commit/93735d6f8469e1a9210d05dec79e7e4bb2fef95c))
* split field builders from the readonly value objects they build ([#146](https://github.com/haddowg/json-api/issues/146)) ([8228497](https://github.com/haddowg/json-api/commit/82284979838e68c4fa2650b2ded85efd1f66ab39))
* type custom constraints, remove the Custom escape hatch ([#29](https://github.com/haddowg/json-api/issues/29)) ([5180582](https://github.com/haddowg/json-api/commit/5180582eacecced84f994c15688ce25ebbfd5622))


### Bug Fixes

* bind a to-one's serializer even when the related value is null ([#35](https://github.com/haddowg/json-api/issues/35)) ([e656ecc](https://github.com/haddowg/json-api/commit/e656ecc80633330b20f16439c370c0fbb840b646))
* error-document status reflects a uniform error set ([#25](https://github.com/haddowg/json-api/issues/25)) ([4306600](https://github.com/haddowg/json-api/commit/43066006cdcd8936e1ce63116d6e71acb8e21e89))
* negotiate profiles via Accept only, not the query parameter ([#109](https://github.com/haddowg/json-api/issues/109)) ([783148c](https://github.com/haddowg/json-api/commit/783148c9cb4075fb033b25261e19056c20940340))
* nullable Shape combinators must admit null in the projected schema ([#132](https://github.com/haddowg/json-api/issues/132)) ([4642f95](https://github.com/haddowg/json-api/commit/4642f95c1479afffb1bfcb3443b386f0b9825c31))
* **openapi:** advertise 401 on the atomic operation from its effective security ([#106](https://github.com/haddowg/json-api/issues/106)) ([2cc99e1](https://github.com/haddowg/json-api/commit/2cc99e12b5b86cf8e19e122893599b452d47da5d))
* **openapi:** align the generated schema with real responses ([#90](https://github.com/haddowg/json-api/issues/90)) ([bff8915](https://github.com/haddowg/json-api/commit/bff89159e0b6b663f01deaf2c25a79db8c28e4b4))
* **openapi:** align the projected document with the served runtime ([#98](https://github.com/haddowg/json-api/issues/98)) ([22541c5](https://github.com/haddowg/json-api/commit/22541c565dead1e30266ff658c00f1ddddde829e))
* **openapi:** correct the unknown-sort error title typo and message punctuation ([#104](https://github.com/haddowg/json-api/issues/104)) ([d10e11a](https://github.com/haddowg/json-api/commit/d10e11a84764bf8b9375c4058a30a469cd30b3fe))
* **openapi:** gate write components on the operation allow-list ([#111](https://github.com/haddowg/json-api/issues/111)) ([67b5ba3](https://github.com/haddowg/json-api/commit/67b5ba39c044c76e970ecd3f53a1febc0b6a5eb7))
* **openapi:** mark read-only pivot fields readOnly and required pivot fields required ([#107](https://github.com/haddowg/json-api/issues/107)) ([93be08a](https://github.com/haddowg/json-api/commit/93be08ac10e9b8027345c6e0ef0f670cb3abfe1a))
* **openapi:** model atomic id/lid exclusivity as a titled oneOf ([#92](https://github.com/haddowg/json-api/issues/92)) ([e7c0760](https://github.com/haddowg/json-api/commit/e7c07605e5dbcdaf0ac4c152a8eac685137e4d09))
* **openapi:** project filter, sort and page on the to-many relationship endpoint ([#96](https://github.com/haddowg/json-api/issues/96)) ([9c6b6a3](https://github.com/haddowg/json-api/commit/9c6b6a3f61a23d9034b4136e9f9e5888d1dda99d))
* **openapi:** project read/create/update attributes in their own context ([#94](https://github.com/haddowg/json-api/issues/94)) ([d438049](https://github.com/haddowg/json-api/commit/d438049d940f40a494964db2c3a3a05d60c557a0))
* **openapi:** project the cursor paginator's real page[after]/page[before] params ([#105](https://github.com/haddowg/json-api/issues/105)) ([0363915](https://github.com/haddowg/json-api/commit/03639158e749a41865ad0b53b148021404de64b9))
* **openapi:** project the merged filter/sort vocabulary on related/relationship endpoints ([#95](https://github.com/haddowg/json-api/issues/95)) ([5ecab3b](https://github.com/haddowg/json-api/commit/5ecab3b203af254488369cd535e3fb43af166d48))
* **openapi:** share one attributes component per shape and exclude atomic id+lid ([#91](https://github.com/haddowg/json-api/issues/91)) ([ebdd14c](https://github.com/haddowg/json-api/commit/ebdd14c605c7acc4cb102ff810b4c94f85c10b53))
* **openapi:** split atomic write into discrete add and update schemas ([#93](https://github.com/haddowg/json-api/issues/93)) ([3e935af](https://github.com/haddowg/json-api/commit/3e935aff9134b98a28e4ebb7938822e3298eb674))
* **openapi:** take no query parameters on a polymorphic to-many relationship endpoint ([#97](https://github.com/haddowg/json-api/issues/97)) ([d9a8403](https://github.com/haddowg/json-api/commit/d9a84034f9ba6ea6b131633fcb7025ee8f81e509))
* reject a local id (lid) outside an Atomic Operations batch ([#110](https://github.com/haddowg/json-api/issues/110)) ([fa67fbb](https://github.com/haddowg/json-api/commit/fa67fbb2c8244cea3ef43a560e7dc11758570e8a))
* render relationship endpoints as linkage-only (no compound included) ([#113](https://github.com/haddowg/json-api/issues/113)) ([64978ab](https://github.com/haddowg/json-api/commit/64978ab41c4bfab70980a623444db00dbb374d5a))
* **request:** invalidate parsed extensions cache when headers change ([#14](https://github.com/haddowg/json-api/issues/14)) ([bfe8a72](https://github.com/haddowg/json-api/commit/bfe8a728e3c5b2c6f61efc76ee38d3212c1757eb))
* witness-contract fixes from the Laravel integration ([#127](https://github.com/haddowg/json-api/issues/127)) ([d59cd71](https://github.com/haddowg/json-api/commit/d59cd71dcd39c30ecb972ae25dde89b08f50ed4e))


### Miscellaneous Chores

* bootstrap repository tooling and scaffolding ([#5](https://github.com/haddowg/json-api/issues/5)) ([fde36c6](https://github.com/haddowg/json-api/commit/fde36c6e86b64bd6de34d8b7c14031eb0721e627))
* build the docs with mkdocs --strict as a pre-commit hook ([#77](https://github.com/haddowg/json-api/issues/77)) ([0f621b2](https://github.com/haddowg/json-api/commit/0f621b215f574808c25aa97f20ef29e7d58ce085))
* exclude non-runtime files from the Composer dist archive ([#152](https://github.com/haddowg/json-api/issues/152)) ([c13e502](https://github.com/haddowg/json-api/commit/c13e502d2b7c8cd6230d6ffa9bfbc59240afc78f))
* raise PHPStan memory limit to 1G ([#17](https://github.com/haddowg/json-api/issues/17)) ([913fe64](https://github.com/haddowg/json-api/commit/913fe64b443a8210039f8d67a8e8adcae72c3c97))
* release 1.0.0 ([#153](https://github.com/haddowg/json-api/issues/153)) ([1e8de0c](https://github.com/haddowg/json-api/commit/1e8de0cf6230d775313492a856463f4411f8c7f1))
* remove planning artifacts and prepare docs for release ([#151](https://github.com/haddowg/json-api/issues/151)) ([d84e5f0](https://github.com/haddowg/json-api/commit/d84e5f0c6cb227f9ffc9e87aeea518c893924a60))
* untrack __pycache__ and gitignore it ([#135](https://github.com/haddowg/json-api/issues/135)) ([ad74c09](https://github.com/haddowg/json-api/commit/ad74c091a558acae0fc25d7d17b28d4cdd26f9f4))


### Code Refactoring

* align the public API surface for the 1.0 freeze ([#75](https://github.com/haddowg/json-api/issues/75)) ([76cfa7c](https://github.com/haddowg/json-api/commit/76cfa7ca22b2536e123bd8115e183b6e9a170cb0))
* name all public interfaces with the Interface suffix ([#15](https://github.com/haddowg/json-api/issues/15)) ([7475a76](https://github.com/haddowg/json-api/commit/7475a761f8498ce21d5f118918d49e53a6f76a17))
* rename relationship linkage methods to data ([#59](https://github.com/haddowg/json-api/issues/59)) ([177f353](https://github.com/haddowg/json-api/commit/177f35328a81999c5cae9594ad4a1c9169c82f7c))
* ship the documentation set and refine the public serializer/resource API ([#12](https://github.com/haddowg/json-api/issues/12)) ([0f271f3](https://github.com/haddowg/json-api/commit/0f271f315128b924e97fe54fe139f0ccc9b151c2))
* split filter builders from their readonly value objects ([#148](https://github.com/haddowg/json-api/issues/148)) ([b625122](https://github.com/haddowg/json-api/commit/b62512217e16a6282d573839a31398968d231e54))
* split relation builders from their readonly value objects ([#149](https://github.com/haddowg/json-api/issues/149)) ([0fe41c5](https://github.com/haddowg/json-api/commit/0fe41c54c345f33384d732993f732f5c2a62642d))
* split remaining attributes into builders and value objects ([#147](https://github.com/haddowg/json-api/issues/147)) ([03c541f](https://github.com/haddowg/json-api/commit/03c541f46f7c235bcc04cecb53dd290164dfc87e))
