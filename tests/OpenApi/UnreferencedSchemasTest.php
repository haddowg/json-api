<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ComponentNaming;
use haddowg\JsonApi\OpenApi\Components;
use haddowg\JsonApi\OpenApi\Info;
use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\OpenApi;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationEnumerator;
use haddowg\JsonApi\OpenApi\Response;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\UnprunedProjection;
use haddowg\JsonApi\OpenApi\UnreferencedSchemas;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ContractWitnessServer;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeActionMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(UnreferencedSchemas::class)]
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(UnprunedProjection::class)]
final class UnreferencedSchemasTest extends TestCase
{
    #[Test]
    public function aChainNothingReachesGoesTogether(): void
    {
        $pruned = self::prune([
            'Used' => Schema::ofType('object')->withProperty('inner', self::ref('Inner')),
            'Inner' => Schema::ofType('string'),
            'Orphan' => Schema::ofType('object')->withProperty('attributes', self::ref('OrphanAttributes')),
            'OrphanAttributes' => Schema::ofType('object'),
        ], ['Used']);

        self::assertSame(['Used', 'Inner'], $pruned);
    }

    #[Test]
    public function schemasThatOnlyReferenceEachOtherAreDropped(): void
    {
        $pruned = self::prune([
            'Used' => Schema::ofType('object'),
            'Left' => Schema::ofType('object')->withProperty('right', self::ref('Right')),
            'Right' => Schema::ofType('object')->withProperty('left', self::ref('Left')),
        ], ['Used']);

        self::assertSame(['Used'], $pruned);
    }

    #[Test]
    public function aDiscriminatorMappingReachesItsTargets(): void
    {
        $pruned = self::prune([
            'Union' => Schema::ofType('object')->withDiscriminator('type', ['cat' => ComponentNaming::schemaRef('Cat'), 'dog' => 'Dog']),
            'Cat' => Schema::ofType('object'),
            'Dog' => Schema::ofType('object'),
            'Bird' => Schema::ofType('object'),
        ], ['Union']);

        self::assertSame(['Union', 'Cat', 'Dog'], $pruned);
    }

    #[Test]
    public function aVendorExtensionReachesTheComponentItNames(): void
    {
        $pruned = self::prune([
            'Used' => Schema::ofType('object')
                ->withExtension('by-pointer', ['schema' => ComponentNaming::schemaRef('Pointed')])
                ->withExtension('by-name', 'Named'),
            'Pointed' => Schema::ofType('object'),
            'Named' => Schema::ofType('object'),
            // A bare string names a component only inside an extension or a mapping.
            'Title' => Schema::ofType('object'),
            'Described' => Schema::ofType('object')->withDescription('Title'),
        ], ['Used', 'Described']);

        self::assertSame(['Used', 'Pointed', 'Named', 'Described'], $pruned);
    }

    #[Test]
    public function aKeptSchemaStaysWithWhatItReferences(): void
    {
        $document = new OpenApi(new Info('API', '1'), new Components([
            'Kept' => Schema::ofType('object')->withProperty('inner', self::ref('Inner')),
            'Inner' => Schema::ofType('string'),
            'Orphan' => Schema::ofType('object'),
        ]));

        self::assertSame(['Kept', 'Inner'], \array_keys(UnreferencedSchemas::prune($document, ['Kept', 'Absent'])->components->schemas));
        self::assertSame([], UnreferencedSchemas::prune($document)->components->schemas);
    }

    #[Test]
    public function aDocumentWithNothingToDropIsReturnedAsIs(): void
    {
        $document = new OpenApi(new Info('API', '1'), new Components(
            ['Used' => Schema::ofType('object')],
            ['Ok' => Response::ofSchema('OK', self::ref('Used'))],
        ));

        self::assertSame($document, UnreferencedSchemas::prune($document));
    }

