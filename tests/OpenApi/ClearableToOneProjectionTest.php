<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ErrorCoverage;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeAtomicOperationsMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An update may clear a to-one that refuses replacement, so its request offers the
 * relationship with `null` linkage alone. A relation an update can neither re-point nor
 * clear stays out.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RelationFacts::class)]
#[CoversClass(ErrorCoverage::class)]
final class ClearableToOneProjectionTest extends TestCase
{
    private const NULL_ONLY = ['properties' => ['data' => ['type' => 'null']]];

    #[Test]
    public function anUpdateOffersAToOneItMayOnlyClearWithNullLinkage(): void
    {
        $update = $this->updateRelationships($this->document());

        self::assertSame([['$ref' => '#/components/schemas/ArticlesOwnerRelationship'], self::NULL_ONLY], $update['owner']['allOf'] ?? null);
        self::assertSame(self::NULL_ONLY, $this->arrAt($update, 'guarded', 'allOf', '1'), 'a removal predicate keeps the offer');
        self::assertSame(['$ref' => '#/components/schemas/ArticlesAuthorRelationship'], $update['author'], 'a replaceable to-one keeps the shared shape');
    }

    #[Test]
    public function aGuaranteedToOneItMayOnlyClearNarrowsItsWriteShape(): void
    {
        $update = $this->updateRelationships($this->document());

        self::assertSame([['$ref' => '#/components/schemas/ArticlesPublisherWriteRelationship'], self::NULL_ONLY], $update['publisher']['allOf'] ?? null);
    }

    #[Test]
    public function aRelationAnUpdateCanNeitherRepointNorClearStaysOut(): void
    {
        $update = $this->updateRelationships($this->document());

        self::assertSame(['author', 'owner', 'guarded', 'publisher', 'kept', 'held'], \array_keys($update));
        foreach (['locked' => 'it refuses removal too', 'needed' => 'it is required and not nullable', 'frozen' => 'it is read-only on update', 'tags' => 'it is a to-many'] as $name => $why) {
            self::assertArrayNotHasKey($name, $update, $why);
        }
    }

    #[Test]
    public function anUpdateRefusesNullForAToOneItMayNeverClear(): void
    {
        $schemas = $this->arrAt($this->document(), 'components', 'schemas');
        $update = $this->updateRelationships($this->document());
        $nonNull = ['properties' => ['data' => ['type' => 'object']]];

        self::assertSame([['$ref' => '#/components/schemas/ArticlesKeptRelationship'], $nonNull], $update['kept']['allOf'] ?? null);
        self::assertSame(['$ref' => '#/components/schemas/ArticlesHeldRelationship'], $update['held'], 'a removal predicate keeps the null offer');

        $atomic = $this->arrAt($schemas, 'ArticlesAtomicUpdate', 'properties', 'relationships', 'properties');
        self::assertArrayNotHasKey('anyOf', $this->arrAt($atomic, 'kept', 'properties', 'data'));
        self::assertArrayHasKey('anyOf', $this->arrAt($atomic, 'held', 'properties', 'data'));

        // A create removes nothing, so it still takes null.
        $create = $this->arrAt($schemas, 'ArticlesCreateRequest', 'properties', 'data', 'properties', 'relationships', 'properties');
        self::assertSame(['$ref' => '#/components/schemas/ArticlesKeptRelationship'], $create['kept'] ?? null);
        self::assertArrayHasKey('anyOf', $this->arrAt($schemas, 'ArticlesAtomicAdd', 'properties', 'relationships', 'properties', 'kept', 'properties', 'data'));

        $shapes = \array_column($this->arrAt($this->document(only: ['kept']), 'components', 'schemas', 'ArticlesUpdate403', 'properties', 'errors', 'items', 'anyOf'), '$ref');
        self::assertContains('#/components/schemas/Error403PointerRemovalProhibited', $shapes, 'a body can still send the null the schema leaves out');
    }

