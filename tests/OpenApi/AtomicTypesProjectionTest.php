<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\Metadata\AtomicOperationsMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresAtomicTypes;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationFacts;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeAtomicOperationsMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ListedAtomicOperationsMetadata;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Atomic Operations metadata naming the types a batch may write leaves every other type out
 * of the batch's schemas: no write shape, no place in the resource unions or the result, and
 * the shared remove and relationship kinds refuse a `ref` naming it. Linkage to it stays.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(OperationFacts::class)]
#[CoversClass(GeneratorContract::class)]
final class AtomicTypesProjectionTest extends TestCase
{
    #[Test]
    public function metadataListingNoTypesProjectsTheSameDocument(): void
    {
        self::assertSame(
            self::project(new FakeAtomicOperationsMetadata())->toJsonString(),
            self::project(new ListedAtomicOperationsMetadata(null))->toJsonString(),
        );
    }

    #[Test]
    public function aListLeavingNoTypeOutChangesOnlyTheContract(): void
    {
        $plain = self::project(new FakeAtomicOperationsMetadata())->toArray();
        $listed = self::project(new ListedAtomicOperationsMetadata(['articles', 'people', 'tags']))->toArray();

        self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::ATOMIC_TYPES)], self::arr($listed, 'info', 'x-generator'));
        self::assertSame(['contract' => GeneratorContract::BASELINE], self::arr($plain, 'info', 'x-generator'));
        unset($plain['info'], $listed['info']);
        self::assertSame($plain, $listed);
    }

    #[Test]
    public function aTypeLeftOffTheListGetsNoAtomicWriteShape(): void
    {
        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['articles', 'tags']))->toArray());

        self::assertArrayNotHasKey('PeopleAtomicAdd', $schemas);
        self::assertArrayNotHasKey('PeopleAtomicUpdate', $schemas);
        self::assertSame(['articles', 'tags'], \array_keys(self::arr($schemas, 'AtomicAddOperation', 'properties', 'data', 'discriminator', 'mapping')));
        self::assertSame(['articles', 'tags'], \array_keys(self::arr($schemas, 'AtomicUpdateOperation', 'properties', 'data', 'discriminator', 'mapping')));
        self::assertSame(['articles', 'tags'], \array_keys(self::arr($schemas, 'AtomicResult', 'properties', 'data', 'anyOf', '0', 'discriminator', 'mapping')));

        // Linking to it writes nothing of it, so the identifier union keeps it.
        self::assertArrayHasKey('PeopleAtomicIdentifier', $schemas);
        self::assertSame(['people', 'tags'], \array_keys(self::arr($schemas, 'AtomicIdentifier', 'discriminator', 'mapping')));
    }

    #[Test]
    public function theSharedKindsRefuseARefNamingATypeLeftOffTheList(): void
    {
        $types = [
            self::type('articles', [FakeRelationMetadata::toOne('author', ['people']), FakeRelationMetadata::toMany('tags', ['tags'])]),
            self::type('people'),
            self::type('tags', [FakeRelationMetadata::toMany('related', ['tags'])]),
        ];
        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['people', 'tags']), $types)->toArray());
        $excluded = ['not' => ['properties' => ['type' => ['type' => 'string', 'const' => 'articles']], 'required' => ['type']]];

        foreach (['AtomicRemoveOperation', 'AtomicRelationshipAddOperation', 'AtomicRelationshipUpdateOperation', 'AtomicRelationshipRemoveOperation'] as $kind) {
            self::assertSame($excluded, self::arr($schemas, $kind, 'properties', 'ref', 'allOf')[1], $kind);
        }
    }

    #[Test]
    public function aTypeTheKindCannotTargetAddsNoExclusionToIt(): void
    {
        // People has no relation, so no relationship operation can name it anyway.
        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['articles', 'tags']))->toArray());

        self::assertSame(['$ref' => '#/components/schemas/AtomicRef'], self::arr($schemas, 'AtomicRelationshipAddOperation', 'properties', 'ref', 'allOf')[0]);
        self::assertSame(
            ['not' => ['properties' => ['type' => ['type' => 'string', 'const' => 'people']], 'required' => ['type']]],
            self::arr($schemas, 'AtomicRemoveOperation', 'properties', 'ref', 'allOf')[1],
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function operations(): iterable
    {
        yield 'add of a listed type' => [['op' => 'add', 'data' => ['type' => 'tags', 'attributes' => ['title' => 'x']]], true];
        yield 'add of an unlisted type' => [['op' => 'add', 'data' => ['type' => 'articles', 'attributes' => ['title' => 'x']]], false];
        yield 'update of an unlisted type' => [['op' => 'update', 'data' => ['type' => 'articles', 'id' => '1']], false];
        yield 'remove of a listed type' => [['op' => 'remove', 'ref' => ['type' => 'tags', 'id' => '1']], true];
        yield 'remove of an unlisted type' => [['op' => 'remove', 'ref' => ['type' => 'articles', 'id' => '1']], false];
        yield 'relationship update of an unlisted type' => [['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'author'], 'data' => null], false];
        yield 'relationship add of an unlisted type' => [['op' => 'add', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'tags'], 'data' => [['type' => 'tags', 'id' => '1']]], false];
        yield 'add of a listed type linking an unlisted one' => [['op' => 'add', 'data' => ['type' => 'people', 'attributes' => ['title' => 'x']]], true];
    }

    /**
     * @param array<string, mixed> $operation
     */
    #[Test]
    #[DataProvider('operations')]
    public function aBatchOperationValidatesOnlyWhenItWritesAListedType(array $operation, bool $valid): void
    {
        $document = self::project(new ListedAtomicOperationsMetadata(['people', 'tags']));

        self::assertSame($valid, self::validates($document->toJson(), $operation, 'AtomicOperation'));
    }

    #[Test]
    public function aKindNoListedTypeCanTakeIsLeftOut(): void
    {
        // Tags can be written but not removed, and has no relation.
        $types = [
            self::type('articles', [FakeRelationMetadata::toOne('author', ['people']), FakeRelationMetadata::toMany('tags', ['tags'])]),
            self::type('people', [FakeRelationMetadata::toOne('manager', ['people'])]),
            self::type('tags', [], [OperationType::Create, OperationType::Update]),
        ];

        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['tags']), $types)->toArray());
        self::assertArrayNotHasKey('AtomicRemoveOperation', $schemas);
        self::assertArrayNotHasKey('AtomicRelationshipAddOperation', $schemas);
        self::assertArrayNotHasKey('AtomicRelationshipUpdateOperation', $schemas);
        self::assertArrayNotHasKey('AtomicRelationshipRemoveOperation', $schemas);
        self::assertSame(
            [['$ref' => '#/components/schemas/AtomicAddOperation'], ['$ref' => '#/components/schemas/AtomicUpdateOperation']],
            self::arr($schemas, 'AtomicOperation', 'oneOf'),
        );

        // People's to-one keeps the relationship update, but no listed type has a to-many.
        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['people', 'tags']), $types)->toArray());
        self::assertArrayHasKey('AtomicRemoveOperation', $schemas);
        self::assertArrayHasKey('AtomicRelationshipUpdateOperation', $schemas);
        self::assertArrayNotHasKey('AtomicRelationshipAddOperation', $schemas);
        self::assertArrayNotHasKey('AtomicRelationshipRemoveOperation', $schemas);
    }

    #[Test]
    public function aResourceKindWithNoListedTypeIsLeftOut(): void
    {
        $types = [
            self::type('articles', [FakeRelationMetadata::toMany('tags', ['tags'])]),
            self::type('tags', [], [OperationType::Delete]),
        ];

        $schemas = self::schemas(self::project(new ListedAtomicOperationsMetadata(['tags']), $types)->toArray());

        self::assertArrayNotHasKey('AtomicAddOperation', $schemas);
        self::assertArrayNotHasKey('AtomicUpdateOperation', $schemas);
        self::assertSame([['$ref' => '#/components/schemas/AtomicRemoveOperation']], self::arr($schemas, 'AtomicOperation', 'oneOf'));
        // An add or update returns no resource, so the result carries only linkage or null.
        foreach (self::arr($schemas, 'AtomicResult', 'properties', 'data', 'anyOf') as $member) {
            self::assertIsArray($member);
            self::assertStringNotContainsString('TagsResource"', (string) \json_encode($member));
        }
    }

    #[Test]
    public function aBatchListingNoTypeAcceptsNoOperation(): void
    {
        $document = self::project(new ListedAtomicOperationsMetadata([]));
        $schemas = self::schemas($document->toArray());

        foreach (['AtomicAddOperation', 'AtomicUpdateOperation', 'AtomicRemoveOperation', 'AtomicRelationshipAddOperation', 'AtomicRelationshipUpdateOperation', 'AtomicRelationshipRemoveOperation'] as $kind) {
            self::assertArrayNotHasKey($kind, $schemas);
        }
        self::assertArrayNotHasKey('oneOf', self::arr($schemas, 'AtomicOperation'));
        self::assertSame('{}', \json_encode($document->toJson()->components->schemas->AtomicOperation->not ?? null));
        self::assertFalse(self::validates($document->toJson(), ['op' => 'remove', 'ref' => ['type' => 'tags', 'id' => '1']], 'AtomicOperation'));
        // The path stays, since a client can still send a batch and be refused.
        self::assertArrayHasKey('/operations', self::arr($document->toArray(), 'paths'));
        // No kind is left to take linkage, so nothing references the identifier union.
        self::assertArrayNotHasKey('AtomicIdentifier', $schemas);
    }

    #[Test]
    public function aTypeLeftOffTheListTakesNoKindForItsDeclaredMeta(): void
    {
        $document = (new OpenApiProjector())->project(new FakeServerMetadata(
            'API',
            '1',
            [Fixture\TypedRequestMetaTypes::bookings(), Fixture\TypedRequestMetaTypes::rooms(), Fixture\TypedRequestMetaTypes::jobs()],
            atomicOperations: new ListedAtomicOperationsMetadata(['rooms', 'jobs']),
        ))->toArray();
        $schemas = self::schemas($document);

        self::assertSame([], \preg_grep('/^Bookings.*Atomic/', \array_keys($schemas)));
        self::assertSame(
            ['not' => ['properties' => ['type' => ['type' => 'string', 'const' => 'bookings']], 'required' => ['type']]],
            self::arr($schemas, 'AtomicRemoveOperation', 'properties', 'ref', 'allOf')[1],
        );
    }

    #[Test]
    public function theFactReadsTheList(): void
    {
        $server = static fn(?AtomicOperationsMetadataInterface $atomic): FakeServerMetadata => new FakeServerMetadata('API', '1', [], atomicOperations: $atomic);

        self::assertFalse(OperationFacts::batchMayWrite($server(null), 'tags'));
        self::assertTrue(OperationFacts::batchMayWrite($server(new FakeAtomicOperationsMetadata()), 'tags'));
        self::assertTrue(OperationFacts::batchMayWrite($server(new ListedAtomicOperationsMetadata(null)), 'tags'));
        self::assertTrue(OperationFacts::batchMayWrite($server(new ListedAtomicOperationsMetadata(['tags'])), 'tags'));
        self::assertFalse(OperationFacts::batchMayWrite($server(new ListedAtomicOperationsMetadata(['people'])), 'tags'));
        self::assertInstanceOf(DeclaresAtomicTypes::class, new ListedAtomicOperationsMetadata([]));
    }

    /**
     * @param list<FakeRelationMetadata> $relations
     * @param list<OperationType>|null   $operations
     */
    private static function type(string $type, array $relations = [], ?array $operations = null): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            type: $type,
            fields: [Id::make()->build(), Str::make('title')->build()],
            relations: $relations,
            operations: $operations ?? OperationType::cases(),
        );
    }

    /**
     * @param list<FakeTypeMetadata>|null $types
     */
    private static function project(AtomicOperationsMetadataInterface $atomic, ?array $types = null): \haddowg\JsonApi\OpenApi\OpenApi
    {
        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: $types ?? [
                self::type('articles', [FakeRelationMetadata::toOne('author', ['people']), FakeRelationMetadata::toMany('tags', ['tags'])]),
                self::type('people'),
                self::type('tags'),
            ],
            atomicOperations: $atomic,
        ));
    }

    /**
     * @param array<array-key, mixed> $operation
     */
    private static function validates(\stdClass $document, array $operation, string $component): bool
    {
        $validator = new Validator();
        $resolver = $validator->resolver();
        self::assertNotNull($resolver);
        $resolver->registerRaw((object) ['components' => $document->components], 'urn:atomic-types');
        $schema = \json_decode((string) \json_encode(['$ref' => 'urn:atomic-types#/components/schemas/' . $component]));
        self::assertInstanceOf(\stdClass::class, $schema);

        return $validator->validate(\json_decode((string) \json_encode($operation)), $schema)->isValid();
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    private static function schemas(array $document): array
    {
        return self::arr($document, 'components', 'schemas');
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function arr(array $value, string ...$keys): array
    {
        $cursor = $value;
        foreach ($keys as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor);
            $cursor = $cursor[$key];
        }
        self::assertIsArray($cursor);

        return $cursor;
    }
}