    /**
     * @return iterable<string, array{ServerMetadataInterface}>
     */
    public static function servers(): iterable
    {
        yield 'the contract witness' => [ContractWitnessServer::build()];
        yield 'the baseline witness' => [ContractWitnessServer::build(...\array_fill(0, (new \ReflectionMethod(ContractWitnessServer::class, 'build'))->getNumberOfParameters(), false))];
    }

    /**
     * Walks the projected document on its own terms rather than through the class under
     * test: from everything outside `components.schemas`, the error catalogue and the
     * resource object of each type with an operation of its own.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aProjectedDocumentCarriesNoSchemaNothingReaches(ServerMetadataInterface $server): void
    {
        $document = (new OpenApiProjector())->project($server)->toArray();
        self::assertIsArray($document['components']);
        $schemas = $document['components']['schemas'];
        self::assertIsArray($schemas);

        $roots = $document;
        unset($roots['components']['schemas']);
        $pending = self::named($roots, $schemas);
        $pending[] = 'ErrorDocument';
        foreach ($server->types() as $type) {
            if (OperationEnumerator::forType($type) !== []) {
                $pending[] = ComponentNaming::base($type->type()) . 'Resource';
            }
        }

        $reached = [];
        while ($pending !== []) {
            $name = \array_pop($pending);
            if (isset($reached[$name]) || !isset($schemas[$name])) {
                continue;
            }
            $reached[$name] = true;
            $pending = [...$pending, ...self::named($schemas[$name], $schemas)];
        }

        self::assertSame([], \array_values(\array_diff(\array_keys($schemas), \array_keys($reached))));
    }

    #[Test]
    public function aTypeCarriesOnlyTheComponentsSomethingReferences(): void
    {
        $schemas = (new OpenApiProjector())->project(ContractWitnessServer::build())->components->schemas;

        // `takedowns` is only an action's document input, so nothing renders its resource object.
        self::assertArrayHasKey('TakedownsCreateRequest', $schemas);
        self::assertArrayHasKey('TakedownsCreateAttributes', $schemas);
        foreach (['Resource', 'Attributes', 'ResourceLinks', 'ResourceIdentifier', 'Document', 'Collection'] as $suffix) {
            self::assertArrayNotHasKey('Takedowns' . $suffix, $schemas);
        }
        // `healthcheck` and `jobs` are fetched one at a time and never linked to.
        self::assertArrayHasKey('HealthcheckDocument', $schemas);
        self::assertArrayHasKey('HealthcheckResource', $schemas);
        self::assertArrayNotHasKey('HealthcheckCollection', $schemas);
        self::assertArrayNotHasKey('HealthcheckResourceIdentifier', $schemas);
        self::assertArrayHasKey('JobsDocument', $schemas);
        self::assertArrayNotHasKey('JobsCollection', $schemas);
        self::assertArrayHasKey('ErrorDocument', $schemas);
    }

    #[Test]
    public function aTypeWithNoOperationThatNothingReachesLeavesNoComponent(): void
    {
        self::assertSame([], self::components(FakeTypeMetadata::resource('drafts', self::fields(), operations: [])));
    }

    #[Test]
    public function aTypeThatIsOnlyAnActionsInputKeepsItsCreateRequest(): void
    {
        $albums = FakeTypeMetadata::resource('albums', self::fields(), actions: [
            new FakeActionMetadata('redraft', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'drafts'),
        ]);

        self::assertSame(
            ['DraftsCreateAttributes', 'DraftsCreateRequest'],
            self::components(FakeTypeMetadata::resource('drafts', self::fields(), operations: []), $albums),
        );
    }

    #[Test]
    public function aTypeThatIsOnlyLinkedToKeepsItsIdentifier(): void
    {
        $albums = FakeTypeMetadata::resource('albums', self::fields(), [
            new FakeRelationMetadata('draft', ['drafts'], false, includable: false, relatedEndpoint: false),
        ]);

        self::assertSame(
            ['DraftsResourceIdentifier'],
            self::components(FakeTypeMetadata::resource('drafts', self::fields(), operations: []), $albums),
        );
    }

    #[Test]
    public function aTypeThatCanOnlyBeDeletedKeepsItsResourceObject(): void
    {
        self::assertSame(
            ['DraftsAttributes', 'DraftsDelete404', 'DraftsResource', 'DraftsResourceLinks'],
            self::components(FakeTypeMetadata::resource('drafts', self::fields(), operations: [OperationType::Delete])),
        );
    }

    #[Test]
    public function aTypeServingOnlyARelationshipEndpointKeepsItsResourceAndRelationshipObjects(): void
    {
        $drafts = FakeTypeMetadata::resource('drafts', self::fields(), [
            new FakeRelationMetadata('album', ['albums'], false, relatedEndpoint: false),
        ], operations: []);

        $components = self::components($drafts);

        self::assertContains('DraftsResource', $components);
        self::assertContains('DraftsAttributes', $components);
        self::assertContains('DraftsAlbumRelationship', $components);
        self::assertContains('DraftsAlbumRelationshipDocument', $components);
        self::assertNotContains('DraftsDocument', $components);
        self::assertNotContains('DraftsResourceIdentifier', $components);
    }

    #[Test]
    public function aTypeAnActionIsMountedOnKeepsItsResourceObject(): void
    {
        $drafts = FakeTypeMetadata::resource('drafts', self::fields(), operations: [], actions: [
            new FakeActionMetadata('discard', ['POST'], ActionScope::Resource, ActionInputMode::None),
        ]);

        self::assertContains('DraftsResource', self::components($drafts));
    }

    #[Test]
    public function anUnprunedProjectionKeepsEverySchemaAndPrunesToTheDefaultDocument(): void
    {
        $server = self::server(FakeTypeMetadata::resource('drafts', self::fields(), operations: []));
        $projector = new OpenApiProjector();

        $unpruned = $projector->projectUnpruned($server);

        foreach (['DraftsResource', 'DraftsAttributes', 'DraftsDocument', 'DraftsCollection', 'DraftsResourceIdentifier'] as $name) {
            self::assertArrayHasKey($name, $unpruned->document->components->schemas);
        }
        self::assertSame(['ErrorDocument', 'AlbumsResource'], $unpruned->roots);
        self::assertEquals($projector->projectWithDiagnostics($server), $unpruned->prune());
        self::assertEquals($projector->project($server), $unpruned->prune()->document);
    }

    #[Test]
    public function aReferenceAddedBeforePruningKeepsTheSchemaAndItsChain(): void
    {
        $unpruned = (new OpenApiProjector())->projectUnpruned(self::server(FakeTypeMetadata::resource('drafts', self::fields(), operations: [])));

        $decorated = $unpruned->document->withComponents(
            $unpruned->document->components->withResponse('Drafts', Response::ofSchema('Every draft.', self::ref('DraftsCollection'))),
        );
        $schemas = \array_keys($unpruned->prune($decorated)->document->components->schemas);

        self::assertSame(
            ['DraftsAttributes', 'DraftsCollection', 'DraftsResource', 'DraftsResourceLinks'],
            \array_values(\array_filter($schemas, static fn(string $name): bool => \str_starts_with($name, 'Drafts'))),
        );
    }

    #[Test]
    public function aSchemaADecoratorAddsStaysWithWhatItReferences(): void
    {
        $unpruned = (new OpenApiProjector())->projectUnpruned(self::server(FakeTypeMetadata::resource('drafts', self::fields(), operations: [])));

        $components = $unpruned->document->components
            ->withSchema('Envelope', Schema::ofType('object')->withProperty('drafts', self::ref('DraftsCollection')))
            ->withSchema('Unused', Schema::ofType('object'));
        $pruned = $unpruned->prune($unpruned->document->withComponents($components));
        $schemas = $pruned->document->components->schemas;

        self::assertArrayHasKey('Unused', $schemas);
        self::assertArrayHasKey('Envelope', $schemas);
        self::assertArrayHasKey('DraftsCollection', $schemas);
        self::assertArrayHasKey('DraftsResource', $schemas);
        // A generated schema nothing references still goes.
        self::assertArrayNotHasKey('DraftsDocument', $schemas);
        self::assertArrayNotHasKey('DraftsResourceIdentifier', $schemas);
        // The finished document no longer tells the added schemas apart, so pruning it again keeps them.
        self::assertSame($pruned->document, $unpruned->prune($pruned->document)->document);
    }

    #[Test]
    public function aGeneratedSchemaADecoratorReplacedStillGoesWhenNothingReferencesIt(): void
    {
        $unpruned = (new OpenApiProjector())->projectUnpruned(self::server(FakeTypeMetadata::resource('drafts', self::fields(), operations: [])));

        $components = $unpruned->document->components->withSchema('DraftsDocument', Schema::ofType('object'));
        $schemas = $unpruned->prune($unpruned->document->withComponents($components))->document->components->schemas;

        self::assertArrayNotHasKey('DraftsDocument', $schemas);
    }

    #[Test]
    public function pruningTwiceChangesNothing(): void
    {
        $unpruned = (new OpenApiProjector())->projectUnpruned(ContractWitnessServer::build());

        $once = $unpruned->prune()->document;

        self::assertSame($once, $unpruned->prune($once)->document);
        self::assertSame($once, UnreferencedSchemas::prune($once, $unpruned->roots));
    }

    /**
     * The schema components a node names: by `$ref`, in a discriminator mapping, or
     * anywhere inside a vendor extension.
     *
     * @param array<mixed> $schemas
     *
     * @return list<string>
     */
    private static function named(mixed $node, array $schemas, bool $loose = false): array
    {
        if (!\is_array($node)) {
            return [];
        }

        $names = [];
        foreach ($node as $key => $value) {
            $key = (string) $key;
            $inside = $loose || $key === 'mapping' || \str_starts_with($key, 'x-');
            if (!\is_string($value)) {
                $names = [...$names, ...self::named($value, $schemas, $inside)];

                continue;
            }
            if ($key !== '$ref' && !$inside) {
                continue;
            }
            $name = \str_starts_with($value, '#/components/schemas/') ? \explode('/', $value)[3] : $value;
            if (isset($schemas[$name])) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The `Drafts…` components of a server registering `albums` (or `$albums`) and `$drafts`.
     *
     * @return list<string>
     */
    private static function components(FakeTypeMetadata $drafts, ?FakeTypeMetadata $albums = null): array
    {
        $names = \array_keys((new OpenApiProjector())->project(self::server($drafts, $albums))->components->schemas);

        return \array_values(\array_filter($names, static fn(string $name): bool => \str_starts_with($name, 'Drafts')));
    }

    private static function server(FakeTypeMetadata $drafts, ?FakeTypeMetadata $albums = null): FakeServerMetadata
    {
        return new FakeServerMetadata('API', '1', [$albums ?? FakeTypeMetadata::resource('albums', self::fields()), $drafts]);
    }

    /**
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface>
     */
    private static function fields(): array
    {
        return [Id::make()->build(), Str::make('title')->build()];
    }

    /**
     * The schemas left once a response references each of `$used`, in their original order.
     *
     * @param array<string, Schema> $schemas
     * @param list<string>          $used
     *
     * @return list<string>
     */
    private static function prune(array $schemas, array $used): array
    {
        $responses = [];
        foreach ($used as $name) {
            $responses[$name] = Response::ofSchema($name, self::ref($name));
        }

        return \array_keys(UnreferencedSchemas::prune(new OpenApi(new Info('API', '1'), new Components($schemas, $responses)))->components->schemas);
    }

    private static function ref(string $name): Schema
    {
        return Schema::ref(ComponentNaming::schemaRef($name));
    }
}