    #[Test]
    public function theRelationshipEndpointRefusesNullForAToOneItMayNeverClear(): void
    {
        $document = $this->document();
        $body = fn(string $relation): array => $this->arrAt($document, 'paths', "/articles/{id}/relationships/{$relation}", 'patch', 'requestBody', 'content', 'application/vnd.api+json', 'schema');

        self::assertSame(['properties' => ['data' => ['type' => 'object']]], $this->arrAt($body('kept'), 'allOf', '1'));
        self::assertArrayNotHasKey('allOf', $body('held'), 'a removal predicate keeps the null offer');
        self::assertArrayNotHasKey('allOf', $body('author'));

        $refs = \json_encode($this->arrAt($document, 'components', 'schemas', 'ArticlesKeptUpdateRelationship403'), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Error403PointerRemovalProhibited', $refs, 'a body can still send the null the schema leaves out');
    }

    #[Test]
    public function aClearOnlyToOneKeepsItsRelationshipReplacementWithNullLinkage(): void
    {
        $document = $this->document();
        $patch = $this->arrAt($document, 'paths', '/articles/{id}/relationships/owner', 'patch');
        $media = $this->arrAt($patch, 'requestBody', 'content', 'application/vnd.api+json');

        self::assertSame('updateRelationship.articles.owner', $patch['operationId'] ?? null);
        self::assertSame('Clear the owner relationship of an article', $patch['summary'] ?? null);
        self::assertSame('Clears the `owner` relationship of an article. It accepts only `null` linkage, which removes the current linkage. The relationship cannot be set to another resource.', $patch['description'] ?? null);
        self::assertSame('Replace the author relationship of an article', $this->arrAt($document, 'paths', '/articles/{id}/relationships/author', 'patch')['summary'] ?? null);
        self::assertSame('Clears the `guarded` relationship of an article. It accepts only `null` linkage, which removes the current linkage. The relationship cannot be set to another resource. Who holds it now.', $this->arrAt($document, 'paths', '/articles/{id}/relationships/guarded', 'patch')['description'] ?? null, 'a declared description follows the generated sentence');
        self::assertSame([['$ref' => '#/components/schemas/ArticlesOwnerRelationshipDocument'], self::NULL_ONLY], $this->arrAt($media, 'schema')['allOf'] ?? null);
        self::assertSame(['data' => null], $media['example'] ?? null);
        $answer = $this->arrAt($patch, 'responses', '200', 'content', 'application/vnd.api+json', 'example');
        self::assertArrayHasKey('data', $answer);
        self::assertNull($answer['data']);

        $shapes = fn(string $relation): array => \array_column(
            $this->arrAt($document, 'components', 'schemas', 'Articles' . \ucfirst($relation) . 'UpdateRelationship403', 'properties', 'errors', 'items', 'anyOf'),
            '$ref',
        );
        self::assertContains('#/components/schemas/Error403PointerFullReplacementProhibited', $shapes('owner'), 'a body can still send an identifier');
        self::assertNotContains('#/components/schemas/Error403PointerRemovalProhibited', $shapes('owner'), 'nothing refuses the clear');
        self::assertContains('#/components/schemas/Error403PointerRemovalProhibited', $shapes('guarded'), 'a predicate can refuse the clear');
    }

    #[Test]
    public function aRelationThatCanBeNeitherRepointedNorClearedHasNoRelationshipReplacement(): void
    {
        $paths = $this->arrAt($this->document(), 'paths');

        foreach (['locked', 'needed', 'frozen', 'tags'] as $relation) {
            self::assertArrayNotHasKey('patch', $this->arrAt($paths, "/articles/{id}/relationships/{$relation}"), $relation);
            self::assertArrayHasKey('get', $this->arrAt($paths, "/articles/{id}/relationships/{$relation}"), $relation);
        }
    }

    #[Test]
    public function onlyADocumentWithAClearOnlyToOneCarriesItsContractTier(): void
    {
        $stamp = fn(string ...$only): mixed => $this->arrAt($this->document(only: \array_values($only)), 'info')['x-generator'] ?? null;

        self::assertSame(['contract' => GeneratorContract::CLEAR_ONLY_LINKAGE], $stamp('owner'));
        self::assertSame(['contract' => GeneratorContract::CLEAR_ONLY_LINKAGE], $stamp('guarded'));
        self::assertSame(['contract' => GeneratorContract::BASELINE], $stamp('author', 'kept', 'held', 'locked', 'needed', 'frozen', 'tags'));
    }

    #[Test]
    public function theCreateRequestIsUnchanged(): void
    {
        $create = $this->arrAt($this->document(), 'components', 'schemas', 'ArticlesCreateRequest', 'properties', 'data', 'properties', 'relationships', 'properties');

        self::assertSame(['$ref' => '#/components/schemas/ArticlesOwnerRelationship'], $create['owner'] ?? null);
    }

    #[Test]
    public function theAtomicUpdateOffersItWithNullLinkageToo(): void
    {
        $schemas = $this->arrAt($this->document(), 'components', 'schemas');
        $update = $this->arrAt($schemas, 'ArticlesAtomicUpdate', 'properties', 'relationships', 'properties');

        self::assertSame(['type' => 'null'], $this->arrAt($update, 'owner', 'properties', 'data'));
        self::assertSame(['type' => 'null'], $this->arrAt($update, 'publisher', 'properties', 'data'));
        self::assertArrayHasKey('anyOf', $this->arrAt($update, 'author', 'properties', 'data'));
        self::assertArrayNotHasKey('locked', $update);
        self::assertArrayNotHasKey('tags', $update);
        self::assertArrayHasKey('anyOf', $this->arrAt($schemas, 'ArticlesAtomicAdd', 'properties', 'relationships', 'properties', 'owner', 'properties', 'data'));
    }

    #[Test]
    public function theUpdateExampleLeavesItOut(): void
    {
        $examples = $this->arrAt($this->document(), 'paths', '/articles/{id}', 'patch', 'requestBody', 'content', 'application/vnd.api+json');
        $encoded = \json_encode($examples, \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('"owner"', $encoded);
    }

    #[Test]
    public function theUpdateListsTheRemovalCodeOnlyWhereTheOfferedNullCanBeRefused(): void
    {
        $shapes = fn(array $document): array => \array_column(
            $this->arrAt($document, 'components', 'schemas', 'ArticlesUpdate403', 'properties', 'errors', 'items', 'anyOf'),
            '$ref',
        );

        $free = $shapes($this->document(only: ['owner']));
        self::assertNotContains('#/components/schemas/Error403PointerRemovalProhibited', $free, 'clearing the owner is never refused');
        self::assertContains('#/components/schemas/Error403PointerFullReplacementProhibited', $free, 'a body can still try to re-point it');

        self::assertContains('#/components/schemas/Error403PointerRemovalProhibited', $shapes($this->document(only: ['guarded'])), 'a predicate can refuse the offered null');
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private function updateRelationships(array $document): array
    {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $this->arrAt($document, 'components', 'schemas', 'ArticlesUpdateRequest', 'properties', 'data', 'properties', 'relationships', 'properties');

        return $properties;
    }

    /**
     * @param list<string>|null $only the relations to keep, all when null
     *
     * @return array<array-key, mixed>
     */
    private function document(?array $only = null): array
    {
        $refuse = static fn(mixed $model, JsonApiRequestInterface $request): bool => true;
        /** @var array<string, AbstractRelationBuilder<mixed>> $builders */
        $builders = [
            'author' => BelongsTo::make('author', 'people'),
            'owner' => BelongsTo::make('owner', 'people')->cannotReplace(),
            'guarded' => BelongsTo::make('guarded', 'people')->cannotReplace()->cannotRemove($refuse),
            'publisher' => BelongsTo::make('publisher', 'people')->cannotReplace()->guaranteed(),
            'locked' => BelongsTo::make('locked', 'people')->cannotReplace()->cannotRemove(),
            'needed' => BelongsTo::make('needed', 'people')->cannotReplace()->required(),
            'frozen' => BelongsTo::make('frozen', 'people')->readOnlyOnUpdate(),
            'kept' => BelongsTo::make('kept', 'people')->cannotRemove(),
            'held' => BelongsTo::make('held', 'people')->cannotRemove($refuse),
            'tags' => HasMany::make('tags', 'people')->cannotReplace(),
        ];
        if ($only !== null) {
            $builders = \array_intersect_key($builders, \array_flip($only));
        }

        $fields = [Id::make()->example('1')->build(), Str::make('title')->example('Hello')->build()];
        $relations = [];
        foreach ($builders as $builder) {
            $field = $builder->build();
            $fields[] = $field;
            $relations[] = new FakeRelationMetadata(
                $field->name(),
                ['people'],
                $field->isToMany(),
                allowsReplace: $field->allowsReplace(),
                allowsAdd: $field->allowsAdd(),
                allowsRemove: $field->allowsRemove(),
                canRefuseDetachment: false,
                description: $field->name() === 'guarded' ? 'Who holds it now.' : null,
            );
        }

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'articles', fields: $fields, relations: $relations),
                FakeTypeMetadata::resource(type: 'people', fields: [Id::make()->example('7')->build(), Str::make('name')->example('Ada')->build()]),
            ],
            atomicOperations: new FakeAtomicOperationsMetadata(),
        ))->toArray();
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function arrAt(array $value, string ...$keys): array
    {
        $cursor = $value;
        foreach ($keys as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor, \implode(' > ', $keys));
            $cursor = $cursor[$key];
        }
        self::assertIsArray($cursor);

        return $cursor;
    }
}
