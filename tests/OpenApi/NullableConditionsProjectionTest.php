<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Keywords;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A nullable value's projected schema admits `null` whatever else it declares, as its compiled
 * validation schema does: an `enum` lists it, and a keyword that applies whatever the type
 * and that `null` could fail moves beside a `null` branch.
 */
#[CoversClass(SchemaProjector::class)]
final class NullableConditionsProjectionTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldInterface, mixed, mixed}>
     */
    public static function nullableValues(): iterable
    {
        yield 'enum' => [Str::make('value')->in(['a', 'b'])->nullable()->build(), 'a', 'c'];
        yield 'integer enum' => [Integer::make('value')->in([1, 2])->nullable()->build(), 2, 3];
        yield 'shape oneOf' => [
            Str::make('value')->constrain(Shape::oneOf(Schema::create()->withMaxLength(2), Schema::create()->withMinLength(5)))->nullable()->build(),
            'ab',
            'abc',
        ];
        yield 'shape oneOf over enums' => [
            Str::make('value')->constrain(Shape::oneOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->nullable()->build(),
            'b',
            'c',
        ];
        yield 'discriminated shape oneOf' => [
            ArrayHash::make('value')->constrain(Shape::oneOf(
                Schema::create()->withRequired(['email']),
                Schema::create()->withRequired(['phone']),
            )->discriminator('kind'))->nullable()->build(),
            ['email' => 'a'],
            ['email' => 'a', 'phone' => 'b'],
        ];
        yield 'shape anyOf' => [
            Str::make('value')->constrain(Shape::anyOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->nullable()->build(),
            'a',
            'c',
        ];
        yield 'shape allOf' => [
            Str::make('value')->constrain(Shape::allOf(Schema::create()->withEnum(['a', 'b']), Schema::create()->withEnum(['b', 'c'])))->nullable()->build(),
            'b',
            'a',
        ];
        yield 'atLeastOneOf' => [Str::make('value')->atLeastOneOf(new In(['none']), new In(['all']))->nullable()->build(), 'all', 'some'];
        yield 'atLeastOneOf beside a shape' => [
            Str::make('value')
                ->atLeastOneOf(new In(['a', 'b']), new In(['c']))
                ->constrain(Shape::oneOf(Schema::create()->withEnum(['b', 'c']), Schema::create()->withEnum(['a'])))
                ->nullable()->build(),
            'c',
            'd',
        ];
        yield 'atLeastOneOf beside a not' => [
            Str::make('value')->atLeastOneOf(new MinLength(5), new In(['x']))->constrain(new Keywords(['not' => ['maxLength' => 5]]))->nullable()->build(),
            'abcdef',
            'abcde',
        ];
        yield 'not' => [Str::make('value')->constrain(new Keywords(['not' => ['minLength' => 3]]))->nullable()->build(), 'ab', 'abc'];
        yield 'notIn' => [Str::make('value')->notIn(['x'])->nullable()->build(), 'y', 'x'];
        yield 'const' => [Str::make('value')->constrain(new Keywords(['const' => 'fixed']))->nullable()->build(), 'fixed', 'other'];
        yield 'repeated pattern' => [Str::make('value')->pattern('^a')->pattern('b$')->nullable()->build(), 'ab', 'ba'];
        yield 'discriminated one-of' => [
            OneOf::make('value')->nullable()->discriminator('kind')
                ->variant('heading', Str::make('text')->required()->build())
                ->variant('image', Str::make('src')->build())->build(),
            ['kind' => 'image', 'src' => 'a.png'],
            ['kind' => 'video'],
        ];
        yield 'undiscriminated one-of' => [
            OneOf::make('value')->nullable()
                ->variant('circle', Integer::make('radius')->required()->build())
                ->variant('rectangle', Integer::make('width')->required()->build(), Integer::make('height')->required()->build())
                ->build(),
            ['radius' => 1],
            ['radius' => 'wide'],
        ];
    }

    #[Test]
    #[DataProvider('nullableValues')]
    public function aNullableValueAcceptsNullAndStillChecksAValue(FieldInterface $field, mixed $valid, mixed $invalid): void
    {
        foreach (RepresentationContext::cases() as $context) {
            $schema = $this->schema($field, $context);

            self::assertTrue(self::validates($schema, null), $context->name . ' refuses null');
            self::assertTrue(self::validates($schema, $valid), $context->name . ' refuses a valid value');
            self::assertFalse(self::validates($schema, $invalid), $context->name . ' accepts an invalid value');
        }
    }

    #[Test]
    public function theKeywordsThatCouldRefuseNullMoveBesideANullBranch(): void
    {
        $field = Str::make('value')
            ->atLeastOneOf(new In(['a', 'b']), new In(['c']))
            ->constrain(Shape::oneOf(Schema::create()->withEnum(['b', 'c']), Schema::create()->withEnum(['a']))->discriminator('kind'))
            ->nullable()->build();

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
        ], $this->project($field));
    }

    #[Test]
    public function aOneOfThatNullCouldMatchMovesBesideANullBranchWithItsDiscriminator(): void
    {
        $field = ArrayHash::make('value')->constrain(Shape::oneOf(
            Schema::create()->withRequired(['email']),
            Schema::create()->withRequired(['phone']),
        )->discriminator('kind'))->nullable()->build();

        self::assertSame([
            'type' => ['object', 'null'],
            'additionalProperties' => [],
            'anyOf' => [
                ['type' => 'null'],
                ['oneOf' => [['required' => ['email']], ['required' => ['phone']]], 'discriminator' => ['propertyName' => 'kind']],
            ],
        ], $this->project($field));
    }

    #[Test]
    public function aNotOrConstMovesBesideANullBranch(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['type' => 'null'], ['not' => ['minLength' => 3]]]],
            $this->project(Str::make('value')->constrain(new Keywords(['not' => ['minLength' => 3]]))->nullable()->build()),
        );
        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['type' => 'null'], ['const' => 'fixed']]],
            $this->project(Str::make('value')->constrain(new Keywords(['const' => 'fixed']))->nullable()->build()),
        );
    }

    #[Test]
    public function keywordsThatPassNullStayInPlace(): void
    {
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['a', null]], $this->project(Str::make('value')->in(['a'])->nullable()->build()));
        self::assertSame(['type' => ['string', 'null'], 'not' => ['enum' => ['x']]], $this->project(Str::make('value')->notIn(['x'])->nullable()->build()));
        self::assertSame(
            ['type' => ['string', 'null'], 'pattern' => '^a', 'allOf' => [['pattern' => 'b$']]],
            $this->project(Str::make('value')->pattern('^a')->pattern('b$')->nullable()->build()),
        );
        self::assertSame(
            ['type' => ['string', 'null'], 'const' => null],
            $this->project(Str::make('value')->constrain(new Keywords(['const' => null]))->nullable()->build()),
        );
    }

    #[Test]
    public function alternativesThatEachRefuseNullGainANullBranch(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'oneOf' => [['enum' => ['a']], ['enum' => ['b']], ['type' => 'null']]],
            $this->project(Str::make('value')->constrain(Shape::oneOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->nullable()->build()),
        );
        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['minLength' => 5], ['enum' => ['x']], ['type' => 'null']]],
            $this->project(Str::make('value')->atLeastOneOf(new MinLength(5), new In(['x']))->nullable()->build()),
        );
    }

    #[Test]
    public function aNullableEnumReferenceIsAnAnyOfOfTheReferenceAndNull(): void
    {
        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['$ref' => '#/components/schemas/Status'], ['type' => 'null']]],
            $this->project(Str::make('value')->enum(Status::class)->nullable()->build()),
        );
    }

    #[Test]
    public function aNullableDiscriminatedOneOfKeepsItsDiscriminatorBesideTheNullBranch(): void
    {
        $schema = $this->project(OneOf::make('value')->nullable()->discriminator('kind')
            ->variant('heading', Str::make('text')->required()->build())
            ->variant('image', Str::make('src')->build())->build());

        self::assertSame(['oneOf', 'discriminator'], \array_keys($schema));
        self::assertSame(['propertyName' => 'kind'], $schema['discriminator']);
        self::assertIsArray($schema['oneOf']);
        self::assertCount(3, $schema['oneOf']);
        self::assertSame(['type' => 'null'], $schema['oneOf'][2]);
    }

    #[Test]
    public function aValueThatIsNotNullableIsUnchanged(): void
    {
        self::assertSame(
            ['type' => 'string', 'minLength' => 1, 'oneOf' => [['maxLength' => 2], ['minLength' => 5]]],
            $this->project(Str::make('value')->required()->constrain(Shape::oneOf(Schema::create()->withMaxLength(2), Schema::create()->withMinLength(5)))->build(), RepresentationContext::Create),
        );
    }

    private function schema(FieldInterface $field, RepresentationContext $context): Schema
    {
        $properties = (new SchemaProjector())->projectAttributes([$field], $context, new EnumComponentCollector())->get('properties');
        self::assertIsArray($properties);
        $schema = $properties[$field->name()] ?? null;
        self::assertInstanceOf(Schema::class, $schema);

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function project(FieldInterface $field, RepresentationContext $context = RepresentationContext::Update): array
    {
        $schema = \json_decode(\json_encode($this->schema($field, $context)->toJson(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        /** @var array<string, mixed> */
        return $schema;
    }

    private static function validates(Schema $schema, mixed $value): bool
    {
        return (new Validator())->validate(\json_decode(\json_encode($value, \JSON_THROW_ON_ERROR)), $schema->toJson())->isValid();
    }
}
