<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Exception\RequestBodyInvalidJsonApi;
use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\NotIn;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\ArrayListBuilder;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Internal\MergedConstraints;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Visibility;
use haddowg\JsonApi\Validation\DocumentValidator;
use haddowg\JsonApi\Validation\SchemaCompiler;
use haddowg\JsonApi\Validation\VendoredSchemaProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every `each()` that applies to a write adds to the list's `items`, in the OpenAPI
 * document and the compiled validation schema alike, and the first backed enum among them
 * is the one both the schema references and a write hydrates. A second `notIn()`,
 * `atLeastOneOf()` or `Shape` likewise keeps the first one holding.
 */
#[CoversClass(SchemaProjector::class)]
#[CoversClass(SchemaCompiler::class)]
#[CoversClass(MergedConstraints::class)]
#[CoversClass(Schema::class)]
#[CoversClass(ArrayList::class)]
#[CoversClass(ArrayListBuilder::class)]
#[CoversClass(NotIn::class)]
#[CoversClass(Shape::class)]
final class RepeatedEachProjectionTest extends TestCase
{
    private const array VISIBILITY_PUBLISHED = ['type' => 'string', 'enum' => ['published'], 'allOf' => [['$ref' => '#/components/schemas/Visibility']]];

    #[Test]
    public function twoEnumEachesDocumentAndValidateTheSharedValuesOfTheFirstEnum(): void
    {
        $field = ArrayList::make('tags')
            ->each(new In(['published', 'hidden'], enumClass: Visibility::class))
            ->each(new In(['draft', 'published', 'archived'], enumClass: Status::class))
            ->build();

        foreach (RepresentationContext::cases() as $context) {
            self::assertSame(self::VISIBILITY_PUBLISHED, $this->items($field, $context), $context->name);
        }
        foreach ([true, false] as $creating) {
            self::assertSame(['enum' => ['published']], $this->compiledItems($field, $creating));
            self::assertSame(['tags' => [Visibility::Published]], $this->hydrate($field, ['published'], $creating));
            $this->assertValid($field, ['published'], $creating);
            $this->assertInvalid($field, ['hidden'], $creating);
            $this->assertInvalid($field, ['draft'], $creating);
        }
    }

    #[Test]
    public function theFirstEnumDeclaredOwnsTheItemsInEitherOrder(): void
    {
        $field = ArrayList::make('tags')
            ->each(new In(['draft', 'published', 'archived'], enumClass: Status::class))
            ->each(new In(['published', 'hidden'], enumClass: Visibility::class))
            ->build();

        self::assertSame(
            ['type' => 'string', 'enum' => ['published'], 'allOf' => [['$ref' => '#/components/schemas/Status']]],
            $this->items($field, RepresentationContext::Create),
        );
        self::assertSame(['tags' => [Status::Published]], $this->hydrate($field, ['published'], true));
    }

