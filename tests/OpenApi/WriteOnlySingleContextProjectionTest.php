<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A write-only field read-only on one write context is in the other write's schema only.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(SchemaProjector::class)]
final class WriteOnlySingleContextProjectionTest extends TestCase
{
    #[Test]
    public function aWriteOnlyFieldReadOnlyOnOneWriteIsOnlyInTheOtherWritesSchema(): void
    {
        $schemas = $this->arrAt($this->document(), 'components', 'schemas');

        self::assertSame(['title'], \array_keys($this->arrAt($schemas, 'ArticlesAttributes', 'properties')));
        self::assertSame(['title', 'firstComment', 'gated'], \array_keys($this->arrAt($schemas, 'ArticlesCreateAttributes', 'properties')));
        self::assertSame(['title', 'correction', 'gated'], \array_keys($this->arrAt($schemas, 'ArticlesUpdateAttributes', 'properties')));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(): array
    {
        $articles = FakeTypeMetadata::resource(type: 'articles', fields: [
            Id::make()->build(),
            Str::make('title')->build(),
            Str::make('firstComment')->writeOnly()->readOnlyOnUpdate()->build(),
            Str::make('correction')->readOnlyOnCreate()->writeOnly()->build(),
            // A request-aware restriction keeps the static schema a superset.
            Str::make('gated')->writeOnly()->readOnlyOnUpdate(static fn(JsonApiRequestInterface $request): bool => true)->build(),
        ]);

        return (new OpenApiProjector())->project(new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$articles]))->toArray();
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function arrAt(array $data, string ...$keys): array
    {
        $value = $data;
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }
        self::assertIsArray($value);

        return $value;
    }
}
