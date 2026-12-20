<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\Accepted;
use haddowg\JsonApi\OpenApi\Metadata\AcceptedBody;
use haddowg\JsonApi\OpenApi\Metadata\ActionCreated;
use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ActionResource;
use haddowg\JsonApi\OpenApi\Metadata\ActionResponse;
use haddowg\JsonApi\OpenApi\Metadata\ActionResponses;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresActionDeprecation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresActionExtensions;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDefaultSort;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresNamedOperationExtensions;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresOperationExtensions;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresSortExample;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresWriteOnlyRelation;
use haddowg\JsonApi\OpenApi\Metadata\DescribesRawBody;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponseInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RawResult;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Resource\Deprecatable;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\DeclaresNestedFieldsetInterface;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\NestedFieldsetKeys;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Filter\AcceptsList;
use haddowg\JsonApi\Resource\Filter\FilterFamilyInterface;
use haddowg\JsonApi\Resource\Filter\HasDefaultValue;
use haddowg\JsonApi\Resource\Filter\ListValue;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Internal\KeyFamilyMatcher;
use haddowg\JsonApi\Resource\RequestMetaContext;
use haddowg\JsonApi\Resource\Sort\DescribedSort;
use haddowg\JsonApi\Resource\Sort\SortFamilyInterface;
use haddowg\JsonApi\Resource\Through\PivotRowRelations;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;

/**
 * Projects a type's HTTP surface into OpenAPI {@see PathItem}s — the full
 * path/operation projection:
 *
 * - **CRUD** — resource-level `GET`/`POST` on `/{uriType}` and `GET`/`PATCH`/`DELETE`
 *   on `/{uriType}/{id}`, honouring the per-type operation allow-list
 *   ({@see TypeMetadataInterface::operations()}).
 * - **Relationship & related endpoints** — per relation, gated by its endpoint
 *   exposure ({@see RelationMetadataInterface::exposesRelatedEndpoint()} /
 *   {@see RelationMetadataInterface::exposesRelationshipEndpoint()}) and mutation flags
 *   ({@see RelationMetadataInterface::allowsReplace()} / `allowsAdd` / `allowsRemove`):
 *   a related read on `…/{id}/{rel}` and the `GET`/`PATCH`/`POST`/`DELETE` linkage
 *   endpoints on `…/{id}/relationships/{rel}`. A to-one that refuses replacement keeps
 *   its `PATCH` while a `null` body can still clear it.
 * - **Custom actions** — per {@see ActionMetadataInterface}, mounted under the
 *   `-actions` segment (resource or collection scope), with input-mode-driven request
 *   bodies and per-action security.
 *
 * Each operation enumerates its concrete query parameters, request body and standard
 * error responses, and carries its tags ({@see TypeMetadataInterface::tags()})
 * plus the configured per-operation security requirement.
 *
 * It is a **pure** projector (no I/O, no Symfony): it composes the
 * {@see SchemaProjector} (for `filter[]` value schemas) and the OAS VO model, and
 * `$ref`s the component schemas the {@see OpenApiProjector} already emitted by their
 * stable {@see ComponentNaming} names.
 */
final class OperationProjector
{
    /**
     * The `sort` parameter schema's list of the sort families it accepts.
     */
    public const string SORT_FAMILIES_EXTENSION = 'x-sort-families';

    /**
     * The `filter` parameter schema's list of the filter families it accepts.
     */
    public const string FILTER_FAMILIES_EXTENSION = 'x-filter-families';

    /**
     * The extension on a `filter[<key>][]` parameter naming the list filter it carries
     * and whether that filter also takes the delimited `filter[<key>]` form.
     */
    public const string FILTER_LIST_EXTENSION = 'x-filter-list';

    /**
     * The `sort` parameter schema's list of the exact sort keys declared deprecated.
     */
    public const string DEPRECATED_SORTS_EXTENSION = 'x-deprecated-sorts';

    /**
     * The `sort` parameter schema's map from each described exact sort key to its
     * description.
     */
    public const string SORT_DESCRIPTIONS_EXTENSION = 'x-sort-descriptions';

    /**
     * The sentence every presence-triggered filter's description ends with.
     */
    public const string PRESENCE_NOTE = 'Applied when present; value ignored.';

    /**
     * The example of every presence-triggered filter's parameter: the value is ignored,
     * and `true` reads as the switch it is.
     */
    private const string PRESENCE_EXAMPLE = 'true';

    /**
     * The `format` values JSON Schema 2020-12 and OpenAPI 3.1 define for strings.
     */
    private const array STRING_FORMATS = [
        'date-time', 'date', 'time', 'duration', 'email', 'idn-email', 'hostname', 'idn-hostname',
        'ipv4', 'ipv6', 'uri', 'uri-reference', 'iri', 'iri-reference', 'uuid', 'uri-template',
        'json-pointer', 'relative-json-pointer', 'regex', 'byte', 'binary', 'password',
    ];

    /**
     * Where a backed enum a filter value declares is hoisted while {@see projectType()}
     * runs, or `null` to keep it inline.
     */
    private ?EnumComponentCollector $filterEnums = null;

    public function __construct(
        private readonly SchemaProjector $schemaProjector = new SchemaProjector(),
    ) {}

    /**
     * Builds every {@see PathItem} for `$type`, keyed by path template: its allowed
     * CRUD endpoints, its relations' exposed related / relationship endpoints, and its
     * custom-action endpoints. A type with no CRUD operation still contributes its
     * relationship reads and action paths (a standalone serializer with only actions,
     * say), but never a relationship mutation — that verb rides on the type's `Update`.
     *
     * A `$filterEnums` collector takes the backed enums the filters' values declare, and
     * each filter parameter references the enum's component instead of carrying the enum
     * inline.
     *
     * @return array<string, PathItem> path template → {@see PathItem}
     */
    public function projectType(TypeMetadataInterface $type, ServerMetadataInterface $server, ?EnumComponentCollector $filterEnums = null): array
    {
        return $this->withFilterEnums($filterEnums, fn(): array => $this->projectTypePaths($type, $server));
    }

    /**
     * Runs `$projection` with `$filterEnums` taking the backed enums its filter values
     * declare.
     *
     * @template T
     *
     * @param \Closure(): T $projection
     *
     * @return T
     */
    private function withFilterEnums(?EnumComponentCollector $filterEnums, \Closure $projection): mixed
    {
        $previous = $this->filterEnums;
        $this->filterEnums = $filterEnums;
        try {
            return $projection();
        } finally {
            $this->filterEnums = $previous;
        }
    }

    /**
     * @return array<string, PathItem>
     */
    private function projectTypePaths(TypeMetadataInterface $type, ServerMetadataInterface $server): array
    {
        ActionDeclarations::validateType($type);

        $operations = OperationEnumerator::forType($type);

        $paths = [];
        foreach ($operations as $operation) {
            $item = $paths[$operation->path] ?? (OperationEnumerator::isResourceScoped($operation)
                ? new PathItem(parameters: [$this->idPathParameter($type)])
                : new PathItem());
            $paths[$operation->path] = $item->withOperation($operation->method, $this->operation($type, $operation, $server));
        }

        $paths = $this->withDeclaredExtensions($type, $operations, $paths);

        return $this->withDeprecations($type, $operations, $paths);
    }

    /**
     * Marks the type's deprecated operations `deprecated: true`: every operation of a
     * deprecated type, each operation the type names in
     * {@see DeclaresDeprecation::deprecatedOperations()}, and each method of an action
     * declaring itself deprecated. A declared sunset appends a sentence naming its date
     * to the description of every operation of the type.
     *
     * @param list<EnumeratedOperation> $operations
     * @param array<string, PathItem>   $paths
     *
     * @return array<string, PathItem>
     */
    private function withDeprecations(TypeMetadataInterface $type, array $operations, array $paths): array
    {
        $declares = $type instanceof DeclaresDeprecation;
        $typeDeprecated = $declares && $type->isDeprecated();
        $sunset = $declares ? $type->sunset() : null;
        $named = $declares ? \array_fill_keys($type->deprecatedOperations(), true) : [];
        $known = [];

        foreach ($operations as $enumerated) {
            $action = $enumerated->action;
            if ($action === null) {
                $known[$enumerated->key->name()] = true;
            }
            $deprecated = $typeDeprecated
                || ($action === null && isset($named[$enumerated->key->name()]))
                || ($action instanceof DeclaresActionDeprecation && $action->isDeprecated());
            if (!$deprecated && $sunset === null) {
                continue;
            }

            $item = $paths[$enumerated->path];
            $operation = $item->operations[$enumerated->method];
            if ($deprecated) {
                $operation = $operation->withDeprecated(true);
            }
            if ($sunset !== null) {
                $sentence = 'This operation may stop responding on or after ' . $sunset->format('Y-m-d') . ', its sunset date.';
                $operation = $operation->withDescription($operation->description === null ? $sentence : $operation->description . "\n\n" . $sentence);
            }
            $paths[$enumerated->path] = $item->withOperation($enumerated->method, $operation);
        }

        foreach (\array_keys($named) as $name) {
            $key = OperationKey::tryFromName((string) $name);
            if ($key === null || !isset($known[$key->name()])) {
                throw new \InvalidArgumentException(\sprintf(
                    'The type "%s" declares the operation "%s" deprecated, which it does not expose. Name one of: %s. Deprecate an action through its own metadata.',
                    $type->type(),
                    $name,
                    \implode(', ', \array_keys($known)),
                ));
            }
        }

        return $paths;
    }

    /**
     * Marks a queried relation's relationship and related reads with
     * `x-mcp.parentLinkage: false`: a parent's document never renders the relation's `data`,
     * so an MCP server points the parent's slot at whichever of the two it has. A declared `x-mcp` object keeps its members
     * and wins on `parentLinkage`; any other declared value, such as `false`, stays as it is.
     *
     * @param array<string, mixed> $extensions
     *
     * @return array<string, mixed>
     */
    private static function withParentLinkage(array $extensions): array
    {
        $declared = $extensions['x-mcp'] ?? [];
        if (\is_array($declared)) {
            $extensions['x-mcp'] = ['parentLinkage' => false, ...$declared];
        }

        return $extensions;
    }

    /**
     * Stamps the type's declared vendor extensions on each of its operations: the
     * type-wide set everywhere, then a CRUD operation's own set, then the set declared
     * under the operation's name, each merged over the last. A queried relation's
     * relationship and related reads then gain `x-mcp.parentLinkage: false`
     * ({@see withParentLinkage()}).
     *
     * @param list<EnumeratedOperation> $operations
     * @param array<string, PathItem>   $paths
     *
     * @return array<string, PathItem>
     */
    private function withDeclaredExtensions(TypeMetadataInterface $type, array $operations, array $paths): array
    {
        $typeWide = $type instanceof DeclaresOperationExtensions ? VendorExtensions::normalise($type->extensions()) : [];
        $named = $type instanceof DeclaresNamedOperationExtensions ? $type->namedOperationExtensions() : [];
        $known = [];

        foreach ($operations as $enumerated) {
            $extensions = $typeWide;
            $crudOperation = $enumerated->key->kind->operationType();
            if ($crudOperation !== null && $type instanceof DeclaresOperationExtensions) {
                $extensions = [...$extensions, ...VendorExtensions::normalise($type->operationExtensions($crudOperation))];
            }
            if ($enumerated->action === null) {
                $name = $enumerated->key->name();
                $known[$name] = true;
                $extensions = [...$extensions, ...VendorExtensions::normalise($named[$name] ?? [])];
                if (\in_array($enumerated->key->kind, [OperationKind::FetchRelationship, OperationKind::FetchRelated], true) && $enumerated->relation !== null && RelationFacts::queriesMembers($enumerated->relation)) {
                    $extensions = self::withParentLinkage($extensions);
                }
            }

            // An action's own extensions are already on its operation, and win.
            $item = $paths[$enumerated->path];
            $operation = $item->operations[$enumerated->method];
            if ($extensions !== []) {
                $paths[$enumerated->path] = $item->withOperation($enumerated->method, $operation->withExtensions([...$extensions, ...$operation->extensions()]));
            }
        }

        foreach (\array_keys($named) as $name) {
            $key = OperationKey::tryFromName((string) $name);
            if ($key === null || !isset($known[$key->name()])) {
                throw new \InvalidArgumentException(\sprintf(
                    'The type "%s" declares extensions for the operation "%s", which it does not expose. Name one of: %s.',
                    $type->type(),
                    $name,
                    \implode(', ', \array_keys($known)),
                ));
            }
        }

        return $paths;
    }

    /**
     * Builds one enumerated operation.
     */
    private function operation(TypeMetadataInterface $type, EnumeratedOperation $operation, ServerMetadataInterface $server): Operation
    {
        $relation = $operation->relation;
        $action = $operation->action;
        $id = $operation->operationId;
        $tags = $operation->tags;
        $scopes = OperationScopes::of($server)?->forOperation($operation) ?? [];

        $built = match (true) {
            $operation->key->kind === OperationKind::FetchCollection => $this->fetchCollectionOperation($type, $server, $id, $tags, $scopes),
            $operation->key->kind === OperationKind::Create => $this->createOperation($type, $server, $id, $tags, $scopes),
            $operation->key->kind === OperationKind::FetchOne => $this->fetchOneOperation($type, $server, $id, $tags, $scopes),
            $operation->key->kind === OperationKind::Update => $this->updateOperation($type, $server, $id, $tags, $scopes),
            $operation->key->kind === OperationKind::Delete => $this->deleteOperation($type, $server, $id, $tags, $scopes),
            $action !== null => $this->actionOperation($type, $action, $server, $scopes, $operation)->withOperationId($id),
            $relation === null => throw new \LogicException(\sprintf('The "%s" operation names no relation.', $operation->key->name())),
            $operation->key->kind === OperationKind::FetchRelated => $this->relatedOperation($type, $relation, $server, $id, $tags, $scopes),
            $operation->key->kind === OperationKind::FetchRelationship => $this->relationshipFetchOperation($type, $relation, $server, $id, $tags, $scopes),
            default => $this->relationshipMutationOperation($type, $relation, $operation->key->kind, $server, $id, $tags, $scopes),
        };

        $relatedQuery = OperationFacts::relatedQueryType($type, $operation, $server);

        return $relatedQuery === null ? $built : $built->withParameter(Reference::to('parameters', self::relatedQueryComponentName($relatedQuery)));
    }

    // ---- Operations -------------------------------------------------------------

