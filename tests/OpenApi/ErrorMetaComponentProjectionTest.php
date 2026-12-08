<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\OpenApi\EnumDescriptionMode;
use haddowg\JsonApi\OpenApi\ErrorCatalogProjector;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationProjector;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\ArticleLocked;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ContributingServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An error descriptor's declared `meta` references the document's hoisted enum and named
 * shape components, as an attribute does.
 */
#[CoversClass(ErrorCatalogProjector::class)]
#[CoversClass(OpenApiProjector::class)]
final class ErrorMetaComponentProjectionTest extends TestCase
{
    #[Test]
    public function aBackedEnumInErrorMetaReferencesTheComponentTheAttributeDoes(): void
    {
        $schemas = $this->schemas(withAttribute: true);

        // The attribute is nullable on a read, so it unions the reference with null.
        self::assertSame(['$ref' => '#/components/schemas/Status'], $this->arrAt($schemas, 'ArticlesAttributes', 'properties', 'status', 'anyOf')[0] ?? null);
        self::assertSame(
            ['type' => 'string', 'allOf' => [['$ref' => '#/components/schemas/Status']]],
            $this->arrAt($this->meta($schemas), 'properties', 'reason'),
        );
        self::assertArrayNotHasKey('Status2', $schemas);
    }

    #[Test]
    public function aBackedEnumOnlyErrorMetaUsesIsHoistedWithTheDocumentsDescriptionMode(): void
    {
        $schemas = $this->schemas(withAttribute: false, mode: EnumDescriptionMode::Description);

        self::assertSame([['$ref' => '#/components/schemas/Status']], $this->arrAt($this->meta($schemas), 'properties', 'reason', 'allOf'));
        $component = $this->arrAt($schemas, 'Status');
        self::assertSame(['draft', 'published', 'archived'], $component['enum'] ?? null);
        self::assertArrayNotHasKey('x-enum-descriptions', $component);
        self::assertIsString($component['description'] ?? null);
    }

    #[Test]
    public function aNamedShapeInErrorMetaIsHoisted(): void
    {
        $schemas = $this->schemas(withAttribute: false);

        self::assertSame(['by'], \array_keys($this->arrAt($schemas, 'LockDetails', 'properties')));
        self::assertSame([['$ref' => '#/components/schemas/LockDetails']], $this->arrAt($this->meta($schemas), 'properties', 'lock', 'allOf'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function schemas(bool $withAttribute, EnumDescriptionMode $mode = EnumDescriptionMode::Both): array
    {
        $fields = [Id::make()->build(), Str::make('title')->build()];
        if ($withAttribute) {
            $fields[] = Str::make('status')->enum(Status::class)->build();
        }
        $server = new ContributingServerMetadata(
            new FakeServerMetadata(title: 'API', version: '1.0.0', types: [FakeTypeMetadata::resource(type: 'articles', fields: $fields)]),
            new ClassListErrorSource(ArticleLocked::class),
        );
        $schemaProjector = new SchemaProjector($mode);

        return $this->arrAt((new OpenApiProjector($schemaProjector, new OperationProjector($schemaProjector)))->project($server)->toArray(), 'components', 'schemas');
    }

    /**
     * @param array<array-key, mixed> $schemas
     *
     * @return array<array-key, mixed>
     */
    private function meta(array $schemas): array
    {
        $narrowing = $this->arrAt($schemas, 'Error409ArticleLocked', 'allOf')[1] ?? null;
        self::assertIsArray($narrowing);

        return $this->arrAt($narrowing, 'properties', 'meta');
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
