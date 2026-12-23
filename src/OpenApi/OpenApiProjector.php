<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApi\OpenApi\Metadata\AcceptedBody;
use haddowg\JsonApi\OpenApi\Metadata\ActionCreated;
use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApi\OpenApi\Metadata\ActionResponses;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\AtomicOperationsMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresActionDeprecation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresActionExtensions;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresAtomicTypes;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresExampleGeneration;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresWriteOnlyRelation;
use haddowg\JsonApi\OpenApi\Metadata\DescribesRawBody;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RawResult;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Resource\Deprecatable;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Internal\FieldDefaults;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\MetaContext;

/**
 * Projects a server's worth of JSON:API metadata (a {@see ServerMetadataInterface})
 * into an OpenAPI 3.1 {@see OpenApi} document — the **skeleton** (openapi / info /
 * servers / tags / security schemes), the **component set** and the **document
 * envelopes**, plus the **named reusable enum components**, and the **paths**.
 *
 * The path / operation projection (every CRUD + relationship + action operation, its
 * parameters, request bodies and responses) is delegated to {@see OperationProjector}.
 * A path-less OAS 3.1 document is valid: the spec requires at least one of `paths` /
 * `components` / `webhooks`, and the projector always emits `components`.
 *
 * It is a **pure** projector (no I/O, no Symfony): it composes the
 * {@see SchemaProjector} (field / constraint → schema, with enum-component hoisting
 * via an {@see EnumComponentCollector}) and the OAS VO model. Component **names**
 * follow stable conventions so the path projection can `$ref` them.
 *
 * @phpstan-type ErrorSet array{status: int, shapes: list<string>, operationId: string, path: string, method: string, description: string}
 */
final class OpenApiProjector
{
    /**
     * An atomic `href` that targets a relationship: one ending in `relationships/<name>`.
     */
    private const RELATIONSHIP_HREF_PATTERN = '(^|/)relationships/[^/?#]+/?$';

    /**
     * Keys an operation's own error response among the shared response components while
     * examples are added to both. No component name contains a colon.
     */
    private const OPERATION_RESPONSE = 'operation:';

    /**
     * The atomic relationship operations' identifier union and its array. A type-derived
     * name is a type's base followed by a fixed suffix, and none of those suffixes can
     * spell either name, so only an author-chosen name can clash, and that is refused.
     */
    private const ATOMIC_IDENTIFIER = 'AtomicIdentifier';

    private const ATOMIC_IDENTIFIERS = 'AtomicIdentifiers';

    private readonly ErrorCatalogProjector $errorCatalogProjector;

    /**
     * @param ErrorCatalogProjector|null $errorCatalogProjector defaults to one projecting through `$schemaProjector`
     */
    public function __construct(
        private readonly SchemaProjector $schemaProjector = new SchemaProjector(),
        private readonly OperationProjector $operationProjector = new OperationProjector(),
        ?ErrorCatalogProjector $errorCatalogProjector = null,
    ) {
        $this->errorCatalogProjector = $errorCatalogProjector ?? new ErrorCatalogProjector($schemaProjector);
    }

    /**
     * Builds the OpenAPI document for `$server`.
     */
    public function project(ServerMetadataInterface $server): OpenApi
    {
        return $this->projectWithDiagnostics($server)->document;
    }

    /**
     * Builds the OpenAPI document for `$server`, with a {@see MissingExample} for each
     * value an operation's example needed and found no declared example for.
     */
    public function projectWithDiagnostics(ServerMetadataInterface $server): Projection
    {
        return $this->projectUnpruned($server)->prune();
    }

    /**
     * Builds the document with every schema component still in it, for a caller that
     * decorates the document before it is final. {@see UnprunedProjection::prune()}
     * finishes it, and a document that skips that step carries schemas nothing references.
     */
    public function projectUnpruned(ServerMetadataInterface $server): UnprunedProjection
    {
        // Refuse before building anything: a related endpoint pointed at a type this
        // server does not register has no honest projection (see the method).
        $this->guardRelatedTypesAreRegistered($server);
        $this->guardRelatedOnlyTypesServeNothing($server);
        self::guardSingletonsServeOneResource($server);

        // The paths are projected FIRST because the error responses are now shared
        // components: which statuses the operations reference decides which response
        // components, and which per-status `ErrorDocument` narrowings, the document
        // carries. Path projection reads only the metadata, so the move is free.
        $filterEnums = new EnumComponentCollector();
        $paths = $this->paths($server, $filterEnums);
        // One `relatedQuery` parameter component per type some operation renders it for,
        // its filters projected as the paths' are.
        $parameters = [];
        foreach ($this->relatedQueryTypes($server) as $rendered) {
            $parameters[OperationProjector::relatedQueryComponentName($rendered)] = $this->operationProjector->relatedQueryParameterComponent($rendered, $server, $filterEnums);
        }
        \ksort($parameters);
        // An operation raising codes scoped to it answers with an error document of its
        // own, so the shared response for that status may go unreferenced.
        [$paths, $errorSets] = $this->scopeErrorResponses($server, $paths);
        $errorStatuses = ErrorResponseProjector::referencedStatuses($paths);

        $links = new LinkSchemaProjector($server, $paths);

        $schemas = [];
        $this->addSharedComponents($schemas, $server, $errorStatuses, $links);

        // The shared meta-document component is referenced by an action that declares a
        // MetaResult response and by a delete that declares a `200` meta-only success
        // (both a {@see \haddowg\JsonApi\OpenApi\Metadata\MetaResult}). Emit it once, only
        // when something references it, and before seeding the collector so a clashing
        // enum short name is disambiguated rather than overwriting it.
        if ($this->referencesMetaDocument($server)) {
            $schemas['MetaDocument'] = $this->metaDocumentSchema();
        }

        // An action declaring SeeOther with a media type answers a JSON:API request with
        // the shared location document; emitted only when one does.
        $actionLocations = self::declaresActionLocation($server);
        if ($actionLocations) {
            $schemas['LocationLink'] = $this->locationLinkSchema();
            $schemas['LocationDocument'] = $this->locationDocumentSchema();
        }

        // Seed the collector with the shared component names already in `$schemas`
        // so a backed enum whose short name clashes with one (`Meta`, `Links`, …) is
        // gracefully disambiguated (`Meta2`) rather than overwriting it.
        $collector = new EnumComponentCollector([...\array_keys($schemas), ...$this->errorCatalogProjector->componentNames($server)]);

        foreach ($server->types() as $type) {
            $this->addTypeComponents($schemas, $type, $collector, $links, $server);
        }

        // The documents of the operations and actions that declare their top-level meta,
        // built now so their members' enums join the collector, and added last so a name
        // another component already holds is refused.
        $typedDocuments = [];
        foreach (TypedDocumentMeta::documents($server) as $name => $typed) {
            $typedDocuments[$name] = TypedDocumentMeta::schema($typed['base'], $typed['meta'], $this->schemaProjector, $collector);
        }
        // Likewise the request documents of the writes that declare their request meta.
        $typedRequests = TypedRequestMeta::documents($server, fn(TypeMetadataInterface $type, Metadata\ActionMetadataInterface $action): ?Schema => $this->operationProjector->actionRequestDocument($action, $server));
        foreach ($typedRequests as $name => $typed) {
            $typedDocuments[$name] = TypedRequestMeta::schema($typed['base'], $typed['meta'], $this->schemaProjector, $collector);
        }
        [$paths, $parameters] = self::adoptFilterEnums($paths, $parameters, $filterEnums, $collector);

        // The error shapes go after everything else that hoists, so a declared error
        // `meta` references the enum and named shape components the types already use
        // without renaming any of them.
        foreach ($this->errorCatalogProjector->components($server, $collector) as $name => $shape) {
            $schemas[$name] = $shape;
        }

        // Every relationship object `$ref`s a `<RelatedType>ResourceIdentifier`, and a
        // linkage-only related type need not be registered here — an identifier is
        // `{type, id}` and asserts no shape. Emit one for each so the document carries no
        // dangling internal reference (the OAS meta-schema treats Schema Objects as
        // opaque and cannot catch one).
        $this->addLinkageOnlyRelatedComponents($schemas, $server);

        // The Atomic Operations extension (opt-in): when enabled, its request/result
        // document components join the schema set (and its path joins the document
        // below). The polymorphic operation/result `data` schemas reference the
        // participating types' resource components already emitted above.
        if ($server->atomicOperations() !== null) {
            $this->addAtomicComponents($schemas, $server);
        }

        // A raw action response naming a schema class `$ref`s one shared component.
        $this->addRawBodyComponents($schemas, $server);

        // The hoisted enum components are known only after every type is projected.
        // The collector was seeded with the shared names and dedupes its own enums, so
        // the only remaining way `$name` is already taken is a collision with a
        // per-type component name (`<Type>Resource`, etc.) — astronomically unlikely,
        // but silent data loss would be worse than a loud, actionable error. The
        // enum's `$ref` is already baked into `$name`, so it cannot be renamed here.
        foreach ($collector->components() as $name => $schema) {
            if (isset($schemas[$name])) {
                throw new \LogicException(\sprintf(
                    'The hoisted enum component "%s" collides with a generated component of the same name. Rename the enum to avoid the clash.',
                    $name,
                ));
            }
            $schemas[$name] = $schema;
        }

        // A named shape's names are the author's, so one a generated or hoisted enum
        // component also takes is refused rather than renamed.
        foreach ($collector->shapeNames() as $name => $field) {
            if (isset($schemas[$name])) {
                throw new \LogicException(\sprintf(
                    'Field "%s" names the schema component "%s", which the document already generates. Choose another name.',
                    $field,
                    $name,
                ));
            }
        }
        $namedShapes = $collector->shapeComponents() !== [];
        foreach ($collector->shapeComponents() as $name => $schema) {
            $schemas[$name] = $schema;
        }

        foreach ($typedDocuments as $name => $schema) {
            if (isset($schemas[$name])) {
                throw new \LogicException(\sprintf(
                    'The document with typed meta "%s" would take the name of another component. Rename the type, relation or action, or the other component.',
                    $name,
                ));
            }
            $schemas[$name] = $schema;
        }

        // Each operation's own error documents go on last, so a name another component
        // already holds is refused rather than overwritten.
        foreach ($errorSets as $name => $set) {
            if (isset($schemas[$name])) {
                throw new \LogicException(\sprintf(
                    'The %d error document of the operation "%s" would be emitted as the component "%s", which another component already uses. Rename the type, relation or action, or the other component.',
                    $set['status'],
                    $set['operationId'],
                    $name,
                ));
            }
            $schemas[$name] = $this->errorDocumentSchema($this->errorCatalogProjector->operationErrorsItemSchema($set['shapes']));
        }
        \ksort($schemas);

        $responses = ErrorResponseProjector::components($errorStatuses, $this->errorCatalogProjector->componentsByStatus($server));
        $codesByResponse = [];
        foreach ($this->errorCatalogProjector->descriptorsByStatus($server) as $status => $descriptors) {
            $codesByResponse[ErrorResponseProjector::name((string) $status)] = ['status' => $status, 'descriptors' => $descriptors];
        }
        // An operation's own error response is keyed apart from the shared components
        // while the examples go on, then moved into the operation.
        $byShape = $this->errorCatalogProjector->descriptorsByShape($server);
        foreach ($errorSets as $name => $set) {
            $responses[self::OPERATION_RESPONSE . $name] = Response::ofSchema(
                $set['description'],
                Schema::ref(ComponentNaming::schemaRef($name)),
            );
            $descriptors = [];
            foreach ($set['shapes'] as $shape) {
                foreach ($byShape[$shape] ?? [] as $descriptor) {
                    $descriptors[] = $descriptor;
                }
            }
            $codesByResponse[self::OPERATION_RESPONSE . $name] = ['status' => $set['status'], 'descriptors' => $descriptors];
        }

        // Examples go on last: they read the finished paths and the error catalogue, and
        // change nothing a schema or a path is built from.
        $exampleComponents = [];
        $examples = self::generatesExamples($server) ? new OperationExampleProjector($server, $links) : null;
        if ($examples !== null) {
            $paths = $examples->paths($paths);
            [$responses, $exampleComponents] = $examples->errorResponses($responses, $codesByResponse);
        }

        $inline = [];
        foreach (\array_keys($errorSets) as $name) {
            $inline[$name] = $responses[self::OPERATION_RESPONSE . $name];
            unset($responses[self::OPERATION_RESPONSE . $name]);
        }
        $paths = self::inlineErrorResponses($paths, $errorSets, $inline);

        $components = new Components(
            schemas: $schemas,
            responses: $responses,
            parameters: $parameters,
            securitySchemes: OperationScopes::of($server)?->securitySchemes() ?? $server->securitySchemes(),
            examples: $exampleComponents,
        );

        $scopes = OperationScopes::of($server);

        $document = new OpenApi(
            info: $this->info($server, $examples?->emitted() ?? false, $scopes !== null, $actionLocations, self::declaresVaryingLocationType($server), self::acceptsSortFamilies($paths), self::filterStructures($paths), $namedShapes, TypedDocumentMeta::documents($server) !== [], self::acceptsSelectedKeys($paths), self::declaresTypedRequestMeta($server), $collector->narrowsEnums() || $filterEnums->narrowsEnums(), $collector->combinesConstraints() || $filterEnums->combinesConstraints(), RelationFacts::anyAlwaysRendersData($server), RelationFacts::anyGuaranteesLinkage($server), RelationFacts::anyRequiresIdentifierMeta($server), RelationFacts::anyNamesIdentifierMeta($server)),
            components: $components,
            servers: $server->servers(),
            security: $server->defaultSecurity(),
            tags: $this->tags($server),
            externalDocs: $server->externalDocs(),
        );

        // The code generators read the whole error catalogue from `ErrorDocument` by name,
        // and a type with an operation of its own from its resource object: a delete or a
        // relationship endpoint names the type in no other component.
        $keep = ['ErrorDocument'];
        foreach ($server->types() as $type) {
            if (OperationEnumerator::forType($type) !== []) {
                $keep[] = $this->componentBase($type->type()) . 'Resource';
            }
        }

        return new UnprunedProjection(
            $paths->isEmpty() ? $document : $document->withPaths($paths),
            $keep,
            $examples?->missingExamples() ?? [],
            $scopes?->undeclaredScopes() ?? [],
            $scopes?->schemeDiagnostic(),
        );
    }

    /**
     * Whether the server wants operation examples generated: yes, unless its metadata
     * switches them off.
     */
    private static function generatesExamples(ServerMetadataInterface $server): bool
    {
        return !$server instanceof DeclaresExampleGeneration || $server->generatesExamples();
    }