    /**
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function fetchCollectionOperation(TypeMetadataInterface $type, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $parameters = $this->concatParameters(
            $this->filterParameters($type->filters(), $type->fields(), $server, type: $type->type()),
            [$this->sortParameter($type->sorts(), [], self::typeSortExample($type))],
            $this->documentShapeParameters($type, $server),
            $this->pageParameters($type->pageSchema(), $server),
            [$this->withCountParameter(OperationFacts::collectionWithCountTokens($type), $server)],
        );

        $security = $this->securityFor($type, OperationType::FetchCollection, $server);

        $security = $this->scoped($security, $scopes, $server);

        $responses = new Responses();
        foreach ($type->responsesFor(OperationType::FetchCollection) as $response) {
            $responses = $responses->with((string) $response->status(), $this->fetchCollectionSuccessResponse($type, $response));
        }
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '406', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'List ' . TypeNoun::of($type)->plural,
            description: $this->crudOperationDescription($type, OperationType::FetchCollection),
            operationId: $operationId,
            parameters: $parameters,
            security: $security,
        );
    }

    /**
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function fetchOneOperation(TypeMetadataInterface $type, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $parameters = $this->concatParameters(
            $this->documentShapeParameters($type, $server),
            [$this->withCountParameter(OperationFacts::resourceWithCountTokens($type), $server)],
        );

        $security = $this->securityFor($type, OperationType::FetchOne, $server);

        $security = $this->scoped($security, $scopes, $server);

        $responses = new Responses();
        foreach ($type->responsesFor(OperationType::FetchOne) as $response) {
            $responses = $responses->with((string) $response->status(), $this->fetchOneSuccessResponse($type, $response));
        }
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '404', '406', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'Fetch ' . self::singularNoun($type),
            description: $this->crudOperationDescription($type, OperationType::FetchOne),
            operationId: $operationId,
            parameters: $parameters,
            security: $security,
        );
    }

    /**
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function createOperation(TypeMetadataInterface $type, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $base = ComponentNaming::base($type->type());

        $requestSchema = $this->typedRequest($type, OperationType::Create, Schema::ref(ComponentNaming::schemaRef($base . 'CreateRequest')));

        $declared = $type->responsesFor(OperationType::Create);

        $responses = new Responses();
        foreach ($declared as $response) {
            $responses = $responses->with((string) $response->status(), $this->createSuccessResponse($type, $response, $server));
        }
        $security = $this->securityFor($type, OperationType::Create, $server);
        $security = $this->scoped($security, $scopes, $server);
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '404', '406', '409', '415', '422', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'Create ' . TypeNoun::of($type)->withArticle(),
            description: $this->crudOperationDescription($type, OperationType::Create),
            operationId: $operationId,
            parameters: OperationFacts::declaresStatus($declared, 201) ? $this->resourceDocumentParameters($type, $server) : [],
            requestBody: RequestBody::ofSchema($requestSchema ?? Schema::ref(ComponentNaming::schemaRef($base . 'CreateRequest'))),
            security: $security,
        );
    }

    /**
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function updateOperation(TypeMetadataInterface $type, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $base = ComponentNaming::base($type->type());

        $requestSchema = $this->typedRequest($type, OperationType::Update, Schema::ref(ComponentNaming::schemaRef($base . 'UpdateRequest')));

        $declared = $type->responsesFor(OperationType::Update);

        $responses = new Responses();
        foreach ($declared as $response) {
            $responses = $responses->with((string) $response->status(), $this->updateSuccessResponse($type, $response, $server));
        }
        $security = $this->securityFor($type, OperationType::Update, $server);
        $security = $this->scoped($security, $scopes, $server);
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '404', '406', '409', '415', '422', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'Update ' . self::singularNoun($type),
            description: $this->crudOperationDescription($type, OperationType::Update),
            operationId: $operationId,
            parameters: OperationFacts::declaresStatus($declared, 200) ? $this->resourceDocumentParameters($type, $server) : [],
            requestBody: RequestBody::ofSchema($requestSchema ?? Schema::ref(ComponentNaming::schemaRef($base . 'UpdateRequest'))),
            security: $security,
        );
    }

    /**
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function deleteOperation(TypeMetadataInterface $type, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $security = $this->securityFor($type, OperationType::Delete, $server);
        $security = $this->scoped($security, $scopes, $server);

        $responses = new Responses();
        foreach ($type->responsesFor(OperationType::Delete) as $response) {
            $responses = $responses->with((string) $response->status(), $this->deleteSuccessResponse($type, $response));
        }
        // A delete declaring its request `meta` takes a body, so it negotiates the
        // `Content-Type` and validates the body.
        $meta = TypedRequestMeta::forOperation($type, RequestMetaContext::forOperation(OperationType::Delete));
        $statuses = $meta->isEmpty() ? ['400', '403', '404', '406', '500'] : ['400', '403', '404', '406', '415', '422', '500'];
        $responses = $this->withErrorResponses($responses, $this->authStatuses($statuses, $security, $server->defaultSecurity()));
        $requestSchema = $this->typedRequest($type, OperationType::Delete, null);

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'Delete ' . TypeNoun::of($type)->withArticle(),
            description: $this->crudOperationDescription($type, OperationType::Delete),
            operationId: $operationId,
            requestBody: $requestSchema === null ? null : RequestBody::ofSchema($requestSchema, required: TypedRequestMeta::hasRequired($meta, $this->schemaProjector)),
            security: $security,
        );
    }

    // ---- Per-operation success responses ----------------------------------------

    /**
     * The concrete {@see Response} for one declared create success response. `201` is
     * the created-resource shape, `204` a bodyless create, `202` the async-accept shape.
     * The `201` carries `Location` only when the type serves fetch-one: the header names
     * the created resource's URL, and a server sends none for a URL it doesn't serve.
     */
    private function createSuccessResponse(TypeMetadataInterface $type, OperationResponseInterface $response, ServerMetadataInterface $server): Response
    {
        return match ($response->status()) {
            201 => new Response(
                'The created ' . TypeNoun::of($type)->singular . '.',
                headers: \in_array(OperationType::FetchOne, $type->operations(), true)
                    ? ['Location' => new Header(
                        'The URL of the created resource.',
                        schema: Schema::ofType('string')->withFormat('uri-reference'),
                    )]
                    : [],
                content: [MediaType::JSON_API => MediaType::ofSchema($this->typedDocument($type, OperationType::Create, 'Document'))],
            ),
            204 => Response::noContent('The resource was created; no content is returned.'),
            202 => $this->acceptedResponse($this->jobTypeOf($response), $server, $this->typedAccepted($type, OperationType::Create, $response, $server)),
            default => throw $this->unexpectedResponse(OperationType::Create, $response->status()),
        };
    }

    /**
     * The concrete {@see Response} for one declared update success response. `200` is
     * the updated-resource shape, `204` a bodyless update, `202` the async-accept shape.
     */
    private function updateSuccessResponse(TypeMetadataInterface $type, OperationResponseInterface $response, ServerMetadataInterface $server): Response
    {
        return match ($response->status()) {
            200 => Response::ofSchema(
                'The updated ' . TypeNoun::of($type)->singular . '.',
                $this->typedDocument($type, OperationType::Update, 'Document'),
            ),
            204 => Response::noContent('The resource was updated; no content is returned.'),
            202 => $this->acceptedResponse($this->jobTypeOf($response), $server, $this->typedAccepted($type, OperationType::Update, $response, $server)),
            default => throw $this->unexpectedResponse(OperationType::Update, $response->status()),
        };
    }

    /**
     * The concrete {@see Response} for one declared delete success response. `204` is
     * the bodyless delete, `200` a meta-only document.
     */
    private function deleteSuccessResponse(TypeMetadataInterface $type, OperationResponseInterface $response): Response
    {
        return match ($response->status()) {
            204 => Response::noContent('The resource was deleted.'),
            200 => Response::ofSchema(
                'The resource was deleted; a meta-only document is returned.',
                TypedDocumentMeta::reference(
                    Schema::ref(ComponentNaming::schemaRef('MetaDocument')),
                    TypedDocumentMeta::operationDocument($type->type(), OperationKey::crud(OperationType::Delete)),
                    TypedDocumentMeta::forDelete($type),
                ),
            ),
            default => throw $this->unexpectedResponse(OperationType::Delete, $response->status()),
        };
    }

    /**
     * The concrete {@see Response} for one declared fetch-one success response. `200`
     * is the resource document, `303` the async-completion redirect (headers only).
     */
    private function fetchOneSuccessResponse(TypeMetadataInterface $type, OperationResponseInterface $response): Response
    {
        return match ($response->status()) {
            200 => Response::ofSchema(
                'The requested ' . TypeNoun::of($type)->singular . '.',
                $this->typedDocument($type, OperationType::FetchOne, 'Document'),
            ),
            303 => $this->seeOtherResponse($response instanceof SeeOther ? $response->description : null),
            default => throw $this->unexpectedResponse(OperationType::FetchOne, $response->status()),
        };
    }

    /**
     * The concrete {@see Response} for one declared fetch-collection success response
     * (`200`, the collection document).
     */
    private function fetchCollectionSuccessResponse(TypeMetadataInterface $type, OperationResponseInterface $response): Response
    {
        return match ($response->status()) {
            200 => Response::ofSchema(
                'A collection of ' . TypeNoun::of($type)->plural . '.',
                $this->typedDocument($type, OperationType::FetchCollection, 'Collection'),
            ),
            default => throw $this->unexpectedResponse(OperationType::FetchCollection, $response->status()),
        };
    }

    /**
     * The document a CRUD operation answers with: the type's shared `<Type><suffix>`, or the
     * operation's own when the type declares its `meta` ({@see TypedDocumentMeta}).
     */
    private function typedDocument(TypeMetadataInterface $type, OperationType $operation, string $suffix): Schema
    {
        return TypedDocumentMeta::reference(
            Schema::ref(ComponentNaming::schemaRef(ComponentNaming::base($type->type()) . $suffix)),
            TypedDocumentMeta::operationDocument($type->type(), OperationKey::crud($operation)),
            TypedDocumentMeta::forOperation($type, $operation),
        );
    }

    /**
     * The `202` document of a CRUD write whose {@see Accepted} declares its `meta`, or
     * `null` for the shared job document.
     */
    private function typedAccepted(TypeMetadataInterface $type, OperationType $operation, OperationResponseInterface $response, ServerMetadataInterface $server): ?Schema
    {
        $jobType = $response->status() === 202 ? $response->jobType() : null;
        if ($jobType === null || $this->typeNamed($jobType, $server) === null) {
            return null;
        }
        $meta = TypedDocumentMeta::forAccepted($type, $operation);

        return $meta->isEmpty() ? null : Schema::ref(ComponentNaming::schemaRef(TypedDocumentMeta::acceptedDocument($type->type(), OperationKey::crud($operation))));
    }

    /**
     * The request document a CRUD write takes: the type's shared one, or the write's own
     * when the type declares its request `meta` ({@see TypedRequestMeta}). `null` for a
     * write that takes no body and declares nothing.
     */
    private function typedRequest(TypeMetadataInterface $type, OperationType $operation, ?Schema $shared): ?Schema
    {
        return TypedRequestMeta::reference(
            $shared,
            TypedRequestMeta::requestDocument($type->type(), OperationKey::crud($operation)),
            TypedRequestMeta::forOperation($type, RequestMetaContext::forOperation($operation)),
        );
    }

    /**
     * The `202 Accepted` async-accept response: the pollable `$jobType` job document,
     * with `Content-Location` (the poll URL) and `Retry-After` (the poll hint) headers.
     */
    private function acceptedResponse(string $jobType, ServerMetadataInterface $server, ?Schema $document = null): Response
    {
        return new Response(
            'The request was accepted for asynchronous processing.',
            headers: [
                'Content-Location' => new Header(
                    'The URL of the job resource to poll for completion.',
                    schema: Schema::ofType('string')->withFormat('uri-reference'),
                ),
                'Retry-After' => new Header(
                    'The number of seconds to wait before polling the job resource.',
                    schema: Schema::ofType('integer'),
                ),
            ],
            content: [MediaType::JSON_API => MediaType::ofSchema($document ?? $this->documentSchemaOf($jobType, $server))],
        );
    }

    /**
     * The `303 See Other` async-completion response: a `Location` header pointing at
     * the produced resource, no body.
     */
    private function seeOtherResponse(?string $description = null): Response
    {
        return new Response(
            $description ?? 'The asynchronous operation is complete; follow Location to the produced resource.',
            headers: ['Location' => new Header(
                'The URL of the produced resource.',
                schema: Schema::ofType('string')->withFormat('uri-reference'),
            )],
        );
    }

    /**
     * An action's `303`, answering any request that does not prefer JSON:API: `Location`
     * is the URL the action produced, and the response is never cached.
     */
    private function actionSeeOtherResponse(SeeOther $declared): Response
    {
        return new Response(
            $declared->description ?? 'Redirects to the URL the action produced.',
            headers: [
                'Location' => new Header(
                    'The URL the action produced.',
                    required: true,
                    schema: Schema::ofType('string')->withFormat('uri-reference'),
                ),
                ...self::noStoreHeader(),
            ],
        );
    }

    /**
     * An action's `200` location document, answering a request that prefers JSON:API.
     * The schema is the shared `LocationDocument`, its `type` narrowed to the declared
     * media type, or only exemplified by it when the type varies
     * ({@see SeeOther::typeVaries()}). `$declared200` is a `200` JSON:API body the action
     * also declares, which the location document joins in a `oneOf`.
     */
    private function actionLocationResponse(SeeOther $declared, string $mediaType, ?Response $declared200): Response
    {
        $type = Schema::ofType('string');
        $schema = Schema::create()->withAllOf([
            Schema::ref(ComponentNaming::schemaRef('LocationDocument')),
            Schema::ofType('object')->withProperty(
                'links',
                Schema::ofType('object')->withProperty(
                    'location',
                    Schema::ofType('object')->withProperty('type', $declared->typeVaries() ? $type->withExample($mediaType) : $type->withConst($mediaType)),
                ),
            ),
        ]);

        $existing = $declared200?->content[MediaType::JSON_API]->schema ?? null;
        if ($declared200 !== null && $existing !== null) {
            return $declared200
                ->withDescription($declared200->description . ' ' . ($declared->description ?? 'Or the URL the action produced, as its `location` link.'))
                ->withMediaType(MediaType::JSON_API, MediaType::ofSchema(Schema::create()->withOneOf([
                    $existing instanceof Schema ? $existing : Schema::ref($existing->ref),
                    $schema,
                ])))
                ->withHeaders([...$declared200->headers, ...self::noStoreHeader()]);
        }

        return Response::ofSchema($declared->description ?? 'The URL the action produced, as its `location` link.', $schema)->withHeaders(self::noStoreHeader());
    }

    /**
     * @return array{Cache-Control: Header}
     */
    private static function noStoreHeader(): array
    {
        return ['Cache-Control' => new Header(
            '`no-store` unless the action sets its own: the URL may be short-lived.',
            schema: Schema::ofType('string'),
        )];
    }

