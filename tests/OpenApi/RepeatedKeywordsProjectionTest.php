<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Exception\RequestBodyInvalidJsonApi;
use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Pattern;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\ArrayListBuilder;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Internal\RepeatedKeywords;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use haddowg\JsonApi\Validation\DocumentValidator;
use haddowg\JsonApi\Validation\SchemaCompiler;
use haddowg\JsonApi\Validation\VendoredSchemaProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A bound, `multipleOf` or `pattern` declared twice on one value keeps both holding, in the
 * OpenAPI document and the compiled validation schema alike: the strictest bound, the least
 * common multiple of two integer `multipleOf`s, and every other pair through `allOf`.
 */
#[CoversClass(SchemaProjector::class)]
#[CoversClass(SchemaCompiler::class)]
#[CoversClass(Schema::class)]
#[CoversClass(RepeatedKeywords::class)]
final class RepeatedKeywordsProjectionTest extends TestCase
{
    #[Test]
    public function theStrictestLengthHoldsWhicheverIsDeclaredFirst(): void
    {
        $field = Str::make('code')->minLength(5)->minLength(2)->maxLength(10)->maxLength(20)->build();

        foreach (RepresentationContext::cases() as $context) {
            self::assertSame(5, $this->project($field, $context)['minLength'], $context->name);
            self::assertSame(10, $this->project($field, $context)['maxLength'], $context->name);
        }
        self::assertSame(['type' => 'string', 'minLength' => 5, 'maxLength' => 10], $this->compiled($field, true));
        $this->assertInvalid($field, 'abcd', true);
        $this->assertInvalid($field, 'abcdefghijk', false);
        $this->assertValid($field, 'abcdefghij', false);
    }

    #[Test]
    public function theStrictestNumericBoundsHold(): void
    {
        $field = Integer::make('rank')->max(10)->max(50)->min(3)->min(1)->exclusiveMax(12)->exclusiveMax(9)->exclusiveMin(0)->exclusiveMin(2)->build();

        $bounds = ['minimum' => 3, 'maximum' => 10, 'exclusiveMinimum' => 2, 'exclusiveMaximum' => 9];
        // The projector writes keywords in its own order, the compiler in declaration order.
        self::assertEquals(['type' => 'integer', ...$bounds], $this->project($field, RepresentationContext::Create));
        self::assertEquals(['type' => 'integer', ...$bounds], $this->compiled($field, true));
        $this->assertInvalid($field, 2, true);
        $this->assertInvalid($field, 9, true);
        $this->assertValid($field, 8, true);
    }

