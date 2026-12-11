<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\UuidFormat;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A UUID narrowed to one version documents that version, so a client can see the id or value
 * the server takes.
 */
#[CoversClass(UuidFormat::class)]
#[CoversClass(SchemaProjector::class)]
final class UuidVersionProjectionTest extends TestCase
{
    private const string V7 = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-7[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$';

    /**
     * @return iterable<string, array{FieldInterface}>
     */
    public static function versioned(): iterable
    {
        yield 'an id' => [Id::make()->uuid(7)->allowClientId()->build()];
        yield 'a string' => [Str::make('ref')->uuid(7)->build()];
    }

    #[Test]
    #[DataProvider('versioned')]
    public function aVersionProjectsAPatternBesideTheFormat(FieldInterface $field): void
    {
        $schema = (new SchemaProjector())->projectField($field, creating: true)->toArray();

        self::assertSame('uuid', $schema['format'] ?? null);
        self::assertSame(self::V7, $schema['pattern'] ?? null);
    }

    #[Test]
    public function thePatternTakesTheVersionAndAnRfcVariantInEitherCase(): void
    {
        $pattern = '/' . self::V7 . '/';

        self::assertMatchesRegularExpression($pattern, '01938f3e-7b2c-7d4e-8f00-0123456789ab');
        self::assertMatchesRegularExpression($pattern, '01938F3E-7B2C-7D4E-BF00-0123456789AB');
        self::assertDoesNotMatchRegularExpression($pattern, '01938f3e-7b2c-4d4e-8f00-0123456789ab');
        self::assertDoesNotMatchRegularExpression($pattern, '01938f3e-7b2c-7d4e-cf00-0123456789ab');
    }

    #[Test]
    public function anyVersionKeepsTheFormatAlone(): void
    {
        $schema = (new SchemaProjector())->projectField(Str::make('ref')->uuid()->build())->toArray();

        self::assertSame('uuid', $schema['format'] ?? null);
        self::assertArrayNotHasKey('pattern', $schema);
    }

    #[Test]
    public function aDeclaredPatternHoldsBesideTheVersion(): void
    {
        $schema = (new SchemaProjector())->projectField(Str::make('ref')->uuid(7)->pattern('^0')->build())->toArray();

        self::assertSame(self::V7, $schema['pattern'] ?? null);
        self::assertSame([['pattern' => '^0']], $schema['allOf'] ?? null);
    }
}