    /**
     * The job type of a `202` response, guaranteed non-null by
     * {@see \haddowg\JsonApi\OpenApi\Metadata\OperationResponses::validate()}; the
     * guard is defensive against a hand-built metadata source.
     */
    private function jobTypeOf(OperationResponseInterface $response): string
    {
        $jobType = $response->jobType();
        if ($jobType === null) {
            throw new \LogicException('A 202 Accepted response was declared without a job type.');
        }

        return $jobType;
    }

    /**
     * A guard for a status a validated response set should never contain for the
     * given operation (defensive against a hand-built metadata source).
     */
    private function unexpectedResponse(OperationType $operation, int $status): \LogicException
    {
        return new \LogicException(\sprintf(
            'Status %d is not a valid success response for the %s operation.',
            $status,
            $operation->value,
        ));
    }

    /**
     * The description for one CRUD operation: the type's declared override (
     * {@see TypeMetadataInterface::operationDescription()}) when present, else a
     * generated default describing the operation in terms of the type — fuller than
     * the terse `summary`.
     */
    private function crudOperationDescription(TypeMetadataInterface $type, OperationType $operation): string
    {
        $declared = $type->operationDescription($operation);
        if ($declared !== null) {
            return $declared;
        }

        $noun = TypeNoun::of($type);
        if (OperationEnumerator::isSingleton($type)) {
            return match ($operation) {
                OperationType::FetchOne => 'Returns the caller\'s ' . $noun->singular . '.',
                OperationType::Update => 'Updates the caller\'s ' . $noun->singular . ', applying the supplied attributes and relationships.',
                default => throw new \LogicException(\sprintf('A singleton serves no %s operation.', $operation->value)),
            };
        }

        return match ($operation) {
            OperationType::FetchCollection => 'Returns a ' . ($type->pageSchema() !== null ? 'paginated ' : '') . 'collection of ' . $noun->plural . '.',
            OperationType::FetchOne => 'Returns a single ' . $noun->singular . ' by its `id`.',
            OperationType::Create => 'Creates a new ' . $noun->singular . ' from the supplied attributes and relationships.',
            OperationType::Update => 'Updates an existing ' . $noun->singular . ', applying the supplied attributes and relationships.',
            OperationType::Delete => 'Deletes the ' . $noun->singular . ' identified by its `id`.',
            default => throw new \LogicException(\sprintf('%s is not a resource operation.', $operation->value)),
        };
    }

    /**
     * The type's noun with an article, or as the caller's own for a singleton, which has one
     * resource per caller.
     */
    private static function singularNoun(TypeMetadataInterface $type): string
    {
        return OperationEnumerator::isSingleton($type) ? 'the caller\'s ' . TypeNoun::of($type)->singular : TypeNoun::of($type)->withArticle();
    }

    // ---- Relationship & related endpoints -------------------------------------

    /**
     * Whether the relation is declared unconditionally write-only
     * ({@see DeclaresWriteOnlyRelation}).
     */
    private static function isWriteOnly(RelationMetadataInterface $relation): bool
    {
        return $relation instanceof DeclaresWriteOnlyRelation && $relation->isWriteOnly();
    }