    #[Test]
    public function aScopedEachNarrowsOnlyItsWrite(): void
    {
        $field = ArrayList::make('tags')
            ->each(new In(['published', 'hidden'], enumClass: Visibility::class))
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['draft', 'published'], enumClass: Status::class)))
            ->build();

        $whole = ['type' => 'string', 'allOf' => [['$ref' => '#/components/schemas/Visibility']]];
        self::assertSame($whole, $this->items($field, RepresentationContext::Read));
        self::assertSame($whole, $this->items($field, RepresentationContext::Create));
        self::assertSame(self::VISIBILITY_PUBLISHED, $this->items($field, RepresentationContext::Update));

        self::assertSame(['enum' => ['published', 'hidden']], $this->compiledItems($field, true));
        self::assertSame(['enum' => ['published']], $this->compiledItems($field, false));
        $this->assertValid($field, ['hidden'], true);
        $this->assertInvalid($field, ['hidden'], false);

        self::assertSame(['tags' => [Visibility::Hidden]], $this->hydrate($field, ['hidden'], true));
        self::assertSame(['tags' => [Visibility::Published]], $this->hydrate($field, ['published'], false));
    }

    #[Test]
    public function anEachInsideSequentiallyJoinsTheOthersOnTheListsElementType(): void
    {
        $field = ArrayList::make('codes')->of('integer')
            ->sequentially(new Each([new In([1, 2, 3])]))
            ->each(new In([2, 3, 4]))
            ->build();

        self::assertSame(['type' => 'integer', 'enum' => [2, 3]], $this->items($field, RepresentationContext::Create));
        self::assertSame(['enum' => [2, 3]], $this->compiledItems($field, true));
        $this->assertValid($field, [2, 3], true);
        $this->assertInvalid($field, [1], true);
        $this->assertInvalid($field, [4], true);
    }

    #[Test]
    public function keywordsFromEveryEachMerge(): void
    {
        $field = ArrayList::make('words')
            ->each(new MinLength(2))
            ->each(new MaxLength(4), new NotIn(['nope']))
            ->build();

        self::assertSame(
            ['type' => 'string', 'minLength' => 2, 'maxLength' => 4, 'not' => ['enum' => ['nope']]],
            $this->items($field, RepresentationContext::Create),
        );
        self::assertSame(['minLength' => 2, 'maxLength' => 4, 'not' => ['enum' => ['nope']]], $this->compiledItems($field, true));
        $this->assertValid($field, ['ab'], true);
        $this->assertInvalid($field, ['a'], true);
        $this->assertInvalid($field, ['abcde'], true);
    }

    #[Test]
    public function aStructuredListRefusesAnEachInsideSequentially(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ArrayList "steps" has structured elements, so it cannot take each() item constraints');

        ArrayList::make('steps')->of(Obj::make('step')->fields(Str::make('label')))->sequentially(new Each([new MinLength(1)]))->build();
    }

    #[Test]
    public function aListOfUnionsRefusesAnEachInsideSequentially(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ArrayList "values" has Union elements, so it cannot take each() item constraints');

        ArrayList::make('values')->of(Union::of(Str::make(), ArrayList::make()))->sequentially(new Each([new MinLength(1)]))->build();
    }

    #[Test]
    public function aSecondNotInAddsItsValues(): void
    {
        $field = Str::make('word')->notIn(['a', 'b'])->notIn(['b', 'c'])->build();

        self::assertSame(['type' => 'string', 'not' => ['enum' => ['a', 'b', 'c']]], $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', 'not' => ['enum' => ['a', 'b', 'c']]], $this->compiled($field, true));
        $this->assertInvalid($field, 'a', true);
        $this->assertInvalid($field, 'c', true);
    }

    #[Test]
    public function aSecondAtLeastOneOfJoinsAllOf(): void
    {
        $field = Str::make('code')
            ->atLeastOneOf(new MinLength(5), new In(['x']))
            ->atLeastOneOf(new MaxLength(1), new In(['yyyyy']))
            ->build();

        $first = ['anyOf' => [['minLength' => 5], ['enum' => ['x']]]];
        $second = ['anyOf' => [['maxLength' => 1], ['enum' => ['yyyyy']]]];
        self::assertSame(['type' => 'string', 'allOf' => [$second], ...$first], $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', ...$first, 'allOf' => [$second]], $this->compiled($field, true));
        $this->assertValid($field, 'x', true);
        $this->assertValid($field, 'yyyyy', true);
        $this->assertInvalid($field, 'zzzzz', true);
    }

    #[Test]
    public function aSecondShapeJoinsAllOf(): void
    {
        $field = Str::make('code')
            ->constrain(Shape::anyOf(Schema::create()->withMinLength(3), Schema::create()->withEnum(['x'])))
            ->constrain(Shape::anyOf(Schema::create()->withMaxLength(4)))
            ->build();

        self::assertSame(
            ['type' => 'string', 'allOf' => [['anyOf' => [['maxLength' => 4]]]], 'anyOf' => [['minLength' => 3], ['enum' => ['x']]]],
            $this->project($field, RepresentationContext::Create),
        );
        $this->assertValid($field, 'abcd', true);
        $this->assertInvalid($field, 'abcde', true);
    }

    #[Test]
    public function aNullableFieldWithTwoCombinatorsAdmitsNullAroundBoth(): void
    {
        $field = Str::make('code')->nullable()
            ->atLeastOneOf(new MinLength(5), new In(['x']))
            ->atLeastOneOf(new MaxLength(1), new In(['yyyyy']))
            ->build();

        self::assertSame(
            [
                'type' => ['string', 'null'],
                'anyOf' => [
                    ['type' => 'null'],
                    [
                        'allOf' => [['anyOf' => [['maxLength' => 1], ['enum' => ['yyyyy']]]]],
                        'anyOf' => [['minLength' => 5], ['enum' => ['x']]],
                    ],
                ],
            ],
            $this->project($field, RepresentationContext::Create),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function items(FieldInterface $field, RepresentationContext $context): array
    {
        $items = $this->project($field, $context)['items'] ?? null;
        self::assertIsArray($items);

        return $items;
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
    private function compiledItems(FieldInterface $field, bool $creating): array
    {
        $items = $this->compiled($field, $creating)['items'] ?? null;
        self::assertIsArray($items);

        return $items;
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

    private function hydrate(FieldInterface $field, mixed $value, bool $creating): mixed
    {
        \assert($field instanceof AbstractFieldValue);

        return $field->hydrate([], $value, [], new StubJsonApiRequest(), $creating);
    }
}
