<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Validation;

use haddowg\JsonApi\Exception\RequestBodyInvalidJsonApi;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\ProvidesJsonSchema;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Validation\DocumentValidator;
use haddowg\JsonApi\Validation\SchemaCompiler;
use haddowg\JsonApi\Validation\VendoredSchemaProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A nullable value admits `null` in the compiled schema whatever else it declares: an
 * `enum` lists it, and a keyword that applies whatever the type moves beside a `null`
 * branch, so the schema accepts the `null` the server accepts.
 */
#[CoversClass(SchemaCompiler::class)]
final class SchemaCompilerNullableTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldBuilderInterface, mixed, mixed}>
     */
    public static function nullableValues(): iterable
    {
        yield 'enum' => [Str::make('value')->in(['a', 'b'])->nullable(), 'a', 'c'];
        yield 'shape oneOf' => [
            Str::make('value')->constrain(Shape::oneOf(Schema::create()->withMaxLength(2), Schema::create()->withMinLength(5)))->nullable(),
            'ab',
            'abc',
        ];
        yield 'shape oneOf over enums' => [
            Str::make('value')->constrain(Shape::oneOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->nullable(),
            'b',
            'c',
        ];
        yield 'shape anyOf' => [
            Str::make('value')->constrain(Shape::anyOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->nullable(),
            'a',
            'c',
        ];
        yield 'shape allOf' => [
            Str::make('value')->constrain(Shape::allOf(Schema::create()->withEnum(['a', 'b']), Schema::create()->withEnum(['b', 'c'])))->nullable(),
            'b',
            'a',
        ];
        yield 'atLeastOneOf' => [
            Str::make('value')->atLeastOneOf(new In(['none']), new In(['all']))->nullable(),
            'all',
            'some',
        ];
        yield 'atLeastOneOf beside a shape' => [
            Str::make('value')
                ->atLeastOneOf(new In(['a', 'b']), new In(['c']))
                ->constrain(Shape::oneOf(Schema::create()->withEnum(['b', 'c']), Schema::create()->withEnum(['a'])))
                ->nullable(),
            'c',
            'd',
        ];
        yield 'not' => [Str::make('value')->constrain(self::fragment(['not' => ['minLength' => 3]]))->nullable(), 'ab', 'abc'];
        yield 'notIn' => [Str::make('value')->notIn(['x'])->nullable(), 'y', 'x'];
        yield 'const' => [Str::make('value')->constrain(self::fragment(['const' => 'fixed']))->nullable(), 'fixed', 'other'];
        yield 'repeated pattern' => [Str::make('value')->pattern('^a')->pattern('b$')->nullable(), 'ab', 'ba'];
        yield 'integer enum' => [Integer::make('value')->in([1, 2])->nullable(), 2, 3];
    }

    #[Test]
    #[DataProvider('nullableValues')]
    public function aNullableValueAcceptsNullAndStillChecksAValue(FieldBuilderInterface $field, mixed $valid, mixed $invalid): void
    {
        $compiled = (new SchemaCompiler())->compile(self::resource($field), creating: false);

        self::validate($compiled, null);
        self::validate($compiled, $valid);

        $this->expectException(RequestBodyInvalidJsonApi::class);
        self::validate($compiled, $invalid);
    }

    #[Test]
    public function theKeywordsThatCouldRefuseNullMoveBesideANullBranch(): void
    {
        $compiled = self::attribute(Str::make('value')
            ->atLeastOneOf(new In(['a', 'b']), new In(['c']))
            ->constrain(Shape::oneOf(Schema::create()->withEnum(['b', 'c']), Schema::create()->withEnum(['a']))->discriminator('kind'))
            ->nullable());

        self::assertSame([
            'type' => ['string', 'null'],
            'anyOf' => [
                ['type' => 'null'],
                [
                    'anyOf' => [['enum' => ['a', 'b']], ['enum' => ['c']]],
                    'oneOf' => [['enum' => ['b', 'c']], ['enum' => ['a']]],
                    'discriminator' => ['propertyName' => 'kind'],
                ],
            ],
        ], $compiled);
    }

    #[Test]
    public function aRefMovesBesideANullBranch(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['type' => 'null'], ['$ref' => '#/$defs/code']]],
            self::attribute(Str::make('value')->constrain(self::fragment(['$ref' => '#/$defs/code']))->nullable()),
        );
    }

    #[Test]
    public function keywordsThatPassNullStayInPlace(): void
    {
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['a', null]], self::attribute(Str::make('value')->in(['a'])->nullable()));
        self::assertSame(['type' => ['string', 'null'], 'not' => ['enum' => ['x']]], self::attribute(Str::make('value')->notIn(['x'])->nullable()));
        self::assertSame(
            ['type' => ['string', 'null'], 'pattern' => '^a', 'allOf' => [['pattern' => 'b$']]],
            self::attribute(Str::make('value')->pattern('^a')->pattern('b$')->nullable()),
        );
    }

    #[Test]
    public function aValueThatIsNotNullableIsUnchanged(): void
    {
        self::assertSame(
            ['type' => 'string', 'anyOf' => [['enum' => ['a']], ['enum' => ['b']]]],
            self::attribute(Str::make('value')->atLeastOneOf(new In(['a']), new In(['b']))),
        );

        $compiled = (new SchemaCompiler())->compile(self::resource(Str::make('value')->in(['a'])), creating: false);
        $this->expectException(RequestBodyInvalidJsonApi::class);
        self::validate($compiled, null);
    }

    /**
     * @param array<string, mixed> $keywords
     */
    private static function fragment(array $keywords): ProvidesJsonSchema
    {
        return new readonly class ($keywords) implements ProvidesJsonSchema {
            /**
             * @param array<string, mixed> $keywords
             */
            public function __construct(private array $keywords) {}

            public function context(): Context
            {
                return new Context();
            }

            public function contribute(Schema $schema): Schema
            {
                return Schema::fromArray([...$schema->toArray(), ...$this->keywords]);
            }
        };
    }

    private static function resource(FieldBuilderInterface $field): AbstractResource
    {
        $resource = new class extends AbstractResource {
            public static string $type = 'values';

            /** @var list<FieldBuilderInterface> */
            public array $declared = [];

            public function fields(): array
            {
                return [Id::make(), ...$this->declared];
            }
        };
        $resource->declared = [$field];

        return $resource;
    }

    private static function validate(object $compiled, mixed $value): void
    {
        $body = ['data' => ['type' => 'values', 'id' => '1', 'attributes' => ['value' => $value]]];

        (new DocumentValidator(new VendoredSchemaProvider()))->validateRequest($body, [$compiled]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function attribute(FieldBuilderInterface $field): array
    {
        $compiled = (new SchemaCompiler())->compile(self::resource($field), creating: false);
        $schema = \json_decode(\json_encode($compiled, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        foreach (['properties', 'data', 'properties', 'attributes', 'properties', 'value'] as $key) {
            self::assertIsArray($schema);
            self::assertArrayHasKey($key, $schema);
            $schema = $schema[$key];
        }
        self::assertIsArray($schema);

        /** @var array<string, mixed> $schema */
        return $schema;
    }
}