    /**
     * Points each operation that raises codes scoped to it
     * ({@see \haddowg\JsonApi\Exception\ErrorScope}) at an error document of its own for
     * that status, offering them beside the codes every operation raises, and adds the
     * status when the operation did not advertise it. The document is named for the
     * operation and the status ({@see ErrorResponseProjector::operationDocument()}), so a
     * scoped code joining or leaving changes what it offers and never its name. The Atomic
     * Operations endpoint is one of them when a scope covers {@see OperationKind::Atomic}.
     *
     * The operation keeps a `$ref` to `#/components/responses/<document>` until
     * {@see inlineErrorResponses()} replaces it with the response itself, so the example
     * pass treats it as it treats a shared response.
     *
     * @return array{Paths, array<string, ErrorSet>} the paths, and each operation's error document by component name
     */
    private function scopeErrorResponses(ServerMetadataInterface $server, Paths $paths): array
    {
        $catalog = $this->errorCatalogProjector;
        $shared = $catalog->componentsByStatus($server);
        $items = $paths->items;
        $sets = [];

        $targets = [];
        foreach ($server->types() as $type) {
            foreach (OperationEnumerator::forType($type) as $enumerated) {
                $qualified = $enumerated->action !== null
                    && \count(\array_unique(\array_map(\strtoupper(...), $enumerated->action->methods()))) > 1;
                $targets[] = [$type->type(), $enumerated->key, $qualified, $enumerated->operationId, $enumerated->path, $enumerated->method];
            }
        }
        $atomic = $server->atomicOperations();
        if ($atomic !== null) {
            $targets[] = ['', OperationKey::atomic(), false, 'atomic.operations', $atomic->path(), 'post'];
        }

        foreach ($targets as [$type, $key, $qualified, $operationId, $path, $method]) {
            $scoped = $catalog->scopedShapes($server, $type, $key->name());
            $item = $items[$path] ?? null;
            $operation = $item?->operations[$method] ?? null;
            if ($scoped === [] || $item === null || $operation === null) {
                continue;
            }

            $responses = $operation->responses->responses;
            foreach ($scoped as $status => $shapes) {
                $document = ErrorResponseProjector::operationDocument($type, $key, $qualified, $status);
                if (isset($sets[$document])) {
                    throw new \LogicException(\sprintf(
                        'The operations "%s" and "%s" would both name their %d error document "%s". Rename a type, relation or action so their names differ.',
                        $sets[$document]['operationId'],
                        $operationId,
                        $status,
                        $document,
                    ));
                }

                $existing = $responses[(string) $status] ?? null;
                $description = $existing instanceof Reference ? $existing->description : null;
                $sets[$document] = [
                    'status' => $status,
                    'shapes' => [...$shared[$status] ?? [], ...$shapes],
                    'operationId' => $operationId,
                    'path' => $path,
                    'method' => $method,
                    'description' => $description ?? ErrorResponseProjector::description((string) $status),
                ];
                $responses[(string) $status] = Reference::to('responses', $document);
            }
            $narrowed = new Responses();
            foreach ($responses as $status => $response) {
                $narrowed = $narrowed->with((string) $status, $response);
            }
            $items[$path] = $item->withOperation($method, $operation->withResponses($narrowed));
        }

        return [new Paths($items), $sets];
    }

    /**
     * Replaces each operation's `$ref` to its own error document's response with the
     * response itself: one set of per-operation names, the documents, and no response
     * component beside each.
     *
     * @param array<string, ErrorSet> $errorSets
     * @param array<string, Response> $responses the response each set's operation answers with, by document name
     */
    private static function inlineErrorResponses(Paths $paths, array $errorSets, array $responses): Paths
    {
        $items = $paths->items;
        foreach ($errorSets as $document => $set) {
            $item = $items[$set['path']];
            $operation = $item->operations[$set['method']];
            $items[$set['path']] = $item->withOperation($set['method'], $operation->withResponse((string) $set['status'], $responses[$document]));
        }

        return new Paths($items);
    }

    /**
     * Assembles the document {@see Paths} by projecting each type's allowed CRUD
     * operations into {@see PathItem}s, grouped by URL template. A path
     * already produced by an earlier type cannot collide (uriTypes are unique), so a
     * simple `with()` accumulation is correct.
     */
    private function paths(ServerMetadataInterface $server, ?EnumComponentCollector $filterEnums = null): Paths
    {
        $paths = new Paths();
        foreach ($server->types() as $type) {
            foreach ($this->operationProjector->projectType($type, $server, $filterEnums) as $path => $item) {
                $paths = $paths->with($path, $item);
            }
        }

        // The Atomic Operations extension endpoint (when enabled) — a single
        // batch-write path, projected after the per-type CRUD paths.
        $atomic = $server->atomicOperations();
        if ($atomic !== null) {
            $paths = $paths->with($atomic->path(), $this->atomicPathItem($atomic, $server->defaultSecurity(), OperationScopes::of($server)));
        }

        return $paths;
    }

