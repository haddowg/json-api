<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\LinkSchemaProjector;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresSelfLink;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A type whose metadata opts out of the `self` link ({@see DeclaresSelfLink}) keeps its
 * paths, and neither its schema nor its examples describe a `self` link.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(LinkSchemaProjector::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
#[CoversClass(GeneratorContract::class)]
final class SelfLinkOptOutProjectionTest extends TestCase
{
    private const JSON_API = 'application/vnd.api+json';

    #[Test]
    public function itsResourceLinksListNoSelf(): void
    {
        $schemas = self::arr(self::at($this->project(), 'components', 'schemas'));

        self::assertSame('#/components/schemas/CommentsResourceLinks', self::at($schemas, 'CommentsResource', 'properties', 'links', '$ref'));
        self::assertSame(
            [
                'type' => 'object',
                'description' => 'The `links` of a resource object of type `comments`. Its resource objects carry no `self` link.',
                'additionalProperties' => ['$ref' => '#/components/schemas/LinkObject'],
            ],
            $schemas['CommentsResourceLinks'],
        );

        // Every other type keeps the shared links, `self` included.
        self::assertSame('#/components/schemas/ResourceLinks', self::at($schemas, 'ArticlesResource', 'properties', 'links', '$ref'));
        self::assertArrayHasKey('self', self::arr(self::at($schemas, 'ResourceLinks', 'properties')));
        self::assertArrayNotHasKey('ArticlesResourceLinks', $schemas);
    }

    #[Test]
    public function itKeepsItsPathsAndRelationshipLinks(): void
    {
        $document = $this->project();

        self::assertIsArray(self::at($document, 'paths', '/comments', 'post'));
        self::assertNull(self::at($document, 'paths', '/comments/{id}'));

        $comment = self::arr(self::at($document, 'paths', '/comments', 'post', 'responses', '201', 'content', self::JSON_API, 'example', 'data'));
        self::assertSame(
            ['self' => ['href' => 'https://api.example.com/comments/com-1/relationships/author'], 'related' => ['href' => 'https://api.example.com/comments/com-1/author']],
            self::at($comment, 'relationships', 'author', 'links'),
        );
    }

    #[Test]
    public function itsCreatedResourceExampleCarriesNoSelf(): void
    {
        $comment = self::arr(self::at($this->project(), 'paths', '/comments', 'post', 'responses', '201', 'content', self::JSON_API, 'example', 'data'));

        self::assertSame('comments', $comment['type']);
        self::assertArrayNotHasKey('links', $comment);
    }

    #[Test]
    public function itsRelatedExamplesCarryNoSelf(): void
    {
        $document = $this->project();

        $comments = self::arr(self::at($document, 'paths', '/articles/{id}/comments', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data'));
        self::assertNotSame([], $comments);
        foreach ($comments as $comment) {
            self::assertIsArray($comment);
            self::assertSame('comments', $comment['type'] ?? null);
            self::assertArrayNotHasKey('links', $comment);
        }

        $pinned = self::arr(self::at($document, 'paths', '/articles/{id}/pinned', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data'));
        self::assertSame('comments', $pinned['type']);
        self::assertArrayNotHasKey('links', $pinned);

        // The parent keeps its own.
        self::assertSame(
            ['href' => 'https://api.example.com/articles/art-1'],
            self::at($document, 'paths', '/articles/{id}', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links', 'self'),
        );
    }

    #[Test]
    public function aTypeWithNamedLinksListsThemWithoutSelf(): void
    {
        $document = $this->project();
        $links = self::arr(self::at($document, 'components', 'schemas', 'FilesResourceLinks'));

        self::assertSame('#/components/schemas/FilesResourceLinks', self::at($document, 'components', 'schemas', 'FilesResource', 'properties', 'links', '$ref'));
        self::assertArrayNotHasKey('allOf', $links, 'the shared links promise a self');
        self::assertSame(['download'], \array_keys(self::arr($links['properties'])));
        self::assertSame(['$ref' => '#/components/schemas/LinkObject'], $links['additionalProperties']);

        self::assertSame(
            ['download' => 'https://cdn.example.com/f-1'],
            self::at($document, 'paths', '/files/{id}', 'get', 'responses', '200', 'content', self::JSON_API, 'example', 'data', 'links'),
        );
    }

    #[Test]
    public function aRelatedOnlyTypeThatAlsoOptsOutReadsAsRelatedOnly(): void
    {
        $both = self::at($this->project(), 'components', 'schemas', 'LabelsResourceLinks');

        self::assertSame(
            'The `links` of a resource object of type `labels`. The type serves no endpoint of its own, so it carries no `self` link.',
            self::at($both, 'description'),
        );
        self::assertSame($both, self::at($this->project(labelsEmitSelfLink: true), 'components', 'schemas', 'LabelsResourceLinks'));
    }

    #[Test]
    public function aTypeThatKeepsItsSelfLinkIsUnchanged(): void
    {
        $declared = $this->project(commentsEmitSelfLink: true, commentsFetchOne: true);
        $comment = self::arr(self::at($declared, 'paths', '/comments', 'post', 'responses', '201', 'content', self::JSON_API, 'example', 'data'));

        self::assertSame('#/components/schemas/ResourceLinks', self::at($declared, 'components', 'schemas', 'CommentsResource', 'properties', 'links', '$ref'));
        self::assertSame(['self' => ['href' => 'https://api.example.com/comments/com-1']], $comment['links'] ?? null);
    }

    #[Test]
    public function theLinkObjectExampleIsAResourceThatHasASelfLink(): void
    {
        self::assertSame(
            [['href' => 'https://api.example.com/articles/art-1']],
            self::at($this->project(), 'components', 'schemas', 'LinkObject', 'examples'),
        );
    }

    #[Test]
    public function aDocumentWithATypeThatOptsOutCarriesItsContract(): void
    {
        self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::SELF_LINK_OPT_OUT)], self::at($this->project(), 'info', 'x-generator'));
        self::assertSame(
            ['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::SELF_LINK_OPT_OUT)],
            self::at($this->project(commentsEmitSelfLink: true, commentsFetchOne: true), 'info', 'x-generator'),
            'one type that opts out is enough',
        );
    }

    #[Test]
    public function aRelatedOnlyTypeThatOptsOutDoesNotRaiseTheContract(): void
    {
        $relatedOnly = \max(GeneratorContract::BASELINE, GeneratorContract::RELATED_ONLY);

        self::assertSame(['contract' => $relatedOnly], self::at($this->project(commentsEmitSelfLink: true, filesEmitSelfLink: true, commentsFetchOne: true), 'info', 'x-generator'));
        self::assertSame(
            self::at($this->project(commentsEmitSelfLink: true, filesEmitSelfLink: true, labelsEmitSelfLink: true, commentsFetchOne: true), 'info', 'x-generator'),
            self::at($this->project(commentsEmitSelfLink: true, filesEmitSelfLink: true, commentsFetchOne: true), 'info', 'x-generator'),
        );
        self::assertLessThan(GeneratorContract::SELF_LINK_OPT_OUT, $relatedOnly);
    }

    /**
     * @return array<string, mixed>
     */
    private function project(bool $commentsEmitSelfLink = false, bool $labelsEmitSelfLink = false, bool $filesEmitSelfLink = false, bool $commentsFetchOne = false): array
    {
        // Listed first, so the `LinkObject` example has to skip it.
        $comments = FakeTypeMetadata::resource(
            type: 'comments',
            fields: [Id::make()->example('com-1')->build(), Str::make('body')->example('Nice.')->build()],
            relations: [new FakeRelationMetadata('author', ['people'], false)],
            operations: $commentsFetchOne ? [OperationType::Create, OperationType::FetchOne] : [OperationType::Create],
            emitsSelfLink: $commentsEmitSelfLink,
        );
        $files = FakeTypeMetadata::resource(
            type: 'files',
            fields: [Id::make()->example('f-1')->build(), Str::make('name')->example('a.png')->build()],
            operations: [OperationType::FetchOne],
            declaredLinks: [
                DeclaredLink::make('download')
                    ->hrefUsing(static fn(mixed $model, JsonApiRequestInterface $request): ?string => null)
                    ->example('https://cdn.example.com/f-1')
                    ->build(),
            ],
            emitsSelfLink: $filesEmitSelfLink,
        );
        $labels = FakeTypeMetadata::resource(
            type: 'labels',
            fields: [Id::make()->example('lab-1')->build(), Str::make('name')->example('Island')->build()],
            operations: [],
            relatedOnly: true,
            emitsSelfLink: $labelsEmitSelfLink,
        );
        $articles = FakeTypeMetadata::resource(
            type: 'articles',
            fields: [Id::make()->example('art-1')->build(), Str::make('title')->example('Hello')->build()],
            relations: [
                new FakeRelationMetadata('comments', ['comments'], true),
                new FakeRelationMetadata('pinned', ['comments'], false),
                new FakeRelationMetadata('label', ['labels'], false),
            ],
        );
        $people = FakeTypeMetadata::resource(
            type: 'people',
            fields: [Id::make()->example('per-1')->build(), Str::make('name')->example('Ada')->build()],
        );

        /** @var array<string, mixed> */
        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'Self Link API',
            version: '1.0.0',
            types: [$comments, $files, $labels, $articles, $people],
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

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
