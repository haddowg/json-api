<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\OpenApi\StandaloneResourceObject;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A to-one declared `guaranteed()` reads without `null`, and its writes, which may still
 * clear it, take request shapes of their own.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RelationFacts::class)]
#[CoversClass(StandaloneResourceObject::class)]
#[CoversClass(GeneratorContract::class)]
final class GuaranteedToOneProjectionTest extends TestCase
{
    #[Test]
    public function everyReadOfTheLinkageDropsNull(): void
    {
        $schemas = $this->schemas(BelongsTo::make('author', 'people')->nullable()->guaranteed()->build());

        self::assertSame(['$ref' => '#/components/schemas/PeopleResourceIdentifier'], self::at($schemas, 'ArticlesAuthorRelationship', 'properties', 'data'));
        self::assertSame(['$ref' => '#/components/schemas/PeopleResourceIdentifier'], self::at($schemas, 'ArticlesAuthorRelationshipDocument', 'properties', 'data'));
        self::assertSame(['$ref' => '#/components/schemas/PeopleResource'], self::at($schemas, 'ArticlesAuthorRelatedDocument', 'properties', 'data'));
    }

    #[Test]
    public function aWriteStillTakesNull(): void
    {
        $schemas = $this->schemas(BelongsTo::make('author', 'people')->nullable()->guaranteed()->build());

        $nullable = ['anyOf' => [['$ref' => '#/components/schemas/PeopleResourceIdentifier'], ['type' => 'null']]];
        self::assertSame($nullable, self::at($schemas, 'ArticlesAuthorWriteRelationship', 'properties', 'data'));
        self::assertSame(['data'], self::at($schemas, 'ArticlesAuthorWriteRelationship', 'required'));
        self::assertSame($nullable, self::at($schemas, 'ArticlesAuthorRelationshipRequest', 'properties', 'data'));
        foreach (['ArticlesCreateRequest', 'ArticlesUpdateRequest'] as $request) {
            self::assertSame(
                ['$ref' => '#/components/schemas/ArticlesAuthorWriteRelationship'],
                self::at($schemas, $request, 'properties', 'data', 'properties', 'relationships', 'properties', 'author'),
                $request,
            );
        }
    }

    #[Test]
    public function theRelationshipMutationTakesTheRequestDocumentAndAnswersTheReadOne(): void
    {
        $patch = self::at(
            $this->document(BelongsTo::make('author', 'people')->nullable()->guaranteed()->build()),
            'paths',
            '/articles/{id}/relationships/author',
            'patch',
        );

        self::assertSame(['$ref' => '#/components/schemas/ArticlesAuthorRelationshipRequest'], self::at($patch, 'requestBody', 'content', 'application/vnd.api+json', 'schema'));
        self::assertSame(['$ref' => '#/components/schemas/ArticlesAuthorRelationshipDocument'], self::at($patch, 'responses', '200', 'content', 'application/vnd.api+json', 'schema'));
    }

    #[Test]
    public function aRequiredGuaranteedToOneKeepsItsWriteNarrowing(): void
    {
        $schemas = $this->schemas(BelongsTo::make('author', 'people')->required()->guaranteed()->build());

        self::assertSame(
            ['allOf' => [
                ['$ref' => '#/components/schemas/ArticlesAuthorWriteRelationship'],
                ['properties' => ['data' => ['type' => 'object']]],
            ]],
            self::at($schemas, 'ArticlesCreateRequest', 'properties', 'data', 'properties', 'relationships', 'properties', 'author'),
        );
    }

    #[Test]
    public function aPolymorphicToOneDropsNullFromItsUnion(): void
    {
        $schemas = $this->schemas(MorphTo::make('author', ['people', 'robots'])->guaranteed()->build());

        $data = self::at($schemas, 'ArticlesAuthorRelationship', 'properties', 'data');
        self::assertIsArray($data);
        self::assertArrayHasKey('oneOf', $data);
        self::assertArrayNotHasKey('anyOf', $data);
    }

    #[Test]
    public function aToOneWithoutTheDeclarationKeepsNullAndTheSharedComponent(): void
    {
        $schemas = $this->schemas(BelongsTo::make('author', 'people')->nullable()->build());

        self::assertSame(
            ['anyOf' => [['$ref' => '#/components/schemas/PeopleResourceIdentifier'], ['type' => 'null']]],
            self::at($schemas, 'ArticlesAuthorRelationship', 'properties', 'data'),
        );
        self::assertArrayNotHasKey('ArticlesAuthorWriteRelationship', $schemas);
        self::assertArrayNotHasKey('ArticlesAuthorRelationshipRequest', $schemas);
        self::assertSame(
            ['$ref' => '#/components/schemas/ArticlesAuthorRelationship'],
            self::at($schemas, 'ArticlesUpdateRequest', 'properties', 'data', 'properties', 'relationships', 'properties', 'author'),
        );
    }

    #[Test]
    public function onlyADocumentWithAGuaranteedToOneCarriesItsTier(): void
    {
        self::assertSame(
            ['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::GUARANTEED_LINKAGE)],
            self::at($this->document(BelongsTo::make('author', 'people')->guaranteed()->build()), 'info', 'x-generator'),
        );
        self::assertSame(
            ['contract' => GeneratorContract::BASELINE],
            self::at($this->document(BelongsTo::make('author', 'people')->build()), 'info', 'x-generator'),
        );
    }

    #[Test]
    public function theStandaloneResourceObjectDropsNullToo(): void
    {
        $author = BelongsTo::make('author', 'people')->guaranteed()->identifierMeta(static fn(): array => [], [Str::make('role')])->build();
        $server = $this->server($author);

        $schema = StandaloneResourceObject::project($server, 'articles', [Id::make()->build(), $author], new SchemaProjector())->toArray();

        self::assertSame('object', self::at($schema, 'properties', 'relationships', 'properties', 'author', 'properties', 'data', 'type'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function schemas(AbstractRelationValue $relation): array
    {
        $schemas = self::at($this->document($relation), 'components', 'schemas');
        self::assertIsArray($schemas);

        return $schemas;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(AbstractRelationValue $relation): array
    {
        return (new OpenApiProjector())->project($this->server($relation))->toArray();
    }

    private function server(AbstractRelationValue $relation): FakeServerMetadata
    {
        $types = $relation->relatedTypes();

        return new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(
                    type: 'articles',
                    fields: [Id::make()->build(), $relation],
                    relations: [new FakeRelationMetadata(
                        $relation->name(),
                        $types,
                        false,
                        polymorphic: $relation instanceof MorphTo,
                        identifierMetaFields: $relation->identifierMetaFields(),
                    )],
                ),
                ...\array_map(static fn(string $type): FakeTypeMetadata => FakeTypeMetadata::resource(type: $type, fields: [Id::make()->build()]), $types),
            ],
        );
    }

    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (\is_array($value) && \array_is_list($value) && \ctype_digit($key)) {
                $key = (int) $key;
            }
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
