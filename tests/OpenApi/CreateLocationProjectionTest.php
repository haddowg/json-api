<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationProjector;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A create's `201` declares `Location` only when the type serves the URL it would name,
 * its fetch-one.
 */
#[CoversClass(OperationProjector::class)]
final class CreateLocationProjectionTest extends TestCase
{
    private const LOCATION = [
        'description' => 'The URL of the created resource.',
        'schema' => ['type' => 'string', 'format' => 'uri-reference'],
    ];

    #[Test]
    public function aTypeServingFetchOneDeclaresTheHeader(): void
    {
        self::assertSame(['Location' => self::LOCATION], $this->created('articles')['headers'] ?? null);
        self::assertSame(['Location' => self::LOCATION], $this->created('drafts')['headers'] ?? null, 'fetch-one beside the create is enough');
    }

    #[Test]
    public function aCreateOnlyTypeDeclaresNone(): void
    {
        $created = $this->created('comments');

        self::assertArrayNotHasKey('headers', $created);
        self::assertArrayHasKey('content', $created);
    }

    #[Test]
    public function aTypeServingOnlyItsCollectionDeclaresNone(): void
    {
        self::assertArrayNotHasKey('headers', $this->created('events'));
    }

    #[Test]
    public function aTypeThatOptsOutOfItsSelfLinkButServesFetchOneKeepsTheHeader(): void
    {
        self::assertSame(['Location' => self::LOCATION], $this->created('files')['headers'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function created(string $type): array
    {
        $fields = [Id::make()->example('1')->build(), Str::make('name')->example('A')->build()];
        $document = (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'articles', fields: $fields),
                FakeTypeMetadata::resource(type: 'drafts', fields: $fields, operations: [OperationType::Create, OperationType::FetchOne]),
                FakeTypeMetadata::resource(type: 'comments', fields: $fields, operations: [OperationType::Create]),
                FakeTypeMetadata::resource(type: 'events', fields: $fields, operations: [OperationType::Create, OperationType::FetchCollection]),
                FakeTypeMetadata::resource(type: 'files', fields: $fields, operations: [OperationType::Create, OperationType::FetchOne], emitsSelfLink: false),
            ],
        ))->toArray();

        $cursor = $document;
        foreach (['paths', '/' . $type, 'post', 'responses', '201'] as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor);
            $cursor = $cursor[$key];
        }
        self::assertIsArray($cursor);

        return $cursor;
    }
}