    #[Test]
    public function twoIntegerMultiplesBecomeTheirLeastCommonMultiple(): void
    {
        $field = Integer::make('step')->multipleOf(4)->multipleOf(6)->build();

        self::assertSame(['type' => 'integer', 'multipleOf' => 12], $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'integer', 'multipleOf' => 12], $this->compiled($field, true));
        $this->assertInvalid($field, 8, true);
        $this->assertValid($field, 24, true);
    }

    #[Test]
    public function twoFractionalMultiplesBothHoldThroughAllOf(): void
    {
        $field = Decimal::make('ratio')->multipleOf(0.5)->multipleOf(0.25)->build();

        $expected = ['type' => 'number', 'multipleOf' => 0.5, 'allOf' => [['multipleOf' => 0.25]]];
        self::assertSame($expected, $this->project($field, RepresentationContext::Create));
        self::assertSame($expected, $this->compiled($field, true));
    }

    #[Test]
    public function everyPatternHolds(): void
    {
        $field = Str::make('slug')->pattern('^a')->pattern('z$')->pattern('^a')->build();

        $expected = ['type' => 'string', 'pattern' => '^a', 'allOf' => [['pattern' => 'z$']]];
        self::assertSame($expected, $this->project($field, RepresentationContext::Create));
        self::assertSame($expected, $this->compiled($field, true));
        $this->assertValid($field, 'abcz', true);
        $this->assertInvalid($field, 'abc', true);
        $this->assertInvalid($field, 'bcz', true);
    }

    #[Test]
    public function aNullableValueKeepsItsPatternsBesideTheNullType(): void
    {
        $field = Str::make('slug')->nullable()->pattern('^a')->pattern('z$')->build();

        self::assertSame(
            ['type' => ['string', 'null'], 'pattern' => '^a', 'allOf' => [['pattern' => 'z$']]],
            $this->project($field, RepresentationContext::Create),
        );
        $this->assertValid($field, null, true);
    }

    #[Test]
    public function aSecondPatternBesideAnEnumReferenceJoinsTheReferencesAllOf(): void
    {
        $field = Str::make('status')->pattern('^a')->in([Status::Draft, Status::Archived])->pattern('d$')->build();

        self::assertSame(
            ['type' => 'string', 'enum' => ['draft', 'archived'], 'pattern' => '^a', 'allOf' => [['$ref' => '#/components/schemas/Status'], ['pattern' => 'd$']]],
            $this->project($field, RepresentationContext::Create),
        );
    }

    #[Test]
    public function aScopedBoundTightensOnlyItsWrite(): void
    {
        $field = Str::make('code')->maxLength(20)
            ->onCreate(static fn(StrBuilder $field): StrBuilder => $field->maxLength(8))
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->maxLength(30)->pattern('^x'))
            ->pattern('^[a-z]')
            ->build();

        self::assertSame(['type' => ['string', 'null'], 'maxLength' => 20, 'pattern' => '^[a-z]'], $this->project($field, RepresentationContext::Read));
        self::assertSame(['type' => 'string', 'maxLength' => 8, 'pattern' => '^[a-z]'], $this->project($field, RepresentationContext::Create));
        self::assertSame(
            ['type' => 'string', 'maxLength' => 20, 'pattern' => '^x', 'allOf' => [['pattern' => '^[a-z]']]],
            $this->project($field, RepresentationContext::Update),
        );
        self::assertSame(['type' => 'string', 'maxLength' => 8, 'pattern' => '^[a-z]'], $this->compiled($field, true));
        self::assertSame(['type' => 'string', 'maxLength' => 20, 'pattern' => '^x', 'allOf' => [['pattern' => '^[a-z]']]], $this->compiled($field, false));
    }

    #[Test]
    public function listItemsAndTheListKeepTheStrictestBounds(): void
    {
        $field = ArrayList::make('words')
            ->each(new MinLength(3), new MaxLength(9), new Pattern('^a'))
            ->each(new MinLength(1), new MaxLength(4), new Pattern('b$'))
            ->minItems(2)->minItems(1)->maxItems(5)
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->maxItems(3))
            ->build();

        $items = ['type' => 'string', 'minLength' => 3, 'maxLength' => 4, 'pattern' => '^a', 'allOf' => [['pattern' => 'b$']]];
        $create = $this->project($field, RepresentationContext::Create);
        self::assertSame([2, 5, $items], [$create['minItems'], $create['maxItems'], $create['items']]);
        self::assertSame(3, $this->project($field, RepresentationContext::Update)['maxItems']);

        $compiled = $this->compiled($field, true);
        self::assertSame([2, 5], [$compiled['minItems'], $compiled['maxItems']]);
        self::assertSame(['minLength' => 3, 'maxLength' => 4, 'pattern' => '^a', 'allOf' => [['pattern' => 'b$']]], $compiled['items']);
        $this->assertInvalid($field, ['abb', 'ab'], true);
        $this->assertValid($field, ['aab', 'abbb'], true);
    }

    #[Test]
    public function aNestedChildKeepsTheStrictestBounds(): void
    {
        $field = Obj::make('review')->fields(
            Integer::make('score')->min(1)->min(3)->max(9)
                ->onUpdate(static fn(IntegerBuilder $field): IntegerBuilder => $field->max(5)),
        )->build();

        $create = $this->project($field, RepresentationContext::Create)['properties'] ?? null;
        $update = $this->project($field, RepresentationContext::Update)['properties'] ?? null;
        self::assertIsArray($create);
        self::assertIsArray($update);
        self::assertSame(['type' => 'integer', 'minimum' => 3, 'maximum' => 9], $create['score']);
        self::assertSame(['type' => 'integer', 'minimum' => 3, 'maximum' => 5], $update['score']);
    }

    /**
     * @return array<string, mixed>
     */
    private function project(FieldInterface $field, RepresentationContext $context): array
    {
        $attributes = (new SchemaProjector())->projectAttributes([$field], $context, new EnumComponentCollector())->toArray();
        $properties = $attributes['properties'] ?? null;
        self::assertIsArray($properties);
        $schema = \json_decode(\json_encode($properties[$field->name()] ?? null, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        /** @var array<string, mixed> */
        return $schema;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function compiled(FieldInterface $field, bool $creating): array
    {
        $node = \json_decode(\json_encode((new SchemaCompiler())->compile(self::resource($field), $creating), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        foreach (['properties', 'data', 'properties', 'attributes', 'properties', $field->name()] as $key) {
            self::assertIsArray($node);
            $node = $node[$key] ?? null;
        }
        self::assertIsArray($node);

        return $node;
    }

    private function assertValid(FieldInterface $field, mixed $value, bool $creating): void
    {
        $this->validate($field, $value, $creating);
        $this->addToAssertionCount(1);
    }

    private function assertInvalid(FieldInterface $field, mixed $value, bool $creating): void
    {
        try {
            $this->validate($field, $value, $creating);
        } catch (RequestBodyInvalidJsonApi) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail(\sprintf('%s validated on %s.', \json_encode($value, \JSON_THROW_ON_ERROR), $creating ? 'create' : 'update'));
    }

    private function validate(FieldInterface $field, mixed $value, bool $creating): void
    {
        $data = ['type' => 'widgets', 'attributes' => [$field->name() => $value]];
        if (!$creating) {
            $data['id'] = '1';
        }
        (new DocumentValidator(new VendoredSchemaProvider()))->validateRequest(['data' => $data], [(new SchemaCompiler())->compile(self::resource($field), $creating)]);
    }

    private static function resource(FieldInterface $field): AbstractResource
    {
        return new class ($field) extends AbstractResource {
            public static string $type = 'widgets';

            public function __construct(private readonly FieldInterface $field) {}

            public function fields(): array
            {
                return [Id::make(), $this->field];
            }
        };
    }
}
