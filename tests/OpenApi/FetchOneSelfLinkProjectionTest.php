<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\LinkSchemaProjector;
use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeActionMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A resource's `self` names its fetch-one route, so a type whose operations leave
 * fetch-one out is described without one, with nothing declared by its metadata.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(LinkSchemaProjector::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
#[CoversClass(GeneratorContract::class)]
final class FetchOneSelfLinkProjectionTest extends TestCase
{
    private const JSON_API = 'application/vnd.api+json';

    private const OPT_OUT = ['contract' => GeneratorContract::SELF_LINK_OPT_OUT];

    #[Test]
    public function aCreateOnlyTypeIsDescribedWithoutSelf(): void
    {
        $document = self::project(self::comments(), self::articles(), self::people());

        self::assertSame('#/components/schemas/CommentsResourceLinks', self::at($document, 'components', 'schemas', 'CommentsResource', 'properties', 'links', '$ref'));
        self::assertSame(
            [
                'type' => 'object',
                'description' => 'The `links` of a resource object of type `comments`. Its resource objects carry no `self` link.',
                'additionalProperties' => ['$ref' => '#/components/schemas/LinkObject'],
            ],
            self::at($document, 'components', 'schemas', 'CommentsResourceLinks'),
        );

        $created = self::at($document, 'paths', '/comments', 'post', 'responses', '201', 'content', self::JSON_API, 'example', 'data');
        self::assertSame('comments', self::at($created, 'type'));
        self::assertNull(self::at($created, 'links'));
        self::assertNotNull(self::at($created, 'relationships', 'author', 'links', 'self'), 'its relationship links are not affected');

        // Another type's related documents show it the same way.
        self::assertNull(self::at($document, 'paths', '/articles/{id}/comments', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', '0', 'links'));
        self::assertSame(self::OPT_OUT, self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aCollectionOnlyTypeIsDescribedWithoutSelf(): void
    {
        $events = FakeTypeMetadata::resource('events', self::fields('eve-1'), operations: [OperationType::FetchCollection]);
        $document = self::project($events);

        self::assertSame('#/components/schemas/EventsResourceLinks', self::at($document, 'components', 'schemas', 'EventsResource', 'properties', 'links', '$ref'));
        self::assertNull(self::at($document, 'paths', '/events', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', '0', 'links'));
        self::assertNotNull(self::at($document, 'paths', '/events', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'links', 'self'), 'the collection document keeps its own');
        self::assertSame(self::OPT_OUT, self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aFullCrudTypeKeepsItsSelf(): void
    {
        $document = self::project(self::articles(), self::comments(fetchOne: true), self::people());

        foreach (['Articles', 'Comments', 'People'] as $base) {
            self::assertSame('#/components/schemas/ResourceLinks', self::at($document, 'components', 'schemas', $base . 'Resource', 'properties', 'links', '$ref'));
        }
        self::assertSame(
            ['href' => 'https://api.example.com/articles/art-1'],
            self::at($document, 'paths', '/articles/{id}', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links', 'self'),
        );
        self::assertSame(['contract' => GeneratorContract::BASELINE], self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aTypeThatOptsOutIsDescribedWithoutSelfThoughItServesFetchOne(): void
    {
        $files = FakeTypeMetadata::resource('files', self::fields('f-1'), operations: [OperationType::FetchOne], emitsSelfLink: false);
        $document = self::project($files);

        self::assertSame('#/components/schemas/FilesResourceLinks', self::at($document, 'components', 'schemas', 'FilesResource', 'properties', 'links', '$ref'));
        self::assertNull(self::at($document, 'paths', '/files/{id}', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links'));
        self::assertSame(self::OPT_OUT, self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aRelatedOnlyTypeReadsAsItDid(): void
    {
        $labels = FakeTypeMetadata::resource('labels', self::fields('lab-1'), operations: [], relatedOnly: true);
        $albums = FakeTypeMetadata::resource('albums', self::fields('alb-1'), [new FakeRelationMetadata('label', ['labels'], false)]);
        $document = self::project($labels, $albums);

        self::assertSame(
            'The `links` of a resource object of type `labels`. The type serves no endpoint of its own, so it carries no `self` link.',
            self::at($document, 'components', 'schemas', 'LabelsResourceLinks', 'description'),
        );
        self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::RELATED_ONLY)], self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aTypeServingNoEndpointDoesNotRaiseTheContract(): void
    {
        // Only ever an action's request document: it has no path a `self` could name.
        $takedowns = FakeTypeMetadata::resource('takedowns', self::fields('tak-1'), operations: []);
        $videos = FakeTypeMetadata::resource('videos', self::fields('vid-1'), actions: [
            new FakeActionMetadata('takedown', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'takedowns'),
        ]);

        self::assertSame(['contract' => GeneratorContract::BASELINE], self::at(self::project($takedowns, $videos), 'info', 'x-generator'));
    }

    #[Test]
    public function aTypeServingOnlyActionsOrWritesIsDescribedWithoutSelf(): void
    {
        $reports = FakeTypeMetadata::resource('reports', self::fields('rep-1'), operations: [OperationType::Update, OperationType::Delete]);
        $document = self::project($reports);

        self::assertSame('#/components/schemas/ReportsResourceLinks', self::at($document, 'components', 'schemas', 'ReportsResource', 'properties', 'links', '$ref'));
        self::assertNull(self::at($document, 'paths', '/reports/{id}', 'patch', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links'));
        self::assertSame(self::OPT_OUT, self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aSingletonServingFetchOneKeepsItsIdlessSelf(): void
    {
        $inbox = FakeTypeMetadata::resource('inboxes', self::fields('me'), uriType: 'inbox', operations: [OperationType::FetchOne, OperationType::Update], singleton: true);
        $document = self::project($inbox);

        self::assertSame('#/components/schemas/ResourceLinks', self::at($document, 'components', 'schemas', 'InboxesResource', 'properties', 'links', '$ref'));
        self::assertSame(
            ['href' => 'https://api.example.com/inbox'],
            self::at($document, 'paths', '/inbox', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links', 'self'),
        );
        self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::SINGLETONS)], self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function theLinkObjectExampleSkipsATypeWithoutFetchOne(): void
    {
        $document = self::project(self::comments(), self::articles(), self::people());

        self::assertSame([['href' => 'https://api.example.com/articles/art-1']], self::at($document, 'components', 'schemas', 'LinkObject', 'examples'));
    }

    private static function comments(bool $fetchOne = false): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource(
            'comments',
            self::fields('com-1'),
            [new FakeRelationMetadata('author', ['people'], false)],
            operations: $fetchOne ? [OperationType::Create, OperationType::FetchOne] : [OperationType::Create],
        );
    }

    private static function articles(): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource('articles', self::fields('art-1'), [new FakeRelationMetadata('comments', ['comments'], true)]);
    }

    private static function people(): FakeTypeMetadata
    {
        return FakeTypeMetadata::resource('people', self::fields('per-1'));
    }

    /**
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface>
     */
    private static function fields(string $id): array
    {
        return [Id::make()->example($id)->build(), Str::make('name')->example('A')->build()];
    }

    /**
     * @return array<string, mixed>
     */
    private static function project(TypeMetadataInterface ...$types): array
    {
        /** @var array<string, mixed> */
        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: \array_values($types),
            servers: [new Server('https://api.example.com')],
        ))->toArray();
    }

    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
