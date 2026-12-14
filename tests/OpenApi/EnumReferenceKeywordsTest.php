<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Priority;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A keyword a constraint sets stays beside a hoisted enum reference whether it was
 * declared before or after the `In`, and the component stays the whole enum.
 */
#[CoversClass(SchemaProjector::class)]
final class EnumReferenceKeywordsTest extends TestCase
{
    private const string STATUS = '#/components/schemas/Status';

    private const string PRIORITY = '#/components/schemas/Priority';

    /**
     * Each pair declares the same constraints with the `In` first and last, and the
     * schema both project to on a create.
     *
     * @return iterable<string, array{FieldInterface, FieldInterface, array<string, mixed>}>
     */
    public static function eitherOrder(): iterable
    {
        yield 'string length on a subset' => [
            Str::make('status')->minLength(2)->in([Status::Draft, Status::Published])->build(),
            Str::make('status')->in([Status::Draft, Status::Published])->minLength(2)->build(),
            ['type' => 'string', 'enum' => ['draft', 'published'], 'minLength' => 2, 'allOf' => [['$ref' => self::STATUS]]],
        ];
        yield 'length and pattern on the whole enum' => [
            Str::make('status')->maxLength(9)->pattern('^[a-z]+$')->enum(Status::class)->build(),
            Str::make('status')->enum(Status::class)->maxLength(9)->pattern('^[a-z]+$')->build(),
            ['type' => 'string', 'maxLength' => 9, 'pattern' => '^[a-z]+$', 'allOf' => [['$ref' => self::STATUS]]],
        ];
        yield 'required int-backed bounds' => [
            Integer::make('priority')->required()->guaranteed()->min(1)->max(2)->enum(Priority::class)->build(),
            Integer::make('priority')->required()->guaranteed()->enum(Priority::class)->min(1)->max(2)->build(),
            ['type' => 'integer', 'minimum' => 1, 'maximum' => 2, 'allOf' => [['$ref' => self::PRIORITY]]],
        ];
        yield 'exclusive bound and multiple' => [
            Integer::make('priority')->exclusiveMin(0)->multipleOf(1)->in([Priority::High])->build(),
            Integer::make('priority')->in([Priority::High])->exclusiveMin(0)->multipleOf(1)->build(),
            ['type' => 'integer', 'enum' => [2], 'exclusiveMinimum' => 0, 'multipleOf' => 1, 'allOf' => [['$ref' => self::PRIORITY]]],
        ];
        yield 'a denied value' => [
            Str::make('status')->notIn(['archived'])->enum(Status::class)->build(),
            Str::make('status')->enum(Status::class)->notIn(['archived'])->build(),
            ['type' => 'string', 'allOf' => [['$ref' => self::STATUS]], 'not' => ['enum' => ['archived']]],
        ];
        yield 'description, example and deprecation' => [
            Str::make('status')->describedAs('Where it is.')->example('draft')->deprecated()->minLength(2)->enum(Status::class)->build(),
            Str::make('status')->enum(Status::class)->minLength(2)->describedAs('Where it is.')->example('draft')->deprecated()->build(),
            ['type' => 'string', 'description' => 'Where it is.', 'deprecated' => true, 'minLength' => 2, 'allOf' => [['$ref' => self::STATUS]], 'examples' => ['draft']],
        ];
        yield 'a nullable use keeps the keyword on the inner reference' => [
            Str::make('status')->nullable()->minLength(2)->enum(Status::class)->build(),
            Str::make('status')->nullable()->enum(Status::class)->minLength(2)->build(),
            ['type' => ['string', 'null'], 'anyOf' => [['$ref' => self::STATUS, 'minLength' => 2], ['type' => 'null']]],
        ];
        yield 'a scoped keyword before a scoped subset' => [
            Str::make('status')->enum(Status::class)->onCreate(static fn(StrBuilder $field): StrBuilder => $field->minLength(5)->in([Status::Published, Status::Archived]))->build(),
            Str::make('status')->onCreate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Published, Status::Archived])->minLength(5))->enum(Status::class)->build(),
            ['type' => 'string', 'enum' => ['published', 'archived'], 'minLength' => 5, 'allOf' => [['$ref' => self::STATUS]]],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('eitherOrder')]
    public function aKeywordSurvivesBesideTheReferenceInEitherOrder(FieldInterface $before, FieldInterface $after, array $expected): void
    {
        foreach ([$before, $after] as $field) {
            $collector = new EnumComponentCollector();
            self::assertSame($expected, $this->project($field, $collector));
            foreach ($collector->components() as $component) {
                self::assertArrayNotHasKey('minLength', $component->toArray());
                self::assertArrayNotHasKey('minimum', $component->toArray());
            }
        }
    }

    #[Test]
    public function aReadKeepsTheKeywordBesideTheReference(): void
    {
        $field = Str::make('status')->required()->guaranteed()->minLength(2)->enum(Status::class)->build();

        self::assertSame(
            ['type' => 'string', 'minLength' => 2, 'allOf' => [['$ref' => self::STATUS]]],
            $this->project($field, new EnumComponentCollector(), RepresentationContext::Read),
        );
    }

    #[Test]
    public function aListsItemsKeepTheirKeywordBesideTheReference(): void
    {
        $field = ArrayList::make('statuses')->of('string')
            ->each(new MinLength(2), new In(['draft'], enumClass: Status::class), new MaxLength(9))
            ->build();

        self::assertSame(
            ['type' => 'string', 'enum' => ['draft'], 'minLength' => 2, 'maxLength' => 9, 'allOf' => [['$ref' => self::STATUS]]],
            $this->project($field, new EnumComponentCollector())['items'] ?? null,
        );
    }

    #[Test]
    public function aFiltersValueKeepsItsKeywordBesideTheReference(): void
    {
        $schema = (new SchemaProjector())->projectConstraints(
            [new MinLength(2), new In(['draft', 'published'], enumClass: Status::class)],
            new EnumComponentCollector(),
        );

        self::assertSame(
            ['type' => 'string', 'enum' => ['draft', 'published'], 'minLength' => 2, 'allOf' => [['$ref' => self::STATUS]]],
            $schema->toArray(),
        );
    }

    #[Test]
    public function theInlineFormKeepsTheSameKeywords(): void
    {
        $field = Str::make('status')->minLength(2)->in([Status::Draft, Status::Published])->build();

        $schema = $this->project($field, null);

        self::assertSame(['draft', 'published'], $schema['enum'] ?? null);
        self::assertSame(2, $schema['minLength'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function project(FieldInterface $field, ?EnumComponentCollector $collector, RepresentationContext $context = RepresentationContext::Create): array
    {
        $attributes = (new SchemaProjector())->projectAttributes([$field], $context, $collector)->toArray();
        $properties = $attributes['properties'] ?? null;
        self::assertIsArray($properties);
        $json = \json_encode($properties[$field->name()] ?? null, \JSON_THROW_ON_ERROR);
        $schema = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        /** @var array<string, mixed> $schema */
        return $schema;
    }
}