    /**
     * The related-resource read operation (`GET /{uriType}/{id}/{rel}`) → a **related
     * document** ($ref the related type's collection for a to-many, the per-relation
     * nullable related document for a to-one). A to-many related collection reuses the
     * CRUD query parameters scoped to the relation's own filters/sorts/pagination/
     * includes.
     *
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function relatedOperation(TypeMetadataInterface $type, RelationMetadataInterface $relation, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $base = ComponentNaming::base($type->type());
        $relBase = $base . ComponentNaming::base($relation->name());

        // A related endpoint returns the **related** resource(s) as primary data, so its
        // `?include` and `fields[]` are scoped to the related type(s) — not the parent.
        $includeParameter = $this->includeParameter($relation->relatedIncludablePaths());
        $fieldsParameters = $this->relatedFieldsParameters($relation, $server);

        $document = TypedDocumentMeta::operationDocument($type->type(), OperationKey::relation(OperationKind::FetchRelated, $relation->name()));
        $meta = TypedDocumentMeta::forRelated($relation, $server);
        if ($relation->isToMany()) {
            $responseRef = TypedDocumentMeta::reference($this->relatedCollectionResponseRef($relBase), $document, $meta);
            $parameters = $this->concatParameters(
                $this->relatedFilterParameters($relation, $server, $type),
                [$this->sortParameter(OperationFacts::relatedSortVocabulary($relation, $server), RelationFacts::defaultSort($relation), $this->relationSortExample($relation, $server))],
                [$includeParameter],
                $fieldsParameters,
                $this->pageParameters($relation->pageSchema(), $server),
                [$this->withCountParameter(OperationFacts::relatedWithCountTokens($relation, $server), $server)],
            );
            $successDescription = 'The related ' . $relation->name() . ' collection.';
        } else {
            $responseRef = TypedDocumentMeta::reference(Schema::ref(ComponentNaming::schemaRef($relBase . 'RelatedDocument')), $document, $meta);
            // A MONOMORPHIC to-one related endpoint honours the related resource's
            // `filter[]` vocabulary (a relation filter that excludes the target nulls the
            // linkage), but not `sort`/`page` (a to-one is not a collection; those are
            // simply not advertised). A POLYMORPHIC to-one (MorphTo) has no shared filter
            // vocabulary — any filter `400`s — so it advertises none, even over one type.
            $parameters = $this->concatParameters(
                RelationFacts::monomorphicType($relation) !== null
                    ? $this->relatedFilterParameters($relation, $server, $type)
                    : [],
                [$includeParameter],
                $fieldsParameters,
                [$this->withCountParameter(OperationFacts::toOneRelatedWithCountTokens($relation, $server), $server)],
            );
            $successDescription = 'The related ' . $relation->name() . ' resource.';
        }

        // A related read mirrors a fetch, but the relation's own declared read security
        // OVERRIDES the parent's (a relation may be more *or* less permissive than the
        // type it hangs off).
        $security = $this->relationSecurityFor($relation->securityRead(), $type, OperationType::FetchOne, $server);
        $security = $this->scoped($security, $scopes, $server);

        $responses = (new Responses())
            ->with('200', Response::ofSchema($successDescription, $responseRef));
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '404', '406', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: 'Fetch the related ' . $relation->name() . ' of ' . self::singularNoun($type),
            description: $this->relationDescription(
                $relation,
                $relation->isToMany()
                    ? 'Returns the related `' . $relation->name() . '` resources of ' . self::singularNoun($type) . '.'
                    : 'Returns the related `' . $relation->name() . '` resource of ' . self::singularNoun($type) . '.',
            ),
            operationId: $operationId,
            parameters: $parameters,
            // A related read mirrors a fetch — it carries security iff fetch-one does.
            security: $security,
        );
    }

    /**
     * The relationship-linkage read (`GET …/relationships/{rel}`), which mirrors a fetch.
     *
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function relationshipFetchOperation(TypeMetadataInterface $type, RelationMetadataInterface $relation, ServerMetadataInterface $server, string $operationId, array $tags, array $scopes): Operation
    {
        $documentRef = $this->relationshipDocumentRef($type, $relation);
        $parent = self::singularNoun($type);

        // A **monomorphic to-one** relationship endpoint honours the related resource's
        // `filter[]` vocabulary (a relation filter that excludes the target nulls the
        // linkage). A **monomorphic to-many** relationship endpoint is a real queryable,
        // paginated linkage collection at parity with the related endpoint: `filter[]`/
        // `sort`/`page` (+`withCount` when countable) scope against the same merged
        // vocabulary, the page-1 linkage rendering with the relationship object's
        // pagination links. A **polymorphic** relationship endpoint (to-one or to-many — members
        // span types, no single related provider or shared vocabulary) takes no query
        // parameters: the host rejects a requested `filter`/`sort`/`page` there with a `400`.
        // A to-many whose members are stored pairs pages them like its related endpoint, so
        // it takes `page` (+`withCount` when countable), and filters and sorts their link
        // rows by the relation's own pivot vocabulary, the one its related endpoint takes.
        if (!$relation->isToMany()) {
            $getParameters = RelationFacts::monomorphicType($relation) !== null
                ? $this->relatedFilterParameters($relation, $server, $type)
                : [];
        } elseif (RelationFacts::monomorphicType($relation) !== null) {
            $getParameters = $this->concatParameters(
                $this->relatedFilterParameters($relation, $server, $type),
                [$this->sortParameter(OperationFacts::relatedSortVocabulary($relation, $server), RelationFacts::defaultSort($relation), $this->relationSortExample($relation, $server))],
                $this->pageParameters($relation->pageSchema(), $server),
                [$this->withCountParameter(OperationFacts::relationshipWithCountTokens($relation), $server)],
            );
        } elseif (RelationFacts::identifiesMembers($relation)) {
            $getParameters = $this->concatParameters(
                $this->relatedFilterParameters($relation, $server, $type),
                [$this->sortParameter(OperationFacts::relatedSortVocabulary($relation, $server), RelationFacts::defaultSort($relation), $this->relationSortExample($relation, $server))],
                $this->pageParameters($relation->pageSchema(), $server),
                [$this->withCountParameter(OperationFacts::relationshipWithCountTokens($relation), $server)],
            );
        } else {
            $getParameters = [];
        }
        // The relation's declared read security overrides the parent's fetch gate.
        $getSecurity = $this->scoped($this->relationSecurityFor($relation->securityRead(), $type, OperationType::FetchOne, $server), $scopes, $server);
        $getResponses = (new Responses())
            ->with('200', Response::ofSchema('The ' . $relation->name() . ' relationship linkage.', $documentRef));

        return new Operation(
            responses: $this->withErrorResponses($getResponses, $this->authStatuses(['400', '403', '404', '406', '500'], $getSecurity, $server->defaultSecurity())),
            tags: $tags,
            summary: 'Fetch the ' . $relation->name() . ' relationship of ' . $parent,
            description: $this->relationDescription(
                $relation,
                'Returns the `' . $relation->name() . '` relationship linkage of ' . $parent . '.',
            ),
            operationId: $operationId,
            parameters: $getParameters,
            security: $getSecurity,
        );
    }

    private function relationshipDocumentRef(TypeMetadataInterface $type, RelationMetadataInterface $relation): Schema
    {
        return Schema::ref(ComponentNaming::schemaRef(ComponentNaming::base($type->type()) . ComponentNaming::base($relation->name()) . 'RelationshipDocument'));
    }

    /**
     * One relationship-mutation operation (`PATCH`/`POST`/`DELETE` on
     * `…/relationships/{rel}`): a relationship-document request body and a
     * `200` (echoing the linkage) plus the enumerated error responses.
     *
     * It takes no `?include` / `fields[<type>]`: the echoed document is linkage-only, and
     * {@see \haddowg\JsonApi\Transformer\DocumentTransformer::transformRelationshipDataMembers()}
     * emits no `included` member for it however the request is spelled.
     *
     * @param list<string> $tags
     * @param list<string> $scopes the scopes the operation needs
     */
    private function relationshipMutationOperation(
        TypeMetadataInterface $type,
        RelationMetadataInterface $relation,
        OperationKind $kind,
        ServerMetadataInterface $server,
        string $operationId,
        array $tags,
        array $scopes,
    ): Operation {
        $documentRef = $this->relationshipDocumentRef($type, $relation);
        $parent = self::singularNoun($type);
        [$summary, $defaultDescription] = match (true) {
            // A to-one that refuses replacement takes only `null` here.
            $kind === OperationKind::UpdateRelationship && RelationFacts::isClearOnlyOnUpdate($type, $relation) => [
                'Clear the ' . $relation->name() . ' relationship of ' . $parent,
                'Clears the `' . $relation->name() . '` relationship of ' . $parent . '. It accepts only `null` linkage, which removes the current linkage. The relationship cannot be set to another resource.',
            ],
            $kind === OperationKind::UpdateRelationship => [
                'Replace the ' . $relation->name() . ' relationship of ' . $parent,
                'Fully replaces the `' . $relation->name() . '` relationship of ' . $parent . ' with the supplied linkage.',
            ],
            $kind === OperationKind::AddRelationship => [
                'Add to the ' . $relation->name() . ' relationship of ' . $parent,
                'Adds the supplied members to the `' . $relation->name() . '` relationship of ' . $parent . '.'
                    . (RelationFacts::addUpdatesPivot($type, $relation) ? ' A member already in the relationship has its writable pivot values updated.' : ''),
            ],
            $kind === OperationKind::RemoveRelationship => [
                'Remove from the ' . $relation->name() . ' relationship of ' . $parent,
                'Removes the supplied members from the `' . $relation->name() . '` relationship of ' . $parent . '.',
            ],
            default => throw new \LogicException(\sprintf('"%s" is not a relationship mutation.', $kind->value)),
        };

        // A relationship mutation mirrors an update, but the relation's own declared
        // mutation security OVERRIDES the parent's update gate.
        $security = $this->relationSecurityFor($relation->securityMutate(), $type, OperationType::Update, $server);
        $security = $this->scoped($security, $scopes, $server);

        // The handler echoes the linkage (`200`), except for a write-only relation, whose
        // linkage is never rendered: that mutation answers `204`. A type declaring the
        // write's document `meta` for the relation answers a meta-only `200` instead.
        $documentMeta = TypedDocumentMeta::forRelationshipWrite($type, $kind, $relation->name());
        $responses = match (true) {
            !$documentMeta->isEmpty() => (new Responses())->with('200', Response::ofSchema(
                'The ' . $relation->name() . ' relationship was updated; a meta-only document is returned.',
                Schema::ref(ComponentNaming::schemaRef(TypedDocumentMeta::operationDocument($type->type(), OperationKey::relation($kind, $relation->name())))),
            )),
            self::isWriteOnly($relation) => (new Responses())->with('204', Response::noContent('The ' . $relation->name() . ' relationship was updated.')),
            default => (new Responses())->with('200', Response::ofSchema('The updated ' . $relation->name() . ' relationship linkage.', $documentRef)),
        };
        $responses = $this->withErrorResponses($responses, $this->authStatuses(['400', '403', '404', '406', '409', '415', '422', '500'], $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $tags,
            summary: $summary,
            description: $this->relationWriteDescription($relation, $defaultDescription),
            operationId: $operationId,
            requestBody: RequestBody::ofSchema($this->relationshipRequestBody($type, $relation, $kind, $documentRef)),
            security: $security,
        );
    }

    /**
     * A relationship mutation's request body. A relation whose write linkage differs from
     * a read's, such as a pivot-backed one whose request linkage types `meta.pivot` with the
     * request pivot shape, takes its own request document. A full replacement sets the whole membership, so its linkage carries the
     * relation's item bounds for an update; an addition or a removal carries a delta and
     * takes none.
     */
    private function relationshipRequestBody(TypeMetadataInterface $type, RelationMetadataInterface $relation, OperationKind $kind, Schema $documentRef): Schema
    {
        $body = RelationFacts::splitsWriteLinkage($type, $relation)
            ? Schema::ref(ComponentNaming::schemaRef(ComponentNaming::base($type->type()) . ComponentNaming::base($relation->name()) . 'RelationshipRequest'))
            : $documentRef;
        $body = TypedRequestMeta::reference(
            $body,
            TypedRequestMeta::requestDocument($type->type(), OperationKey::relation($kind, $relation->name())),
            TypedRequestMeta::forOperation($type, TypedRequestMeta::relationshipContext($relation, $kind)),
        ) ?? $body;
        if ($kind !== OperationKind::UpdateRelationship) {
            return $body;
        }

        $narrowing = RelationFacts::writeLinkageNarrowing($type, $relation, creating: false);

        return $narrowing->toArray() === [] ? $body : Schema::create()->withAllOf([$body, Schema::create()->withProperty('data', $narrowing)]);
    }

    /**
     * The description for a relation's related or relationship read: the relation's own
     * declared description ({@see RelationMetadataInterface::description()}) when present,
     * else the operation-specific generated default.
     */
    private function relationDescription(RelationMetadataInterface $relation, string $default): string
    {
        return $relation->description() ?? $default;
    }

    /**
     * The description for a relationship write: the generated sentence, which says what
     * the operation does, then the relation's write text
     * ({@see RelationFacts::writeDescription()}) when it has one.
     */
    private function relationWriteDescription(RelationMetadataInterface $relation, string $generated): string
    {
        $written = RelationFacts::writeDescription($relation);

        return $written === null ? $generated : $generated . ' ' . $written;
    }

    /**
     * The `200` response `$ref` for a to-many related-collection endpoint
     * (`GET /{uriType}/{id}/{rel}`): the per-relation `<Base><Rel>RelatedCollection`
     * document, whose `data.items` is the related resource (the `anyOf` of every member
     * for a polymorphic relation) and whose `links` are the related endpoint's own.
     */
    private function relatedCollectionResponseRef(string $relBase): Schema
    {
        return Schema::ref(ComponentNaming::schemaRef($relBase . 'RelatedCollection'));
    }

    // ---- Custom-action endpoints ----------------------------------------------

    /**
     * One custom action's operation: its input mode → `requestBody`
     * (`None` → none; `Document` → the input type's create-request schema; `Raw` → a
     * permissive binary body under a generic media type with relaxed content-type
     * negotiation), its declared responses ({@see ActionMetadataInterface::responds()})
     * → one success response each, its tags, and the configured security requirement
     * when {@see isSecured()}. A collection-scope action taking its type's filters
     * ({@see ActionDeclarations::filters()}) carries their `filter[<key>]` parameters as
     * the type's collection fetch documents them.
     *
     * @param list<string> $scopes the scopes this method of the action needs
     */
    private function actionOperation(TypeMetadataInterface $type, ActionMetadataInterface $action, ServerMetadataInterface $server, array $scopes, EnumeratedOperation $operation): Operation
    {
        $byStatus = [];
        foreach ($action->responds() as $response) {
            if (!$response instanceof RawResult) {
                $byStatus[$response->status()] = $this->actionSuccessResponse($type, $action, $response, $server);
            }
        }
        $location = ActionResponses::location($action->responds());
        if ($location?->mediaType !== null) {
            $byStatus[200] = $this->actionLocationResponse($location, $location->mediaType, $byStatus[200] ?? null);
            \ksort($byStatus);
        }
        foreach ($action->responds() as $response) {
            if ($response instanceof RawResult) {
                $byStatus[$response->status()] = $this->withRawResult($byStatus[$response->status()] ?? new Response('The action result.'), $response);
            }
        }
        $responses = new Responses();
        foreach ($byStatus as $status => $success) {
            $responses = $responses->with((string) $status, $success);
        }

        $security = $this->scoped($action->isSecured() ? $this->configuredSecurity($server) : null, $scopes, $server);

        // Every action negotiates the `Accept` header (`406`); a `None`/`Document` input
        // mode also negotiates the `Content-Type` (`415`), while a `Raw` mode relaxes it
        // unless the action lists the media types it accepts.
        $statuses = ['400', '403', '404', '406', '422', '500'];
        if ($action->inputMode() !== ActionInputMode::Raw || AcceptedBody::of($action) !== []) {
            $statuses[] = '415';
        }
        $responses = $this->withErrorResponses($responses, $this->authStatuses($statuses, $security, $server->defaultSecurity()));

        return new Operation(
            responses: $responses,
            tags: $action->tags(),
            // A custom action carries the author's summary/description when declared, else a
            // generated default — so an action (the least path-inferable operation) is never the
            // only operation left undescribed.
            summary: $action->summary() ?? ('Invoke the `' . $action->path() . '` action'),
            description: $action->description() ?? ('Invokes the `' . $action->path() . '` custom action on ' . ($action->scope() === ActionScope::Resource
                ? self::singularNoun($type)
                : 'the ' . TypeNoun::of($type)->plural . ' collection') . '.'),
            parameters: $this->concatParameters(
                $this->filterParameters(ActionDeclarations::filters($type, $action), $type->fields(), $server, type: $type->type()),
                $this->actionDocumentShapeParameters($action, $server),
                [$this->withCountParameter(OperationFacts::actionWithCountTokens($action, $server), $server)],
            ),
            requestBody: $this->typedActionRequestBody($type, $action, $server, $operation),
            security: $security,
            extensions: self::actionExtensions($action),
        );
    }

    /**
     * The action's request body, its JSON:API document narrowed to the request `meta` the
     * action declares for the method, when it declares any ({@see TypedRequestMeta}). An
     * action taking no document then takes a meta-only one.
     */
    private function typedActionRequestBody(TypeMetadataInterface $type, ActionMetadataInterface $action, ServerMetadataInterface $server, EnumeratedOperation $operation): ?RequestBody
    {
        $body = $this->actionRequestBody($action, $server);
        $meta = $action->inputMode() === ActionInputMode::Raw ? null : TypedRequestMeta::forAction($action, $operation->method);
        if ($meta === null || $meta->isEmpty()) {
            return $body;
        }

        $typed = Schema::ref(ComponentNaming::schemaRef(TypedRequestMeta::requestDocument($type->type(), $operation->key, TypedRequestMeta::methodQualified($action))));
        $required = TypedRequestMeta::hasRequired($meta, $this->schemaProjector) || $action->inputMode() === ActionInputMode::Document;
        if ($body === null) {
            return RequestBody::ofSchema($typed, required: $required);
        }

        $content = [];
        foreach ($body->content as $mediaType => $entry) {
            $content[$mediaType] = $mediaType === MediaType::JSON_API ? MediaType::ofSchema($typed) : $entry;
        }

        return $body->withContent($content);
    }

    /**
     * The shared request document an action takes under the JSON:API media type, which its
     * typed request document narrows: the input type's `<Type>CreateRequest` for a document
     * input, an open object for one naming no registered type, and `null` for an action
     * taking no document.
     */
    public function actionRequestDocument(ActionMetadataInterface $action, ServerMetadataInterface $server): ?Schema
    {
        if ($action->inputMode() === ActionInputMode::Document) {
            return $this->actionDocumentSchema($action, $server);
        }
        foreach (AcceptedBody::of($action) as $accepted) {
            if ($accepted->document) {
                return $this->actionDocumentSchema($action, $server);
            }
        }

        return null;
    }

    /**
     * The action's own vendor extensions, then its declared safety as `x-safety`, which
     * wins over an extension of the same name.
     *
     * @return array<string, mixed>
     */
    private static function actionExtensions(ActionMetadataInterface $action): array
    {
        $extensions = $action instanceof DeclaresActionExtensions ? VendorExtensions::normalise($action->extensions()) : [];
        $safety = ActionDeclarations::safety($action);
        if ($safety !== []) {
            $extensions['x-safety'] = $safety;
        }

        return $extensions;
    }

    /**
     * The action's request body for its input mode: `None` → no body;
     * `Document` → the input type's `<Type>CreateRequest` under the JSON:API media
     * type; `Raw` → a permissive string/binary body under `application/octet-stream`
     * (the author owns the negotiation, so the schema is left open).
     */
    private function actionRequestBody(ActionMetadataInterface $action, ServerMetadataInterface $server): ?RequestBody
    {
        $accepts = AcceptedBody::of($action);
        if ($accepts !== []) {
            return $this->acceptedRequestBody($action, $accepts, $server);
        }

        return match ($action->inputMode()) {
            ActionInputMode::None => null,
            ActionInputMode::Document => $this->actionDocumentRequestBody($action, $server),
            ActionInputMode::Raw => new RequestBody(
                content: ['application/octet-stream' => MediaType::ofSchema(Schema::ofType('string')->withFormat('binary'))],
                description: 'A raw request body; the action relaxes content-type negotiation and owns the body shape.',
                required: false,
            ),
        };
    }

    /**
     * The `Document`-mode request body: the input type's create-request schema under the
     * JSON:API media type. An action declaring `Document` input with no `inputType`
     * degrades to a permissive JSON:API document body.
     */
    private function actionDocumentRequestBody(ActionMetadataInterface $action, ServerMetadataInterface $server): RequestBody
    {
        return RequestBody::ofSchema($this->actionDocumentSchema($action, $server));
    }

    /**
     * The schema of the action's JSON:API request document: the input type's
     * `<Type>CreateRequest`, emitted for every type an action takes as its document
     * whether or not the type exposes create, since the action parses, validates and
     * hydrates it in a create context. An open object when the action names no
     * registered input type.
     */
    private function actionDocumentSchema(ActionMetadataInterface $action, ServerMetadataInterface $server): Schema
    {
        $inputType = $action->inputType();
        $input = $inputType === null ? null : $this->typeNamed($inputType, $server);
        if ($input === null) {
            return Schema::ofType('object');
        }

        return Schema::ref(ComponentNaming::schemaRef(ComponentNaming::base($input->type()) . 'CreateRequest'));
    }

    /**
     * One `content` entry per accepted body, in declared order (see {@see AcceptedBody}
     * for how each entry's schema is chosen). The body is required only for a `Document`
     * input action, as the input-mode projection has it.
     *
     * @param list<AcceptedBody> $accepts
     */
    private function acceptedRequestBody(ActionMetadataInterface $action, array $accepts, ServerMetadataInterface $server): RequestBody
    {
        $content = [];
        foreach ($accepts as $accepted) {
            $schema = match (true) {
                $accepted->document => $this->actionDocumentSchema($action, $server),
                $accepted->binary => Schema::ofType('string')->withFormat('binary'),
                \is_string($accepted->schema) => self::rawBodyReference($accepted->schema),
                \is_array($accepted->schema) => Schema::fromArray($accepted->schema),
                default => self::defaultAcceptedSchema($accepted->essence()),
            };
            $content[$accepted->essence()] = MediaType::ofSchema($schema);
        }

        return new RequestBody(
            content: $content,
            description: 'The request body, in one of the media types the action accepts.',
            required: $action->inputMode() === ActionInputMode::Document,
        );
    }

    /**
     * The schema of an accepted body that declares none, by media-type family: text is a
     * string, JSON any JSON value, a form an object, and anything else opaque bytes.
     */
    private static function defaultAcceptedSchema(string $essence): Schema
    {
        [$type, $subtype] = \explode('/', $essence, 2);

        return match (true) {
            $type === 'text' => Schema::ofType('string'),
            $essence === 'application/json', \str_ends_with($subtype, '+json') => Schema::create(),
            $essence === 'multipart/form-data', $essence === 'application/x-www-form-urlencoded' => Schema::ofType('object'),
            default => Schema::ofType('string')->withFormat('binary'),
        };
    }

    /**
     * The single-resource document schema for `$type`: a `$ref` to its `<Type>Document`
     * component when the server registers the type, else an inline document whose
     * `data` is any resource object, so a response never names a component the
     * document doesn't define.
     */
    private function documentSchemaOf(string $type, ServerMetadataInterface $server): Schema
    {
        if ($this->typeNamed($type, $server) !== null) {
            return Schema::ref(ComponentNaming::schemaRef(ComponentNaming::base($type) . 'Document'));
        }

        return Schema::ofType('object')
            ->withProperty('data', Schema::ofType('object')
                ->withProperty('type', Schema::ofType('string')->withConst($type))
                ->withProperty('id', Schema::ofType('string'))
                ->withProperty('attributes', Schema::ofType('object'))
                ->withProperty('relationships', Schema::ofType('object'))
                ->withRequired(['type', 'id']))
            ->withProperty('meta', Schema::ref(ComponentNaming::schemaRef('Meta')))
            ->withProperty('jsonapi', Schema::ref(ComponentNaming::schemaRef('JsonApi')))
            ->withRequired(['data']);
    }

    /**
     * The concrete success {@see Response} for one declared action response:
     * {@see ActionResource} → `200` with that type's document; {@see ActionCreated} →
     * `201` with it and an optional `Location`; {@see MetaResult} → `200`
     * meta-only document; {@see NoContent} → `204`; {@see Accepted} → the async `202`;
     * {@see SeeOther} → the plain `303`, or with a media type the `303` to the URL the
     * action produced, beside which {@see actionOperation()} adds the `200` location
     * document.
     */
    private function actionSuccessResponse(TypeMetadataInterface $type, ActionMetadataInterface $action, ActionResponse $response, ServerMetadataInterface $server): Response
    {
        $typed = static fn(Schema $shared): Schema => TypedDocumentMeta::reference(
            $shared,
            TypedDocumentMeta::actionDocument($type->type(), $action, $response),
            TypedDocumentMeta::forActionResponse($response, $server),
        );

        return match (true) {
            $response instanceof ActionCreated => new Response(
                'The resource the action created.',
                headers: ['Location' => new Header(
                    'The URL of the created resource.',
                    schema: Schema::ofType('string')->withFormat('uri-reference'),
                )],
                content: [MediaType::JSON_API => MediaType::ofSchema($typed($this->documentSchemaOf($response->bodyType(), $server)))],
            ),
            $response instanceof ActionResource => Response::ofSchema(
                'The action result.',
                $typed($this->documentSchemaOf($response->bodyType(), $server)),
            ),
            $response instanceof MetaResult => Response::ofSchema(
                'The action result: a meta-only document.',
                $typed(Schema::ref(ComponentNaming::schemaRef('MetaDocument'))),
            ),
            $response instanceof NoContent => Response::noContent('The action completed with no content.'),
            $response instanceof Accepted => $this->acceptedResponse($response->jobType(), $server, TypedDocumentMeta::forActionResponse($response, $server)->isEmpty()
                ? null
                : Schema::ref(ComponentNaming::schemaRef(TypedDocumentMeta::actionDocument($type->type(), $action, $response)))),
            $response instanceof SeeOther => $response->mediaType === null
                ? $this->seeOtherResponse($response->description)
                : $this->actionSeeOtherResponse($response),
            default => throw new \LogicException(\sprintf(
                'Unsupported action response %s (status %d).',
                $response::class,
                $response->status(),
            )),
        };
    }

    /**
     * A `$ref` to the component {@see OpenApiProjector} emits for a raw body class,
     * carrying the `type` its schema declares, as the schema would inline.
     *
     * @param class-string<DescribesRawBody> $class
     */
    private static function rawBodyReference(string $class): Schema
    {
        return Schema::ref(ComponentNaming::schemaRef(ComponentNaming::rawBody($class)))
            ->withTypeOf(Schema::fromArray($class::jsonSchema()));
    }

    /**
     * Adds one {@see RawResult} to the success response at its status: its media type
     * joins the `content` map beside any JSON:API body, with its schema and example, and
     * its headers join the response's. A schema class is a `$ref` to the component
     * {@see OpenApiProjector} emits for it.
     */
    private function withRawResult(Response $response, RawResult $raw): Response
    {
        $schema = match (true) {
            $raw->binary => Schema::ofType('string')->withFormat('binary'),
            \is_string($raw->schema) => self::rawBodyReference($raw->schema),
            \is_array($raw->schema) => Schema::fromArray($raw->schema),
            default => null,
        };
        $media = new MediaType($schema);
        if ($raw->example !== null) {
            $media = $media->withExample($raw->example);
        }
        $response = $response->withMediaType($raw->essence(), $media);

        foreach ($raw->headers as $name => $header) {
            // A Header Object needs a schema; a header value is a string unless the author says otherwise.
            $response = $response->withHeader($name, $header instanceof Header
                ? ($header->schema === null ? new Header($header->description, $header->required, $header->deprecated, Schema::ofType('string')) : $header)
                : new Header(description: $header, schema: Schema::ofType('string')));
        }

        return $response;
    }

    // ---- Parameters (reused by the stage-B relationship/action projection) ------

    /**
     * The `?include` and `fields[<type>]` parameters for an operation whose success body
     * is `$type`'s resource document.
     *
     * The pair shapes the **rendered document**, not the query that selects the data, so
     * it belongs to every operation that answers with a resource document — a `POST`
     * create and a `PATCH` update as much as a `GET`. The runtime treats them the same
     * way: {@see \haddowg\JsonApi\Negotiation\StrictQueryParameterValidator} gates on the
     * family name only, and
     * {@see \haddowg\JsonApi\Transformer\DocumentTransformer::transformResourceDocument()}
     * builds `included` and applies sparse fieldsets without ever consulting the HTTP
     * method. The allowed paths and members are a property of the type, so a write
     * carries the identical enums its reads do.
     *
     * @return list<Parameter>
     */
    private function documentShapeParameters(TypeMetadataInterface $type, ServerMetadataInterface $server): array
    {
        $include = $this->includeParameter($type->includablePaths());

        return [
            ...($include === null ? [] : [$include]),
            ...$this->fieldsParameters($type, $server, $type->includablePaths()),
        ];
    }

    /**
     * The parameters of a write answering with `$type`'s resource document: the pair that
     * shapes it, and the `withCount` its relations take.
     *
     * @return list<Parameter|Reference>
     */
    private function resourceDocumentParameters(TypeMetadataInterface $type, ServerMetadataInterface $server): array
    {
        return $this->concatParameters(
            $this->documentShapeParameters($type, $server),
            [$this->withCountParameter(OperationFacts::resourceWithCountTokens($type), $server)],
        );
    }

    /**
     * The `?include` / `fields[<type>]` parameters for a custom action: the pair for the
     * type named by its {@see ActionResource} or {@see ActionCreated} response, since that response is rendered
     * as a resource document through the same serializer a read of that type uses. An
     * action answering `204`/`202`/`303`, or a meta-only `200`, has no resource document
     * to shape and takes neither parameter. The parameters are rooted at the **body**
     * type, not the type the action is mounted on — an action on `/articles` returning a
     * `people` document advertises `people`'s include paths.
     *
     * @return list<Parameter>
     */
    private function actionDocumentShapeParameters(ActionMetadataInterface $action, ServerMetadataInterface $server): array
    {
        foreach ($action->responds() as $response) {
            if (!$response instanceof ActionResource && !$response instanceof ActionCreated) {
                continue;
            }

            $bodyType = $this->typeNamed($response->bodyType(), $server);

            return $bodyType === null ? [] : $this->documentShapeParameters($bodyType, $server);
        }

        return [];
    }

    /**
     * The metadata for the type named `$type`, or `null` when the server does not
     * describe it.
     */
    private function typeNamed(string $type, ServerMetadataInterface $server): ?TypeMetadataInterface
    {
        foreach ($server->types() as $candidate) {
            if ($candidate->type() === $type) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * One `filter[<key>]` query parameter per declared filter. Its **value**
     * schema comes from the filter's declared value constraints; its **container**
     * shape comes from the filter kind. The two compose: the kind says "a list", the
     * constraints say "of integers".
     *
     * A filter with a **structured** wire shape describes its own parameter envelope
     * via {@see \haddowg\JsonApi\Resource\Filter\DescribesQueryParameter}: a
     * {@see \haddowg\JsonApi\Resource\Filter\Range} (and its
     * {@see \haddowg\JsonApi\Resource\Filter\DateRange} specialisation) wraps its
     * per-bound value schema into an **object** with `min`/`max` properties and the
     * OAS `deepObject` style for the nested `filter[<key>][min]`/`[max]` wire shape;
     * a set filter ({@see \haddowg\JsonApi\Resource\Filter\WhereIn} and friends) wraps
     * it into an **array** whose OAS style spells its declared delimiter.
     * A scalar filter (the default) is its value schema with no style — so a
     * consumer-defined structured filter documents correctly with no change here.
     *
     * Where the filter declared **no** value constraints, `$fields` is the fallback:
     * a filter that names the column of one field in the inventory documents as that
     * field's JSON type, and one that names nothing resolvable documents as `string`,
     * the type every query parameter has on the wire
     * ({@see derivedFilterValueType()}).
     *
     * A server-composed group ({@see \haddowg\JsonApi\Resource\Filter\WhereAll} /
     * {@see \haddowg\JsonApi\Resource\Filter\WhereAny}) projects as a single scalar
     * `filter[<key>]` too: a fanning group carries the shared value schema from its
     * own `constraints()`, and an all-fixed group (like a `->fixed()` scalar filter)
     * declares none.
     *
     * A presence-triggered filter ({@see \haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter})
     * ignores its value, so its description ends with {@see PRESENCE_NOTE} and its
     * example is always `true`, whatever example it declares.
     *
     * Any other declared `->example(...)` ({@see \haddowg\JsonApi\Resource\Filter\ExemplifiedFilter})
     * becomes the parameter's own `example`, and a declared default
     * ({@see HasDefaultValue}) the `default` of its schema. A list filter's are converted
     * to the form each of its parameters takes ({@see listFormValue()}). Neither the
     * description nor the example is copied into the schema.
     *
     * A filter that {@see AcceptsList accepts a list} adds a `filter[<key>][]` parameter
     * for the array form, an `array` of the value schema with `style: form, explode:
     * true`, marked with {@see FILTER_LIST_EXTENSION}. It keeps its `filter[<key>]`
     * parameter only while the list is delimited, since that is the parameter the
     * delimited string travels in.
     *
     * Filter families ({@see FilterFamilyInterface}) have no fixed keys, so together they
     * are one `filter` parameter in `deepObject` style whose object schema matches each
     * family's keys with a `patternProperties` entry, see {@see filterFamiliesParameter()}.
     *
     * A path-traversing filter is first resolved against the relation graph
     * ({@see ThroughPathResolver}), so one whose path ends on a relationship takes its
     * value schema from the related id's format when it declares no constraints.
     *
     * @param list<\haddowg\JsonApi\Resource\Filter\FilterInterface> $filters
     * @param list<\haddowg\JsonApi\Resource\Field\FieldInterface>   $fields  the inventory of the type the filters run against
     * @param string                                                 $type    the type the filters run against, when known
     *
     * @return list<Parameter>
     */
    private function filterParameters(array $filters, array $fields, ServerMetadataInterface $server, ?\haddowg\JsonApi\Resource\Filter\RelationHop $under = null, string $type = ''): array
    {
        $parameters = [];
        $families = [];
        $paths = new ThroughPathResolver(fn(string $type): ?array => $this->typeNamed($type, $server)?->fields(), $server instanceof PivotRowRelations ? $server : null);
        foreach ($paths->resolveAll($filters, $fields, $under, $type) as $filter) {
            if ($filter instanceof FilterFamilyInterface) {
                $families[] = $filter;

                continue;
            }

            $valueSchema = $this->schemaProjector->projectConstraints($filter->constraints(), $this->filterEnums);
            // Only a value the constraints said NOTHING about falls back to the column's
            // type. One that declared a keyword keeps what it declared, so the fallback
            // never contradicts an author's own narrowing; an untyped one that only a
            // string can satisfy, such as `format: uuid`, documents as the string it is.
            if ($valueSchema->toArray() === []) {
                $valueSchema = $valueSchema->withType($this->derivedFilterValueType($filter, $fields) ?? 'string');
                // A comparison or list filter over a date field reads its values as that
                // date, so it documents the RFC 3339 format the field writes.
                $format = \haddowg\JsonApi\Resource\Filter\DateFilterValue::fieldFor($filter, $fields)?->schemaFormat();
                if ($format !== null) {
                    $valueSchema = $valueSchema->withFormat($format);
                }
            } elseif (self::onlyAStringSatisfies($valueSchema)) {
                $valueSchema = $valueSchema->withType('string');
            }

            $list = $filter instanceof AcceptsList ? $filter->listValue() : null;

            if ($list === null || $list->isDelimited()) {
                $shape = match (true) {
                    $filter instanceof \haddowg\JsonApi\Resource\Filter\DescribesQueryParameter => $filter->describeQueryParameter($valueSchema),
                    $list !== null => QueryParameterShape::delimitedList($list->delimiter, $valueSchema),
                    default => new QueryParameterShape($valueSchema),
                };

                $schema = $shape->schema;
                if (self::hasDefault($filter)) {
                    $schema = $schema->withDefault(self::listFormValue($list, $schema, $filter->defaultValue()));
                }

                $parameter = Parameter::query(
                    'filter[' . $filter->key() . ']',
                    $schema,
                    $this->filterDescription($filter),
                    style: $shape->style,
                    explode: $shape->explode,
                );
                if (self::isPresenceTriggered($filter)) {
                    $parameter = $parameter->withExample(self::PRESENCE_EXAMPLE);
                } elseif ($filter instanceof \haddowg\JsonApi\Resource\Filter\ExemplifiedFilter && $filter->hasExample()) {
                    $parameter = $parameter->withExample(self::listFormValue($list, $schema, $filter->getExample()));
                }
                $parameters[] = $this->deprecatedFilterParameter($parameter, $filter);
            }

            if ($list !== null) {
                $parameters[] = $this->listFilterParameter($filter, $list, $valueSchema);
            }
        }

        if ($families !== []) {
            $parameters[] = $this->filterFamiliesParameter($families);
        }

        return $parameters;
    }

    /**
     * Whether the filter applies a fixed condition when its key is present, ignoring
     * the value sent with it.
     */
    private static function isPresenceTriggered(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter): bool
    {
        return $filter instanceof \haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter && $filter->isPresenceTriggered();
    }

    /**
     * @phpstan-assert-if-true HasDefaultValue $filter
     */
    private static function hasDefault(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter): bool
    {
        return $filter instanceof HasDefaultValue && $filter->hasDefault();
    }

    /**
     * A declared example or default as the parameter carrying `$schema` takes it. A
     * scalar filter's is as declared. A list filter's parameter takes its members: a
     * list where the schema is an array, the members joined with the delimiter where it
     * is a string. A string value is split on the delimiter first, so both of a list
     * filter's parameters show the same members whichever form was declared.
     */
    private static function listFormValue(?ListValue $list, Schema $schema, mixed $value): mixed
    {
        if ($list === null) {
            return $value;
        }

        $members = $list->members($value);
        if ($schema->get('type') === 'array') {
            return $members;
        }

        return \implode($list->delimiter ?? ',', \array_map(self::memberText(...), $members));
    }

    private static function memberText(mixed $member): string
    {
        return match (true) {
            \is_bool($member) => $member ? 'true' : 'false',
            \is_string($member), \is_int($member), \is_float($member) => (string) $member,
            default => \json_encode($member, \JSON_THROW_ON_ERROR),
        };
    }

    /**
     * Whether an untyped value schema declares a keyword that applies only to a string:
     * a standard string `format`, a `pattern` or a length bound. A format the JSON Schema
     * and OpenAPI vocabularies do not name as a string's is left alone.
     */
    private static function onlyAStringSatisfies(Schema $schema): bool
    {
        $keywords = $schema->keywords();
        // A `$ref`, such as a backed enum's component, carries its own type.
        if (\array_key_exists('type', $keywords) || \array_key_exists('$ref', $keywords)) {
            return false;
        }

        $format = $keywords['format'] ?? null;

        return (\is_string($format) && \in_array($format, self::STRING_FORMATS, true))
            || \array_key_exists('pattern', $keywords)
            || \array_key_exists('minLength', $keywords)
            || \array_key_exists('maxLength', $keywords);
    }

    /**
     * The `filter[<key>][]` parameter of a list filter: the array form, one
     * `filter[<key>][]=<member>` pair per member. Its example and default are the
     * declared ones as a list of members.
     */
    private function listFilterParameter(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter, ListValue $list, Schema $valueSchema): Parameter
    {
        $schema = Schema::ofType('array')->withItems($valueSchema);
        if (self::hasDefault($filter)) {
            $schema = $schema->withDefault($list->members($filter->defaultValue()));
        }

        $parameter = Parameter::query(
            'filter[' . $filter->key() . '][]',
            $schema,
            $this->filterDescription($filter),
            style: ParameterStyle::Form,
            explode: true,
        )->withExtension(self::FILTER_LIST_EXTENSION, ['key' => $filter->key(), 'delimited' => $list->isDelimited()]);

        if ($filter instanceof \haddowg\JsonApi\Resource\Filter\ExemplifiedFilter && $filter->hasExample()) {
            $parameter = $parameter->withExample($list->members($filter->getExample()));
        }

        return $this->deprecatedFilterParameter($parameter, $filter);
    }

    private function deprecatedFilterParameter(Parameter $parameter, \haddowg\JsonApi\Resource\Filter\FilterInterface $filter): Parameter
    {
        return $filter instanceof Deprecatable && $filter->isDeprecated() ? $parameter->withDeprecated(true) : $parameter;
    }

    /**
     * The one `filter` parameter carrying every family's keys: an object in `deepObject`
     * style, so `filter[value.cap]=a` is its `value.cap` member, with one
     * `patternProperties` entry per family matching `<prefix>.<suffix>`. A family's
     * members are strings, or a list of strings when it accepts a list. The schema lists
     * each family under {@see FILTER_FAMILIES_EXTENSION} with its prefix, suffix pattern,
     * whether it takes a list and, for a list, whether the delimited string form is
     * accepted, plus `deprecated: true` on a deprecated family's entry. A described
     * family's entry carries its `description`, which the parameter's description also
     * lists one line per family, and an exemplified family's its `example`, one full key
     * and its value such as `{"value.cap": 10}`. The parameter's example is every
     * family's example together.
     *
     * @param non-empty-list<FilterFamilyInterface> $families
     */
    private function filterFamiliesParameter(array $families): Parameter
    {
        $patterns = [];
        $declared = [];
        $lines = [];
        $example = [];
        foreach ($families as $family) {
            $list = $family instanceof AcceptsList ? $family->listValue() : null;
            $string = Schema::ofType('string');
            $patterns['^' . self::escapeEcmaPattern($family->key()) . '\\.(?:' . $family->suffixPattern() . ')$'] = match (true) {
                $list === null => $string,
                $list->isDelimited() => Schema::create()->withAnyOf([$string, Schema::ofType('array')->withItems($string)]),
                default => Schema::ofType('array')->withItems($string),
            };

            $entry = ['prefix' => $family->key(), 'suffixPattern' => $family->suffixPattern(), 'list' => $list !== null];
            if ($list !== null) {
                $entry['delimited'] = $list->isDelimited();
            }
            if ($family instanceof Deprecatable && $family->isDeprecated()) {
                $entry['deprecated'] = true;
            }
            $description = $family instanceof \haddowg\JsonApi\Resource\Filter\DescribedFilter ? $family->getDescription() : null;
            if ($description !== null && $description !== '') {
                $entry['description'] = $description;
                $lines[] = '- `filter[' . $family->key() . '.<suffix>]`: ' . $description;
            }
            if ($family instanceof \haddowg\JsonApi\Resource\Filter\ExemplifiedFilter && $family->hasExample() && \is_array($family->getExample())) {
                $entry['example'] = $family->getExample();
                $example = [...$example, ...$family->getExample()];
            }
            $declared[] = $entry;
        }

        $parameter = Parameter::query(
            'filter',
            Schema::ofType('object')
                ->withPatternProperties($patterns)
                ->withExtension(self::FILTER_FAMILIES_EXTENSION, $declared),
            'Filter the collection by keys a filter family answers: `filter[<prefix>.<suffix>]`, the suffix naming the value to filter on. '
            . 'A family that takes a list accepts `filter[<prefix>.<suffix>][]` once per member, and a comma-separated string unless its `x-filter-families` entry says `delimited: false`.'
            . ($lines === [] ? '' : "\n\n" . \implode("\n", $lines)),
            style: ParameterStyle::DeepObject,
            explode: true,
        );

        return $example === [] ? $parameter : $parameter->withExample($example);
    }

    /**
     * The JSON type a filter's value carries when its declared constraints said nothing
     * about it, or `null` when nothing narrower can be derived. The caller floors that
     * `null` at `string`, which a query parameter is on the wire whatever the server
     * parses it into.
     *
     * A **presence-triggered** filter is `string` whatever it targets: the server
     * decides the match and discards whatever the request carried, so typing it from a
     * column would tell a client to send something that is never read.
     *
     * Otherwise the filter must name a column ({@see \haddowg\JsonApi\Resource\Filter\TargetsColumn})
     * that **exactly one** field in `$fields` backs, and that field must have a scalar
     * wire form. Anything else derives nothing: a relationship path or a relationship
     * name, a computed value no field stores, a column two fields share, a composite or
     * relation field. A guessed narrower type says something false that a client would
     * then be validated against. See ADR 0055.
     *
     * @param list<\haddowg\JsonApi\Resource\Field\FieldInterface> $fields
     */
    private function derivedFilterValueType(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter, array $fields): ?string
    {
        if ($filter instanceof \haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter && $filter->isPresenceTriggered()) {
            return 'string';
        }

        if (!$filter instanceof \haddowg\JsonApi\Resource\Filter\TargetsColumn) {
            return null;
        }

        // A filter reaching through relations compares a field of the type its path
        // reaches, which resolution has already found.
        if ($filter instanceof \haddowg\JsonApi\Resource\Through\FiltersThrough && $filter->throughRelations() !== null) {
            $leaf = $filter->resolvedThrough()?->leaf;

            return $leaf === null ? null : $this->schemaProjector->scalarValueType($leaf);
        }

        $column = $filter->targetColumn();
        $match = null;
        foreach ($fields as $field) {
            // A computed field's column is null (it stores nothing), and a field
            // flattened from a to-one relation reads its column off the RELATED object —
            // neither names storage on the type being filtered.
            if ($field->column() !== $column || $field->relatedVia() !== null) {
                continue;
            }
            if ($match !== null) {
                return null;
            }
            $match = $field;
        }

        return $match === null ? null : $this->schemaProjector->scalarValueType($match);
    }

    /**
     * The description for one filter's `filter[<key>]` parameter: the author's own
     * declared description ({@see \haddowg\JsonApi\Resource\Filter\DescribedFilter},
     * which the convenience filters preset — "Matches values containing the given
     * substring.", "Matches values within the given inclusive numeric range…") when
     * present, else a generic per-key fallback. Read through the `DescribedFilter`
     * interface so it stays type-safe over the bare {@see \haddowg\JsonApi\Resource\Filter\FilterInterface}.
     * A presence-triggered filter's ends with {@see PRESENCE_NOTE}, whichever it is.
     */
    private function filterDescription(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter): string
    {
        $description = 'Filter the collection by `' . $filter->key() . '`.';
        $authored = false;
        if ($filter instanceof \haddowg\JsonApi\Resource\Filter\DescribedFilter) {
            $declared = $filter->getDescription();
            if ($declared !== null && $declared !== '') {
                $description = $declared;
                $authored = !(($filter instanceof \haddowg\JsonApi\Resource\Filter\Where || $filter instanceof \haddowg\JsonApi\Resource\Filter\Range) && $filter->presetDescription);
            }
        }

        // A generated description says which related resource the filter compares; an
        // author's own is left as written.
        if (!$authored && $filter instanceof \haddowg\JsonApi\Resource\Through\FiltersThrough && ($through = $filter->throughRelations()) !== null) {
            $description = \rtrim($description, '.') . ($through === \haddowg\JsonApi\Resource\Through\RelationPath::PIVOT ? ', on the pivot row.' : ', on the related `' . $through . '`.');
        }

        if (self::isPresenceTriggered($filter)) {
            $description .= ' ' . self::PRESENCE_NOTE;
        }

        return $description;
    }

    /**
     * The single `sort` parameter: a comma-separated **list** of sort fields, each
     * a sortable key or its `-`-prefixed descending form. JSON:API carries
     * the list in one parameter, so this is an OAS `form`/`explode: false` array
     * parameter (the standard comma-delimited shape); the allowed tokens are
     * preserved as the array `items` enum. Returns `null` when the type declares no
     * sorts.
     *
     * A {@see SortFamilyInterface} has no closed token list, so with one the items
     * become an `anyOf` of that enum and one `pattern` per family, and the array
     * schema lists each family's prefix and suffix pattern under `x-sort-families`, with
     * `deprecated: true` on a deprecated family's entry and its `description` on a
     * described one. The exact keys declared deprecated are listed, without the `-`,
     * under `x-deprecated-sorts`.
     *
     * A described sort ({@see DescribedSort}) is documented the way a described enum
     * value is, as {@see SchemaProjector::enumDescriptionMode()} says: a markdown table of
     * every key appended to the parameter's description, and an
     * {@see SORT_DESCRIPTIONS_EXTENSION} map on the array schema from each described
     * exact key to its description.
     *
     * A relation's declared default order becomes the array schema's `default`, the
     * tokens a request without `sort` behaves as if it had sent.
     *
     * The parameter's example is `$example`, the declared or default order the caller
     * resolved, else the first exact key ascending. Only families leave it without one.
     *
     * @param list<\haddowg\JsonApi\Resource\Sort\SortInterface> $sorts
     * @param list<string>                                     $default the default order's tokens, `-` marking descending
     * @param list<string>                                     $example the example's tokens, `[]` for the first exact key
     */
    private function sortParameter(array $sorts, array $default = [], array $example = []): ?Parameter
    {
        if ($sorts === []) {
            return null;
        }

        $tokens = [];
        $families = [];
        $deprecated = [];
        $described = [];
        $rows = [];
        $rowDescriptions = [];
        foreach ($sorts as $sort) {
            $description = $sort instanceof DescribedSort ? ($sort->getDescription() ?? '') : '';
            if ($sort instanceof SortFamilyInterface) {
                $families[] = $sort;
                $rows[] = $sort->key() . '.<suffix>';
                $rowDescriptions[] = $description;

                continue;
            }
            $tokens[] = $sort->key();
            $tokens[] = '-' . $sort->key();
            if ($sort instanceof Deprecatable && $sort->isDeprecated()) {
                $deprecated[] = $sort->key();
            }
            if ($description !== '') {
                $described[$sort->key()] = $description;
            }
            $rows[] = $sort->key();
            $rowDescriptions[] = $description;
        }

        $items = Schema::ofType('string')->withEnum($tokens);
        $schema = Schema::ofType('array');

        if ($families !== []) {
            $anyOf = $tokens === [] ? [] : [$items];
            $declared = [];
            foreach ($families as $family) {
                $anyOf[] = Schema::ofType('string')->withPattern(
                    '^-?' . self::escapeEcmaPattern($family->key()) . '\\.(?:' . $family->suffixPattern() . ')$',
                );
                $entry = ['prefix' => $family->key(), 'suffixPattern' => $family->suffixPattern()];
                if ($family instanceof Deprecatable && $family->isDeprecated()) {
                    $entry['deprecated'] = true;
                }
                $description = $family instanceof DescribedSort ? $family->getDescription() : null;
                if ($description !== null && $description !== '') {
                    $entry['description'] = $description;
                }
                $declared[] = $entry;
            }
            $items = Schema::create()->withAnyOf($anyOf);
            $schema = $schema->withExtension(self::SORT_FAMILIES_EXTENSION, $declared);
        }

        if ($deprecated !== []) {
            $schema = $schema->withExtension(self::DEPRECATED_SORTS_EXTENSION, $deprecated);
        }

        $mode = $this->schemaProjector->enumDescriptionMode();
        if ($described !== [] && $mode->emitsExtensions()) {
            $schema = $schema->withExtension(self::SORT_DESCRIPTIONS_EXTENSION, $described);
        }

        $schema = $schema->withItems($items);
        if ($default !== []) {
            $schema = $schema->withDefault($default);
        }

        $description = 'A comma-separated list of sort fields. Prefix a field with `-` for descending order.';
        if ($mode->emitsDescription() && \array_filter($rowDescriptions, static fn(string $text): bool => $text !== '') !== []) {
            $description .= "\n\n" . $this->schemaProjector->descriptionTable($rows, $rowDescriptions, 'Sort');
        }

        $parameter = Parameter::query(
            'sort',
            $schema,
            $description,
            style: ParameterStyle::Form,
            explode: false,
        );

        if ($example === [] && ($tokens[0] ?? null) !== null) {
            $example = [$tokens[0]];
        }

        return $example === [] ? $parameter : $parameter->withExample($example);
    }

    /**
     * The `sort` example a type's collections show: the type's declared example
     * ({@see DeclaresSortExample}), else its default order ({@see DeclaresDefaultSort}),
     * else `[]`, which leaves {@see sortParameter()} to take the first exact key.
     *
     * @return list<string>
     */
    private static function typeSortExample(?TypeMetadataInterface $type): array
    {
        $declared = $type instanceof DeclaresSortExample ? $type->sortExample() : null;
        if ($declared !== null && $declared !== []) {
            return $declared;
        }

        return $type instanceof DeclaresDefaultSort ? self::sortTokens($type->defaultSort()) : [];
    }

    /**
     * The `sort` example a relation's related and relationship endpoints show: its own
     * default order, else what its related type's collections show.
     *
     * @return list<string>
     */
    private function relationSortExample(RelationMetadataInterface $relation, ServerMetadataInterface $server): array
    {
        $own = RelationFacts::defaultSort($relation);

        return $own !== [] ? $own : self::typeSortExample($this->relatedTypeMetadata($relation, $server));
    }

    /**
     * @param list<\haddowg\JsonApi\Resource\Sort\SortDirective> $directives
     *
     * @return list<string>
     */
    private static function sortTokens(array $directives): array
    {
        return \array_map(
            static fn(\haddowg\JsonApi\Resource\Sort\SortDirective $directive): string => ($directive->descending ? '-' : '') . $directive->sort->key(),
            $directives,
        );
    }

    /**
     * The single `include` parameter: a comma-separated **list** of the type's allowed
     * includable relationship paths. JSON:API carries the list in one parameter,
     * so this is an OAS `form`/`explode: false` array parameter (the standard
     * comma-delimited shape); the allowed paths are preserved as the array `items`
     * enum. Returns `null` when nothing is includable.
     *
     * @param list<string> $includablePaths
     */
    private function includeParameter(array $includablePaths): ?Parameter
    {
        if ($includablePaths === []) {
            return null;
        }

        $schema = Schema::ofType('array')
            ->withItems(Schema::ofType('string')->withEnum($includablePaths));

        return Parameter::query(
            'include',
            $schema,
            'A comma-separated list of relationship paths to include in a compound document.',
            style: ParameterStyle::Form,
            explode: false,
        );
    }

    /**
     * The `fields[<type>]` sparse-fieldset parameters: one per type
     * **reachable in the document** — the primary `$type` plus every type a declared
     * `?include` path can resolve to (so a client doing `?include=author&fields[people]=…`
     * uses a parameter the document actually declares). Only field-bearing types
     * contribute a parameter (a standalone serializer with no inventory has no fields to
     * select). Resolution walks the `$server`'s relation graph along each includable
     * path to its terminal type(s).
     *
     * @param list<string> $includablePaths
     * @return list<Parameter>
     */
    private function fieldsParameters(TypeMetadataInterface $type, ServerMetadataInterface $server, array $includablePaths): array
    {
        $byType = [];
        foreach ($server->types() as $candidate) {
            $byType[$candidate->type()] = $candidate;
        }

        $parameters = [];
        foreach ($this->reachableFieldTypes($type, $server, $includablePaths) as $reachableType) {
            $reachable = $byType[$reachableType] ?? null;
            if ($reachable === null) {
                continue;
            }
            $parameters[] = $this->fieldsetParameter($reachable);
        }

        return $parameters;
    }

    /**
     * The `fields[<type>]` parameters for a **related** endpoint
     * (`GET /{type}/{id}/{rel}`), whose primary data is the related type(s): one per
     * related (member) type plus every type reachable through the relation's
     * related-scoped includable paths. A monomorphic relation roots at its single
     * related type; a polymorphic one unions over every member (its
     * `relatedIncludablePaths()` is empty, so only the member types contribute). Only
     * types registered with a field inventory yield a parameter.
     *
     * @return list<Parameter>
     */
    private function relatedFieldsParameters(RelationMetadataInterface $relation, ServerMetadataInterface $server): array
    {
        $byType = [];
        foreach ($server->types() as $candidate) {
            $byType[$candidate->type()] = $candidate;
        }

        $parameters = [];
        $seen = [];
        foreach ($relation->relatedTypes() as $relatedType) {
            $rootType = $byType[$relatedType] ?? null;
            if ($rootType === null) {
                continue;
            }
            foreach ($this->reachableFieldTypes($rootType, $server, $relation->relatedIncludablePaths()) as $reachableType) {
                if (isset($seen[$reachableType])) {
                    continue;
                }
                $seen[$reachableType] = true;
                $reachable = $byType[$reachableType] ?? null;
                if ($reachable === null) {
                    continue;
                }
                $parameters[] = $this->fieldsetParameter($reachable);
            }
        }

        return $parameters;
    }

    /**
     * A single `fields[<type>]` sparse-fieldset parameter. JSON:API carries the selected
     * members as one comma-separated value, so — mirroring `sort`/`include` — this is an
     * OAS `form`/`explode: false` array parameter whose `items` enumerate the type's
     * selectable member vocabulary: its read-representation attribute names
     * ({@see SchemaProjector::readAttributeNames()}) plus its relation names. The runtime
     * `400`s (`FieldsetMemberUnrecognized`, strict query params default on) an unknown
     * member, so the enum lets a client — and a code generator — offer exactly the members
     * the server accepts. A type with no selectable members (defensive: a field-bearing
     * type normally has some) falls back to a bare string array with no enum.
     */
    private function fieldsetParameter(TypeMetadataInterface $reachable): Parameter
    {
        $members = $this->schemaProjector->readAttributeNames($reachable->fields());
        foreach ($reachable->relations() as $relation) {
            if (!self::isWriteOnly($relation)) {
                $members[] = $relation->name();
            }
        }

        $items = Schema::ofType('string');
        if ($members !== []) {
            $items = $items->withEnum($members);
        }

        $description = 'A comma-separated list of `' . $reachable->type() . '` fields to return (sparse fieldsets).';
        [$attributes, $lists, $selectable, $nested] = $this->nestedFieldsetPatterns($reachable);
        if ($selectable !== []) {
            $items = Schema::create()->withAnyOf([$items, ...$selectable]);
            $profile = ' under the [Nested Fieldsets profile](' . NestedFieldsetsProfile::URI . ')';
            if ($attributes !== []) {
                $description .= ' Select single keys of ' . self::codeNames($attributes) . ' as `<attribute>.<key>`' . $profile . '; listing the attribute itself selects all of it.';
            }
            if ($lists !== []) {
                $description .= ' Select keys of every item of ' . self::codeNames($lists) . ' as `<attribute>.*.<key>`' . ($attributes === [] ? $profile : '') . '; the list keeps its length and order'
                    . ($attributes === [] ? ', and listing the attribute itself selects all of it.' : '.');
            }
            if ($nested['object']) {
                $description .= ' A key of a nested object is selected as `<attribute>.<key>.<key>`, and listing the key itself selects all of it.';
            }
            if ($nested['list']) {
                $description .= ' Every item of a list inside an object is reached as `<attribute>.<key>.*.<key>`.';
            }
        }

        return Parameter::query(
            'fields[' . $reachable->type() . ']',
            Schema::ofType('array')->withItems($items),
            $description,
            style: ParameterStyle::Form,
            explode: false,
        );
    }

    /**
     * The read object attributes of the type declaring a nested fieldset, the read list
     * attributes whose element does, one string schema per path a fieldset member may
     * select, and whether any path reaches into a nested object or a nested list. An object
     * gives `<attribute>.<key>` and a list `<attribute>.*.<key>`, then each nested object
     * or list declaring a nested fieldset gives its paths in turn, at any depth.
     *
     * @return array{list<string>, list<string>, list<Schema>, array{object: bool, list: bool}}
     */
    private function nestedFieldsetPatterns(TypeMetadataInterface $reachable): array
    {
        $readable = \array_flip($this->schemaProjector->readAttributeNames($reachable->fields()));
        $attributes = [];
        $lists = [];
        $patterns = [];
        $nested = ['object' => false, 'list' => false];
        foreach ($reachable->fields() as $field) {
            $declared = $field instanceof DeclaresNestedFieldsetInterface ? $field->nestedFieldsetKeys() : null;
            if ($declared === null || !$field instanceof DeclaresNestedFieldsetInterface || !isset($readable[$field->name()])) {
                continue;
            }
            if ($field instanceof ArrayList) {
                $lists[] = $field->name();
            } else {
                $attributes[] = $field->name();
            }
            foreach (self::nestedFieldsetPaths($field, $declared, self::escapeEcmaPattern($field->name()), $nested, true) as $path) {
                $patterns[] = Schema::ofType('string')->withPattern('^' . $path . '$');
            }
        }

        return [$attributes, $lists, $patterns, $nested];
    }

    /**
     * The pattern of every path below `$prefix` a member may select: the object's own keys,
     * then each nested object or list declaring a nested fieldset, reached through a declared
     * child whose name the object accepts or through the field of its undeclared members. A
     * list's own path is `.*`, which selects every item whole, and its element's paths follow
     * it.
     *
     * @param array{object: bool, list: bool} $nested set when a path reaches below the top level
     *
     * @return list<string>
     */
    private static function nestedFieldsetPaths(DeclaresNestedFieldsetInterface $field, NestedFieldsetKeys $declared, string $prefix, array &$nested, bool $top = false): array
    {
        if ($field instanceof ArrayList) {
            $element = $field->nestedFieldsetElement();
            if ($element === null) {
                return [];
            }
            if (!$top) {
                $nested['list'] = true;
            }

            $inner = $element->nestedFieldsetKeys();

            return $inner === null ? [] : [$prefix . '\\.\\*', ...self::nestedFieldsetPaths($element, $inner, $prefix . '\\.\\*', $nested, true)];
        }
        if ($field instanceof OneOf) {
            // A one-of takes every path one of its variants declares, at the level it sits.
            $paths = [];
            foreach ($field->nestedFieldsetVariants() as $variant) {
                $inner = $variant->nestedFieldsetKeys();
                if ($inner !== null) {
                    \array_push($paths, ...self::nestedFieldsetPaths($variant, $inner, $prefix, $nested, $top));
                }
            }

            return \array_values(\array_unique($paths));
        }
        if (!$top) {
            $nested['object'] = true;
        }

        $paths = [$prefix . '\\.' . self::nestedFieldsetKeySegment($declared)];

        $children = match (true) {
            $field instanceof Obj => [...$field->children(), ...($field->additionalProperties() !== null ? [$field->additionalProperties()] : [])],
            $field instanceof Map => $field->children(),
            default => [],
        };
        foreach ($children as $child) {
            $inner = $child instanceof DeclaresNestedFieldsetInterface ? $child->nestedFieldsetKeys() : null;
            if ($inner === null || !$child instanceof DeclaresNestedFieldsetInterface || $child->isWriteOnly() || $child->isHidden()) {
                continue;
            }
            if ($field instanceof Obj && $child === $field->additionalProperties()) {
                $segment = self::nestedFieldsetKeySegment($declared);
            } elseif ($declared->pattern === null || \preg_match(KeyFamilyMatcher::suffixRegex($declared->pattern), $child->name()) === 1) {
                $segment = self::escapeEcmaPattern($child->name());
            } else {
                continue;
            }
            \array_push($paths, ...self::nestedFieldsetPaths($child, $inner, $prefix . '\\.' . $segment, $nested));
        }

        return $paths;
    }

    /**
     * @param non-empty-list<string> $names
     */
    private static function codeNames(array $names): string
    {
        $names = \array_map(static fn(string $name): string => '`' . $name . '`', $names);
        $last = \array_pop($names);

        return $names === [] ? $last : \implode(', ', $names) . ' or ' . $last;
    }

    /**
     * The pattern of an `<attribute>.<key>` fieldset member: the declared key pattern, or
     * any key up to the next `.` or comma when only a predicate decides.
     */
    public static function nestedFieldsetKeyPattern(string $attribute, NestedFieldsetKeys $declared): string
    {
        return '^' . self::escapeEcmaPattern($attribute) . '\\.' . self::nestedFieldsetKeySegment($declared) . '$';
    }

    private static function nestedFieldsetKeySegment(NestedFieldsetKeys $declared): string
    {
        return $declared->pattern === null ? NestedFieldsetKeys::ANY_KEY_PATTERN : '(?:' . $declared->pattern . ')';
    }

    /**
     * The related metadata for a **monomorphic** relation's single related type, or
     * `null` (a polymorphic relation has no single related type, so no shared
     * filter/sort vocabulary).
     */
    private function relatedTypeMetadata(RelationMetadataInterface $relation, ServerMetadataInterface $server): ?TypeMetadataInterface
    {
        return OperationFacts::relatedType($relation, $server);
    }

    /**
     * The `filter[…]` parameters of a related / relationship endpoint. Both halves of
     * the merged vocabulary run against the **related** type's rows, so its inventory
     * — not the parent's — is what a filter's column resolves against. A polymorphic
     * relation has no single related type, hence no inventory: its (own) filters
     * document untyped. A path starting with `pivot` reaches the pivot row of the
     * relation as `$parent` declares it.
     *
     * @return list<Parameter>
     */
    private function relatedFilterParameters(RelationMetadataInterface $relation, ServerMetadataInterface $server, TypeMetadataInterface $parent): array
    {
        $related = $this->relatedTypeMetadata($relation, $server);

        return $this->filterParameters(
            OperationFacts::relatedFilterVocabulary($relation, $server),
            $related?->fields() ?? [],
            $server,
            OperationFacts::declaredRelation($parent, $relation),
            $related?->type() ?? '',
        );
    }

    /**
     * Escapes a literal for an ECMA-262 pattern, which rejects the identity escapes
     * `preg_quote()` adds for characters such as `#` under the `u` flag.
     */
    private static function escapeEcmaPattern(string $literal): string
    {
        return \preg_replace('/[\\\\^$.*+?()[\]{}|\/]/', '\\\\$0', $literal) ?? $literal;
    }

    /**
     * The distinct, **field-bearing** JSON:API types reachable in a document whose
     * primary data is `$type` under the given `?include` `$includablePaths`: the
     * primary type plus the terminal type(s) every includable path resolves to via the
     * `$server`'s relation graph. The owning type leads (stable, idiomatic order); the
     * rest follow in first-discovery order, deduped. A path segment that cannot be
     * resolved (an unknown relation, or a related type absent from the server) simply
     * contributes nothing — never a wrong parameter.
     *
     * @param list<string> $includablePaths
     * @return list<string>
     */
    private function reachableFieldTypes(TypeMetadataInterface $type, ServerMetadataInterface $server, array $includablePaths): array
    {
        $byType = [];
        foreach ($server->types() as $candidate) {
            $byType[$candidate->type()] = $candidate;
        }

        $reachable = [];
        $add = static function (string $candidate) use (&$reachable, $byType): void {
            if (isset($reachable[$candidate]) || !isset($byType[$candidate]) || !$byType[$candidate]->hasFields()) {
                return;
            }
            $reachable[$candidate] = true;
        };

        $add($type->type());

        foreach ($includablePaths as $path) {
            foreach (IncludeReachability::terminalTypes($type->type(), $path, $byType) as $terminalType) {
                $add($terminalType);
            }
        }

        return \array_keys($reachable);
    }

    /**
     * The single `page` query parameter. JSON:API carries the whole `page[…]`
     * family under one key, so it projects as one OAS `deepObject` parameter
     * (`style: deepObject, explode: true` — the wire form `page[number]=…` is
     * byte-identical to before), whose schema each paginator self-describes via
     * {@see \haddowg\JsonApi\Pagination\PaginatorInterface::describePageSchema()}: a
     * plain object for a single strategy, a `oneOf` menu for a
     * {@see \haddowg\JsonApi\Pagination\MultiPaginator}. A `null` schema means the
     * collection is unpaginated — no `page` parameter at all.
     *
     * A paginator's page schema may carry a schema-level `x-profile` marker (the
     * cursor strategy does — see {@see \haddowg\JsonApi\Pagination\CursorPaginator::describePageSchema()}).
     * The marker is emitted STATICALLY by the registration-blind paginator VO, so here
     * — the one place that knows the registered set — any `x-profile` whose profile the
     * server did not register is stripped (top level and each `oneOf` branch). Only the
     * marker is registration-gated: the branch/parameter itself always stays (cursor
     * pagination works without the profile registered).
     *
     * @return list<Parameter>
     */
    private function pageParameters(?Schema $pageSchema, ServerMetadataInterface $server): array
    {
        if ($pageSchema === null) {
            return [];
        }

        $pageSchema = $this->stripUnregisteredProfileMarkers($pageSchema, $server->profiles());

        return [
            Parameter::query(
                'page',
                $pageSchema,
                'Pagination parameters, e.g. `page[number]=2&page[size]=10`.',
                style: ParameterStyle::DeepObject,
                explode: true,
            ),
        ];
    }

    /**
     * Strips any page-schema `x-profile` marker naming an UNREGISTERED profile — at the
     * top level (a bare cursor page) and in each `oneOf` branch (a MultiPaginator menu,
     * whose cursor arm carries the marker). A marker naming a registered profile is
     * kept. The schema is otherwise untouched: the cursor branch stays regardless.
     *
     * @param list<string> $profiles
     */
    private function stripUnregisteredProfileMarkers(Schema $pageSchema, array $profiles): Schema
    {
        $pageSchema = $this->stripProfileMarker($pageSchema, $profiles);

        $oneOf = $pageSchema->get('oneOf');
        if (\is_array($oneOf)) {
            $branches = [];
            foreach ($oneOf as $branch) {
                if ($branch instanceof Schema) {
                    $branches[] = $this->stripProfileMarker($branch, $profiles);
                }
            }
            if ($branches !== []) {
                $pageSchema = $pageSchema->withOneOf($branches);
            }
        }

        return $pageSchema;
    }

    /**
     * Removes a schema's `x-profile` marker when it names a profile absent from the
     * registered `$profiles`; a no-op otherwise.
     *
     * @param list<string> $profiles
     */
    private function stripProfileMarker(Schema $schema, array $profiles): Schema
    {
        $marker = $schema->extension('profile');
        if (\is_string($marker) && !\in_array($marker, $profiles, true)) {
            return $schema->withoutExtension('profile');
        }

        return $schema;
    }

    /**
     * The `withCount` parameter for an endpoint that honours the Countable profile — a
     * comma-separated list of count tokens (`_self_` and/or countable relation names),
     * exactly as `?include` is a comma list (OAS `form`/`explode: false` array). `null`
     * when no token is valid for the endpoint (nothing countable), so the parameter is
     * advertised only where the runtime would honour it. Registration-gated: the runtime
     * recognises `withCount` only when the Countable profile is **registered** and
     * negotiated, so a server that did not register the Countable profile advertises no
     * `withCount` at all — advertising it there would document a parameter every request
     * `400`s on.
     *
     * @param list<string> $tokens
     */
    private function withCountParameter(array $tokens, ServerMetadataInterface $server): ?Parameter
    {
        if ($tokens === [] || !\in_array(CountableProfile::URI, $server->profiles(), true)) {
            return null;
        }

        $schema = Schema::ofType('array')
            ->withItems(Schema::ofType('string')->withEnum($tokens));

        $description = 'A comma-separated list of count tokens (the Countable profile), recognised only when the Countable profile is negotiated.';
        if (\in_array(CountableProfile::SELF_TOKEN, $tokens, true)) {
            $description .= ' Request `withCount=' . CountableProfile::SELF_TOKEN . '` to receive the collection total in the top-level `meta.total`'
                . ' (also in `meta.page.total` when the collection is paginated).';
        }
        $relationTokens = \array_values(\array_filter($tokens, static fn(string $token): bool => $token !== CountableProfile::SELF_TOKEN));
        if ($relationTokens !== []) {
            $description .= ' Request a relation name, e.g. `withCount=' . $relationTokens[0] . '`, to receive that relation\'s total on each resource'
                . ' in `relationships.' . $relationTokens[0] . '.meta.total`.';
        }

        return Parameter::query(
            'withCount',
            $schema,
            $description,
            style: ParameterStyle::Form,
            explode: false,
        )->withExtension('profile', CountableProfile::URI);
    }

    /**
     * The name of the `relatedQuery` parameter component for operations rendering `$type`'s
     * resources, under `#/components/parameters`.
     */
    public static function relatedQueryComponentName(TypeMetadataInterface $type): string
    {
        return ComponentNaming::base($type->type()) . 'RelatedQuery';
    }

    /**
     * The `relatedQuery` parameter (the Relationship Queries profile) every operation
     * rendering `$type`'s resources references, as {@see OperationFacts::relatedQueryType()}
     * decides. A `deepObject` object keyed by the relations the runtime addresses
     * ({@see OperationFacts::relatedQueryRelations()}), each by its name and closed to any
     * other. A to-many's entry takes a `sort` over its related endpoint's sort vocabulary and
     * a to-one's none, since a single member has nothing to order. Each takes a `filter`
     * whose members are the related endpoint's `filter[<key>]` values. An entry leaves out
     * a `sort` or `filter` its relation has no vocabulary for. Only the canonical family is
     * projected: the `rQ` shorthand is an undocumented alias the canonical wins over.
     *
     * A `$filterEnums` collector takes the backed enums the filters' values declare, as
     * it does for {@see projectType()}, so each `filter` member is the schema of the
     * related endpoint's `filter[<key>]` parameter.
     */
    public function relatedQueryParameterComponent(TypeMetadataInterface $type, ServerMetadataInterface $server, ?EnumComponentCollector $filterEnums = null): Parameter
    {
        return $this->withFilterEnums($filterEnums, fn(): Parameter => $this->relatedQueryParameter($type, $server));
    }

    private function relatedQueryParameter(TypeMetadataInterface $type, ServerMetadataInterface $server): Parameter
    {
        $paths = Schema::ofType('object');
        foreach (OperationFacts::relatedQueryRelations($type) as $relation) {
            $entry = Schema::ofType('object');
            if ($relation->isToMany()) {
                $sort = $this->relatedQuerySortSchema($relation, $server);
                if ($sort !== null) {
                    $entry = $entry->withProperty('sort', $sort);
                }
            }
            $filter = $this->relatedQueryFilterSchema($relation, $server, $type);
            if ($filter !== null) {
                $entry = $entry->withProperty('filter', $filter);
            }
            $paths = $paths->withProperty($relation->name(), $entry->withAdditionalProperties(false)->withDescription(
                'Sorts and filters the `' . $relation->name() . '` relationship as its related endpoint would.',
            ));
        }

        $first = OperationFacts::relatedQueryRelations($type)[0]->name();

        return Parameter::query(
            RelationshipQueriesProfile::FAMILY,
            $paths->withAdditionalProperties(false),
            'Per-relationship sort and filter applied from this request, addressed by relationship name (the Relationship Queries profile), '
            . 'e.g. `' . RelationshipQueriesProfile::FAMILY . '[' . $first . '][filter][<key>]=<value>`. '
            . 'Each relationship takes the sort and filter vocabulary of its related endpoint. '
            . 'Recognised only when the Relationship Queries profile is negotiated.',
            style: ParameterStyle::DeepObject,
            explode: true,
        )->withExtension('profile', RelationshipQueriesProfile::URI);
    }

    /**
     * A to-many's `relatedQuery[<name>][sort]`: a comma-separated string of its related
     * endpoint's sort keys, each optionally `-` prefixed, with a family matching its
     * prefixed keys, and that endpoint's default order as its default. `null` when the
     * relation sorts by nothing.
     */
    private function relatedQuerySortSchema(RelationMetadataInterface $relation, ServerMetadataInterface $server): ?Schema
    {
        $sorts = OperationFacts::relatedSortVocabulary($relation, $server);
        if ($sorts === []) {
            return null;
        }

        $keys = [];
        $alternatives = [];
        foreach ($sorts as $sort) {
            if ($sort instanceof SortFamilyInterface) {
                $keys[] = '`' . $sort->key() . '.<suffix>`';
                $alternatives[] = self::escapeEcmaPattern($sort->key()) . '\\.(?:' . $sort->suffixPattern() . ')';

                continue;
            }
            $keys[] = '`' . $sort->key() . '`';
            $alternatives[] = self::escapeEcmaPattern($sort->key());
        }
        $token = '-?(?:' . \implode('|', $alternatives) . ')';

        $schema = Schema::ofType('string')
            ->withPattern('^' . $token . '(?:,' . $token . ')*$')
            ->withDescription('A comma-separated list of sort fields, any of ' . \implode(', ', $keys) . '. Prefix a field with `-` for descending order.');
        $default = RelationFacts::defaultSort($relation);

        return $default === [] ? $schema : $schema->withDefault(\implode(',', $default));
    }

    /**
     * A relation's `relatedQuery[<name>][filter]`: an object whose members are the
     * values its related endpoint's `filter[<key>]` parameters take, a key taking a list
     * as `filter[<key>][]` there accepting that list too, and whose filter families match
     * their prefixed keys. Closed to any other key. `null` when the relation filters by
     * nothing.
     */
    private function relatedQueryFilterSchema(RelationMetadataInterface $relation, ServerMetadataInterface $server, TypeMetadataInterface $type): ?Schema
    {
        $properties = [];
        $patterns = [];
        foreach ($this->relatedFilterParameters($relation, $server, $type) as $parameter) {
            $schema = $parameter->schema;
            if (!$schema instanceof Schema) {
                continue;
            }
            if ($parameter->name === 'filter') {
                $families = $schema->get('patternProperties');
                foreach (\is_array($families) ? $families : [] as $pattern => $member) {
                    if ($member instanceof Schema) {
                        $patterns[(string) $pattern] = $member;
                    }
                }

                continue;
            }

            $list = \str_ends_with($parameter->name, '[]');
            $key = \substr($parameter->name, \strlen('filter['), $list ? -3 : -1);
            if ($parameter->description !== null) {
                $schema = $schema->withDescription($parameter->description);
            }
            if ($parameter->deprecated === true) {
                $schema = $schema->withDeprecated();
            }
            $properties[$key] = match (true) {
                !isset($properties[$key]) => $schema,
                $properties[$key]->get('type') === 'array' => $properties[$key],
                default => Schema::create()->withAnyOf([$properties[$key], $schema->without('description')]),
            };
        }

        if ($properties === [] && $patterns === []) {
            return null;
        }

        $schema = Schema::ofType('object')->withProperties($properties);
        if ($patterns !== []) {
            $schema = $schema->withPatternProperties($patterns);
        }

        return $schema->withAdditionalProperties(false);
    }

    /**
     * Flattens parameter groups into one list, dropping the `null`s a single-or-none
     * helper (`sortParameter`/`includeParameter`) returns when its source is empty.
     *
     * @param list<Parameter|Reference|null> ...$groups
     * @return list<Parameter|Reference>
     */
    private function concatParameters(array ...$groups): array
    {
        $parameters = [];
        foreach ($groups as $group) {
            foreach ($group as $parameter) {
                if ($parameter !== null) {
                    $parameters[] = $parameter;
                }
            }
        }

        return $parameters;
    }

    /**
     * The shared `{id}` path parameter for the resource-scoped endpoints. When the
     * type constrains its id (an encoded or ULID id, the same constraint that drives
     * the `{id}` route requirement), the schema advertises that pattern — fully
     * anchored, since the router accepts only a complete match — so a documented id
     * and an accepted id cannot diverge.
     */
    private function idPathParameter(TypeMetadataInterface $type): Parameter
    {
        $schema = Schema::ofType('string');

        $pattern = $type->idPattern();
        if ($pattern !== null && $pattern !== '') {
            $schema = $schema->withPattern('^(?:' . $pattern . ')$');
        }

        return Parameter::path(
            'id',
            $schema,
            'The `id` of the ' . TypeNoun::of($type)->singular . '.',
        );
    }

    // ---- Responses / security ---------------------------------------------------

    /**
     * Appends `401` to an operation's error statuses when the operation carries a
     * security requirement: an authenticated firewall returns `401` for a missing or
     * invalid credential (the unauthenticated twin of the `403` a denied-but-authenticated
     * caller gets), so a secured operation can produce both. An unsecured operation
     * (`$security === null`) is unaffected.
     *
     * @param list<string>                   $statuses
     * @param list<SecurityRequirement>|null $security        the per-operation requirement, or `null` when the operation inherits the document default
     * @param list<SecurityRequirement>      $defaultSecurity the document-level default
     *
     * @return list<string>
     */
    private function authStatuses(array $statuses, ?array $security, array $defaultSecurity): array
    {
        // The operation's EFFECTIVE security: its per-operation requirement when set
        // (an explicit `[]` is a public override), else the inherited document default.
        // A non-empty effective requirement means an unauthenticated caller can get a
        // `401` (the firewall / security layer returns it).
        $effective = $security ?? $defaultSecurity;

        return $effective === [] ? $statuses : [...$statuses, '401'];
    }

    /**
     * Adds the enumerated standard error responses, each a `$ref` to the shared
     * `components.responses` entry for its status ({@see ErrorResponseProjector}).
     * Statuses are supplied per operation by the caller.
     *
     * @param list<string> $statuses
     */
    private function withErrorResponses(Responses $responses, array $statuses): Responses
    {
        foreach ($statuses as $status) {
            $responses = $responses->with($status, ErrorResponseProjector::reference($status));
        }

        return $responses;
    }

    /**
     * The per-operation security requirement: the document-level
     * {@see ServerMetadataInterface::defaultSecurity()} when this operation is in the
     * type's secured-operations set, otherwise `null` (inherit the document default —
     * no per-operation `security` emitted). Mirrors the action `isSecured()` intent;
     * the requirement VOs come only from the configured default.
     *
     * An **empty** configured default ({@see ServerMetadataInterface::defaultSecurity()}
     * is `[]`) carries nothing to attach: a secured operation then emits no
     * per-operation `security` (returns `null`, inheriting the equally-empty document
     * default) rather than `security: []`, which in OAS 3.1 actively declares auth
     * *optional* — the opposite of the secured intent.
     *
     * An operation explicitly declared **public** ({@see TypeMetadataInterface::publicOperations()})
     * returns an empty requirement (`[]`) — the projector emits the OAS "no auth"
     * operation override `security: []`, opting it out of the document default
     * regardless of what that default is.
     *
     * @return list<SecurityRequirement>|null
     */
    private function securityFor(TypeMetadataInterface $type, OperationType $operation, ServerMetadataInterface $server): ?array
    {
        if (\in_array($operation, $type->publicOperations(), true)) {
            return [];
        }

        if (!\in_array($operation, $type->securedOperations(), true)) {
            return null;
        }

        return $this->configuredSecurity($server);
    }

    /**
     * The security requirement for one of a relation's endpoints, OVERRIDING the
     * owning type's projected requirement with the relation's own declared security:
     *
     * - `false` ⇒ the relation is explicitly public — emit `security: []` (the OAS
     *   "no auth" override), regardless of the parent.
     * - a string or `true` ⇒ the relation is secured — emit the configured document
     *   security (mirrors {@see configuredSecurity()}); the expression itself is a
     *   runtime concern not projected into the document.
     * - `null` ⇒ the relation declares no security of its own, so it inherits the
     *   parent operation's projected requirement ({@see securityFor()}).
     *
     * @return list<SecurityRequirement>|null
     */
    private function relationSecurityFor(string|bool|null $relationSecurity, TypeMetadataInterface $type, OperationType $parentOperation, ServerMetadataInterface $server): ?array
    {
        if ($relationSecurity === false) {
            return [];
        }

        if ($relationSecurity === null) {
            return $this->securityFor($type, $parentOperation, $server);
        }

        return $this->configuredSecurity($server);
    }

    /**
     * The operation's security with the scopes it needs named under the scope scheme
     * ({@see OperationScopes::apply()}).
     *
     * @param list<SecurityRequirement>|null $security
     * @param list<string>                   $scopes
     *
     * @return list<SecurityRequirement>|null
     */
    private function scoped(?array $security, array $scopes, ServerMetadataInterface $server): ?array
    {
        $operationScopes = OperationScopes::of($server);

        return $operationScopes === null ? $security : $operationScopes->apply($security, $scopes, $server->defaultSecurity());
    }

    /**
     * The configured per-operation security requirement, or `null` when the document
     * default is empty — so a secured operation never emits the intent-inverting
     * `security: []`. Shared by CRUD/relationship operations and custom actions.
     *
     * @return list<SecurityRequirement>|null
     */
    private function configuredSecurity(ServerMetadataInterface $server): ?array
    {
        $default = $server->defaultSecurity();

        return $default === [] ? null : $default;
    }
}
