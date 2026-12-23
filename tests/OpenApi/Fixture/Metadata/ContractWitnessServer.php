<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\Exception\ErrorScope;
use haddowg\JsonApi\Exception\ScopedErrorSource;
use haddowg\JsonApi\OpenApi\Contact;
use haddowg\JsonApi\OpenApi\ExternalDocumentation;
use haddowg\JsonApi\OpenApi\Header;
use haddowg\JsonApi\OpenApi\License;
use haddowg\JsonApi\OpenApi\Metadata\Accepted;
use haddowg\JsonApi\OpenApi\Metadata\AcceptedBody;
use haddowg\JsonApi\OpenApi\Metadata\ActionCreated;
use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionResource;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\OpenApi\Metadata\Ok;
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RawResult;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\OAuthFlow;
use haddowg\JsonApi\OpenApi\OAuthFlows;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SecurityRequirement;
use haddowg\JsonApi\OpenApi\SecurityScheme;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\OpenApi\Tag;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\Email;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Ip;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\ObjBuilder;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Slug;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Field\UnionBuilder;
use haddowg\JsonApi\Resource\Field\Url;
use haddowg\JsonApi\Resource\Filter\Boolean as BooleanFilter;
use haddowg\JsonApi\Resource\Filter\Contains;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\FilterFamily;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\GreaterThan;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAll;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Filter\WhereNotIn;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Link\ActionLink;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortFamily;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApi\Scope\OperationScopeResolverInterface;
use haddowg\JsonApi\Scope\ScopeTableBuilder;
use haddowg\JsonApi\Tests\Exception\Fixture\ArticleLocked;
use haddowg\JsonApi\Tests\Exception\Fixture\PaymentRequired;
use haddowg\JsonApi\Tests\Exception\Fixture\SubscriptionExpired;
use haddowg\JsonApi\Tests\OpenApi\Fixture\ArticleImportRow;
use haddowg\JsonApi\Tests\OpenApi\Fixture\ArticleSummary;
use haddowg\JsonApi\Tests\OpenApi\Fixture\CommaListFilter;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Keywords;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Priority;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use haddowg\JsonApi\Tests\OpenApi\Fixture\TypedRequestMetaTypes;

/**
 * The server behind the **contract witness** — the one document
 * {@see \haddowg\JsonApi\Tests\OpenApi\ContractWitnessTest} projects and compares against a
 * committed artifact, so a projector change that moves the emitted structure cannot land
 * without a decision about {@see \haddowg\JsonApi\OpenApi\GeneratorContract::CONTRACT}.
 *
 * It is deliberately maximal rather than realistic: every branch it reaches is a branch a
 * change can be caught in, and a branch it misses is one that moves the document silently.
 * It covers the field vocabulary (scalars, formats, nested maps/objects, a discriminated
 * union, both enum backing types), all three client-id policies, a read-only type whose
 * relation is nonetheless mutable, a standalone type with no field inventory, an
 * unregistered linkage-only related type, every relation shape (to-one, to-many,
 * pivot-backed, polymorphic over several types and over one, endpoint-suppressed,
 * mutation-locked, write-only, served under a renamed URI segment), the filter/sort/pagination vocabulary (a page strategy, a cursor, a
 * menu of both, and an unpaginated collection), custom actions in each input mode and
 * scope, non-default success responses, raw action responses beside and instead of a
 * JSON:API one, both registered profiles, the Atomic
 * Operations extension, operation scopes under an oauth2 scheme, and described link
 * objects (a document URL, an id example and an
 * action rendered as a resource link). Between them those reach every {@see \haddowg\JsonApi\Exception\ErrorFeature}
 * the error catalogue gates on, and a contributed error code whose descriptor carries a
 * description and an example detail.
 *
 * Widen it whenever the projector grows a branch it does not reach.
 */
