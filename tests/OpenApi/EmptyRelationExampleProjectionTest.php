<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
#[CoversClass(RelationFacts::class)]
final class EmptyRelationExampleProjectionTest extends TestCase
{
    #[Test]
    public function theRelationshipComponentShowsAnEmptyLinkage(): void
    {
        $document = $this->project();

        self::assertSame([['data' => null]], self::at($document, 'components', 'schemas', 'ArticlesReviewerRelationship', 'examples'));
        self::assertSame([['data' => []]], self::at($document, 'components', 'schemas', 'ArticlesTagsRelationship', 'examples'));
        self::assertSame([['data' => null]], self::at($document, 'components', 'schemas', 'ArticlesSubjectRelationship', 'examples'));
        self::assertSame([['data' => []]], self::at($document, 'components', 'schemas', 'ArticlesAttachmentsRelationship', 'examples'));
        // A relation that declares neither keeps its identifier.
        self::assertSame([['data' => ['type' => 'people', 'id' => 'per-1']]], self::at($document, 'components', 'schemas', 'ArticlesAuthorRelationship', 'examples'));
    }

    #[Test]
    public function itWinsOverTheRelatedIdExampleAndTheDeclaredExampleId(): void
    {
        $document = $this->project();

        // `reviewer` declares exampleId() and its related type has an Id example.
        $read = self::at($document, 'paths', '/articles/{id}', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example');
        self::assertNull(self::at($read, 'data', 'relationships', 'reviewer', 'data'));
        self::assertTrue(\array_key_exists('data', self::arr(self::at($read, 'data', 'relationships', 'reviewer'))));
        self::assertSame([], self::at($read, 'data', 'relationships', 'tags', 'data'));
        self::assertSame(['type' => 'people', 'id' => 'per-1'], self::at($read, 'data', 'relationships', 'author', 'data'));
    }

    #[Test]
    public function aCollectionShowsItsResourcesRelationsEmpty(): void
    {
        $collection = self::at($this->project(), 'paths', '/articles', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example', 'data');

        self::assertIsArray($collection);
        self::assertNull(self::at($collection, '0', 'relationships', 'reviewer', 'data'));
        self::assertSame([], self::at($collection, '0', 'relationships', 'tags', 'data'));
    }

    #[Test]
    public function aReadOfTheRelationshipEndpointShowsItEmpty(): void
    {
        $document = $this->project();

        $toOne = self::arr(self::at($document, 'paths', '/articles/{id}/relationships/reviewer', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example'));
        self::assertNull($toOne['data']);
        self::assertSame(['href' => 'https://api.example.com/articles/art-1/relationships/reviewer'], self::at($toOne, 'links', 'self'));

        // A paginated to-many shows no page beyond an empty first one.
        $toMany = self::arr(self::at($document, 'paths', '/articles/{id}/relationships/tags', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example'));
        self::assertSame([], $toMany['data']);
        self::assertSame(['href' => 'https://api.example.com/articles/art-1/relationships/tags'], self::at($toMany, 'links', 'self'));
        self::assertNull(self::at($toMany, 'links', 'next'));
        self::assertNull(self::at($toMany, 'meta', 'page'));
    }

    #[Test]
    public function aRelationshipWriteKeepsTheLinkageItSends(): void
    {
        $document = $this->project();

        self::assertSame(['data' => ['type' => 'people', 'id' => 'declared']], self::at($document, 'paths', '/articles/{id}/relationships/reviewer', 'patch', 'requestBody', 'content', 'application/vnd.api+json', 'example'));
        self::assertSame(['data' => [['type' => 'tags', 'id' => 'tag-1']]], self::at($document, 'paths', '/articles/{id}/relationships/tags', 'post', 'requestBody', 'content', 'application/vnd.api+json', 'example'));
        self::assertSame(['type' => 'people', 'id' => 'declared'], self::at($document, 'paths', '/articles/{id}/relationships/reviewer', 'patch', 'responses', '200', 'content', 'application/vnd.api+json', 'example', 'data'));
    }

    #[Test]
    public function createAndUpdateRequestsLeaveTheRelationOut(): void
    {
        $document = $this->project();

        foreach (['/articles' => 'post', '/articles/{id}' => 'patch'] as $path => $method) {
            $relationships = self::arr(self::at($document, 'paths', $path, $method, 'requestBody', 'content', 'application/vnd.api+json', 'example', 'data', 'relationships'));
            self::assertSame(['author'], \array_keys($relationships), $path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function project(): array
    {
        $fields = [
            Id::make()->example('art-1')->build(),
            BelongsTo::make('author', 'people')->build(),
            BelongsTo::make('reviewer', 'people')->nullable()->exampleId('declared')->exampleNull()->build(),
            HasMany::make('tags', 'tags')->exampleEmpty()->build(),
            MorphTo::make('subject', ['people', 'tags'])->exampleNull()->build(),
            MorphToMany::make('attachments', ['people', 'tags'])->exampleEmpty()->build(),
        ];
        $articles = FakeTypeMetadata::resource('articles', $fields, relations: [
            FakeRelationMetadata::toOne('author', ['people']),
            new FakeRelationMetadata('reviewer', ['people'], false, exampleId: 'declared'),
            FakeRelationMetadata::toMany('tags', ['tags']),
            FakeRelationMetadata::morph('subject', ['people', 'tags']),
            FakeRelationMetadata::morph('attachments', ['people', 'tags'], toMany: true),
        ]);

        // The JSON form, where an empty list and an empty object differ.
        /** @var array<string, mixed> */
        return \json_decode((new OpenApiProjector())->project(new FakeServerMetadata(
            'Examples',
            '1',
            [
                $articles,
                FakeTypeMetadata::resource('people', [Id::make()->example('per-1')->build()]),
                FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()]),
            ],
            servers: [new Server('https://api.example.com')],
            generatesExamples: true,
        ))->toJsonString(), true, 512, \JSON_THROW_ON_ERROR);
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

    /**
     * @return array<string, mixed>
     */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }
}