    /**
     * Registers the backed enums the filter parameters declared in the document's
     * collector, so a filter and a field declaring one enum reference one component. The
     * paths and the `relatedQuery` parameter components were projected before the
     * document's component names were known, so a filter's `$ref` is renamed where the
     * document gave its enum another name.
     *
     * @param array<string, Parameter> $components
     *
     * @return array{Paths, array<string, Parameter>}
     */
    private static function adoptFilterEnums(Paths $paths, array $components, EnumComponentCollector $filterEnums, EnumComponentCollector $collector): array
    {
        $bodies = $filterEnums->components();
        $renamed = [];
        foreach ($filterEnums->enumNames() as $class => $name) {
            $final = $collector->register($class, $bodies[$name]);
            if ($final !== $name) {
                $renamed[ComponentNaming::schemaRef($name)] = ComponentNaming::schemaRef($final);
            }
        }
        if ($renamed === []) {
            return [$paths, $components];
        }

        $rename = static fn(Parameter $parameter): Parameter => $parameter->schema instanceof Schema
            ? $parameter->withSchema(Schema::fromArray(self::renameRefs($parameter->schema->toArray(), $renamed)))
            : $parameter;

        $items = [];
        foreach ($paths->items as $path => $item) {
            $operations = [];
            foreach ($item->operations as $method => $operation) {
                $operations[$method] = $operation->withParameters(\array_map(
                    static fn(Parameter|Reference $parameter): Parameter|Reference => $parameter instanceof Parameter ? $rename($parameter) : $parameter,
                    $operation->parameters,
                ));
            }
            $items[$path] = $item->withOperations($operations);
        }

        return [new Paths($items), \array_map($rename, $components)];
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, string>   $renamed
     *
     * @return array<array-key, mixed>
     */
    private static function renameRefs(array $node, array $renamed): array
    {
        foreach ($node as $key => $value) {
            if ($key === '$ref' && \is_string($value) && isset($renamed[$value])) {
                $node[$key] = $renamed[$value];
            } elseif (\is_array($value)) {
                $node[$key] = self::renameRefs($value, $renamed);
            }
        }

        return $node;
    }

    /**
     * The document-root tag list, with the Atomic Operations tag unioned in (and
     * defined) when the extension is enabled and the configured tags do not already
     * declare it — so the atomic operation's `tags` always resolves to a defined
     * document-root tag.
     *
     * @return list<Tag>
     */
    private function tags(ServerMetadataInterface $server): array
    {
        $tags = $server->tags();

        $atomic = $server->atomicOperations();
        if ($atomic === null) {
            return $tags;
        }

        foreach ($tags as $tag) {
            if ($tag->name === $atomic->tag()) {
                return $tags;
            }
        }

        $tags[] = new Tag($atomic->tag(), 'The JSON:API Atomic Operations extension (transactional batch writes).');

        return $tags;
    }

    /**
     * The document metadata, plus the `x-generator` compatibility stamp every projected
     * document carries ({@see GeneratorContract}). The stamp is projector-owned, not
     * metadata-driven: it describes the structure this library emits, so a server has
     * nothing to say about it.
     *
     * @param array{filterFamilies: bool, listFilters: bool} $filters
     */
    private function info(ServerMetadataInterface $server, bool $examples, bool $scopes, bool $actionLocations, bool $varyingLocationTypes, bool $sortFamilies, array $filters, bool $namedComponents, bool $typedDocumentMeta, bool $nestedFieldsets, bool $typedRequestMeta, bool $narrowedEnums, bool $combinedConstraints, bool $renderedLinkage, bool $guaranteedLinkage, bool $requiredIdentifierMeta, bool $namedIdentifierMeta): Info
    {
        $actions = $this->actionStructures($server);

        return (new Info(
            title: $server->title(),
            version: $server->version(),
            description: $server->description(),
            contact: $server->contact(),
            license: $server->license(),
        ))->withExtension('generator', GeneratorContract::toArray(
            rawContent: $this->usesRawContent($server),
            acceptedBodies: $this->declaresAcceptedBodies($server),
            examples: $examples,
            declaredLinks: LinkSchemaProjector::serverDeclaresLinks($server),
            actionMethodIds: $actions['actionMethodIds'],
            actionSafety: $actions['actionSafety'],
            actionExtensions: $actions['actionExtensions'],
            scopes: $scopes,
            singleTargetPolymorphism: self::hasSingleTargetPolymorphism($server),
            actionLocations: $actionLocations,
            varyingLocationTypes: $varyingLocationTypes,
            discriminatedUnions: self::hasDiscriminatedUnion($server),
            sortFamilies: $sortFamilies,
            structuredListElements: self::hasStructuredList($server),
            deprecation: self::declaresDeprecation($server),
            actionFilters: $actions['actionFilters'],
            actionCreated: $actions['actionCreated'],
            relatedOnly: self::hasRelatedOnlyType($server),
            singletons: self::hasSingleton($server),
            filterFamilies: $filters['filterFamilies'],
            listFilters: $filters['listFilters'],
            identifierMeta: self::declaresIdentifierMeta($server),
            openObjects: self::hasOpenObject($server),
            identifiedPivots: self::queriesLinkRows($server),
            fixedMembership: RelationFacts::anyFixesMembership($server),
            unions: self::hasUnion($server),
            namedComponents: $namedComponents,
            typedDocumentMeta: $typedDocumentMeta,
            nestedFieldsets: $nestedFieldsets,
            typedRequestMeta: $typedRequestMeta,
            narrowedEnums: $narrowedEnums,
            combinedConstraints: $combinedConstraints,
            renderedLinkage: $renderedLinkage,
            guaranteedLinkage: $guaranteedLinkage,
            requiredIdentifierMeta: $requiredIdentifierMeta,
            namedIdentifierMeta: $namedIdentifierMeta,
            atomicTypes: self::listsAtomicTypes($server),
            clearOnlyLinkage: RelationFacts::anyClearOnlyOnUpdate($server),
            selfLinkOptOut: self::hasSelfLinkOptOut($server),
            fieldDefaults: $this->documentsFieldDefault($server),
        ));
    }

    /**
     * Whether the Atomic Operations metadata lists the types a batch may write, which
     * shapes the batch's schemas as {@see GeneratorContract::ATOMIC_TYPES} describes.
     */
    private static function listsAtomicTypes(ServerMetadataInterface $server): bool
    {
        $atomic = $server->atomicOperations();

        return $atomic instanceof DeclaresAtomicTypes && $atomic->types() !== null;
    }

    /**
     * Whether the document carries a structure {@see GeneratorContract::TYPED_REQUEST_META}
     * introduced: a typed request document or resource object `meta`, a relationship write's
     * or a `202`'s typed document, an object an `additionalProperties` entry opens, or a
     * closed pivot or identifier meta object.
     */
    private static function declaresTypedRequestMeta(ServerMetadataInterface $server): bool
    {
        if (TypedRequestMeta::any($server)) {
            return true;
        }
        foreach (TypedDocumentMeta::documents($server) as $name => $typed) {
            if ($typed['meta']->additional !== null || \str_ends_with($name, 'AcceptedDocument') || \str_ends_with($name, 'RelationshipDocument')) {
                return true;
            }
        }
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (RelationFacts::hasPivot($relation) || RelationFacts::hasIdentifierMeta($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some polymorphic to-many identified by stored pairs filters, sorts or
     * renders pivot values from its link rows ({@see GeneratorContract::IDENTIFIED_PIVOTS}).
     */
    private static function queriesLinkRows(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (RelationFacts::queriesLinkRows($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some relation declares the members its identifier meta resolver adds
     * ({@see GeneratorContract::IDENTIFIER_META}).
     */
    private static function declaresIdentifierMeta(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (RelationFacts::hasIdentifierMeta($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether something the document describes is declared deprecated: a type or one of
     * its named operations, an action, a relation, a projected attribute, pivot field or
     * identifier meta member at any depth, a filter or a sort. A sunset alone adds prose only, so it does not count.
     */
    private static function declaresDeprecation(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if ($type instanceof DeclaresDeprecation && ($type->isDeprecated() || $type->deprecatedOperations() !== [])) {
                return true;
            }
            foreach ($type->actions() as $action) {
                if ($action instanceof DeclaresActionDeprecation && $action->isDeprecated()) {
                    return true;
                }
            }
            $fields = $type->fields();
            $filters = $type->filters();
            $sorts = $type->sorts();
            foreach ($type->relations() as $relation) {
                if (RelationFacts::isDeprecated($relation)) {
                    return true;
                }
                $fields = [...$fields, ...$relation->pivotFields(), ...RelationFacts::identifierMetaFields($relation)];
                $filters = [...$filters, ...$relation->filters()];
                $sorts = [...$sorts, ...$relation->sorts()];
            }
            foreach ([...$filters, ...$sorts] as $member) {
                if ($member instanceof Deprecatable && $member->isDeprecated()) {
                    return true;
                }
            }
            foreach ($fields as $field) {
                if (!$field instanceof Id && !$field instanceof RelationInterface && self::declaresDeprecatedField($field)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresDeprecatedField(FieldInterface $field): bool
    {
        if ($field->isHidden()) {
            return false;
        }
        if ($field instanceof Deprecatable && $field->isDeprecated()) {
            return true;
        }

        $members = match (true) {
            $field instanceof ArrayList => $field->element() !== null ? [$field->element()] : [],
            $field instanceof Obj, $field instanceof Map => $field->children(),
            $field instanceof OneOf => \array_values($field->variants()),
            default => [],
        };
        foreach ($members as $member) {
            if (self::declaresDeprecatedField($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether some attribute, pivot field or identifier meta member, at any depth, is a
     * list of structured elements.
     */
    private static function hasStructuredList(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            $fields = $type->fields();
            foreach ($type->relations() as $relation) {
                $fields = [...$fields, ...$relation->pivotFields(), ...RelationFacts::identifierMetaFields($relation)];
            }
            foreach ($fields as $field) {
                if (self::declaresStructuredList($field)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresStructuredList(FieldInterface $field): bool
    {
        if ($field instanceof ArrayList) {
            return $field->element() !== null;
        }

        $members = match (true) {
            $field instanceof Obj, $field instanceof Map => $field->children(),
            $field instanceof OneOf => \array_values($field->variants()),
            default => [],
        };
        foreach ($members as $member) {
            if (self::declaresStructuredList($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether some attribute, pivot field or identifier meta member is, or nests, a
     * {@see Union} ({@see GeneratorContract::UNIONS}).
     */
    private static function hasUnion(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            $fields = $type->fields();
            foreach ($type->relations() as $relation) {
                $fields = [...$fields, ...$relation->pivotFields(), ...RelationFacts::identifierMetaFields($relation)];
            }
            foreach ($fields as $field) {
                if (!$field instanceof RelationInterface && self::declaresUnion($field)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresUnion(FieldInterface $field): bool
    {
        if ($field->isHidden()) {
            return false;
        }
        if ($field instanceof Union || ($field instanceof ArrayList && $field->elementUnion() !== null)) {
            return true;
        }

        $members = match (true) {
            $field instanceof Obj => [...$field->children(), ...($field->additionalProperties() === null ? [] : [$field->additionalProperties()])],
            $field instanceof Map => $field->children(),
            $field instanceof OneOf => \array_values($field->variants()),
            $field instanceof ArrayList => $field->element() === null ? [] : [$field->element()],
            default => [],
        };
        foreach ($members as $member) {
            if (self::declaresUnion($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether some attribute or pivot field is, or nests, an {@see Obj} open to members it
     * does not declare.
     */
    private static function hasOpenObject(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            $fields = $type->fields();
            foreach ($type->relations() as $relation) {
                $fields = [...$fields, ...$relation->pivotFields()];
            }
            foreach ($fields as $field) {
                if (self::declaresOpenObject($field)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresOpenObject(FieldInterface $field): bool
    {
        if ($field->isHidden()) {
            return false;
        }
        if ($field instanceof Obj && $field->additionalProperties()?->isHidden() === false) {
            return true;
        }

        $members = match (true) {
            $field instanceof Obj, $field instanceof Map => $field->children(),
            $field instanceof OneOf => \array_values($field->variants()),
            $field instanceof ArrayList => $field->element() === null ? [] : [$field->element()],
            default => [],
        };
        foreach ($members as $member) {
            if (self::declaresOpenObject($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether some `fields[<type>]` parameter accepts single keys of an attribute
     * ({@see GeneratorContract::NESTED_FIELDSETS}).
     */
    private static function acceptsSelectedKeys(Paths $paths): bool
    {
        foreach ($paths->items as $pathItem) {
            foreach ($pathItem->operations as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if ($parameter instanceof Parameter
                        && \str_starts_with($parameter->name, 'fields[')
                        && $parameter->schema instanceof Schema
                        && $parameter->schema->get('items') instanceof Schema
                        && $parameter->schema->get('items')->get('anyOf') !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether some operation's `sort` parameter accepts a family of keys by prefix.
     */
    private static function acceptsSortFamilies(Paths $paths): bool
    {
        foreach ($paths->items as $pathItem) {
            foreach ($pathItem->operations as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if ($parameter instanceof Parameter
                        && $parameter->schema instanceof Schema
                        && $parameter->schema->extension(OperationProjector::SORT_FAMILIES_EXTENSION) !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Which of the scoped filter structures some operation's parameters use: a `filter`
     * parameter accepting families ({@see GeneratorContract::FILTER_FAMILIES}) and a
     * `filter[<key>][]` list parameter ({@see GeneratorContract::LIST_FILTERS}).
     *
     * @return array{filterFamilies: bool, listFilters: bool}
     */
    private static function filterStructures(Paths $paths): array
    {
        $uses = ['filterFamilies' => false, 'listFilters' => false];
        foreach ($paths->items as $pathItem) {
            foreach ($pathItem->operations as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if (!$parameter instanceof Parameter) {
                        continue;
                    }
                    $uses['listFilters'] = $uses['listFilters'] || $parameter->extension(OperationProjector::FILTER_LIST_EXTENSION) !== null;
                    $uses['filterFamilies'] = $uses['filterFamilies']
                        || ($parameter->schema instanceof Schema && $parameter->schema->extension(OperationProjector::FILTER_FAMILIES_EXTENSION) !== null);
                }
            }
        }

        return $uses;
    }

    /**
     * Whether the document carries a `type`-discriminated union: a polymorphic relation,
     * a compound document whose `included` reaches a type, or the atomic endpoint.
     */
    private static function hasDiscriminatedUnion(ServerMetadataInterface $server): bool
    {
        if ($server->atomicOperations() !== null) {
            return true;
        }

        $byType = IncludeReachability::byType($server);
        foreach ($server->types() as $type) {
            if (IncludeReachability::includedTypes([$type->type()], $type->includablePaths(), $byType) !== []) {
                return true;
            }
            foreach ($type->relations() as $relation) {
                if ($relation->relatedTypes() !== [] && RelationFacts::isPolymorphic($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether some relation the server declares is polymorphic over a single type, which
     * the document projects as a one-member union.
     */
    private static function hasSingleTargetPolymorphism(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (RelationFacts::isSingleTargetPolymorphic($relation)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The components shared by every document: the JSON:API object, the top-level
     * links / meta containers and the error document. The error shapes it lists go on
     * once the types have hoisted their enums and named shapes, which a declared error
     * `meta` references.
     *
     * `$errorStatuses` are the statuses the projected paths advertise; each one the
     * catalogue claims also gets an `ErrorDocument<status>` narrowing.
     *
     * @param array<string, Schema> $schemas
     * @param list<string>          $errorStatuses
     */
    private function addSharedComponents(array &$schemas, ServerMetadataInterface $server, array $errorStatuses, LinkSchemaProjector $links): void
    {
        $schemas['JsonApi'] = $this->jsonApiObjectSchema(
            $server->jsonApiVersion(),
            $server->profiles(),
            $this->advertisedExtensions($server),
        );
        $schemas['Meta'] = Schema::ofType('object')
            ->withDescription('A JSON:API meta object: a free-form set of non-standard members.')
            ->withAdditionalProperties(Schema::create())
            // Without an example, samplers fill the open object with invented keys.
            ->withExample(new \stdClass());
        foreach ($links->sharedComponents() as $name => $schema) {
            $schemas[$name] = $schema;
        }
        $schemas['ErrorSource'] = $this->errorSourceSchema();
        $schemas['Error'] = $this->errorObjectSchema();

        $catalog = $this->errorCatalogProjector;
        $schemas['ErrorDocument'] = $this->errorDocumentSchema(
            $catalog->errorsItemSchema($catalog->componentNames($server)),
        );

        // One narrowing per advertised status the catalogue claims, even when only scoped
        // codes claim it. A status it claims no code for keeps the generic document, such as
        // a status whose codes the server's feature set gated out.
        $byStatus = $catalog->componentsByStatus($server);
        foreach ($errorStatuses as $status) {
            $codes = $byStatus[(int) $status] ?? null;
            if ($codes === null) {
                continue;
            }
            $schemas['ErrorDocument' . $status] = $this->errorDocumentSchema(
                $catalog->errorsItemSchema($codes, (int) $status),
            );
        }
    }

    /**
     * Whether any of the server's types references the shared
     * {@see metaDocumentSchema()} component — either a custom action that declares a
     * {@see \haddowg\JsonApi\OpenApi\Metadata\MetaResult} response, or an exposed delete
     * declaring a `200` meta-only success (also a {@see \haddowg\JsonApi\OpenApi\Metadata\MetaResult}).
     */
    /**
     * Emits the component of each {@see DescribesRawBody} class a raw action response or
     * accepted request body names, once per class. A class whose short name another component already holds
     * is refused, since its `$ref`s would silently point at the other schema.
     *
     * @param array<string, Schema> $schemas
     */
    private function addRawBodyComponents(array &$schemas, ServerMetadataInterface $server): void
    {
        $emitted = [];
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                $classes = [];
                foreach ($action->responds() as $response) {
                    if ($response instanceof RawResult && \is_string($response->schema)) {
                        $classes[] = $response->schema;
                    }
                }
                foreach (AcceptedBody::of($action) as $accepted) {
                    if (\is_string($accepted->schema)) {
                        $classes[] = $accepted->schema;
                    }
                }

                foreach ($classes as $class) {
                    if (isset($emitted[$class])) {
                        continue;
                    }

                    $name = ComponentNaming::rawBody($class);
                    if (isset($schemas[$name])) {
                        throw new \LogicException(\sprintf(
                            'The raw body schema %s would be emitted as the component "%s", which another component already uses. Rename the class.',
                            $class,
                            $name,
                        ));
                    }

                    $schemas[$name] = Schema::fromArray($class::jsonSchema());
                    $emitted[$class] = true;
                }
            }
        }
    }

    /**
     * Whether any action answers with a {@see RawResult}, which the document's generator
     * contract reflects ({@see GeneratorContract::RAW_CONTENT}).
     */
    private function usesRawContent(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                foreach ($action->responds() as $response) {
                    if ($response instanceof RawResult) {
                        return true;
                    }
                }

            }
        }

        return false;
    }

    /**
     * Which of the action structures the document's generator contract reflects the
     * server's actions use: an action answering to several methods
     * ({@see GeneratorContract::ACTION_METHOD_IDS}), declared safety
     * ({@see GeneratorContract::ACTION_SAFETY}), an action's own vendor extensions
     * ({@see GeneratorContract::ACTION_EXTENSIONS}), a collection action taking its
     * type's filters ({@see GeneratorContract::ACTION_FILTERS}) and an action answering
     * `201 Created` ({@see GeneratorContract::ACTION_CREATED}).
     *
     * @return array{actionMethodIds: bool, actionSafety: bool, actionExtensions: bool, actionFilters: bool, actionCreated: bool}
     */
    private function actionStructures(ServerMetadataInterface $server): array
    {
        $uses = ['actionMethodIds' => false, 'actionSafety' => false, 'actionExtensions' => false, 'actionFilters' => false, 'actionCreated' => false];
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                $uses['actionMethodIds'] = $uses['actionMethodIds'] || \count(\array_unique(\array_map(\strtolower(...), $action->methods()))) > 1;
                $uses['actionSafety'] = $uses['actionSafety'] || ActionDeclarations::safety($action) !== [];
                $uses['actionExtensions'] = $uses['actionExtensions'] || ($action instanceof DeclaresActionExtensions && $action->extensions() !== []);
                $uses['actionFilters'] = $uses['actionFilters'] || ActionDeclarations::filters($type, $action) !== [];
                foreach ($action->responds() as $response) {
                    $uses['actionCreated'] = $uses['actionCreated'] || $response instanceof ActionCreated;
                }
            }
        }

        return $uses;
    }

    /**
     * Whether any action declares the request bodies it accepts, which the document's
     * generator contract reflects ({@see GeneratorContract::ACCEPTED_BODIES}).
     */
    private function declaresAcceptedBodies(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                if (AcceptedBody::of($action) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    private function referencesMetaDocument(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                foreach ($action->responds() as $response) {
                    if ($response instanceof MetaResult) {
                        return true;
                    }
                }
            }

            if ($this->allowsOperation($type, OperationType::Delete)) {
                foreach ($type->responsesFor(OperationType::Delete) as $response) {
                    if ($response->status() === 200) {
                        return true;
                    }
                }
            }
        }

        // A relationship write the parent type declares document meta for answers one.
        foreach (TypedDocumentMeta::documents($server) as $typed) {
            if ($typed['base']->toArray() === ['$ref' => ComponentNaming::schemaRef('MetaDocument')]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The shared meta-document schema: a JSON:API document whose primary content is
     * its top-level `meta` object (the success response for a
     * {@see \haddowg\JsonApi\OpenApi\Metadata\MetaResult} action response or delete). It
     * carries no `data`; `meta` is required, `links` / `jsonapi` are the usual optional
     * top-level members.
     */
    private function metaDocumentSchema(): Schema
    {
        return Schema::ofType('object')
            ->withDescription('A JSON:API document whose primary content is its top-level `meta` object (no `data`).')
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('links', Schema::ref('#/components/schemas/Links'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['meta']);
    }

    /**
     * Whether any action declares a {@see SeeOther} with a media type, so answers with a
     * URL. The document
     * then carries the location components, and the generator contract reflects it
     * ({@see GeneratorContract::ACTION_LOCATION}).
     */
    private static function declaresActionLocation(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                if (ActionResponses::location($action->responds()) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any action declares a {@see SeeOther} with `application/octet-stream`, so
     * its location document's `type` is any string
     * ({@see GeneratorContract::VARYING_LOCATION_TYPE}).
     */
    private static function declaresVaryingLocationType(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            foreach ($type->actions() as $action) {
                if (ActionResponses::location($action->responds())?->typeVaries() === true) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The `location` link of an action's location document: the URL the action produced,
     * the media type it serves, and when it expires.
     */
    private function locationLinkSchema(): Schema
    {
        return Schema::ofType('object')
            ->withDescription('The URL a custom action produced, such as a short-lived download link.')
            ->withProperty('href', Schema::ofType('string')->withFormat('uri-reference'))
            ->withProperty('type', Schema::ofType('string')->withDescription('The media type the URL serves.'))
            ->withProperty('meta', Schema::ofType('object')
                ->withProperty('expiresAt', Schema::ofType('string')->withFormat('date-time')->withDescription('When the URL stops working.'))
                ->withRequired(['expiresAt']))
            ->withRequired(['href', 'type']);
    }

    /**
     * The document an action declaring {@see SeeOther} with a media type answers a JSON:API request with:
     * the URL as its `links.location`, and its expiry, `null` when it has none, as the
     * required top-level `meta`.
     */
    private function locationDocumentSchema(): Schema
    {
        $link = Schema::ref(ComponentNaming::schemaRef('LinkObject'));

        return Schema::ofType('object')
            ->withDescription('The URL a custom action produced, as the document\'s `location` link.')
            ->withProperty('links', Schema::ofType('object')
                ->withProperty('self', $link)
                ->withProperty('location', Schema::ref(ComponentNaming::schemaRef('LocationLink')))
                ->withProperty('describedby', $link)
                ->withRequired(['location']))
            ->withProperty('meta', Schema::ofType('object')
                ->withProperty('expiresAt', Schema::nullable('string')->withFormat('date-time')->withDescription('When the URL stops working, or `null` when it does not expire.'))
                ->withAdditionalProperties(Schema::create())
                ->withRequired(['expiresAt']))
            ->withProperty('jsonapi', Schema::ref(ComponentNaming::schemaRef('JsonApi')))
            ->withRequired(['links', 'meta']);
    }

    /**
     * Whether the type's per-type operation allow-list exposes the given CRUD
     * operation — the same gate the path projection uses, applied to component
     * emission so a read-only type emits no dangling write/atomic-write components.
     */
    private function allowsOperation(TypeMetadataInterface $type, OperationType $operation): bool
    {
        return \in_array($operation, $type->operations(), true);
    }

    /**
     * Adds one type's component set: attributes, resource object, resource
     * identifier, create / update request schemas, the per-relationship relationship
     * objects, and the single / collection / relationship / compound document
     * envelopes.
     *
     * @param array<string, Schema> $schemas
     */
    private function addTypeComponents(array &$schemas, TypeMetadataInterface $type, EnumComponentCollector $collector, LinkSchemaProjector $links, ServerMetadataInterface $server): void
    {
        $byType = IncludeReachability::byType($server);
        $name = $this->componentBase($type->type());
        $fields = $type->fields();

        // Attributes + resource object (a fieldless standalone type gets a permissive
        // object schema, never a broken empty one). Context-correct attributes
        // components are emitted and `$ref`'d — they cannot share one schema because a
        // field's visibility (read-only / write-only) and the `required` set differ by
        // representation:
        //   - `<Type>Attributes`        (read)   — the resource object.
        //   - `<Type>CreateAttributes`  (create) — the create request + atomic add.
        //   - `<Type>UpdateAttributes`  (update) — the update request + atomic update.
        // The create/update attributes are emitted only when the type's operation
        // allow-list exposes the corresponding write (a read-only type emits no write
        // components, so nothing dangles), matching the path projection which emits a
        // Create/Update path only for an allowed operation. A type an action takes as its
        // request document is written in a create context too, so it gets the create
        // components whether or not it exposes create itself.
        $allowsCreate = $this->hasCreateAttributes($server, $type);
        $allowsUpdate = $this->allowsOperation($type, OperationType::Update);
        if ($type->hasFields()) {
            $schemas[$name . 'Attributes'] = $this->schemaProjector->projectAttributes($fields, RepresentationContext::Read, $collector);
            if ($allowsCreate) {
                $schemas[$name . 'CreateAttributes'] = $this->schemaProjector->projectAttributes($fields, RepresentationContext::Create, $collector);
            }
            if ($allowsUpdate) {
                $schemas[$name . 'UpdateAttributes'] = $this->schemaProjector->projectAttributes($fields, RepresentationContext::Update, $collector);
            }
            $resource = $this->schemaProjector->projectResourceObject($type->type(), $fields, $collector, $type->description() ?? SchemaProjector::resourceObjectDescription($type->type(), TypeNoun::of($type)->singular), '#/components/schemas/' . $name . 'Attributes');
        } else {
            $resource = $this->permissiveResourceObject($type->type(), $type->description() ?? SchemaProjector::resourceObjectDescription($type->type(), TypeNoun::of($type)->singular));
        }
        $resource = $this->withRelationshipsProperty($resource, $type);
        $resource = $this->withLinksAndSharedMeta($resource, LinkSchemaProjector::resourceLinksComponent($type, $name));
        if (OperationEnumerator::isSingleton($type)) {
            // Names the singleton's own path, which carries no `{id}`, so a generator finds
            // the type without a collection or create endpoint to start from.
            $resource = $resource->withExtension('singleton', PathTemplate::resource($type->uriType(), true));
        }
        // A type declaring its resource objects' `meta` types it in each direction.
        $readMeta = TypedRequestMeta::forResource($type, MetaContext::read());
        if (!$readMeta->isEmpty()) {
            $readSchema = TypedRequestMeta::resourceMetaSchema($readMeta, null, $this->schemaProjector, $collector);
            // A pivot relation's related endpoint renders each member with its link's
            // `pivot` beside the declared members.
            if (RelationFacts::isPivotTarget($server, $type->type()) && $readMeta->field('pivot') === null) {
                $readSchema = $readSchema->withProperty('pivot', Schema::ofType('object')->withDescription('The pivot values of the link a related endpoint reached this resource through.'));
            }
            $schemas[TypedRequestMeta::resourceMetaComponent($type->type())] = $readSchema;
            $resource = $resource->withProperty('meta', Schema::ref(ComponentNaming::schemaRef(TypedRequestMeta::resourceMetaComponent($type->type()))));
        }
        foreach ([[OperationType::Create, $allowsCreate], [OperationType::Update, $allowsUpdate]] as [$write, $allowed]) {
            $writeMeta = TypedRequestMeta::forResource($type, MetaContext::write($write));
            if ($allowed && !$writeMeta->isEmpty()) {
                $schemas[TypedRequestMeta::resourceMetaComponent($type->type(), $write)] = TypedRequestMeta::resourceMetaSchema($writeMeta, $write, $this->schemaProjector, $collector);
            }
        }
        $schemas[$name . 'Resource'] = $resource;

        $schemas[$name . 'ResourceIdentifier'] = $this->resourceIdentifierSchema($type->type());

        // Write request document schemas (create requires/allows id per the policy;
        // update never carries a writable id beyond the path identifier). Both `$ref`
        // the shared attributes components above, and are emitted only when the type
        // exposes the corresponding write operation. A fieldless type's write requests
        // take an open attributes object.
        if ($allowsCreate) {
            $schemas[$name . 'CreateRequest'] = $this->createRequestSchema($type);
        }
        if ($allowsUpdate) {
            $schemas[$name . 'UpdateRequest'] = $this->updateRequestSchema($type);
        }

        // Per-relationship relationship-object schemas + the relationship/related
        // document envelopes the relationship & related endpoints (path projection)
        // respond with.
        $examples = null;
        foreach ($type->relations() as $relation) {
            $relBase = $name . $this->componentBase($relation->name());
            if (RelationFacts::hasPivot($relation) || RelationFacts::hasIdentifierMeta($relation)) {
                $examples ??= new ExampleDocumentBuilder($server, $links);
            }
            $schemas[$relBase . 'Relationship'] = $this->relationshipObjectSchema($server, $type, $relation, $relBase, $byType, $examples);

            // The relationship-linkage endpoint's document envelope — emitted whenever
            // the relationship endpoint is exposed (the path projection $ref's it).
            if ($relation->exposesRelationshipEndpoint()) {
                $schemas[$relBase . 'RelationshipDocument'] = $this->relationshipDocumentSchema($type, $relation, $relBase);
            }

            // A pivot-backed relation's `meta.pivot` reads differently from how it is
            // written (a response carries read-only pivot fields and promises presence; a
            // request carries only what a write may set), so its linkage gets a response
            // and a request shape, and the writes $ref the request ones.
            if (RelationFacts::hasPivot($relation)) {
                $schemas[$relBase . 'Pivot'] = $this->schemaProjector->projectReadPivotObject($relation->pivotFields(), $collector, RelationFacts::pivotAdditional($relation));
                // A computed pivot field is never written, so the request shape leaves it out.
                $schemas[$relBase . 'WritePivot'] = $this->schemaProjector->projectPivotObject(
                    \array_filter($relation->pivotFields(), static fn(FieldInterface $field): bool => !BelongsToMany::isComputedPivotField($field)),
                    $collector,
                    RelationFacts::pivotAdditional($relation),
                );
            }
            // A write whose linkage differs from a read's, by its pivot, by a `null` a read
            // never renders or by a `meta` only a read carries, gets request shapes of its
            // own, which the writes $ref.
            if (RelationFacts::splitsWriteLinkage($type, $relation)) {
                $schemas[$relBase . 'WriteRelationship'] = $this->writeRelationshipObjectSchema($type, $relation, $relBase);
                if ($relation->exposesRelationshipEndpoint()) {
                    $schemas[$relBase . 'RelationshipRequest'] = $this->relationshipRequestSchema($type, $relation, $relBase);
                }
            }

            // The members a relation declares its identifier meta resolver adds, typed
            // under each response linkage identifier's `meta` beside any `pivot`.
            // The object is closed, so a pivot-backed relation's `pivot` is one of its
            // properties rather than a sibling `allOf` branch, which the closed branch would refuse.
            // A response renders `pivot` on every member, so it is required.
            if (RelationFacts::hasIdentifierMeta($relation)) {
                $identifierMeta = $this->schemaProjector->responseOnly(fn(): Schema => $this->schemaProjector->projectReadObject(RelationFacts::identifierMetaFields($relation), $collector)
                    ->withAdditionalProperties($this->schemaProjector->additionalMembers(RelationFacts::identifierMetaAdditional($relation), false, true, $collector)));
                if (RelationFacts::hasPivot($relation)) {
                    $required = $identifierMeta->get('required');
                    $identifierMeta = $identifierMeta->withProperty('pivot', Schema::ref('#/components/schemas/' . $relBase . 'Pivot'))
                        ->withRequired([...(\is_array($required) ? \array_values(\array_filter($required, \is_string(...))) : []), 'pivot']);
                }
                $component = RelationFacts::identifierMetaComponent($type, $relation);
                if ($component === null) {
                    $schemas[$relBase . 'IdentifierMeta'] = $identifierMeta;
                } else {
                    // Shared by name, so every relation naming it must project the same shape.
                    $collector->referenceShape($component, $type->type() . '.' . $relation->name(), ['read' => $identifierMeta, 'create' => $identifierMeta, 'update' => $identifierMeta], RepresentationContext::Read);
                }
            }

            // The to-one related endpoint renders `data: <Resource> | null` (an empty
            // to-one is `data: null`), so it needs a per-relation nullable related
            // document — but only when that endpoint is actually exposed.
            if (!$relation->isToMany() && self::exposesRelatedRead($relation)) {
                $schemas[$relBase . 'RelatedDocument'] = $this->relatedToOneDocumentSchema($type, $relation, IncludeReachability::includedTypes($relation->relatedTypes(), $relation->relatedIncludablePaths(), $byType));
            }

            // A to-many related endpoint gets a per-relation related collection, so its
            // links are the related endpoint's and a polymorphic relation's members span
            // types. Emitted only when the endpoint is exposed (so component emission
            // tracks path emission exactly).
            if ($relation->isToMany() && self::exposesRelatedRead($relation)) {
                $schemas[$relBase . 'RelatedCollection'] = $this->relatedCollectionSchema($relation, IncludeReachability::includedTypes($relation->relatedTypes(), $relation->relatedIncludablePaths(), $byType));
            }
        }

        // Document envelopes, whose `included` reaches what the type's `?include` enum does.
        $includedTypes = IncludeReachability::includedTypes([$type->type()], $type->includablePaths(), $byType);
        $schemas[$name . 'Document'] = $this->singleDocumentSchema($name, $includedTypes);
        $schemas[$name . 'Collection'] = $this->collectionDocumentSchema($name, $includedTypes);

        foreach ($links->typeComponents($type, $name, $this->schemaProjector, $collector) as $component => $schema) {
            $schemas[$component] = $schema;
        }
    }

    /**
     * Emits a `<RelatedType>ResourceIdentifier` for every related type a relation names
     * but the server does not register (so its own `addTypeComponents()` never ran),
     * since every relationship object `$ref`s one and the document must carry no dangling
     * `$ref`.
     *
     * An identifier is `{type, id}` — it asserts no shape, so a server can honestly point
     * linkage at a type it knows nothing else about. A resource **object** is the opposite,
     * and a related type that needs one is registered here or the projection already
     * refused in {@see guardRelatedTypesAreRegistered()}.
     *
     * @param array<string, Schema> $schemas
     */
    private function addLinkageOnlyRelatedComponents(array &$schemas, ServerMetadataInterface $server): void
    {
        $registered = \array_fill_keys(ProjectedTypes::registered($server), true);

        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                foreach ($relation->relatedTypes() as $relatedType) {
                    if (isset($registered[$relatedType])) {
                        continue;
                    }

                    $identifier = $this->componentBase($relatedType) . 'ResourceIdentifier';
                    $schemas[$identifier] ??= $this->resourceIdentifierSchema($relatedType);
                }
            }
        }
    }

    /**
     * Refuses a related-only type whose metadata exposes an operation, an action or a
     * relationship or related endpoint, since such a type serves no endpoint of its own.
     */
    private function guardRelatedOnlyTypesServeNothing(ServerMetadataInterface $server): void
    {
        foreach ($server->types() as $type) {
            if (!LinkSchemaProjector::isRelatedOnly($type)) {
                continue;
            }

            $serves = $type->operations() !== [] ? 'operations' : ($type->actions() !== [] ? 'actions' : null);
            foreach ($type->relations() as $relation) {
                if ($serves === null && ($relation->exposesRelationshipEndpoint() || self::exposesRelatedRead($relation))) {
                    $serves = \sprintf('an endpoint for its "%s" relation', $relation->name());
                }
            }

            if ($serves !== null) {
                throw new \LogicException(\sprintf(
                    'Type "%s" is related-only, so it serves no endpoint of its own, but its metadata exposes %s.',
                    $type->type(),
                    $serves,
                ));
            }
        }
    }

    /**
     * Refuses a singleton type whose metadata exposes a collection fetch, a create, a delete
     * or a collection-scope action, none of which a singleton serves.
     *
     * @throws \haddowg\JsonApi\Resource\SingletonMisdeclared
     */
    private static function guardSingletonsServeOneResource(ServerMetadataInterface $server): void
    {
        foreach ($server->types() as $type) {
            if (!OperationEnumerator::isSingleton($type)) {
                continue;
            }

            $collectionActions = [];
            foreach ($type->actions() as $action) {
                if ($action->scope() === ActionScope::Collection) {
                    $collectionActions[] = $action->path();
                }
            }

            \haddowg\JsonApi\Resource\SingletonMisdeclared::assertExclusive($type->type(), $type->operations(), $collectionActions);
        }
    }

    /**
     * Whether a type of the server is a singleton, which the document's generator contract
     * reflects ({@see GeneratorContract::SINGLETONS}).
     */
    private static function hasSingleton(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (OperationEnumerator::isSingleton($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a type of the server serves an endpoint of its own while its resource
     * objects carry no `self` link, which the document's generator contract reflects
     * ({@see GeneratorContract::SELF_LINK_OPT_OUT}). A type serving no endpoint, related-only
     * or only ever an action's input, has no path a `self` could be expected to name.
     */
    private static function hasSelfLinkOptOut(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (!LinkSchemaProjector::rendersSelfLink($type) && OperationEnumerator::forType($type) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a type's `<Type>CreateAttributes` is emitted: its create is exposed, or an
     * action takes the type as its request document.
     */
    private function hasCreateAttributes(ServerMetadataInterface $server, TypeMetadataInterface $type): bool
    {
        return $this->allowsOperation($type, OperationType::Create)
            || isset(ActionDocumentInput::inputTypes($server)[$type->type()]);
    }

    /**
     * Whether a create schema of the document carries an attribute's default, which its
     * generator contract reflects ({@see GeneratorContract::FIELD_DEFAULTS}).
     */
    private function documentsFieldDefault(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (!$this->hasCreateAttributes($server, $type)) {
                continue;
            }
            foreach ($type->fields() as $field) {
                if (FieldDefaults::declaredIn($field)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a type of the server is related-only, which the document's generator
     * contract reflects ({@see GeneratorContract::RELATED_ONLY}).
     */
    private static function hasRelatedOnlyType(ServerMetadataInterface $server): bool
    {
        foreach ($server->types() as $type) {
            if (LinkSchemaProjector::isRelatedOnly($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses to project a server whose relation exposes its **related** endpoint to a
     * type the server does not register.
     *
     * A document is one server's contract. That endpoint returns the related type as
     * primary data, so the document has to state its shape — and with no registration
     * there is no field inventory to state it from. The projector used to synthesize an
     * open `<RelatedType>Resource` instead, which put two different shapes behind one
     * JSON:API `type` across two documents from the same process, with nothing marking
     * the weaker one as a guess.
     *
     * Two servers serving the same type stay legitimate: each projects from its own
     * registrations, so each states a shape it can honour. The fault is describing a type
     * you do not serve.
     *
     * @throws RelatedTypeNotRegistered naming the first offending relation
     */
    /**
     * Whether a relation's related endpoint is projected: exposed, and not write-only.
     */
    private static function exposesRelatedRead(RelationMetadataInterface $relation): bool
    {
        return $relation->exposesRelatedEndpoint() && !($relation instanceof DeclaresWriteOnlyRelation && $relation->isWriteOnly());
    }

    private function guardRelatedTypesAreRegistered(ServerMetadataInterface $server): void
    {
        $registered = \array_fill_keys(ProjectedTypes::registered($server), true);

        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (!self::exposesRelatedRead($relation)) {
                    continue;
                }

                foreach ($relation->relatedTypes() as $relatedType) {
                    if (!isset($registered[$relatedType])) {
                        throw new RelatedTypeNotRegistered($server->title(), $type->type(), $relation->name(), $relatedType);
                    }
                }
            }
        }
    }

    // ---- Atomic Operations extension --------------------------------------------

    /**
     * Adds the Atomic Operations extension's request/result document component
     * schemas (the extension is opt-in; only emitted when
     * {@see ServerMetadataInterface::atomicOperations()} is non-`null`):
     *
     * - `AtomicOperationsRequest` — the request document (`{atomic:operations: […],
     *   jsonapi?, meta?}`).
     * - `AtomicOperation` — a `oneOf` over one component per operation kind:
     *   `AtomicAddOperation`, `AtomicUpdateOperation`, `AtomicRemoveOperation` and the
     *   `AtomicRelationship{Add,Update,Remove}Operation`s, sharing the `AtomicRef`.
     * - `AtomicResultsResponse` — the response document (`{atomic:results: […],
     *   jsonapi?, meta?, links?}`).
     * - `AtomicResult` — one result fragment (`{data?, meta?}`; an empty `{}` is
     *   valid).
     *
     * A resource kind's `data` is a `oneOf` over `<Type>AtomicAdd` or `<Type>AtomicUpdate`
     * discriminated by `type`. A relationship kind's `data` references `AtomicIdentifier`,
     * the `oneOf` over `<Type>AtomicIdentifier` discriminated by `type`, or
     * `AtomicIdentifiers`, its array. Each `<Type>AtomicIdentifier` takes an `id` or a `lid`.
     *
     * A type the batch may not write ({@see DeclaresAtomicTypes}) contributes no write shape,
     * no kind of its own and no result, and the shared remove and relationship kinds refuse a
     * `ref` naming it. It stays in the identifier union, since linking to it writes nothing
     * of it. When the metadata lists the types, a shared kind no listed type can take is
     * left out.
     *
     * @param array<string, Schema> $schemas
     */
    private function addAtomicComponents(array &$schemas, ServerMetadataInterface $server): void
    {
        // `add` and `update` are **discrete** write shapes — they differ in their
        // attributes (an `add` offers the create-context attributes with their
        // `required`; an `update` is partial, no `required`) and in identification (an
        // `add` may carry a client `id` only where the type allows it; an `update`
        // identifies an existing resource by `id`/`lid`). One fused `<Type>AtomicWrite`
        // could express neither precisely, so the two are projected separately. Each is
        // emitted only when the type's operation allow-list exposes the corresponding
        // write (a read-only type contributes no atomic write shape), so the atomic
        // `data` union references only shapes that exist.
        $atomic = $server->atomicOperations();
        $listed = $atomic instanceof DeclaresAtomicTypes && $atomic->types() !== null;
        $writable = [];
        $unwritable = [];
        foreach ($server->types() as $type) {
            if (OperationFacts::batchMayWrite($server, $type->type())) {
                $writable[] = $type;
            } else {
                $unwritable[] = $type;
            }
        }

        foreach ($writable as $type) {
            $base = $this->componentBase($type->type());
            if ($this->allowsOperation($type, OperationType::Create)) {
                $schemas[$base . 'AtomicAdd'] = $this->atomicAddSchema($type);
            }
            if ($this->allowsOperation($type, OperationType::Update)) {
                $schemas[$base . 'AtomicUpdate'] = $this->atomicUpdateSchema($type);
            }
        }

        $linkageTypes = self::linkageTypes($server);
        foreach ($linkageTypes as $type) {
            $schemas[$this->componentBase($type) . 'AtomicIdentifier'] = $this->atomicIdentifierSchema($type);
        }
        $schemas['AtomicRef'] = $this->atomicRefSchema();

        // One component per operation kind, each with its own `data` union. The `op` const
        // and the target, a relationship or not, keep the kinds exclusive.
        $adds = $this->typesAllowing($writable, OperationType::Create);
        $updates = $this->typesAllowing($writable, OperationType::Update);
        // A batch refuses a `ref` naming a type it may not write, so the shared kinds that
        // match on the `ref` leave those types out.
        $unremovable = \array_map(static fn(string $type): array => [$type, null], $this->typesAllowing($unwritable, OperationType::Delete));
        $unrelatable = [];
        foreach ($unwritable as $type) {
            if ($this->allowsOperation($type, OperationType::Update) && $this->relationshipTargets([$type], false) !== []) {
                $unrelatable[] = [$type->type(), null];
            }
        }
        $kinds = [];
        // A type declaring an operation's `meta` takes a kind of its own, which types that
        // `meta` and is told apart from the shared kind by its `data` or its `ref`.
        $typedKinds = $this->typedAtomicKinds($server);
        $untypedAdds = \array_values(\array_diff($adds, $typedKinds['add']));
        $untypedUpdates = \array_values(\array_diff($updates, $typedKinds['update']));
        if ($untypedAdds !== []) {
            $kinds['AtomicAddOperation'] = $this->atomicKindSchema('add', false, 'Adds a resource.', $this->discriminatedUnion($untypedAdds, 'AtomicAdd'), true);
        }
        if ($untypedUpdates !== []) {
            $kinds['AtomicUpdateOperation'] = $this->atomicKindSchema('update', false, 'Updates a resource.', $this->discriminatedUnion($untypedUpdates, 'AtomicUpdate'), true);
        }
        if (!$listed || \array_diff($this->typesAllowing($writable, OperationType::Delete), $typedKinds['remove']) !== []) {
            $kinds['AtomicRemoveOperation'] = self::excludingRefs(
                $this->atomicKindSchema('remove', false, 'Removes a resource.', null, false),
                [...\array_map(static fn(string $type): array => [$type, null], $typedKinds['remove']), ...$unremovable],
            );
        }
        if ($linkageTypes !== []) {
            // The linkage union and its array are components, so a type joining the server
            // adds a branch to one named `oneOf` rather than reshaping three inline lists.
            $schemas[self::ATOMIC_IDENTIFIER] = $this->discriminatedUnion($linkageTypes, 'AtomicIdentifier')
                ->withDescription('A resource identifier an atomic relationship operation carries, naming its resource by `id` or by the `lid` an earlier operation in the batch gave it.');
            $schemas[self::ATOMIC_IDENTIFIERS] = Schema::ofType('array')
                ->withItems(Schema::ref(ComponentNaming::schemaRef(self::ATOMIC_IDENTIFIER)));
            $identifier = Schema::ref(ComponentNaming::schemaRef(self::ATOMIC_IDENTIFIER));
            $toMany = Schema::ref(ComponentNaming::schemaRef(self::ATOMIC_IDENTIFIERS));
            $relationshipData = [
                'add' => $toMany,
                'update' => Schema::create()->withOneOf([$identifier, Schema::ofType('null'), $toMany]),
                'remove' => $toMany,
            ];
            $descriptions = [
                'add' => 'Adds members to a to-many relationship.',
                'update' => 'Replaces a relationship: an identifier or `null` for a to-one, an array of identifiers for a to-many.',
                'remove' => 'Removes members from a to-many relationship.',
            ];
            $updatable = \array_values(\array_filter($writable, fn(TypeMetadataInterface $type): bool => $this->allowsOperation($type, OperationType::Update)));
            foreach ($descriptions as $op => $description) {
                $remaining = \array_diff(
                    \array_map(static fn(array $target): string => $target[0] . "\0" . $target[1], $this->relationshipTargets($updatable, $op !== 'update')),
                    \array_map(static fn(array $target): string => $target[0] . "\0" . $target[1], $typedKinds['relationship'][$op]),
                );
                if ($listed && $remaining === []) {
                    continue;
                }
                $kinds['AtomicRelationship' . \ucfirst($op) . 'Operation'] = self::excludingRefs(
                    $this->atomicKindSchema($op, true, $description, $relationshipData[$op], true),
                    [...$typedKinds['relationship'][$op], ...$unrelatable],
                );
            }
        }
        foreach ($typedKinds['schemas'] as $name => [$op, $type, $relation, $meta]) {
            $base = $this->componentBase($type);
            $data = match (true) {
                $relation !== null => $relationshipData[$op] ?? null,
                $op === 'add' => Schema::ref(ComponentNaming::schemaRef($base . 'AtomicAdd')),
                $op === 'update' => Schema::ref(ComponentNaming::schemaRef($base . 'AtomicUpdate')),
                default => null,
            };
            $kind = $this->atomicKindSchema($op, $relation !== null, \sprintf('%s, carrying the `meta` the "%s" type declares for it.', ucfirst($op) . ($relation === null ? 's a resource' : 's on the "' . $relation . '" relationship'), $type), $data, $data !== null);
            $kinds[$name] = $this->withTypedAtomicMeta($kind, $type, $relation, $op, $meta);
        }

        $branches = [];
        foreach ($kinds as $name => $kind) {
            $schemas[$name] = $kind;
            $branches[] = Schema::ref('#/components/schemas/' . $name);
        }
        $operation = Schema::create()
            ->withDescription('One operation in the batch. Its `op` and its target, a relationship or a resource, decide its kind and the shape of its `data`.');
        // A server whose batch may write none of its types accepts no operation at all.
        $schemas['AtomicOperation'] = $branches === [] ? $operation->withNot(Schema::create()) : $operation->withOneOf($branches);

        $schemas['AtomicOperationsRequest'] = $this->atomicOperationsRequestSchema();
        [$plainLinkageTypes, $typedLinkage] = $this->atomicResultLinkage($server);
        $schemas['AtomicResult'] = $this->atomicResultSchema(\array_values(\array_unique([...$adds, ...$updates])), $plainLinkageTypes, $typedLinkage);
        $schemas['AtomicResultsResponse'] = $this->atomicResultsResponseSchema();
    }

    /**
     * The atomic operations whose target type declares their `meta`: the types whose `add`,
     * `update` or `remove` does, the type and relation pairs whose relationship operations
     * do, and one kind component per declaring operation, keyed by name.
     *
     * @return array{add: list<string>, update: list<string>, remove: list<string>, relationship: array{add: list<array{string, string}>, update: list<array{string, string}>, remove: list<array{string, string}>}, schemas: array<string, array{string, string, ?string, \haddowg\JsonApi\Resource\MetaShape}>}
     */
    private function typedAtomicKinds(ServerMetadataInterface $server): array
    {
        $kinds = ['add' => [], 'update' => [], 'remove' => [], 'relationship' => ['add' => [], 'update' => [], 'remove' => []], 'schemas' => []];
        foreach ($server->types() as $type) {
            if (!OperationFacts::batchMayWrite($server, $type->type())) {
                continue;
            }
            $base = $this->componentBase($type->type());
            foreach (['add' => OperationType::Create, 'update' => OperationType::Update, 'remove' => OperationType::Delete] as $op => $operation) {
                if (!$this->allowsOperation($type, $operation)) {
                    continue;
                }
                $meta = TypedRequestMeta::forOperation($type, \haddowg\JsonApi\Resource\RequestMetaContext::forOperation($operation, true));
                if (!$meta->isEmpty()) {
                    $kinds[$op][] = $type->type();
                    $kinds['schemas'][$base . 'Atomic' . \ucfirst($op) . 'Operation'] = [$op, $type->type(), null, $meta];
                }
            }
            if (!$this->allowsOperation($type, OperationType::Update)) {
                continue;
            }
            foreach ($type->relations() as $relation) {
                if (!$relation->exposesRelationshipEndpoint()) {
                    continue;
                }
                $modes = $relation->isToMany()
                    ? ['update' => \haddowg\JsonApi\OpenApi\Metadata\OperationKind::UpdateRelationship, 'add' => \haddowg\JsonApi\OpenApi\Metadata\OperationKind::AddRelationship, 'remove' => \haddowg\JsonApi\OpenApi\Metadata\OperationKind::RemoveRelationship]
                    : ['update' => \haddowg\JsonApi\OpenApi\Metadata\OperationKind::UpdateRelationship];
                foreach ($modes as $op => $kind) {
                    $meta = TypedRequestMeta::forOperation($type, TypedRequestMeta::relationshipContext($relation, $kind, true));
                    if (!$meta->isEmpty()) {
                        $kinds['relationship'][$op][] = [$type->type(), $relation->name()];
                        $kinds['schemas'][$base . $this->componentBase($relation->name()) . 'AtomicRelationship' . \ucfirst($op) . 'Operation'] = [$op, $type->type(), $relation->name(), $meta];
                    }
                }
            }
        }

        return $kinds;
    }

    /**
     * A kind of its own for one declaring operation: its target named by a `ref` whose
     * `type`, and `relationship` for a relationship operation, are the declaring ones, and
     * its `meta` the declared object.
     */
    private function withTypedAtomicMeta(Schema $kind, string $type, ?string $relation, string $op, \haddowg\JsonApi\Resource\MetaShape $meta): Schema
    {
        $target = Schema::create()->withProperty('type', Schema::ofType('string')->withConst($type))->withRequired(['type']);
        if ($relation !== null) {
            $target = $target->withProperty('relationship', Schema::ofType('string')->withConst($relation))->withRequired(['type', 'relationship']);
        }
        $required = $kind->get('required');
        $required = \is_array($required) ? \array_values(\array_filter($required, \is_string(...))) : [];
        // An `add` of a resource is told apart by its `data`; every other kind by its `ref`.
        if ($relation !== null || $op === 'remove') {
            $kind = $kind
                ->withProperty('ref', Schema::create()->withAllOf([Schema::ref('#/components/schemas/AtomicRef'), $target]))
                ->withProperty('href', Schema::never());
            $required[] = 'ref';
        }
        $kind = $kind->withProperty('meta', $this->schemaProjector->projectMetaObject($meta, true, true));
        if (TypedRequestMeta::hasRequired($meta, $this->schemaProjector)) {
            $required[] = 'meta';
        }

        return $kind->withRequired(\array_values(\array_unique($required)))->withExtension(TypedRequestMeta::EXTENSION, true);
    }

    /**
     * A shared kind that no longer matches an operation whose `ref` names one of
     * `$targets`, each a type and, for a relationship operation, its relation, since those
     * take a kind of their own.
     *
     * @param list<array{string, ?string}> $targets
     */
    private static function excludingRefs(Schema $kind, array $targets): Schema
    {
        if ($targets === []) {
            return $kind;
        }
        $branches = [];
        foreach ($targets as [$type, $relation]) {
            $branch = Schema::create()->withProperty('type', Schema::ofType('string')->withConst($type));
            $branches[] = $relation === null
                ? $branch->withRequired(['type'])
                : $branch->withProperty('relationship', Schema::ofType('string')->withConst($relation))->withRequired(['type', 'relationship']);
        }
        $ref = $kind->get('properties');
        $ref = \is_array($ref) ? ($ref['ref'] ?? null) : null;
        $excluded = Schema::create()->withNot(\count($branches) === 1 ? $branches[0] : Schema::create()->withAnyOf($branches));

        return $kind->withProperty('ref', $ref instanceof Schema ? Schema::create()->withAllOf([$ref, $excluded]) : $excluded);
    }

    /**
     * The names of `$types` whose operation allow-list exposes `$operation`.
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<string>
     */
    private function typesAllowing(array $types, OperationType $operation): array
    {
        $names = [];
        foreach ($types as $type) {
            if ($this->allowsOperation($type, $operation)) {
                $names[] = $type->type();
            }
        }

        return $names;
    }

    /**
     * The type and relation pairs of `$types` a relationship operation can target: each
     * relation exposing a relationship endpoint, only the to-many ones when `$toMany`.
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<array{string, string}>
     */
    private function relationshipTargets(array $types, bool $toMany): array
    {
        $targets = [];
        foreach ($types as $type) {
            foreach ($type->relations() as $relation) {
                if ($relation->exposesRelationshipEndpoint() && (!$toMany || $relation->isToMany())) {
                    $targets[] = [$type->type(), $relation->name()];
                }
            }
        }

        return $targets;
    }

    /**
     * Every type some relation links to, registered or not, in first-encountered order:
     * the types a relationship operation's linkage can name.
     *
     * @return list<string>
     */
    private static function linkageTypes(ServerMetadataInterface $server): array
    {
        $types = [];
        foreach ($server->types() as $type) {
            foreach ($type->relations() as $relation) {
                foreach ($relation->relatedTypes() as $relatedType) {
                    if (!\in_array($relatedType, $types, true)) {
                        $types[] = $relatedType;
                    }
                }
            }
        }

        return $types;
    }

    /**
     * An identifier an atomic relationship operation carries: its `type` as a `const`
     * and exactly one of `id` or `lid`, since it may name a resource an earlier `add` in
     * the batch created.
     */
    private function atomicIdentifierSchema(string $type): Schema
    {
        return Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('lid', Schema::ofType('string')->withDescription('The local id of a resource created earlier in the batch.'))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withRequired(['type'])
            ->withOneOf([
                Schema::create()->withTitle('By id')->withRequired(['id']),
                Schema::create()->withTitle('By local id (lid)')->withRequired(['lid']),
            ]);
    }

    /**
     * The `ref` an operation targets: a resource by `type` and exactly one of `id` or
     * `lid`, or its type's collection by `type` alone, narrowed to one of its
     * relationships by `relationship`.
     */
    private function atomicRefSchema(): Schema
    {
        return Schema::ofType('object')
            ->withDescription('A structural reference to the operation\'s target (an alternative to `href`). Identifies a resource by `type` plus exactly one of `id` or `lid`; `relationship` narrows the target to that relationship.')
            ->withProperty('type', Schema::ofType('string'))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('lid', Schema::ofType('string')->withDescription('A local id referencing a resource created earlier in the same batch.'))
            ->withProperty('relationship', Schema::ofType('string'))
            ->withRequired(['type']);
    }

    /**
     * One operation kind: its `op` as a `const`, a target that is a relationship or is
     * not, and its `data`, required when given and forbidden when `null`.
     *
     * A relationship target is a `ref` naming a `relationship` or an `href` ending in
     * `relationships/<name>`. A resource kind refuses both, so for one `op` exactly one of
     * the two kinds matches.
     */
    private function atomicKindSchema(string $op, bool $relationship, string $description, ?Schema $data, bool $dataRequired): Schema
    {
        $namesRelationship = Schema::create()->withRequired(['relationship']);
        $relationshipHref = Schema::ofType('string')->withPattern(self::RELATIONSHIP_HREF_PATTERN);

        $schema = Schema::ofType('object')
            ->withDescription($description . ' The target is given by at most one of `ref` or `href`.')
            ->withProperty('op', Schema::ofType('string')->withConst($op))
            ->withProperty('ref', Schema::create()->withAllOf([
                Schema::ref('#/components/schemas/AtomicRef'),
                $relationship ? $namesRelationship : Schema::create()->withNot($namesRelationship),
            ]))
            ->withProperty('href', Schema::create()->withAllOf([
                Schema::ofType('string')->withFormat('uri-reference')->withDescription('A URI reference to the operation\'s target (an alternative to `ref`).'),
                $relationship ? $relationshipHref : Schema::create()->withNot($relationshipHref),
            ]))
            ->withProperty('data', $data ?? Schema::never())
            ->withRequired($dataRequired ? ['op', 'data'] : ['op']);

        // A relationship kind needs a target that names the relationship.
        return $relationship
            ? $schema->withAnyOf([Schema::create()->withRequired(['ref']), Schema::create()->withRequired(['href'])])
            : $schema;
    }

    /**
     * The linkage a relationship operation's result can carry, split by whether its
     * relation types its identifiers' `meta`: the related types of every relation that
     * does not, and one schema per relation that does and has a relationship operation
     * returning its linkage. That schema is the relation's response linkage, so a pivot
     * relation's members require their `meta.pivot`. A result does not say which
     * operation produced it, so each typed relation is a branch of its own, and a type
     * only typed relations link to leaves the shared identifier union.
     *
     * @return array{list<string>, list<Schema>}
     */
    private function atomicResultLinkage(ServerMetadataInterface $server): array
    {
        $plain = [];
        $typed = [];
        foreach ($server->types() as $type) {
            $base = $this->componentBase($type->type());
            $updatable = $this->allowsOperation($type, OperationType::Update) && OperationFacts::batchMayWrite($server, $type->type());
            foreach ($type->relations() as $relation) {
                $relBase = $base . $this->componentBase($relation->name());
                if ($this->linkageMetaNarrowing($type, $relation, $relBase, writing: false) === null) {
                    foreach ($relation->relatedTypes() as $relatedType) {
                        if (!\in_array($relatedType, $plain, true)) {
                            $plain[] = $relatedType;
                        }
                    }
                    continue;
                }
                $mutable = $relation->allowsReplace() || ($relation->isToMany() && ($relation->allowsAdd() || $relation->allowsRemove()));
                if (!$updatable || !$relation->exposesRelationshipEndpoint() || RelationFacts::isWriteOnly($relation) || !$mutable) {
                    continue;
                }
                $identifier = $this->linkageIdentifierSchema($type, $relation, $relBase, writing: false);
                $typed[] = ($relation->isToMany() ? Schema::ofType('array')->withItems($identifier) : $identifier)
                    ->withDescription(\sprintf('The linkage of the "%s" relationship of the "%s" type.', $relation->name(), $type->type()));
            }
        }

        // Kept in the order the request's identifier union lists them.
        return [\array_values(\array_intersect(self::linkageTypes($server), $plain)), $typed];
    }

    /**
     * The `AtomicResult` object: one entry of the `atomic:results` array, carrying only
     * `data` and `meta`, and empty for a `remove` or an update the server applied as
     * sent. Its `data` is the resource an `add` or `update` returns, or the linkage a
     * relationship operation returns. Those two overlap, since a resource object with
     * no attributes is also an identifier, so the choice between them is an `anyOf`,
     * while each is a `oneOf` discriminated by `type`. A relation typing its identifiers'
     * `meta` returns linkage typed as its relationship endpoint's.
     *
     * @param list<string> $resourceTypes the types an `add` or `update` can return
     * @param list<string> $linkageTypes  the types a relationship's untyped linkage can name
     * @param list<Schema> $typedLinkage  the linkage of each relation typing its identifiers' `meta`
     */
    private function atomicResultSchema(array $resourceTypes, array $linkageTypes, array $typedLinkage): Schema
    {
        $members = [];
        if ($resourceTypes !== []) {
            $members[] = $this->discriminatedUnion($resourceTypes, 'Resource');
        }
        if ($linkageTypes !== []) {
            $identifier = $this->discriminatedUnion($linkageTypes, 'ResourceIdentifier');
            $members[] = $identifier;
            $members[] = Schema::ofType('array')->withItems($identifier);
        }
        $members = [...$members, ...$typedLinkage];
        $members[] = Schema::ofType('null');

        return Schema::ofType('object')
            ->withDescription('The result fragment of one operation. It carries only `data` and `meta`, and a `remove` returns it empty.')
            ->withProperty('data', Schema::create()
                ->withDescription('The created or updated resource, or the linkage a relationship operation returns.')
                ->withAnyOf($members))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'));
    }

    /**
     * The resource object an atomic **`add`** carries: `type` (const), the
     * create-context `attributes` (`<Type>CreateAttributes`, with their `required`),
     * `relationships`, and an optional `lid` to reference the created resource later
     * in the batch. A client `id` is offered **only** where the type allows one
     * ({@see TypeMetadataInterface::allowsClientId()}); there it is mutually exclusive
     * with `lid` (a titled `oneOf`: client id / local id / server-assigned). Where a
     * client id is not allowed, `id` is **forbidden** (a `false` schema) so a server
     * assigns it — exactly mirroring the standalone `<Type>CreateRequest`.
     */
    private function atomicAddSchema(TypeMetadataInterface $type): Schema
    {
        $base = $this->componentBase($type->type());
        $resource = Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type->type()))
            ->withProperty('lid', Schema::ofType('string')->withDescription('A local id assigned to the created resource, referenceable by later operations in the batch.'))
            ->withProperty('attributes', $type->hasFields()
                ? Schema::ref('#/components/schemas/' . $base . 'CreateAttributes')
                : Schema::ofType('object'))
            ->withProperty('relationships', $relationships = $this->writeRelationshipsProperty($type, creating: true, atomic: true) ?? Schema::ofType('object'))
            ->withRequired(['type', ...$this->requiredCreateMembers($type, $relationships)])
            ->withDescription('The ' . TypeNoun::of($type)->singular . ' resource object an `add` operation creates.');
        $resource = $this->withWrittenResourceMeta($resource, $type, OperationType::Create, atomic: true);

        if ($type->allowsClientId()) {
            // A client `id` is permitted: `id`, `lid`, or neither (server-assigned),
            // never both.
            return $resource
                ->withProperty('id', Schema::ofType('string'))
                ->withOneOf([
                    Schema::create()->withTitle('Client-supplied id')->withRequired(['id']),
                    Schema::create()->withTitle('Local id (lid)')->withRequired(['lid']),
                    Schema::create()->withTitle('Server-assigned id')
                        ->withProperty('id', Schema::never())
                        ->withProperty('lid', Schema::never()),
                ]);
        }

        // No client id: `id` must be absent (the server assigns it); `lid` stays
        // optional, so no further choice is needed.
        return $resource->withProperty('id', Schema::never());
    }

    /**
     * The resource object an atomic **`update`** carries: `type` (const), the
     * **partial** `attributes` (`<Type>UpdateAttributes`, no `required` — an absent
     * member means "no change", as in `<Type>UpdateRequest`), `relationships`, and the target
     * identification by `id` or `lid` (a resource created earlier in the batch), or
     * neither when the operation targets via its `ref`/`href` instead. A titled
     * `oneOf` makes that an explicit choice and rejects a body carrying both `id` and
     * `lid`.
     */
    private function atomicUpdateSchema(TypeMetadataInterface $type): Schema
    {
        $base = $this->componentBase($type->type());

        return $this->withWrittenResourceMeta(Schema::ofType('object'), $type, OperationType::Update, atomic: true)
            ->withProperty('type', Schema::ofType('string')->withConst($type->type()))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('lid', Schema::ofType('string')->withDescription('The local id of a resource created earlier in the batch.'))
            ->withProperty('attributes', $type->hasFields()
                ? Schema::ref('#/components/schemas/' . $base . 'UpdateAttributes')
                : Schema::ofType('object'))
            ->withProperty('relationships', $this->writeRelationshipsProperty($type, creating: false, atomic: true) ?? Schema::ofType('object'))
            ->withRequired(['type'])
            ->withDescription('The ' . TypeNoun::of($type)->singular . ' resource object an `update` operation writes.')
            ->withOneOf([
                Schema::create()->withTitle('By id')->withRequired(['id']),
                Schema::create()->withTitle('By local id (lid)')->withRequired(['lid']),
                Schema::create()->withTitle('Targeted by ref/href')
                    ->withDescription('Neither `id` nor `lid` in `data` — the operation targets the resource by its `ref` or `href`.')
                    ->withProperty('id', Schema::never())
                    ->withProperty('lid', Schema::never()),
            ]);
    }

    /**
     * The `AtomicOperationsRequest` document: a required `atomic:operations` array
     * (`minItems: 1`) of {@see atomicOperationSchema()}, plus the optional `jsonapi`
     * and `meta` top-level members.
     */
    private function atomicOperationsRequestSchema(): Schema
    {
        return Schema::ofType('object')
            ->withDescription('The Atomic Operations extension request document: an ordered, all-or-nothing batch of write operations.')
            ->withProperty(AtomicExtension::OPERATIONS_MEMBER, Schema::ofType('array')
                ->withDescription('The ordered list of operations to apply. Applied in array order, all-or-nothing within one transaction.')
                ->withItems(Schema::ref('#/components/schemas/AtomicOperation'))
                ->withMinItems(1))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withRequired([AtomicExtension::OPERATIONS_MEMBER]);
    }

    /**
     * The `AtomicResultsResponse` document: a required `atomic:results` array of
     * {@see atomicResultSchema()}, plus the optional `jsonapi` / `meta` / `links`
     * top-level members.
     */
    private function atomicResultsResponseSchema(): Schema
    {
        return Schema::ofType('object')
            ->withDescription('The Atomic Operations extension response document: one result fragment per applied operation, in batch order.')
            ->withProperty(AtomicExtension::RESULTS_MEMBER, Schema::ofType('array')
                ->withDescription('The result of each operation, in batch order.')
                ->withItems(Schema::ref('#/components/schemas/AtomicResult')))
            ->withProperty('links', Schema::ref('#/components/schemas/Links'))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired([AtomicExtension::RESULTS_MEMBER]);
    }

    /**
     * The Atomic Operations {@see PathItem}: a single `POST` that consumes an
     * `AtomicOperationsRequest` and returns an `AtomicResultsResponse`, both under the
     * extension-qualified JSON:API media type (`application/vnd.api+json; ext="<URI>"`).
     * Carries the configured atomic tag + security and the standard error responses.
     *
     * @param list<SecurityRequirement> $defaultSecurity the document-level default security
     */
    private function atomicPathItem(AtomicOperationsMetadataInterface $atomic, array $defaultSecurity, ?OperationScopes $scopes): PathItem
    {
        return (new PathItem())->withOperation('post', $this->atomicOperation($atomic, $defaultSecurity, $scopes));
    }

    /**
     * The single atomic `POST` operation: an extension-qualified request body
     * ($ref `AtomicOperationsRequest`), a `200` carrying `AtomicResultsResponse` under
     * the same extension media type, the standard error responses, the atomic tag and
     * the configured security.
     */
    /**
     * @param list<SecurityRequirement> $defaultSecurity the document-level default security
     */
    private function atomicOperation(AtomicOperationsMetadataInterface $atomic, array $defaultSecurity, ?OperationScopes $scopes): Operation
    {
        $mediaType = $this->atomicMediaType();

        $requestBody = new RequestBody(
            content: [$mediaType => MediaType::ofSchema(Schema::ref('#/components/schemas/AtomicOperationsRequest'))],
            description: 'The batch of operations. Sent under the extension-qualified `' . MediaType::JSON_API . '; ext="' . AtomicExtension::URI . '"` media type.',
            required: true,
        );

        $security = $atomic->security();
        if ($scopes !== null) {
            $security = $scopes->apply($security === [] ? null : $security, $scopes->atomic(), $defaultSecurity) ?? [];
        }
        // Effective security mirrors the CRUD authStatuses rule: an empty per-endpoint security
        // means "inherit the document default". Advertise 401 whenever that effective security is
        // non-empty — the invariant core #99 established for every other operation.
        $effective = $security !== [] ? $security : $defaultSecurity;

        $responses = (new Responses())
            ->with('200', new Response(
                'The result of each operation, in batch order.',
                content: [$mediaType => MediaType::ofSchema(Schema::ref('#/components/schemas/AtomicResultsResponse'))],
            ));
        $responses = $this->withAtomicErrorResponses($responses, $effective !== []);

        return new Operation(
            responses: $responses,
            tags: [$atomic->tag()],
            summary: 'Apply a batch of atomic operations',
            description: 'Applies an ordered batch of write operations all-or-nothing within a single transaction (the JSON:API Atomic Operations extension). '
                . 'Negotiated via the `ext="' . AtomicExtension::URI . '"` media-type parameter on both the request `Content-Type` and the `Accept` header. '
                . 'Either every operation is committed or none is; a failure rolls the whole batch back. The batch commits through a single transactional persister.',
            operationId: 'atomic.operations',
            requestBody: $requestBody,
            security: $security === [] ? null : $security,
        );
    }

    /**
     * The extension-qualified JSON:API media-type key
     * (`application/vnd.api+json; ext="<AtomicExtension::URI>"`) the atomic request and
     * response are carried under.
     */
    private function atomicMediaType(): string
    {
        return MediaType::JSON_API . '; ext="' . AtomicExtension::URI . '"';
    }

    /**
     * Adds the atomic endpoint's standard error responses (each a `$ref` to the shared
     * `components.responses` entry for its status): `400`/`403`/`404`/`406`/`409`/`415`/`500`,
     * plus `422` for a validation failure within the batch, and `401` when the operation is
     * secured (its effective security is non-empty — the same invariant every CRUD/action
     * operation carries).
     *
     * The batch phrases six of these in terms of an operation within it rather than the
     * request as a whole; those `$ref`s carry the wording as a Reference Object
     * `description` override, which OAS 3.1 permits. The three it phrases identically to
     * every other endpoint reference the component bare.
     */
    private function withAtomicErrorResponses(Responses $responses, bool $secured): Responses
    {
        $statuses = [
            '400' => 'Bad Request — the operations document was malformed.',
            '403' => 'Forbidden — the request is not authorised.',
            '404' => 'Not Found — an operation targets a resource that does not exist.',
            '406' => 'Not Acceptable — the `Accept` header did not request the atomic extension.',
            '409' => 'Conflict — an operation conflicts with the resource state (e.g. a type or id mismatch).',
            '415' => 'Unsupported Media Type — the `Content-Type` did not carry the atomic `ext` parameter.',
            '422' => 'Unprocessable Entity — an operation in the batch failed validation. The whole batch is rolled back.',
            '500' => 'Internal Server Error.',
        ];
        if ($secured) {
            $statuses['401'] = 'Unauthorized — authentication is required and was missing or invalid.';
        }
        foreach ($statuses as $status => $description) {
            $responses = $responses->with((string) $status, ErrorResponseProjector::reference((string) $status, $description));
        }

        return $responses;
    }

    // ---- Resource-level schemas -------------------------------------------------

    /**
     * A permissive resource object for a type with no declared field inventory: the
     * `type` const + a string `id`, with open attributes / relationships / meta.
     *
     * Like the field-backed resource object this is a **response** shape, so it
     * requires both `type` and `id` (JSON:API 1.1 §7.2).
     */
    private function permissiveResourceObject(string $type, ?string $description = null): Schema
    {
        return Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('attributes', Schema::ofType('object'))
            ->withProperty('meta', Schema::ofType('object'))
            ->withRequired(['type', 'id'])
            ->withDescription($description ?? SchemaProjector::resourceObjectDescription($type));
    }

    /**
     * Replaces the resource object's permissive `relationships` placeholder with a
     * concrete `{type: object, properties}` over the type's declared relations, each
     * `$ref`-ing its relationship-object component.
     */
    private function withRelationshipsProperty(Schema $resource, TypeMetadataInterface $type): Schema
    {
        // A write-only relation never appears in a response.
        $relations = \array_filter(
            $type->relations(),
            static fn(RelationMetadataInterface $relation): bool => !($relation instanceof DeclaresWriteOnlyRelation && $relation->isWriteOnly()),
        );
        if ($relations === []) {
            return $resource;
        }

        $base = $this->componentBase($type->type());
        $properties = [];
        foreach ($relations as $relation) {
            $component = $base . $this->componentBase($relation->name()) . 'Relationship';
            $property = Schema::ref('#/components/schemas/' . $component);
            $properties[$relation->name()] = RelationFacts::isDeprecated($relation) ? $property->withDeprecated() : $property;
        }

        return $resource->withProperty('relationships', Schema::ofType('object')->withProperties($properties));
    }

    /**
     * Replaces the resource object's permissive `links`/`meta` placeholders with `$ref`s
     * to `$linksComponent` (the shared `ResourceLinks`, or the type's own
     * `<Type>ResourceLinks` when it has named links) and the shared `Meta`.
     *
     * Applied only in the OpenAPI-document path (which owns the shared components); the
     * standalone `/schemas.json` projection has no components and keeps the inline
     * permissive objects {@see SchemaProjector::projectResourceObject()} produces.
     */
    private function withLinksAndSharedMeta(Schema $resource, string $linksComponent): Schema
    {
        return $resource
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef($linksComponent)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'));
    }

    /**
     * The typed `relationships` property for a **write** resource object: a
     * `{type: object, properties}` over the relations settable in that write, each
     * `$ref`-ing the per-relation relationship-object component the read side uses, or the
     * `<Type><Rel>WriteRelationship` of a relation whose write linkage differs from a read's
     * ({@see RelationFacts::splitsWriteLinkage()}), such as a pivot-backed one, whose
     * `meta.pivot` takes the request pivot shape. A write-only relation's property is marked `writeOnly`. A
     * **create** sets a relation's initial linkage, so it lists every relation not
     * read-only on create ({@see RelationFacts::isReadOnlyOnCreate()}); an **update**
     * replaces an existing association, so it lists only the relations whose replacement
     * is permitted ({@see RelationMetadataInterface::allowsReplace()}), and a to-one it may
     * still clear, with its linkage narrowed to `null`
     * ({@see RelationFacts::isClearOnlyOnUpdate()}). Either way a
     * relation read-only only by a request predicate stays, as such an attribute does. Returns `null` when the write exposes no settable relation,
     * so the caller emits no `relationships` property at all.
     */
    private function writeRelationshipsProperty(TypeMetadataInterface $type, bool $creating, bool $atomic = false): ?Schema
    {
        $base = $this->componentBase($type->type());
        $properties = [];
        $required = [];
        foreach ($type->relations() as $relation) {
            if ($creating ? RelationFacts::isReadOnlyOnCreate($type, $relation) : !RelationFacts::isSettableOnUpdate($type, $relation)) {
                continue;
            }
            $relBase = $base . $this->componentBase($relation->name());
            if ($atomic) {
                $property = $this->atomicRelationshipObjectSchema($relation, $relBase, $type, $creating);
            } else {
                $property = Schema::ref('#/components/schemas/' . $relBase . (RelationFacts::splitsWriteLinkage($type, $relation) ? 'WriteRelationship' : 'Relationship'));
                // The relationship object is shared with the read side, so a write's item
                // bounds, its refusal of a null to-one, or an update that may only clear it,
                // narrow it here rather than on the component.
                $narrowing = RelationFacts::writeLinkageNarrowing($type, $relation, $creating);
                if ($narrowing->toArray() !== []) {
                    $property = Schema::create()->withAllOf([$property, Schema::create()->withProperty('data', $narrowing)]);
                }
                // Beside the `$ref` or the `allOf`, never inside a wrapper of its own: a
                // generator reads a bare `$ref` here directly.
                $property = $this->withWriteDescription($property, $relation);
            }
            // A write-only relation is never rendered back, which the response schemas
            // show only by its absence; say it here, where the relation is.
            if (RelationFacts::isWriteOnly($relation)) {
                $property = $property->withWriteOnly();
            }
            if (RelationFacts::isDeprecated($relation)) {
                $property = $property->withDeprecated();
            }
            $properties[$relation->name()] = $property;
            if ($creating && RelationFacts::isRequired($type, $relation, true)) {
                $required[] = $relation->name();
            }
        }

        if ($properties === []) {
            return null;
        }

        return Schema::ofType('object')->withProperties($properties)->withRequired($required);
    }

    /**
     * The relationship object an atomic `add` or `update` carries: linkage of
     * `<Type>AtomicIdentifier`s, so a member may be named by the `lid` of a resource an
     * earlier operation in the batch created, typed with the request pivot where the
     * relation has one, and a to-many's linkage bounded by its item bounds for the write.
     * A to-one an update may only clear takes `null` alone, and one it may never clear
     * takes no `null`.
     */
    private function atomicRelationshipObjectSchema(RelationMetadataInterface $relation, string $relBase, TypeMetadataInterface $type, bool $creating): Schema
    {
        $types = $relation->relatedTypes();
        $single = RelationFacts::monomorphicType($relation);
        if ($types === []) {
            $identifier = Schema::ofType('object')
                ->withProperty('type', Schema::ofType('string'))
                ->withProperty('id', Schema::ofType('string'))
                ->withProperty('lid', Schema::ofType('string'))
                ->withRequired(['type']);
        } elseif ($single !== null) {
            $identifier = Schema::ref('#/components/schemas/' . $this->componentBase($single) . 'AtomicIdentifier');
            $narrowing = $this->linkageMetaNarrowing($type, $relation, $relBase, writing: true);
            if ($narrowing !== null) {
                $identifier = Schema::create()->withAllOf([$identifier, $narrowing]);
            }
        } else {
            $identifier = $this->discriminatedUnion($types, 'AtomicIdentifier');
        }

        $schema = Schema::ofType('object')
            ->withProperty('data', $relation->isToMany()
                ? RelationFacts::withItemBounds(Schema::ofType('array')->withItems($identifier), $type, $relation, $creating)
                : match (true) {
                    !$creating && RelationFacts::isClearOnlyOnUpdate($type, $relation) => Schema::ofType('null'),
                    RelationFacts::refusesNull($type, $relation, $creating), !$creating && RelationFacts::refusesClearingOnUpdate($relation) => $identifier,
                    default => $this->nullable($identifier),
                })
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withRequired(['data']);

        return $this->withWriteDescription($schema, $relation);
    }

    /**
     * The resource-identifier (linkage) schema: `type` (const for a monomorphic
     * relation, free string otherwise) + a string `id`, with an optional `meta`.
     */
    private function resourceIdentifierSchema(string $type): Schema
    {
        return Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('meta', Schema::ofType('object'))
            ->withRequired(['type', 'id']);
    }

    private function createRequestSchema(TypeMetadataInterface $type): Schema
    {
        $resource = Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type->type()))
            ->withProperty('attributes', $type->hasFields()
                ? Schema::ref('#/components/schemas/' . $this->componentBase($type->type()) . 'CreateAttributes')
                : Schema::ofType('object'));

        $required = ['type'];
        if ($type->requiresClientId()) {
            // The id policy REQUIRES a client-supplied id: a create without it `403`s, so
            // the schema makes `id` present and required.
            $resource = $resource->withProperty('id', Schema::ofType('string'));
            $required[] = 'id';
        } elseif ($type->allowsClientId()) {
            // A client id is permitted but optional (the server assigns one when absent).
            $resource = $resource->withProperty('id', Schema::ofType('string'));
        } else {
            // No client id: `id` MUST be absent (the server assigns it). Forbid it (as the
            // atomic `add` schema does) so a client generated against the spec cannot send
            // an `id` the runtime would `403`.
            $resource = $resource->withProperty('id', Schema::never());
        }

        $relationships = $this->writeRelationshipsProperty($type, creating: true);
        if ($relationships !== null) {
            $resource = $resource->withProperty('relationships', $relationships);
        }
        $resource = $resource->withRequired([...$required, ...$this->requiredCreateMembers($type, $relationships)]);
        $resource = $this->withWrittenResourceMeta($resource, $type, OperationType::Create);

        return $this->writeDocumentEnvelope($resource);
    }

    private function updateRequestSchema(TypeMetadataInterface $type): Schema
    {
        $resource = Schema::ofType('object')
            ->withProperty('type', Schema::ofType('string')->withConst($type->type()))
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('attributes', $type->hasFields()
                ? Schema::ref('#/components/schemas/' . $this->componentBase($type->type()) . 'UpdateAttributes')
                : Schema::ofType('object'));

        $relationships = $this->writeRelationshipsProperty($type, creating: false);
        if ($relationships !== null) {
            $resource = $resource->withProperty('relationships', $relationships);
        }
        $resource = $resource->withRequired(['type', 'id']);
        $resource = $this->withWrittenResourceMeta($resource, $type, OperationType::Update);

        return $this->writeDocumentEnvelope($resource);
    }

    /**
     * A write resource object with its `meta` typed by the type's declared resource meta
     * for the write, and unchanged when it declares none. A required member makes `meta`
     * required.
     */
    private function withWrittenResourceMeta(Schema $resource, TypeMetadataInterface $type, OperationType $write, bool $atomic = false): Schema
    {
        $meta = TypedRequestMeta::forResource($type, MetaContext::write($write, $atomic));
        if ($meta->isEmpty()) {
            return $resource;
        }

        $resource = $resource->withProperty('meta', $atomic
            ? TypedRequestMeta::resourceMetaSchema($meta, $write, $this->schemaProjector)
            : Schema::ref(ComponentNaming::schemaRef(TypedRequestMeta::resourceMetaComponent($type->type(), $write))));
        $required = $resource->get('required');

        return $write === OperationType::Create && TypedRequestMeta::hasRequired($meta, $this->schemaProjector)
            ? $resource->withRequired([...(\is_array($required) ? \array_values(\array_filter($required, \is_string(...))) : []), 'meta'])
            : $resource;
    }

    /**
     * The members of a create's resource object that every create must send: `attributes`
     * when an attribute is required on create, and `relationships` when a relation is.
     *
     * @return list<string>
     */
    private function requiredCreateMembers(TypeMetadataInterface $type, ?Schema $relationships): array
    {
        $members = [];
        if ($type->hasFields() && $this->schemaProjector->requiresAttributesOnCreate($type->fields())) {
            $members[] = 'attributes';
        }
        if (($relationships?->get('required') ?? []) !== []) {
            $members[] = 'relationships';
        }

        return $members;
    }

    /**
     * Wraps a write resource object in the `{data: <resource>}` request document.
     */
    private function writeDocumentEnvelope(Schema $resource): Schema
    {
        return Schema::ofType('object')
            ->withProperty('data', $resource)
            ->withRequired(['data']);
    }

    // ---- Relationship schemas ---------------------------------------------------

    /**
     * The relationship-object schema for one relation: `links` + `meta` + the
     * linkage `data` — a single identifier (or `null`) for a to-one, an array for a
     * to-many; a polymorphic relation's identifier is a `oneOf` of its member
     * identifiers.
     *
     * `links` `$ref`s the shared `RelationshipLinks`: the by-convention `self`/`related`
     * links and the pagination links of a paginated to-many. `meta` `$ref`s the shared
     * `Meta` component. Each linkage identifier's own `meta` is typed by
     * {@see linkageMetaNarrowing()}: a `belongsToMany` relation's `pivot` object and the
     * members an `identifierMeta()` resolver declares.
     *
     * Its example is the linkage of one member, {@see RelationFacts::relationshipExample()},
     * or the empty linkage of a relation declaring {@see RelationFacts::exemplifiesEmpty()}.
     * A pivot-backed relation's member carries the `meta.pivot` its identifiers require, and
     * a relation declaring identifier meta carries those members, both built as the
     * operation examples build them, with no example when a value has none.
     *
     * It requires `data` when a parent's document renders the relation's linkage every
     * time it renders the relationship ({@see RelationFacts::alwaysRendersData()}).
     *
     * @param array<string, TypeMetadataInterface> $byType
     */
    private function relationshipObjectSchema(ServerMetadataInterface $server, TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase, array $byType, ?ExampleDocumentBuilder $examples): Schema
    {
        $schema = Schema::ofType('object')
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::RELATIONSHIP_LINKS)))
            ->withProperty('data', $this->linkageData($owner, $relation, $relBase, writing: false))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'));
        $rendersData = RelationFacts::alwaysRendersData($server, $owner, $relation);
        if ($rendersData) {
            $schema = $schema->withRequired(['data']);
        }

        // A queried relation shows no `data` in a parent's document, so no example does.
        $example = match (true) {
            RelationFacts::queriesMembers($relation) => null,
            RelationFacts::exemplifiesEmpty($owner, $relation) => ['data' => RelationFacts::emptyLinkage($relation)],
            RelationFacts::hasPivot($relation), RelationFacts::hasIdentifierMeta($relation) => $examples?->relationshipObject($owner, $relation),
            default => RelationFacts::relationshipExample($relation, $byType),
        };
        if ($example !== null) {
            $schema = $schema->withExample($example);
        }

        $schema = $this->withRelationDescription($schema, $relation);
        if (RelationFacts::queriesMembers($relation)) {
            return $schema->withDescription(\trim(($schema->description() ?? '') . ' ' . RelationFacts::ENDPOINT_ONLY_LINKAGE));
        }

        return RelationFacts::pagesLinkageData($relation)
            ? $schema->withDescription(\trim(($schema->description() ?? '') . ' ' . ($rendersData ? RelationFacts::RENDERED_FIRST_PAGE_LINKAGE : RelationFacts::FIRST_PAGE_LINKAGE)))
            : $schema;
    }

    /**
     * The relationship object a create or update request carries for a relation whose write
     * linkage differs from a read's ({@see RelationFacts::splitsWriteLinkage()}): the linkage
     * `data` (required in a request), whose identifiers type a pivot relation's `meta.pivot`
     * with the request pivot shape, which carry no read-only identifier meta and admit the
     * `null` a guaranteed to-one never reads, plus an optional `meta`.
     */
    private function writeRelationshipObjectSchema(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase): Schema
    {
        $schema = Schema::ofType('object')
            ->withProperty('data', $this->linkageData($owner, $relation, $relBase, writing: true))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withRequired(['data']);

        return $this->withWriteDescription($schema, $relation);
    }

    private function withRelationDescription(Schema $schema, RelationMetadataInterface $relation): Schema
    {
        $description = $relation->description();

        return $description !== null && $description !== '' ? $schema->withDescription($description) : $schema;
    }

    /**
     * A schema only a write uses, described by the relation's write text
     * ({@see RelationFacts::writeDescription()}) when it has one.
     */
    private function withWriteDescription(Schema $schema, RelationMetadataInterface $relation): Schema
    {
        $description = RelationFacts::writeDescription($relation);

        return $description !== null ? $schema->withDescription($description) : $schema;
    }

    /**
     * The linkage `data` member for a relation: an array of identifiers for a to-many,
     * a single nullable identifier for a to-one (the empty to-one is `data: null`), except
     * on a read of a to-one declared `guaranteed()`, which is never `null`
     * ({@see RelationFacts::guaranteesLinkage()}). `$writing` selects the request pivot
     * shape over the response one.
     */
    private function linkageData(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase, bool $writing): Schema
    {
        $identifier = $this->linkageIdentifierSchema($owner, $relation, $relBase, $writing);

        return match (true) {
            $relation->isToMany() => Schema::ofType('array')->withItems($identifier),
            !$writing && RelationFacts::guaranteesLinkage($owner, $relation) => $identifier,
            default => $this->nullable($identifier),
        };
    }

    /**
     * The **relationship document** envelope a relationship endpoint
     * (`GET|PATCH|POST|DELETE /{type}/{id}/relationships/{rel}`) responds with:
     * `{jsonapi?, links?, data: <linkage>, meta?}` — the top-level document around the
     * bare linkage (`data` is the array / nullable-identifier of {@see linkageData()}).
     *
     * Its `links` are the shared `RelationshipDocumentLinks`: the relationship's own
     * `self`/`related`, `describedby`, and, for a paginated to-many (a queryable linkage
     * collection), the pagination members. A relationship
     * endpoint returns linkage only —
     * never a compound `included` — so no `included` is described here.
     */
    private function relationshipDocumentSchema(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase): Schema
    {
        return Schema::ofType('object')
            ->withProperty('data', $this->linkageData($owner, $relation, $relBase, writing: false))
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::RELATIONSHIP_DOCUMENT_LINKS)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']);
    }

    /**
     * The request document the relationship mutations
     * (`PATCH`/`POST`/`DELETE …/relationships/{rel}`) of a relation whose write linkage
     * differs from a read's take ({@see RelationFacts::splitsWriteLinkage()}): the linkage
     * `data`, a pivot relation's typed with the request pivot shape, plus the optional
     * `meta` and `jsonapi` members. Any other relation takes its
     * {@see relationshipDocumentSchema()} instead.
     */
    private function relationshipRequestSchema(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase): Schema
    {
        return $this->withWriteDescription(Schema::ofType('object')
            ->withProperty('data', $this->linkageData($owner, $relation, $relBase, writing: true))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']), $relation);
    }

    /**
     * The **related document** envelope a to-one related endpoint
     * (`GET /{type}/{id}/{rel}`) responds with: like the single-resource document but
     * with a **nullable** `data` (an empty to-one renders `data: null`). A monomorphic
     * relation `$ref`s the related type's resource component; a polymorphic one unions
     * each member's resource (a `oneOf` discriminated by `type`); either way widened with
     * `null`, unless the relation is declared `guaranteed()`.
     *
     * @param list<string> $includedTypes the types its `included` can carry
     */
    private function relatedToOneDocumentSchema(TypeMetadataInterface $owner, RelationMetadataInterface $relation, array $includedTypes): Schema
    {
        $resource = $this->relatedResourceSchema($relation);

        return $this->withIncluded(
            Schema::ofType('object')->withProperty('data', RelationFacts::guaranteesLinkage($owner, $relation) ? $resource : $this->nullable($resource)),
            $includedTypes,
        )
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::RELATED_DOCUMENT_LINKS)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']);
    }

    /**
     * The **related collection** envelope a to-many related endpoint
     * (`GET /{type}/{id}/{rel}`) responds with: like the resource-collection document,
     * with `data.items` the related type's resource (the discriminated `oneOf` of every member type's
     * resource for a polymorphic relation, since a real response may mix members) and
     * `links` the shared `RelatedDocumentLinks`.
     *
     * @param list<string> $includedTypes the types its `included` can carry
     */
    private function relatedCollectionSchema(RelationMetadataInterface $relation, array $includedTypes): Schema
    {
        return $this->withIncluded(
            Schema::ofType('object')->withProperty('data', Schema::ofType('array')->withItems($this->relatedResourceSchema($relation))),
            $includedTypes,
        )
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::RELATED_DOCUMENT_LINKS)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']);
    }

    /**
     * A relation's related **resource** schema (not linkage): a `$ref` to the single
     * related type's resource component for a monomorphic relation, a discriminated `oneOf` of every
     * member's resource for a polymorphic one (a single member included, see
     * {@see RelationFacts::isPolymorphic()}), and a permissive object for a relation
     * declaring no related types.
     */
    private function relatedResourceSchema(RelationMetadataInterface $relation): Schema
    {
        $types = $relation->relatedTypes();
        if ($types === []) {
            return Schema::ofType('object');
        }

        $single = RelationFacts::monomorphicType($relation);
        if ($single !== null) {
            return Schema::ref('#/components/schemas/' . $this->componentBase($single) . 'Resource');
        }

        return $this->discriminatedUnion($types, 'Resource');
    }

    /**
     * A relation's linkage identifier: a `$ref` to the single related type's
     * identifier component for a monomorphic relation, or a discriminated `oneOf` of every member
     * type's identifier for a polymorphic one, even a polymorphic one with a single
     * member, so adding a member later changes no shape. A relation declaring no related
     * types degrades to a permissive identifier shape.
     */
    private function linkageIdentifierSchema(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase, bool $writing): Schema
    {
        $types = $relation->relatedTypes();
        $single = RelationFacts::monomorphicType($relation);
        if ($types === []) {
            $identifier = Schema::ofType('object')
                ->withProperty('type', Schema::ofType('string'))
                ->withProperty('id', Schema::ofType('string'))
                ->withRequired(['type', 'id']);
        } elseif ($single !== null) {
            $identifier = Schema::ref('#/components/schemas/' . $this->componentBase($single) . 'ResourceIdentifier');
        } else {
            $identifier = $this->discriminatedUnion($types, 'ResourceIdentifier');
        }

        // Typed identifier `meta` (pivot data, declared identifier meta members) composes
        // onto the base identifier via `allOf`: the `$ref` or union carries `type`/`id`,
        // the narrowing adds the typed `meta` (a `$ref` cannot carry sibling property
        // keywords here).
        $narrowing = $this->linkageMetaNarrowing($owner, $relation, $relBase, $writing);

        return $narrowing === null ? $identifier : Schema::create()->withAllOf([$identifier, $narrowing]);
    }

    /**
     * A `oneOf` over one component per type, `<Type>Resource` or
     * `<Type>ResourceIdentifier`, with a `type` discriminator mapping each type to its
     * member. Every member declares its `type` as a `const`, so exactly one matches.
     *
     * @param list<string> $types
     */
    private function discriminatedUnion(array $types, string $suffix): Schema
    {
        $members = [];
        $mapping = [];
        foreach ($types as $type) {
            $ref = '#/components/schemas/' . $this->componentBase($type) . $suffix;
            $members[] = Schema::ref($ref);
            $mapping[$type] = $ref;
        }

        return Schema::create()->withOneOf($members)->withDiscriminator('type', $mapping);
    }

    /**
     * The typed `meta` narrowing for a relation's linkage identifier, or `null` when its
     * `meta` carries nothing declared. A pivot-backed (`belongsToMany`) relation's
     * `meta.pivot` `$ref`s its response (`<Type><Rel>Pivot`) or request
     * (`<Type><Rel>WritePivot`) pivot component. On a response, the members an
     * `identifierMeta()` resolver declares `$ref` the relation's `<Type><Rel>IdentifierMeta`
     * component, or the component its `identifierMeta()` names, a closed object which lists
     * `pivot` among its properties when the relation has a pivot too. A request never carries
     * them, as they are read-only.
     *
     * A response renders `meta.pivot` on every member of a pivot-backed relation's linkage,
     * `{}` when the request hides every pivot field, so a response requires both `meta` and
     * its `pivot`. It requires `meta` too when a declared member is `required()` or
     * `guaranteed()` ({@see RelationFacts::requiresIdentifierMeta()}). A request may leave
     * them out.
     */
    private function linkageMetaNarrowing(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $relBase, bool $writing): ?Schema
    {
        $hasPivot = RelationFacts::hasPivot($relation);
        $pivot = $hasPivot
            ? Schema::ofType('object')
                ->withProperty('pivot', Schema::ref('#/components/schemas/' . $relBase . ($writing ? 'WritePivot' : 'Pivot')))
                ->withRequired($writing ? [] : ['pivot'])
            : null;
        $declared = !$writing && RelationFacts::hasIdentifierMeta($relation)
            ? Schema::ref('#/components/schemas/' . (RelationFacts::identifierMetaComponent($owner, $relation) ?? $relBase . 'IdentifierMeta'))
            : null;

        $meta = match (true) {
            $declared !== null => $declared,
            $pivot !== null => $pivot,
            default => null,
        };

        return $meta === null ? null : Schema::ofType('object')
            ->withProperty('meta', $meta)
            ->withRequired(!$writing && ($hasPivot || RelationFacts::requiresIdentifierMeta($relation)) ? ['meta'] : []);
    }

    /**
     * Makes a schema nullable. A `$ref` (which carries no `type` to widen) is unioned
     * with the null type — the OAS-3.1 idiom for a nullable referenced schema; a
     * schema with a scalar `type` is widened in place.
     */
    private function nullable(Schema $schema): Schema
    {
        if ($schema->hasScalarType()) {
            return $schema->asNullable();
        }

        return Schema::create()->withAnyOf([$schema, Schema::ofType('null')]);
    }

    // ---- Document envelopes -----------------------------------------------------

    /**
     * The single-resource document: `{data: <Resource>, included?, links?, meta?,
     * jsonapi?}`.
     *
     * The `data` member is a **non-nullable** resource reference: this envelope
     * describes a primary single-resource fetch (`GET /{type}/{id}`), where JSON:API
     * mandates a present resource object (a `null` primary `data` is only valid for an
     * empty to-one *related* endpoint, which is described separately by the
     * relationship-object schema). (Design recon 5b.)
     *
     * @param list<string> $includedTypes the types its `included` can carry
     */
    private function singleDocumentSchema(string $base, array $includedTypes): Schema
    {
        return $this->withIncluded(
            Schema::ofType('object')->withProperty('data', Schema::ref('#/components/schemas/' . $base . 'Resource')),
            $includedTypes,
        )
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::DOCUMENT_LINKS)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']);
    }

    /**
     * The resource-collection document: `{data: [<Resource>], included?, links
     * (pagination), meta?, jsonapi?}`.
     *
     * @param list<string> $includedTypes the types its `included` can carry
     */
    private function collectionDocumentSchema(string $base, array $includedTypes): Schema
    {
        return $this->withIncluded(
            Schema::ofType('object')->withProperty('data', Schema::ofType('array')->withItems(Schema::ref('#/components/schemas/' . $base . 'Resource'))),
            $includedTypes,
        )
            ->withProperty('links', Schema::ref(ComponentNaming::schemaRef(LinkSchemaProjector::COLLECTION_LINKS)))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['data']);
    }

    /**
     * Adds the `included` member of a compound document when its `?include` paths reach
     * a type: an array of the reached types' resources, discriminated by `type`. With
     * nothing to reach, `?include` is never advertised or rejected, so no response
     * carries `included` and the member is left out.
     *
     * @param list<string> $includedTypes
     */
    private function withIncluded(Schema $document, array $includedTypes): Schema
    {
        if ($includedTypes === []) {
            return $document;
        }

        return $document->withProperty('included', Schema::ofType('array')->withItems(
            $this->discriminatedUnion($includedTypes, 'Resource'),
        ));
    }

    // ---- Shared schemas ---------------------------------------------------------

    /**
     * The `jsonapi` object schema (`{version, ext, profile, meta}`), pinning the
     * `version` property to the server's configured JSON:API version: a
     * server-generated response document always carries that version, and `const`
     * only constrains when the optional `jsonapi` member is present.
     *
     * The `ext` and `profile` members are registration-aware: a **non-empty** advertised
     * set pins the member's items to an `enum` of exactly those URIs (the document can
     * only ever advertise a registered extension / profile), while an **empty** set keeps
     * the open `array<uri-string>` shape — an empty JSON Schema `enum` is invalid, so
     * there is nothing to pin and the member stays unconstrained.
     *
     * @param list<string> $profiles   the registered profile URIs
     * @param list<string> $extensions the advertised extension URIs
     */
    private function jsonApiObjectSchema(string $jsonApiVersion, array $profiles, array $extensions): Schema
    {
        $extItems = Schema::ofType('string')->withFormat('uri');
        if ($extensions !== []) {
            $extItems = $extItems->withEnum($extensions);
        }

        $profileItems = Schema::ofType('string')->withFormat('uri');
        if ($profiles !== []) {
            $profileItems = $profileItems->withEnum($profiles);
        }

        return Schema::ofType('object')
            ->withDescription("An object describing the server's implementation of the JSON:API specification.")
            ->withProperty('version', Schema::ofType('string')->withConst($jsonApiVersion))
            ->withProperty('ext', Schema::ofType('array')->withItems($extItems))
            ->withProperty('profile', Schema::ofType('array')->withItems($profileItems))
            ->withProperty('meta', Schema::ofType('object'));
    }

    /**
     * The advertised JSON:API extension URIs, derived from the server metadata rather
     * than a second interface accessor: the Atomic Operations extension is the only
     * extension core models, so the list is `[AtomicExtension::URI]` when the atomic
     * endpoint is enabled ({@see ServerMetadataInterface::atomicOperations()} is
     * non-`null`) and `[]` otherwise.
     *
     * @return list<string>
     */
    private function advertisedExtensions(ServerMetadataInterface $server): array
    {
        return $server->atomicOperations() !== null ? [AtomicExtension::URI] : [];
    }

    /**
     * The types whose `relatedQuery` parameter component some operation references
     * ({@see OperationFacts::relatedQueryType()}), each once.
     *
     * @return list<TypeMetadataInterface>
     */
    private function relatedQueryTypes(ServerMetadataInterface $server): array
    {
        $types = [];
        foreach ($server->types() as $type) {
            foreach (OperationEnumerator::forType($type) as $operation) {
                $rendered = OperationFacts::relatedQueryType($type, $operation, $server);
                if ($rendered !== null) {
                    $types[$rendered->type()] = $rendered;
                }
            }
        }

        return \array_values($types);
    }

    /**
     * The shared error-document schema: `{errors: [<Error>], meta?, jsonapi?, links?}`,
     * mirroring core's {@see \haddowg\JsonApi\Schema\Error\Error} object shape. `$item`
     * is the open error-code catalogue built by {@see ErrorCatalogProjector}.
     */
    private function errorDocumentSchema(Schema $item): Schema
    {
        return Schema::ofType('object')
            ->withProperty('errors', Schema::ofType('array')->withItems($item)->withMinItems(1))
            ->withProperty('links', Schema::ref('#/components/schemas/Links'))
            ->withProperty('meta', Schema::ref('#/components/schemas/Meta'))
            ->withProperty('jsonapi', Schema::ref('#/components/schemas/JsonApi'))
            ->withRequired(['errors']);
    }

    /**
     * A single JSON:API error object (every member optional, per the spec), matching
     * core's {@see \haddowg\JsonApi\Schema\Error\Error}.
     */
    private function errorObjectSchema(): Schema
    {
        return Schema::ofType('object')
            ->withProperty('id', Schema::ofType('string'))
            ->withProperty('status', Schema::ofType('string'))
            ->withProperty('code', Schema::ofType('string'))
            ->withProperty('title', Schema::ofType('string'))
            ->withProperty('detail', Schema::ofType('string'))
            ->withProperty('source', Schema::ref('#/components/schemas/ErrorSource'))
            ->withProperty('links', Schema::ofType('object'))
            ->withProperty('meta', Schema::ofType('object'));
    }

    /**
     * The error `source` member: `pointer` / `parameter` / `header`, matching core's
     * {@see \haddowg\JsonApi\Schema\Error\ErrorSource}.
     */
    private function errorSourceSchema(): Schema
    {
        return Schema::ofType('object')
            ->withProperty('pointer', Schema::ofType('string'))
            ->withProperty('parameter', Schema::ofType('string'))
            ->withProperty('header', Schema::ofType('string'));
    }

    // ---- Naming -----------------------------------------------------------------

    /**
     * A PascalCase component-name base from a JSON:API type/member name (e.g.
     * `blog-post` → `BlogPost`, `author` → `Author`), so component names are stable
     * and idiomatic. Delegates to the shared {@see ComponentNaming} so the path
     * projection names the identical components.
     */
    private function componentBase(string $name): string
    {
        return ComponentNaming::base($name);
    }
}