final class ContractWitnessServer
{
    /**
     * @param bool $rawContent whether the articles carry their raw-body actions; the
     *                         baseline witness leaves them out, so it shows the shape a
     *                         document using no scoped structure keeps
     * @param bool $examples   whether the server generates operation examples, which the
     *                         baseline witness switches off for the same reason
     * @param bool $declaredLinks whether the images declare their resource links, which the
     *                            baseline witness leaves out for the same reason
     * @param bool $actionDeclarations whether the articles carry the actions answering to
     *                                 several methods or declaring safety or their own
     *                                 extensions, which the baseline witness leaves out too
     * @param bool $scopes whether the operations declare the OAuth scopes they need, under
     *                     an oauth2 scheme the baseline witness leaves out as well
     * @param bool $singleTargetPolymorphism whether the articles carry polymorphic relations
     *                                       over a single type, which the baseline witness
     *                                       leaves out too
     * @param bool $actionLocations whether the articles carry the actions answering with a
     *                              URL, which the baseline witness leaves out too
     * @param bool $sortFamilies whether the articles accept sort families, which the
     *                           baseline witness leaves out too
     * @param bool $structuredLists whether the articles carry lists of structured elements,
     *                              which the baseline witness leaves out too
     * @param bool $deprecations whether the tags type, an articles operation, action,
     *                           attribute, relation, filter, sort and sort family are
     *                           declared deprecated, which the baseline witness leaves out too
     * @param bool $actionFilters whether collection actions on the articles take every
     *                            filter or a named subset, which the baseline witness
     *                            leaves out too
     * @param bool $actionCreated whether an articles action answers `201 Created` with a
     *                            resource document, which the baseline witness leaves
     *                            out too
     * @param bool $relatedOnly whether the related-only credits type, and the videos action
     *                          taking and answering with one, are served, which the baseline
     *                          witness leaves out too
     * @param bool $filterFamilies whether the articles accept filter families, which the
     *                             baseline witness leaves out too
     * @param bool $listFilters whether articles filters take a list as `filter[<key>][]`,
     *                          which the baseline witness leaves out too
     * @param bool $identifierMeta whether articles relations declare their identifier meta
     *                             members, which the baseline witness leaves out too
     * @param bool $openObjects whether the articles carry objects open to members they do
     *                          not declare, which the baseline witness leaves out too
     * @param bool $identifiedPivots whether the articles' polymorphic to-many identified by
     *                               stored pairs declares pivot fields and filters and
     *                               sorts its link rows, which the baseline witness
     *                               leaves out too
     * @param bool $fixedMembership whether the articles' tags relation fixes its members,
     *                              which the baseline witness leaves out too
     * @param bool $unions whether the articles carry values of several primitive types,
     *                     which the baseline witness leaves out too
     * @param bool $namedComponents whether articles fields share shapes declared as named
     *                              components, which the baseline witness leaves out too
     * @param bool $typedDocumentMeta whether the notices type, whose documents declare their
     *                                top-level meta, is served, which the baseline witness
     *                                leaves out too
     * @param bool $singletons whether the singleton inboxes type is served, which the
     *                         baseline witness leaves out too
     * @param bool $nestedFieldsets whether the articles carry objects whose keys a
     *                             `fields[articles]` member selects one by one, which the
     *                             baseline witness leaves out too
     * @param bool $typedRequestMeta whether the bookings type, whose writes declare their
     *                               request meta and whose resource objects, relationship
     *                               writes and 202s declare theirs, is served with the rooms
     *                               and jobs types it needs, which the baseline witness
     *                               leaves out too
     * @param bool $narrowedEnums whether an articles field allows only some of an enum's
     *                            cases, narrowing its reference to the enum's component
     *                            beside a length declared before it, which the baseline
     *                            witness leaves out too
     * @param bool $combinedConstraints whether articles fields repeat constraints that hold
     *                                  through more than one condition: two patterns and two
     *                                  atLeastOneOf on a nullable string, two patterns beside an
     *                                  enum reference and two fractional multipleOf, and a
     *                                  nullable string whose oneOf members carry no type and one
     *                                  holding a const, which the baseline witness leaves out too
     * @param bool $renderedLinkage whether articles declare a `withData()` to-many and an
     *                              identified `MorphToMany` no caller can be refused, whose
     *                              relationship objects require `data`, and a queried
     *                              `MorphToMany`, which never renders it on a parent, all of
     *                              which the baseline witness leaves out too
     * @param bool $guaranteedLinkage whether articles declare a nullable `guaranteed()` to-one,
     *                                whose reads drop `null` and whose writes take request
     *                                shapes of their own, which the baseline witness leaves
     *                                out too
     * @param bool $atomicTypes whether the atomic metadata lists the types a batch may write,
     *                          leaving out the bookings, whose writes declare their meta and
     *                          whose rooms relation has a relationship endpoint, and the
     *                          tags, which the baseline witness leaves out too
     * @param bool $clearOnlyLinkage whether people declare a to-one an update may only clear,
     *                               with and without a removal predicate, and one it may
     *                               re-point but never clear, which the baseline witness
     *                               leaves out too
     * @param bool $selfLinkOptOut whether the reactions and receipts types, whose resource
     *                             objects carry no `self` link, are served, which the
     *                             baseline witness leaves out too
     * @param bool $fieldDefaults whether an articles field declares a default, which its create
     *                            schema carries and the baseline witness leaves out too
     */
    public static function build(bool $rawContent = true, bool $examples = true, bool $declaredLinks = true, bool $actionDeclarations = true, bool $scopes = true, bool $singleTargetPolymorphism = true, bool $actionLocations = true, bool $sortFamilies = true, bool $structuredLists = true, bool $deprecations = true, bool $actionFilters = true, bool $actionCreated = true, bool $relatedOnly = true, bool $filterFamilies = true, bool $listFilters = true, bool $identifierMeta = true, bool $openObjects = true, bool $identifiedPivots = true, bool $fixedMembership = true, bool $unions = true, bool $namedComponents = true, bool $singletons = true, bool $typedDocumentMeta = true, bool $nestedFieldsets = true, bool $typedRequestMeta = true, bool $narrowedEnums = true, bool $combinedConstraints = true, bool $renderedLinkage = true, bool $guaranteedLinkage = true, bool $atomicTypes = true, bool $clearOnlyLinkage = true, bool $selfLinkOptOut = true, bool $fieldDefaults = true): ServerMetadataInterface
    {
        $types = [
            self::articles($rawContent, $actionDeclarations, $singleTargetPolymorphism, $actionLocations, $sortFamilies, $structuredLists, $deprecations, $actionFilters, $actionCreated, $filterFamilies, $listFilters, $identifierMeta, $openObjects, $identifiedPivots, $fixedMembership, $unions, $namedComponents, $nestedFieldsets, $narrowedEnums, $combinedConstraints, $renderedLinkage, $guaranteedLinkage, $fieldDefaults),
            self::people($clearOnlyLinkage),
            self::tags($deprecations),
            self::images($declaredLinks),
            // Names one video in prose through the opt-in singular-name seam.
            new SingularNameTypeMetadata(self::videos($relatedOnly), 'video clip'),
            FakeTypeMetadata::standalone('healthcheck', tags: ['Ops'], operations: [OperationType::FetchOne]),
            // Only ever an action's document input, so nothing renders its resource object.
            FakeTypeMetadata::resource(
                type: 'takedowns',
                fields: [Id::make()->example('tak-1')->build(), Str::make('reason')->required()->example('Copyright claim')->build()],
                tags: ['Media'],
                operations: [],
            ),
            ...($relatedOnly ? [self::credits()] : []),
            ...($singletons ? [self::inboxes()] : []),
            // Two types whose resource objects carry no `self` link: one created at its own
            // path and fetched nowhere, one fetched by id whose resource opts out.
            ...($selfLinkOptOut ? [
                FakeTypeMetadata::resource(
                    type: 'reactions',
                    fields: [Id::make()->example('rea-1')->build(), Str::make('emoji')->required()->example('+1')->build()],
                    tags: ['Content'],
                    operations: [OperationType::Create],
                ),
                FakeTypeMetadata::resource(
                    type: 'receipts',
                    fields: [Id::make()->example('rec-1')->build(), Str::make('reference')->example('R-1001')->build()],
                    tags: ['Content'],
                    operations: [OperationType::FetchOne],
                    emitsSelfLink: false,
                ),
            ] : []),
            ...($typedDocumentMeta ? [self::notices()] : []),
            ...($typedRequestMeta ? [TypedRequestMetaTypes::bookings(), TypedRequestMetaTypes::rooms(declaresResourceMeta: true), TypedRequestMetaTypes::jobs()] : []),
        ];
        $atomicSecurity = [SecurityRequirement::scheme('bearer')];
        $server = new FakeServerMetadata(
            title: 'Contract Witness API',
            version: '3.4.1',
            types: $types,
            description: 'Every projector branch the witness can reach, in one document.',
            contact: new Contact('API Team', 'https://example.com/support', 'api@example.com'),
            license: new License('MIT', identifier: 'MIT'),
            servers: [
                new Server('https://api.example.com', 'Production'),
                new Server('https://staging.example.com', 'Staging'),
            ],
            tags: [
                new Tag('Articles', 'Blog articles'),
                new Tag('People'),
                new Tag('Tags'),
                new Tag('Media', 'Images and videos'),
                new Tag('Ops'),
            ],
            securitySchemes: [
                'bearer' => SecurityScheme::bearer('JWT'),
                'apiKey' => SecurityScheme::apiKey('X-Api-Key', 'header'),
            ],
            defaultSecurity: [SecurityRequirement::scheme('bearer')],
            externalDocs: new ExternalDocumentation('https://example.com/docs', 'The narrative guide'),
            atomicOperations: $atomicTypes
                ? new ListedAtomicOperationsMetadata(
                    \array_values(\array_diff(\array_map(static fn(TypeMetadataInterface $type): string => $type->type(), $types), ['bookings', 'tags'])),
                    $atomicSecurity,
                )
                : new FakeAtomicOperationsMetadata('/operations', 'Atomic Operations', $atomicSecurity),
            profiles: [CountableProfile::URI, RelationshipQueriesProfile::URI],
            generatesExamples: $examples,
            // Only the article writes carry a security gate an authenticated caller can
            // fail. The bearer firewall answers a rejected token everywhere, public
            // operations too, so every operation can require authentication.
            canDenyAccess: static fn(?TypeMetadataInterface $type, OperationKey $operation): bool => $type?->type() === 'articles'
                && \in_array($operation->kind, [OperationKind::Create, OperationKind::Update], true),
            // Request documents are not schema-validated, but a create or update whose
            // resource object members are not objects is refused; responses are validated.
            validatesRequestDocuments: false,
            checksResourceObjectMembers: true,
            maxIncludeDepth: 3,
            // Only the two article relations declared for it are never withheld.
            canWithholdRelationData: static fn(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool => !\in_array($relation->name(), ['coAuthors', 'mentions'], true),
        );

        $witness = new LinkDeclaringServerMetadata(
            new ContributingServerMetadata(
                $server,
                // ArticleLocked scopes itself to an article update and delete, so those two offer it
                // and a delete, which advertises no 409 otherwise, gains one. PaymentRequired is
                // scoped here, as for an error the application does not own, to a CRUD operation,
                // a relationship operation, an action and one method of a two-method action, so
                // each way of naming an operation's own error document is reached.
                new ClassListErrorSource(SubscriptionExpired::class, ArticleLocked::class),
                new ScopedErrorSource(
                    ErrorScope::on('tags', 'create')->and(ErrorScope::on('articles', 'addRelationship.tags', 'action.publish.post', 'action.export.post')),
                    PaymentRequired::class,
                ),
            ),
            documentUrl: '/docs/openapi.json',
        );

        return $scopes ? self::scoped($witness) : $witness;
    }

    /**
     * The witness with operation scopes, built by the same table builder enforcement uses:
     * reads and writes of articles, related reads that also need the types they return,
     * a people read beside a public people collection, a relationship to the linkage-only
     * companies whose read scope the resolver gives by name, the publish action, and the
     * atomic batch. The oauth2 scheme configures one scope and the catalogue describes
     * the rest.
     */
    private static function scoped(ServerMetadataInterface $witness): ServerMetadataInterface
    {
        $resolver = new class implements OperationScopeResolverInterface {
            public function requiredScopes(?TypeMetadataInterface $type, OperationKey $operation): array
            {
                $kind = $operation->kind;

                return match (true) {
                    $kind === OperationKind::Atomic => ['batch'],
                    // The linkage-only companies are asked about by name.
                    $type === null => $operation->type === 'companies' ? ['companies:read'] : [],
                    $operation->type === 'articles' && $kind === OperationKind::Action => $operation->actionPath === 'publish' ? ['articles:publish'] : [],
                    $operation->type === 'articles' && $operation->method === 'GET' => ['articles:read'],
                    $operation->type === 'articles' => ['articles:write'],
                    $operation->type === 'people' && $kind === OperationKind::FetchOne => ['people:read'],
                    default => [],
                };
            }
        };

        return new ScopeDeclaringServerMetadata(
            $witness,
            (new ScopeTableBuilder($witness, $resolver))->build(),
            schemes: ['oauth2' => SecurityScheme::oauth2(new OAuthFlows(
                clientCredentials: new OAuthFlow(['articles:read' => 'Read articles.'], tokenUrl: 'https://auth.example.com/token'),
            ))],
            catalog: [
                'articles:read' => 'Read articles, catalogued.',
                'articles:write' => 'Create, change and delete articles.',
                'articles:publish' => 'Publish articles.',
                'people:read' => 'Read people.',
                'companies:read' => 'Read the companies people work for.',
                'batch' => 'Send Atomic Operations batches.',
            ],
        );
    }

    /**
     * The rich type: the whole field vocabulary, every relation shape, the filter/sort
     * vocabulary, custom actions in each scope and input mode, and a non-default success
     * response on three of the five operations.
     */
    private static function placeholderValue(string $name): UnionBuilder
    {
        return Union::make($name)->of(Str::make()->maxLength(200), Decimal::make(), Boolean::make())->component('PlaceholderValue');
    }

    private static function reviewer(string $name): ObjBuilder
    {
        return Obj::make($name)->fields(
            Str::make('name')->required(),
            DateTime::make('reviewedAt')->readOnly(),
        )->component('Reviewer');
    }

    private static function articles(bool $rawContent, bool $actionDeclarations, bool $singleTargetPolymorphism, bool $actionLocations, bool $sortFamilies, bool $structuredLists, bool $deprecations, bool $actionFilters, bool $actionCreated, bool $filterFamilies, bool $listFilters, bool $identifierMeta, bool $openObjects, bool $identifiedPivots, bool $fixedMembership, bool $unions, bool $namedComponents, bool $nestedFieldsets, bool $narrowedEnums, bool $combinedConstraints, bool $renderedLinkage, bool $guaranteedLinkage, bool $fieldDefaults): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'articles',
            fields: [
                Id::make()->example('art-1')->build(),
                Str::make('title')->required()->minLength(3)->maxLength(120)->describedAs('The article headline.')->example('Hello, world')->build(),
                Slug::make('slug')->build(),
                Str::make('status')->enum(Status::class)->describedAs('Publication status.')->example('published')->build(),
                Integer::make('priority')->enum(Priority::class)->build(),
                ...($narrowedEnums ? [Str::make('reviewStatus')->minLength(5)->in([Status::Published, Status::Draft])->build()] : []),
                // Always set on a read, though a write may still clear it.
                ...($guaranteedLinkage ? [BelongsTo::make('owner', 'people')->nullable()->guaranteed()->build()] : []),
                // Identifier meta projected as a shared, named component.
                ...($identifierMeta ? [
                    BelongsTo::make('curator', 'people')->identifierMeta(static fn(): array => ['since' => '2024'], [Str::make('since')->example('2024')], component: 'CuratorMeta')->build(),
                ] : []),
                ...($renderedLinkage ? [
                    HasMany::make('coAuthors', 'people')->withData()->exampleEmpty()->build(),
                    MorphToMany::make('mentions', ['people', 'images'])->identifiedBy(static fn(): array => [])->build(),
                    MorphToMany::make('citations', ['people', 'images'])->queriedBy(static fn(): CollectionResult => new CollectionResult([]))->build(),
                ] : []),
                ...($combinedConstraints ? [
                    Str::make('reference')->nullable()->pattern('^[A-Z]')->pattern('[0-9]$')
                        ->atLeastOneOf(new MinLength(4), new In(['none']))
                        ->atLeastOneOf(new MaxLength(8), new In(['unassigned']))
                        ->build(),
                    Str::make('stage')->enum(Status::class)->pattern('^[a-z]')->pattern('[a-z]$')->build(),
                    Decimal::make('weight')->multipleOf(0.5)->multipleOf(0.2)->build(),
                    // Conditions null could pass or fail on a nullable value: a oneOf whose
                    // members carry no type, and a const, move beside a null branch.
                    Str::make('code')->nullable()->constrain(Shape::oneOf(Schema::create()->withMaxLength(2), Schema::create()->withMinLength(5)))->build(),
                    Str::make('edition')->nullable()->constrain(new Keywords(['const' => 'first']))->build(),
                ] : []),
                Integer::make('wordCount')->nullable()->min(0)->multipleOf(10)->build(),
                Decimal::make('rating')->exclusiveMin(0.0)->exclusiveMax(10.0)->build(),
                $fieldDefaults ? Boolean::make('featured')->default(false)->build() : Boolean::make('featured')->build(),
                Date::make('releasedOn')->build(),
                DateTime::make('publishedAt')->nullable()->build(),
                // The three temporal projections: a non-default format that is still
                // RFC 3339 keeps its keyword, one that is not loses it for a shape note,
                // and Time's own default is the second of those (`H:i:s` carries no
                // offset, so it is not an RFC 3339 full-time).
                DateTime::make('syncedAt')->format(\DateTimeInterface::RFC3339_EXTENDED)->build(),
                DateTime::make('archivedAt')->format('d/m/Y H:i')->build(),
                Time::make('embargoLifts')->build(),
                Email::make('editorEmail')->build(),
                Url::make('canonicalUrl')->build(),
                // Constraint contexts: a create-only bound narrows only the create body, and
                // the read schema drops it even on a field only a create can write; a
                // conditional `nullable()` widens every schema; an either-family IP carries
                // no format.
                Str::make('excerpt')->onCreate(static function (StrBuilder $f): void {
                    $f->maxLength(280);
                })->build(),
                Integer::make('revision')->readOnlyOnUpdate()->onCreate(static function (IntegerBuilder $f): void {
                    $f->min(1);
                })->build(),
                Str::make('reviewNote')->when(static fn(mixed $value): bool => $value === null, static function (StrBuilder $f): void {
                    $f->nullable();
                })->build(),
                Ip::make('originIp')->build(),
                ArrayList::make('keywords')->minItems(1)->maxItems(10)->uniqueItems()->build(),
                ArrayList::make('priorities')->of('integer')->each(new In(\array_map(static fn(Priority $case): int => $case->value, Priority::cases()), enumClass: Priority::class))->build(),
                ArrayHash::make('analytics')->nullable()->build(),
                Map::make('address')->fields(
                    Str::make('street')->required()->build(),
                    Str::make('city')->build(),
                )->build(),
                OneOf::make('block')->discriminator('kind')
                    ->variant('heading', Str::make('text')->required()->build())
                    ->variant('image', Url::make('src')->build())
                    ->build(),
                // An undiscriminated union: each variant's required signature selects it,
                // and every write replaces the whole value.
                OneOf::make('shape')->nullable()
                    ->variant('circle', Integer::make('radius')->required()->build())
                    ->variant('rectangle', Integer::make('width')->required()->build(), Integer::make('height')->required()->build())
                    ->build(),
                // Read presence inside a nested object: every child the runtime always
                // renders is required, recursively; a write-only child is not rendered and
                // a request-conditional one may be absent.
                Obj::make('contact')->nullable()->fields(
                    Str::make('firstName')->guaranteed()->build(),
                    Str::make('nickname')->build(),
                    Str::make('pin')->writeOnly()->build(),
                    Str::make('phone')->hidden(static fn(mixed $model, JsonApiRequestInterface $request): bool => true)->build(),
                    Obj::make('geo')->fields(Integer::make('lat')->build())->build(),
                )->build(),
                // Read nullability: a response promises a non-null value only when the
                // server guarantees one. An asserted read-only timestamp and a computed
                // value with a non-null return type are non-null; a plain read-only field
                // and a value flattened through a to-one are not. A sparse-by-default
                // member is left out of the read `required`.
                DateTime::make('createdAt')->readOnly()->guaranteed()->build(),
                Str::make('legacyRef')->readOnly()->build(),
                Integer::make('commentCount')->computedUsing(static fn(mixed $model): int => 0)->build(),
                Str::make('authorName')->on('author')->build(),
                Integer::make('score')->sparseByDefault()->build(),
                // Lists of structured elements: items built from an Obj's children, and a
                // discriminated union whose variant nests an object.
                ...($structuredLists ? [
                    ArrayList::make('sources')->of(Obj::make('source')->fields(
                        Url::make('href')->required(),
                        DateTime::make('retrievedAt'),
                    ))->maxItems(5)->build(),
                    ArrayList::make('steps')->of(OneOf::make('step')
                        ->discriminator('operation')
                        ->variant('trim')
                        ->variant('find_replace', Obj::make('params')->fields(
                            Str::make('find')->guaranteed(),
                            Str::make('replace')->guaranteed(),
                        )))->maxItems(50)->build(),
                ] : []),
                ...($deprecations ? [Str::make('subtitle')->deprecated()->build()] : []),
                // Objects open to members they do not declare: string values alone, a list
                // of rows mixing a declared child with bounded nullable members, and
                // read-only members that leave the object closed on a write.
                ...($openObjects ? [
                    Obj::make('labels')->additionalProperties(Str::make('*')->maxLength(40))->maxProperties(20)->build(),
                    ArrayList::make('rows')->of(Obj::make('row')
                        ->fields(Str::make('Key')->required())
                        ->additionalProperties(Str::make('*')->nullable()->maxLength(200))
                        ->minProperties(1)
                        ->maxProperties(50))->maxItems(1000)->build(),
                    Obj::make('metrics')->additionalProperties(Integer::make('*')->readOnly()->min(0))->build(),
                ] : []),
                // Objects whose keys a fieldset member selects one by one: one whose keys
                // match a declared pattern, a map whose predicate alone decides, a closed
                // object with a nested object that declares a nested fieldset in turn, a list
                // whose items' keys are selected through `*`, one of them an object too, a
                // list of a union bound to an enum whose variants each declare their own keys,
                // or none, and a union attribute only one of whose variants declares them.
                ...($nestedFieldsets ? [
                    Obj::make('scores')->additionalProperties(Integer::make('*'))->nestedFieldset(pattern: '[a-z][a-z0-9_]*')->build(),
                    Map::make('totals')->fields(Integer::make('views'), Integer::make('shares'))
                        ->nestedFieldset(static fn(string $key): bool => $key !== 'internal')->build(),
                    Obj::make('location')->fields(
                        Str::make('postcode'),
                        Obj::make('geo')->fields(Decimal::make('lat'), Decimal::make('lng'))->nestedFieldset(pattern: 'lat|lng'),
                    )->nestedFieldset(pattern: '[a-z]+')->build(),
                    ArrayList::make('lines')->of(Obj::make('line')->fields(
                        Str::make('sku'),
                        Integer::make('quantity'),
                        Obj::make('price')->fields(Decimal::make('amount'), Str::make('currency'))->nestedFieldset(pattern: 'amount|currency'),
                    )->nestedFieldset(pattern: 'sku|quantity|price'))->build(),
                    ArrayList::make('sections')->of(OneOf::make('section')
                        ->discriminator('kind', \haddowg\JsonApi\Tests\OpenApi\Fixture\SectionKind::class)
                        ->variants(static fn(\haddowg\JsonApi\Tests\OpenApi\Fixture\SectionKind $kind): ?Obj => match ($kind) {
                            \haddowg\JsonApi\Tests\OpenApi\Fixture\SectionKind::Heading => Obj::make('heading')->fields(Str::make('text'), Integer::make('level'))->nestedFieldset(pattern: 'text|level')->build(),
                            \haddowg\JsonApi\Tests\OpenApi\Fixture\SectionKind::Figure => Obj::make('figure')
                                ->fields(Str::make('src'), Obj::make('size')->fields(Integer::make('width'), Integer::make('height'))->nestedFieldset(pattern: 'width|height'))
                                ->nestedFieldset(pattern: 'src|size')->build(),
                            \haddowg\JsonApi\Tests\OpenApi\Fixture\SectionKind::Rule => null,
                        }))->build(),
                    OneOf::make('hero')->nullable()
                        ->discriminator('kind')
                        ->variant('image', Obj::make('image')->fields(Str::make('src'), Str::make('alt'))->nestedFieldset(pattern: 'src|alt'))
                        ->variant('video', Str::make('url'))->build(),
                ] : []),
                // Values of several primitive types: one schema listing the members' types
                // with their keywords merged, and a oneOf of the members once one carries
                // an enum, which no single schema could scope to its own type.
                ...($unions ? [
                    Union::make('value')->of(
                        Str::make()->maxLength(200),
                        Decimal::make(),
                        Boolean::make(),
                        ArrayList::make()->of(Union::of(Str::make(), Decimal::make(), Boolean::make())),
                    )->nullable()->build(),
                    Union::make('threshold')->of(Str::make()->in(['auto', 'off']), Integer::make()->min(0))->build(),
                    Union::make('level')->of(Str::make()->enum(Status::class), Integer::make()->min(0))->build(),
                    // An Integer and a Decimal member list `number` once, and share one
                    // anyOf branch once their keywords differ.
                    Union::make('amount')->of(Str::make(), Integer::make(), Decimal::make(), Boolean::make())->build(),
                    Union::make('reading')->of(Str::make(), Integer::make()->min(0), Decimal::make()->max(1.0))->build(),
                ] : []),
                // Shapes declared once and shared as named components: a union both fields
                // reference, and an object whose read-only member makes its write shapes
                // differ, so it projects a read, a create and an update component.
                ...($namedComponents ? [
                    self::placeholderValue('defaultValue')->required()->guaranteed()->describedAs('The value a placeholder takes when nothing is bound.')->build(),
                    self::placeholderValue('fallbackValue')->nullable()->build(),
                    self::reviewer('reviewedBy')->describedAs('Who reviewed the article.')->build(),
                    self::reviewer('approvedBy')->nullable()->deprecated()->build(),
                    // A named list, and a named union of objects, which has no single type.
                    ArrayList::make('aliases')->maxItems(5)->component('Aliases')->build(),
                    ArrayList::make('formerAliases')->maxItems(5)->component('Aliases')->nullable()->build(),
                    OneOf::make('placement')
                        ->discriminator('kind')
                        ->variant('inline')
                        ->variant('sidebar', Obj::make('position')->fields(Integer::make('order')->guaranteed()))
                        ->component('Placement')
                        ->build(),
                ] : []),
            ],
            relations: [
                // Declared identifier meta: typed under each response linkage identifier's
                // `meta`, on a to-one, beside a pivot and over a polymorphic union.
                new FakeRelationMetadata('author', ['people'], false, 'Who wrote it.', identifierMetaFields: $identifierMeta ? [
                    Str::make('role')->example('lead')->guaranteed()->build(),
                    Boolean::make('primary')->example(true)->build(),
                ] : []),
                // Described for readers and again for writers: the write text sits beside the
                // relation in the write bodies, on its write components and after the
                // generated sentence of its relationship writes.
                new FakeRelationMetadata(
                    'tags',
                    ['tags'],
                    true,
                    'The tags it carries.',
                    writeDescription: 'Changing the tags reindexes the article.',
                    countable: true,
                    pageSchema: PagePaginator::make()->describePageSchema(),
                    filters: [Where::make('label')->describedAs('Filter tags by label.')->build()],
                    sorts: [SortByField::make('label')->describedAs('Alphabetical by label.')],
                    relatedIncludablePaths: ['articles'],
                    // A pivot-backed (belongsToMany) relation: the linkage identifier
                    // carries a typed `meta.pivot`, with a response shape (read-only fields
                    // in, presence and read nullability per field) and a request shape
                    // (only what a write may set, create-required fields required).
                    pivotFields: [
                        Integer::make('position')->required()->build(),
                        Boolean::make('primary')->build(),
                        DateTime::make('taggedAt')->readOnly()->guaranteed()->build(),
                        Str::make('taggedBy')->readOnly()->build(),
                        Str::make('reason')->writeOnly()->build(),
                    ],
                    identifierMetaFields: $identifierMeta ? [Str::make('addedVia')->example('editor')->build()] : [],
                    // Fixed membership behind a closure: a replacement may reorder the tags
                    // but not change them, and add and remove stay routed for the requests
                    // the closure lets through.
                    fixesMembership: $fixedMembership,
                    droppedFilterDefaults: ['color'],
                ),
                // Served under a URI segment other than its name: its paths and links use
                // the segment, its member and operation ids the name.
                new UriFieldNameRelationMetadata(new FakeRelationMetadata('publisher', ['people'], false), 'published-by'),
                // Relationship-only: no related endpoint, so no related document envelope.
                new FakeRelationMetadata('cover', ['images'], false, relatedEndpoint: false),
                ...($guaranteedLinkage ? [new FakeRelationMetadata('owner', ['people'], false)] : []),
                ...($identifierMeta ? [new FakeRelationMetadata('curator', ['people'], false, identifierMetaFields: [Str::make('since')->example('2024')->build()])] : []),
                // Mutation-locked: read-only linkage, omitted from the update request. Its
                // declared identifier meta types its reads, and no atomic result carries it.
                new FakeRelationMetadata('locked', ['people'], true, allowsReplace: false, allowsAdd: false, allowsRemove: false, identifierMetaFields: $identifierMeta ? [Str::make('lockedBy')->example('editor')->build()] : []),
                // Polymorphic to-many with its related endpoint exposed — the one shape
                // that needs a per-relation related collection.
                new FakeRelationMetadata('attachments', ['images', 'videos'], true, identifierMetaFields: $identifierMeta ? [Integer::make('order')->example(1)->build()] : []),
                // Write-only, as metadata that opts into DeclaresWriteOnlyRelation reports
                // it: settable on a write, absent from every read, mutated with a `204`.
                // The fixture states the facts a write-only core relation reports too
                // (not includable, no related endpoint, not countable).
                new WriteOnlyRelationMetadata(new FakeRelationMetadata('reviewer', ['people'], false, includable: false, relatedEndpoint: false)),
                new WriteOnlyRelationMetadata(new FakeRelationMetadata('watchers', ['people'], true, includable: false, relatedEndpoint: false)),
                // Opted in but readable: projects exactly as a relation that never opted in.
                new WriteOnlyRelationMetadata(new FakeRelationMetadata('editor', ['people'], false), writeOnly: false),
                // A polymorphic to-many identified by stored pairs: its relationship endpoint
                // takes the page parameters its related endpoint does, and with pivot fields
                // on its link rows it filters and sorts them there too and types each
                // identifier's `meta.pivot`.
                $identifiedPivots
                    ? new FakeRelationMetadata(
                        'sponsors',
                        ['people', 'images'],
                        true,
                        countable: true,
                        pageSchema: PagePaginator::make()->describePageSchema(),
                        filters: [Where::make('minRank', 'pivot.rank', '>=')->integer()->example(2)->build()],
                        sorts: [SortByField::make('rank'), SortByField::make('since')],
                        pivotFields: [
                            Integer::make('rank')->required()->example(1)->build(),
                            DateTime::make('since')->readOnly()->example('2026-01-01T00:00:00+00:00')->build(),
                        ],
                        polymorphic: true,
                        identifiesMembers: true,
                    )
                    : FakeRelationMetadata::identifiedMorphToMany('sponsors', ['people', 'images'], countable: true, pageSchema: PagePaginator::make()->describePageSchema()),
                // Polymorphic over one type, to-one and to-many: projected as the union they
                // would be with several members.
                ...($singleTargetPolymorphism ? [
                    FakeRelationMetadata::morph('subject', ['people']),
                    FakeRelationMetadata::morph('gallery', ['images'], toMany: true),
                ] : []),
                ...($deprecations ? [new FakeRelationMetadata('formerAuthor', ['people'], false, relatedEndpoint: false, deprecated: true)] : []),
                // Fixed membership with no closure: add and remove are closed for good, so
                // only the replacement is routed.
                ...($fixedMembership ? [new FakeRelationMetadata('contributors', ['people'], true, allowsAdd: false, allowsRemove: false, fixesMembership: true)] : []),
                // Linkage rendered every time the relationship is: their relationship objects
                // require `data`. A queried relation never renders it on a parent, so its
                // relationship read carries `x-mcp.parentLinkage: false` instead.
                ...($renderedLinkage ? [
                    new FakeRelationMetadata('coAuthors', ['people'], true, pageSchema: PagePaginator::make()->describePageSchema()),
                    FakeRelationMetadata::identifiedMorphToMany('mentions', ['people', 'images']),
                    new FakeRelationMetadata('citations', ['people', 'images'], true, includable: false, relatedEndpoint: false, pageSchema: PagePaginator::make()->describePageSchema(), polymorphic: true, identifiesMembers: true, queried: true),
                ] : []),
            ],
            tags: ['Articles'],
            description: 'A blog article.',
            securedOperations: [OperationType::Create, OperationType::Update],
            countable: true,
            filters: [
                Where::make('status')->describedAs('Filter by status.')->example('published')->build(),
                Where::make('wordCount')->integer()->build(),
                // A filter declaring the enum its field declares references the field's component.
                WhereIn::make('priorities', 'priority')->enum(Priority::class)->build(),
                Where::make('archived')->fixed(true)->build(),
                Range::make('rating')->example(['min' => 1, 'max' => 5])->build(),
                DateRange::make('publishedAt')->build(),
                new CommaListFilter('labels'),
                WhereAny::make('search', Contains::make('title'), Contains::make('summary'))
                    ->describedAs('Search title or summary.')->build(),
                WhereAll::make('urgent', GreaterThan::make('wordCount')->fixed(1000), BooleanFilter::make('featured')->fixed(true))->build(),
                // The value-schema fallback, one branch each: a boolean column,
                // a temporal column (a string in the field's `date` format), a
                // set over a list column (a list of what the projector will not guess), a
                // relationship path it cannot resolve at all, and a presence-only filter
                // whose value is read by nobody.
                Where::make('featured')->build(),
                Where::make('releasedOn')->build(),
                WhereIn::make('publishedOn', 'publishedAt')->build(),
                WhereIn::make('keywords')->example(['php', 'json'])->build(),
                WhereThrough::make('author.name')->build(),
                WhereNull::make('unpublished', 'publishedAt')->describedAs('Articles not yet published.'),
                WhereHas::make('tagged', 'tags'),
                Where::make('language')->default('en')->example('fr')->build(),
                ...($deprecations ? [Where::make('state', 'status')->deprecated()->build()] : []),
                ...($listFilters ? [
                    WhereIn::make('categories')->acceptsList()->example(['news', 'tech'])->build(),
                    WhereIn::make('columns')->acceptsList(delimited: false)->build(),
                    WhereNotIn::make('excludedRegions', 'region')->delimiter('|')->acceptsList()->example('eu|us')->build(),
                ] : []),
                ...($filterFamilies ? [
                    FilterFamily::make('value', static fn(string $suffix): ?FilterInterface => null)->acceptsList()
                        ->describedAs('Matches a custom field value.')->example('cap', ['10', '20']),
                    FilterFamily::make('exact', static fn(string $suffix): ?FilterInterface => null)->acceptsList(delimited: false)->withSuffixPattern('[a-z][a-z_]*'),
                    FilterFamily::make('meta', static fn(string $suffix): ?FilterInterface => null),
                    ...($deprecations ? [FilterFamily::make('legacy', static fn(string $suffix): ?FilterInterface => null)->deprecated()] : []),
                ] : []),
            ],
            sorts: [
                SortByField::make('title')->describedAs('Alphabetical by title.'),
                SortByField::make('wordCount'),
                ...($deprecations ? [SortByField::make('length', 'wordCount')->deprecated()] : []),
                ...($sortFamilies ? [
                    ...($deprecations ? [SortFamily::make('legacy', static fn(string $suffix): ?SortInterface => null)->deprecated()] : []),
                    SortFamily::make('meta', static fn(string $suffix): ?SortInterface => null)->withSuffixPattern('[a-z][a-z_]*'),
                    SortFamily::make('custom.fields', static fn(string $suffix): ?SortInterface => null)->describedAs('By a custom field value.'),
                ] : []),
            ],
            // The default order, shown as the sort parameter's example.
            defaultSort: [new SortDirective(SortByField::make('wordCount'), true)],
            actions: [
                ...($deprecations ? [new FakeActionMetadata('retract', ['POST'], ActionScope::Resource, ActionInputMode::None, tags: ['Articles'], example: false, deprecated: true)] : []),
                new FakeActionMetadata('publish', ['POST'], ActionScope::Resource, ActionInputMode::None, outputType: 'articles', secured: true, tags: ['Articles'], summary: 'Publish the article', example: false),
                new FakeActionMetadata('import', ['POST'], ActionScope::Collection, ActionInputMode::Raw, tags: ['Articles']),
                new FakeActionMetadata('draft', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'articles', tags: ['Articles'], description: 'Save a draft revision.'),
                new FakeActionMetadata('stats', ['GET'], ActionScope::Collection, ActionInputMode::None, responds: [new MetaResult()], tags: ['Articles'], example: new OperationExample(responses: [200 => ['meta' => ['published' => 12]]])),
                ...($rawContent ? [
                    // A JSON:API response with raw siblings in each schema form, and a raw-only action.
                    new FakeActionMetadata('report', ['GET'], ActionScope::Collection, ActionInputMode::None, responds: [
                        new MetaResult(),
                        new RawResult('text/csv', schema: ['type' => 'string'], headers: ['Content-Disposition' => 'Names the downloaded file.'], example: "id,title\n1,Hello\n"),
                        new RawResult('application/pdf', binary: true, headers: ['Content-Disposition' => 'Names the downloaded file.']),
                        new RawResult('application/json', schema: ArticleSummary::class),
                    ], tags: ['Articles']),
                    new FakeActionMetadata('cover', ['GET'], ActionScope::Resource, ActionInputMode::None, responds: [
                        new RawResult('image/png', binary: true, headers: ['Cache-Control' => new Header('How long the image may be cached.', required: true)]),
                    ], tags: ['Articles']),
                    // An action accepting several request bodies, one per schema form.
                    new FakeActionMetadata('bulk-import', ['POST'], ActionScope::Collection, ActionInputMode::Raw, tags: ['Articles'], accepts: [
                        new AcceptedBody('text/csv', schema: ['type' => 'string']),
                        new AcceptedBody('image/*', binary: true),
                        new AcceptedBody('multipart/form-data', schema: ['type' => 'object']),
                        new AcceptedBody('application/json', schema: ArticleImportRow::class),
                    ]),
                ] : []),
                ...($actionDeclarations ? [
                    // One action answering to two methods, and declared safety, whole and partial,
                    // beside an action's own extensions.
                    new FakeActionMetadata('export', ['GET', 'POST'], ActionScope::Collection, ActionInputMode::None, responds: [new MetaResult()], tags: ['Articles'], example: false),
                    new FakeActionMetadata('preview', ['GET'], ActionScope::Resource, ActionInputMode::None, outputType: 'articles', tags: ['Articles'], example: false, readOnly: true, destructive: false, idempotent: true),
                    new FakeActionMetadata('purge', ['POST'], ActionScope::Resource, ActionInputMode::None, tags: ['Articles'], destructive: true, extensions: ['workflows' => ['source' => 'workflows.arazzo.yaml', 'workflowId' => 'purgeArticle']]),
                ] : []),
                ...($actionLocations ? [
                    // Actions answering with a URL: a described CSV download rendered as a
                    // resource link, and an octet-stream one beside a 200 resource document. The
                    // bare SeeOther on `archive` is the control that stays a plain 303.
                    new FakeActionMetadata('download', ['GET'], ActionScope::Resource, ActionInputMode::None, responds: [
                        new SeeOther('A short-lived link to the article as CSV.', 'text/csv'),
                    ], tags: ['Articles'], linkName: 'download', readOnly: true),
                    new FakeActionMetadata('archive', ['GET'], ActionScope::Collection, ActionInputMode::None, responds: [new SeeOther()], tags: ['Articles']),
                    new FakeActionMetadata('revision', ['GET'], ActionScope::Resource, ActionInputMode::None, responds: [new ActionResource('articles'), new SeeOther(mediaType: 'application/octet-stream')], tags: ['Articles'], example: false),
                ] : []),
                ...($actionFilters ? [
                    // Collection actions taking the articles' filters: every one, and a subset
                    // covering a deepObject range, a delimited list and a declared example.
                    new FakeActionMetadata('count', ['GET'], ActionScope::Collection, ActionInputMode::None, responds: [new MetaResult()], tags: ['Articles'], example: false, filters: true),
                    new FakeActionMetadata('bulk-archive', ['POST'], ActionScope::Collection, ActionInputMode::None, tags: ['Articles'], filters: ['status', 'rating', 'labels']),
                ] : []),
                ...($actionCreated ? [
                    // Actions answering 201 with the article they created: one only, and one
                    // beside a 200 document for the existing article.
                    new FakeActionMetadata('duplicate', ['POST'], ActionScope::Resource, ActionInputMode::None, responds: [new ActionCreated('articles')], tags: ['Articles']),
                    new FakeActionMetadata('restore', ['POST'], ActionScope::Resource, ActionInputMode::None, responds: [new ActionResource('articles'), new ActionCreated('articles')], tags: ['Articles'], example: false),
                ] : []),
            ],
            includablePaths: ['author', 'tags', 'author.company'],
            // `publish` links through a declared action link, which implies the link and
            // replaces its description; `download` links through its own metadata.
            actionLinks: [
                ActionLink::for('publish')
                    ->when(static fn(mixed $article, JsonApiRequestInterface $request): bool => true)
                    ->describedAs('Present while the article is a draft.')
                    ->build(),
            ],
            idPattern: 'art-[0-9]+',
            operationDescriptions: [OperationType::FetchCollection->value => 'List every article the caller may read.'],
            // Example overrides: a meta-only delete the projector cannot exemplify, and a
            // fetch-one whose generated example (missing, like every other article
            // operation's) is replaced outright.
            operationExamples: [
                'delete' => new OperationExample(responses: [200 => ['meta' => ['deleted' => true]]]),
                'fetchOne' => new OperationExample(responses: [200 => ['data' => ['type' => 'articles', 'id' => 'art-1']]]),
                'fetchRelationship.cover' => false,
            ],
            responses: [
                OperationType::FetchOne->value => [new Ok(), new SeeOther()],
                OperationType::Update->value => [new Ok(), new Accepted('article-jobs')],
                OperationType::Delete->value => [new NoContent(), new MetaResult()],
            ],
            deprecatedOperations: $deprecations ? ['fetchRelated.author'] : [],
        );
    }

    /**
     * A client id is permitted but optional, and `companies` is a **linkage-only** related
     * type: named by a relation that suppresses its related endpoint, and never registered,
     * so the document gives it a bare `ResourceIdentifier` and no resource object. Its
     * collection offers a pagination **menu** — the one page shape that projects as a
     * `oneOf` of strategies and makes `page[kind]` selectable (and therefore refusable).
     */
    private static function people(bool $clearOnlyLinkage): FakeTypeMetadata
    {
        // A to-one an update may clear but not re-point, the same behind a removal predicate,
        // and one an update may re-point but never clear. The data layer refuses no
        // detachment, so only the declarations decide the codes.
        $guarded = $clearOnlyLinkage ? [
            BelongsTo::make('mentor', 'people')->cannotReplace()->build(),
            BelongsTo::make('sponsor', 'people')->cannotReplace()->cannotRemove(static fn(mixed $model, JsonApiRequestInterface $request): bool => false)->build(),
            BelongsTo::make('manager', 'people')->cannotRemove()->build(),
        ] : [];

        return FakeTypeMetadata::resource(
            type: 'people',
            fields: [
                Id::make()->example('per-1')->build(),
                Str::make('name')->required()->example('Ada Lovelace')->build(),
                // No example, so every people operation reports it missing and has none.
                Str::make('role')->enum(Status::class)->build(),
                // Every person works for a company: a create must name it and no write may
                // clear it.
                BelongsTo::make('company', 'companies')->required()->build(),
                ...$guarded,
            ],
            // The company is an owning foreign key the data layer sets without loading,
            // so its linkage never misses and detaching it is never refused.
            relations: [
                new FakeRelationMetadata('company', ['companies'], false, relatedEndpoint: false, canRefuseDetachment: false, canMissLinkage: false),
                ...\array_map(static fn(BelongsTo $field): FakeRelationMetadata => new FakeRelationMetadata(
                    $field->name(),
                    ['people'],
                    false,
                    relatedEndpoint: false,
                    allowsReplace: $field->allowsReplace(),
                    allowsRemove: $field->allowsRemove(),
                    canRefuseDetachment: false,
                    canMissLinkage: false,
                ), $guarded),
            ],
            tags: ['People'],
            allowsClientId: true,
            // No include safeguards of its own: the server's depth applies.
            includeSafeguards: ['allowed' => null, 'excluded' => [], 'depth' => null],
            pageSchema: (new MultiPaginator(PagePaginator::make(), CursorPaginator::make()))->describePageSchema(),
            filters: [Where::make('name')->build()],
            publicOperations: [OperationType::FetchCollection],
        );
    }

    /**
     * A client id is mandatory, and the collection is cursor-paginated (the one
     * paginator whose page schema omits a total). Its create answers `204`: the client
     * already knows the id it sent, so there is no resource document to echo — and
     * therefore nothing for `?include` / `fields[…]` to shape.
     */
    private static function tags(bool $deprecations): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'tags',
            fields: [
                Id::make()->example('tag-1')->build(),
                Str::make('label')->required()->example('php')->build(),
                // A new tag names at least one article.
                HasMany::make('articles', 'articles')->requiredOnCreate()->cannotRemove(static fn(mixed $model, JsonApiRequestInterface $request): bool => false)->build(),
            ],
            // A removal some callers may not make, and no data-layer refusal: the
            // relationship's replacement and addition are never refused.
            relations: [new FakeRelationMetadata('articles', ['articles'], true, canRefuseDetachment: false)],
            includeSafeguards: ['allowed' => null, 'excluded' => ['articles.author'], 'depth' => 2],
            tags: ['Tags'],
            allowsClientId: true,
            requiresClientId: true,
            pageSchema: CursorPaginator::make()->describePageSchema(),
            filters: [
                // Defaults: a scalar one the articles' tags relation drops, and a list one
                // it keeps, documented in both of the list's forms.
                Where::make('color')->default('blue')->build(),
                WhereIn::make('label')->acceptsList()->default('php,json')->build(),
                // A delimiter OAS cannot spell: the value documents as the one string
                // the client sends, never as a list split on the wrong character.
                WhereIdNotIn::make('excludeId')->delimiter(';')->build(),
                // A date field reached through a relation documents its format, as one on
                // the type does.
                Where::make('articleReleasedOn', 'releasedOn')->through('articles')->build(),
                WhereIn::make('articlesPublishedAt', 'publishedAt')->through('articles')->build(),
            ],
            sorts: [SortByField::make('id')],
            // The sort example a type declares in place of its first sort.
            sortExample: ['-id'],
            responses: [OperationType::Create->value => [new NoContent()]],
            deprecated: $deprecations,
            sunset: $deprecations ? new \DateTimeImmutable('2027-06-30T00:00:00Z') : null,
        );
    }

    /**
     * Read-only: the operation allow-list exposes no write, so no create/update
     * components (standalone or atomic) are emitted for it. Its `clips` relation leaves
     * every mutation flag on, which is the branch that proves the relation flags alone do
     * not open a relationship mutation — the type has no `Update` for one to ride on, so
     * `/images/{id}/relationships/clips` is `GET`-only.
     */
    private static function images(bool $declaredLinks): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'images',
            fields: [Id::make()->example('img-1')->build(), Url::make('url')->example('https://cdn.example.com/cover.png')->build()],
            relations: [FakeRelationMetadata::toMany('clips', ['videos'])],
            tags: ['Media'],
            operations: [OperationType::FetchCollection, OperationType::FetchOne],
            // Declared links: a link object with static members and typed meta (one
            // member a request may hide, so `meta` lists only the others as required),
            // and a bare-string link.
            declaredLinks: $declaredLinks ? [
                DeclaredLink::make('download')
                    ->describedAs('Where to fetch the original file.')
                    ->title('Original')
                    ->type('image/png')
                    ->meta(
                        Str::make('method')->in(['GET'])->guaranteed()->describedAs('The HTTP method to use.')->example('GET'),
                        DateTime::make('expiresAt')->guaranteed()->describedAs('When the URL stops working.')->example('2026-10-26T12:00:00+00:00'),
                        ArrayHash::make('headers')->hidden(static fn(mixed $model, JsonApiRequestInterface $request): bool => false)->example(['Range' => 'bytes=0-']),
                    )
                    ->hrefUsing(static fn(mixed $model, JsonApiRequestInterface $request): ?string => null)
                    ->metaUsing(static fn(mixed $model, JsonApiRequestInterface $request): array => [])
                    ->example('https://cdn.example.com/originals/img-1.png')
                    ->build(),
                DeclaredLink::make('thumbnail')
                    ->hrefUsing(static fn(mixed $model, JsonApiRequestInterface $request): ?string => null)
                    ->example('https://cdn.example.com/thumbs/img-1.png')
                    ->build(),
            ] : [],
        );
    }

    /**
     * Unpaginated: a collection with no `page[…]` parameters at all. Its update answers
     * `204`, the other write that returns no resource document to shape.
     */
    private static function videos(bool $relatedOnly): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'videos',
            fields: [Id::make()->example('vid-1')->build(), Url::make('url')->example('https://cdn.example.com/intro.mp4')->build(), Integer::make('seconds')->example(90)->build()],
            filters: [
                WhereNotIn::make('seconds')->delimiter('|')->build(),
                WhereIdIn::make()->build(),
            ],
            tags: ['Media'],
            unpaginated: true,
            responses: [OperationType::Update->value => [new NoContent()]],
            actions: [
                ...($relatedOnly ? [new FakeActionMetadata('credit', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'credits', outputType: 'credits', tags: ['Media'])] : []),
                new FakeActionMetadata('takedown', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'takedowns', tags: ['Media']),
            ],
        );
    }

    /**
     * Typed document meta: a collection counting what is unread beside core's page members,
     * a fetch and update carrying an etag, a related endpoint serving the type, a delete and
     * actions whose documents declare their members, each with an example.
     */
    private static function notices(): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'notices',
            fields: [
                Id::make()->example('n-1')->build(),
                Str::make('message')->example('Your export is ready.')->build(),
            ],
            relations: [new FakeRelationMetadata('replies', ['notices'], true)],
            tags: ['People'],
            countable: true,
            actions: [
                new FakeActionMetadata('mark-read', ['POST'], ActionScope::Collection, ActionInputMode::None, responds: [
                    new ActionResource('notices', meta: [Integer::make('marked')->required()->describedAs('How many notices this call marked read.')->example(12)]),
                ], tags: ['People']),
                new FakeActionMetadata('snapshot', ['POST'], ActionScope::Resource, ActionInputMode::None, responds: [
                    new MetaResult(meta: [Boolean::make('unchanged')->required()->example(true)]),
                    new ActionCreated('notices', meta: [Str::make('snapshotOf')->required()->example('n-1')]),
                ], tags: ['People']),
            ],
            responses: [OperationType::Delete->value => [new MetaResult(meta: [Integer::make('archived')->required()->example(1)])]],
            documentMeta: [
                OperationType::FetchCollection->value => [
                    Integer::make('unread')->required()->describedAs('How many notices are unread.')->example(3),
                    Str::make('digest')->nullable(),
                ],
                OperationType::FetchOne->value => [Str::make('etag')->required()->example('W/"7"')],
                OperationType::Update->value => [Str::make('etag')->example('W/"8"')],
            ],
        );
    }

    /**
     * A singleton: the caller's one inbox at `/inbox`, fetched and updated with no `{id}`,
     * with read-only counts and a writable watermark. Its relation's endpoints and its
     * resource action, which also renders as a link, hang off `/inbox`.
     */
    private static function inboxes(): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'inboxes',
            fields: [
                Id::make()->example('42')->build(),
                Integer::make('unseen')->readOnly()->example(3)->build(),
                Integer::make('unread')->readOnly()->example(5)->build(),
                DateTime::make('seenUpTo')->example('2026-11-16T09:30:00+00:00')->build(),
            ],
            relations: [new FakeRelationMetadata('owner', ['people'], false, exampleId: '7')],
            uriType: 'inbox',
            tags: ['People'],
            operations: [OperationType::FetchOne, OperationType::Update],
            actions: [
                new FakeActionMetadata('mark-all-read', ['POST'], ActionScope::Resource, ActionInputMode::None, outputType: 'inboxes', tags: ['People']),
            ],
            actionLinks: [ActionLink::for('mark-all-read')->build()],
            singleton: true,
        );
    }

    /**
     * Related-only: no operations, no actions and no endpoint for its relation, so its
     * resources carry no `self` and its `<Type>ResourceLinks` lists only its declared link.
     * The videos `credit` action takes one as its request document and answers with one.
     */
    private static function credits(): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: 'credits',
            fields: [Id::make()->example('cre-1')->build(), Str::make('role')->required()->example('Director')->build()],
            relations: [new FakeRelationMetadata('person', ['people'], false, relatedEndpoint: false, relationshipEndpoint: false)],
            tags: ['Media'],
            operations: [],
            declaredLinks: [
                DeclaredLink::make('profile')
                    ->hrefUsing(static fn(mixed $model, JsonApiRequestInterface $request): ?string => null)
                    ->example('https://example.com/credits/cre-1')
                    ->build(),
            ],
            relatedOnly: true,
        );
    }
}
