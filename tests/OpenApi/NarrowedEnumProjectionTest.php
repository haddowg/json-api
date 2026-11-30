<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Priority;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A hoisted enum component lists every case whichever use reaches it first, and a use
 * allowing only some cases narrows its reference with an `enum` beside the `$ref`.
 */
#[CoversClass(SchemaProjector::class)]
#[CoversClass(EnumComponentCollector::class)]
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(GeneratorContract::class)]
final class NarrowedEnumProjectionTest extends TestCase
{
    private const string STATUS = '#/components/schemas/Status';

    private const array STATUS_REF = ['type' => 'string', 'allOf' => [['$ref' => self::STATUS]]];

    private const array WHOLE_STATUS = [
        'description' => "| Value | Description |\n| --- | --- |\n| `draft` | Not yet visible to readers |\n| `published` | Live and public |\n| `archived` |  |",
        'enum' => ['draft', 'published', 'archived'],
        'x-enum-varnames' => ['Draft', 'Published', 'Archived'],
        'x-enum-descriptions' => ['Not yet visible to readers', 'Live and public', ''],
    ];

    #[Test]
    public function theComponentIsTheWholeEnumWhicheverFieldIsProjectedFirst(): void
    {
        $subset = Str::make('subset')->in([Status::Published, Status::Draft])->build();
        $whole = Str::make('whole')->enum(Status::class)->build();

        foreach (RepresentationContext::cases() as $context) {
            [$subsetFirst, $subsetFirstComponents] = $this->projectAll([$subset, $whole], $context);
            [$wholeFirst, $wholeFirstComponents] = $this->projectAll([$whole, $subset], $context);

            self::assertSame(['Status' => self::WHOLE_STATUS], $subsetFirstComponents, $context->name);
            self::assertSame($subsetFirstComponents, $wholeFirstComponents, $context->name);
            self::assertSame($subsetFirst['subset'], $wholeFirst['subset'], $context->name);
            self::assertSame($subsetFirst['whole'], $wholeFirst['whole'], $context->name);
        }
    }

    #[Test]
    public function aSubsetNarrowsTheReferenceInDeclaredOrder(): void
    {
        $field = Str::make('status')->in([Status::Published, Status::Draft])->required()->build();

        $expected = ['type' => 'string', 'enum' => ['published', 'draft'], 'allOf' => [['$ref' => self::STATUS]]];
        self::assertSame($expected, $this->project($field, RepresentationContext::Create));
        self::assertSame($expected, $this->project($field, RepresentationContext::Update));
    }

    #[Test]
    public function aNullableSubsetKeepsItsEnumOnTheReferenceInsideTheUnion(): void
    {
        $field = Str::make('status')->in([Status::Published, Status::Draft])->nullable()->build();

        self::assertSame(
            ['type' => ['string', 'null'], 'anyOf' => [['$ref' => self::STATUS, 'enum' => ['published', 'draft']], ['type' => 'null']]],
            $this->project($field, RepresentationContext::Create),
        );
    }

    #[Test]
    public function everyCaseInAnotherOrderIsTheBareReference(): void
    {
        $collector = new EnumComponentCollector();
        $field = Str::make('status')->in([Status::Archived, Status::Draft, Status::Published])->build();

        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Create, $collector));
        self::assertSame(self::STATUS_REF, $this->project(Str::make('status')->enum(Status::class)->build(), RepresentationContext::Create, $collector));
        self::assertFalse($collector->narrowsEnums());
    }

    #[Test]
    public function anIntBackedSubsetNarrowsWithIntegers(): void
    {
        self::assertSame(
            ['type' => 'integer', 'enum' => [2], 'allOf' => [['$ref' => '#/components/schemas/Priority']]],
            $this->project(Integer::make('priority')->in([Priority::High])->build(), RepresentationContext::Create),
        );
    }

    #[Test]
    public function anUpdateOnlySubsetNarrowsOnlyTheUpdate(): void
    {
        $field = Str::make('status')->required()
            ->enum(Status::class)
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived]))
            ->build();

        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Read));
        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', 'enum' => ['archived'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update));

        self::assertSame(['status' => Status::Draft], $this->hydrate($field, 'draft', true));
        self::assertSame(['status' => Status::Archived], $this->hydrate($field, 'archived', false));
    }

    #[Test]
    public function aCreateOnlySubsetNarrowsOnlyTheCreate(): void
    {
        $field = Str::make('status')->required()
            ->enum(Status::class)
            ->onCreate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Draft]))
            ->build();

        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Read));
        self::assertSame(['type' => 'string', 'enum' => ['draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Create));
        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Update));

        self::assertSame(['status' => Status::Draft], $this->hydrate($field, 'draft', true));
        self::assertSame(['status' => Status::Published], $this->hydrate($field, 'published', false));
    }

    #[Test]
    public function aScopedSubsetDeclaredBeforeTheEnumStillNarrows(): void
    {
        $field = Str::make('status')->required()
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived, Status::Draft]))
            ->enum(Status::class)
            ->build();

        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', 'enum' => ['archived', 'draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update));
    }

    #[Test]
    public function twoSubsetsNarrowToTheValuesBothAllow(): void
    {
        $field = Str::make('status')->required()
            ->in([Status::Published, Status::Draft])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Draft, Status::Archived]))
            ->build();

        self::assertSame(['type' => 'string', 'enum' => ['published', 'draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', 'enum' => ['draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update));
    }

    #[Test]
    public function withoutACollectorTheSubsetStaysInline(): void
    {
        $field = Str::make('status')->in([Status::Published, Status::Draft])->required()->build();

        $schema = $this->project($field, RepresentationContext::Create, null);

        self::assertSame(['published', 'draft'], $schema['enum'] ?? null);
        self::assertSame(['Published', 'Draft'], $schema['x-enum-varnames'] ?? null);
        self::assertArrayNotHasKey('allOf', $schema);
    }

    /**
     * @return iterable<string, array{FieldInterface}>
     */
    public static function updateSubsetInEitherOrder(): iterable
    {
        yield 'enum first' => [Str::make('status')->required()
            ->enum(Status::class)
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived, Status::Draft]))
            ->build()];
        yield 'subset first' => [Str::make('status')->required()
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived, Status::Draft]))
            ->enum(Status::class)
            ->build()];
    }

    #[Test]
    #[DataProvider('updateSubsetInEitherOrder')]
    public function anUpdateSubsetNarrowsTheHoistedUpdateInEitherOrder(FieldInterface $field): void
    {
        self::assertSame(self::STATUS_REF, $this->project($field, RepresentationContext::Create));
        self::assertSame(['type' => 'string', 'enum' => ['archived', 'draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update));
    }

    #[Test]
    #[DataProvider('updateSubsetInEitherOrder')]
    public function anUpdateSubsetNarrowsTheInlineUpdateInEitherOrder(FieldInterface $field): void
    {
        $whole = self::WHOLE_STATUS;
        self::assertSame([
            'type' => 'string',
            'description' => $whole['description'],
            'enum' => $whole['enum'],
            'minLength' => 1,
            'x-enum-varnames' => $whole['x-enum-varnames'],
            'x-enum-descriptions' => $whole['x-enum-descriptions'],
        ], $this->project($field, RepresentationContext::Create, null));
        self::assertSame([
            'type' => 'string',
            'description' => "| Value | Description |\n| --- | --- |\n| `archived` |  |\n| `draft` | Not yet visible to readers |",
            'enum' => ['archived', 'draft'],
            'minLength' => 1,
            'x-enum-varnames' => ['Archived', 'Draft'],
            'x-enum-descriptions' => ['', 'Not yet visible to readers'],
        ], $this->project($field, RepresentationContext::Update, null));
    }

    /**
     * @return iterable<string, array{FieldInterface}>
     */
    public static function twoSubsetsInEitherOrder(): iterable
    {
        yield 'wider first' => [Str::make('status')->required()
            ->in([Status::Published, Status::Draft])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Draft, Status::Archived]))
            ->build()];
        yield 'update first' => [Str::make('status')->required()
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Draft, Status::Archived]))
            ->in([Status::Published, Status::Draft])
            ->build()];
    }

    #[Test]
    #[DataProvider('twoSubsetsInEitherOrder')]
    public function twoSubsetsAgreeInlineAndHoistedInEitherOrder(FieldInterface $field): void
    {
        self::assertSame(['type' => 'string', 'enum' => ['draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update));

        $inline = $this->project($field, RepresentationContext::Update, null);
        self::assertSame(['draft'], $inline['enum'] ?? null);
        self::assertSame(['Draft'], $inline['x-enum-varnames'] ?? null);
        self::assertSame(['Not yet visible to readers'], $inline['x-enum-descriptions'] ?? null);
        self::assertSame("| Value | Description |\n| --- | --- |\n| `draft` | Not yet visible to readers |", $inline['description'] ?? null);
    }

    #[Test]
    public function anInlineIntersectionDropsDescriptionsItNoLongerCarries(): void
    {
        $field = Str::make('status')->required()
            ->in([Status::Draft, Status::Archived])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived]))
            ->build();

        self::assertSame(
            ['type' => 'string', 'enum' => ['archived'], 'minLength' => 1, 'x-enum-varnames' => ['Archived']],
            $this->project($field, RepresentationContext::Update, null),
        );
    }

    #[Test]
    public function aPlainInAfterAnEnumNarrowsTheReferenceAndCountsAsNarrowing(): void
    {
        $collector = new EnumComponentCollector();
        $field = Str::make('status')->required()
            ->enum(Status::class)
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['archived', 'draft']))
            ->build();

        self::assertSame(['type' => 'string', 'enum' => ['archived', 'draft'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($field, RepresentationContext::Update, $collector));
        self::assertTrue($collector->narrowsEnums());
    }

    #[Test]
    public function twoPlainInsAllowOnlyTheValuesBothAllowInEitherOrder(): void
    {
        $wideFirst = Str::make('state')
            ->in(['queued', 'running', 'done'])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['done', 'running', 'failed']))
            ->build();
        $narrowFirst = Str::make('state')
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['done', 'running', 'failed']))
            ->in(['queued', 'running', 'done'])
            ->build();

        self::assertSame(['type' => 'string', 'enum' => ['running', 'done']], $this->project($wideFirst, RepresentationContext::Update));
        self::assertSame(['type' => 'string', 'enum' => ['done', 'running']], $this->project($narrowFirst, RepresentationContext::Update));
        self::assertSame(['type' => 'string', 'enum' => ['queued', 'running', 'done']], $this->project($narrowFirst, RepresentationContext::Create));
    }

    #[Test]
    public function aListsEachSubsetNarrowsItsItems(): void
    {
        $collector = new EnumComponentCollector();
        $subset = ArrayList::make('statuses')->of('string')->each(new In(['published'], enumClass: Status::class))->build();
        $whole = ArrayList::make('all')->of('string')->each(new In(['draft', 'published', 'archived'], enumClass: Status::class))->build();

        self::assertSame(['type' => 'string', 'enum' => ['published'], 'allOf' => [['$ref' => self::STATUS]]], $this->project($subset, RepresentationContext::Create, $collector)['items'] ?? null);
        self::assertSame(self::STATUS_REF, $this->project($whole, RepresentationContext::Create, $collector)['items'] ?? null);
        self::assertSame(['Status' => self::WHOLE_STATUS], $this->components($collector));
    }

    #[Test]
    public function aStructuredListElementsChildNarrows(): void
    {
        $collector = new EnumComponentCollector();
        $field = ArrayList::make('history')->of(Obj::make('entry')->fields(Str::make('status')->in([Status::Draft])->required()))->build();

        $items = $this->project($field, RepresentationContext::Create, $collector)['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame(['type' => 'string', 'enum' => ['draft'], 'allOf' => [['$ref' => self::STATUS]]], self::node($items, 'properties', 'status'));
        self::assertSame(['Status' => self::WHOLE_STATUS], $this->components($collector));
    }

    #[Test]
    public function anObjectChildAndAOneOfMemberNarrow(): void
    {
        $collector = new EnumComponentCollector();
        $object = Obj::make('review')->fields(Str::make('status')->in([Status::Archived])->required())->build();
        $oneOf = OneOf::make('block')->discriminator('kind')->variant('note', Str::make('status')->in([Status::Published])->required())->build();

        $narrowed = static fn(string $value): array => ['type' => 'string', 'enum' => [$value], 'allOf' => [['$ref' => self::STATUS]]];
        self::assertSame($narrowed('archived'), self::node($this->project($object, RepresentationContext::Create, $collector), 'properties', 'status'));
        self::assertStringContainsString(
            \json_encode($narrowed('published'), \JSON_THROW_ON_ERROR),
            \json_encode($this->project($oneOf, RepresentationContext::Create, $collector), \JSON_THROW_ON_ERROR),
        );
        self::assertSame(['Status' => self::WHOLE_STATUS], $this->components($collector));
    }

    #[Test]
    public function aFiltersSubsetNarrowsItsValueAndKeepsTheSharedComponent(): void
    {
        $document = $this->document([Where::make('status')->constrain(new In(['draft'], enumClass: Status::class))->build()]);

        $parameter = null;
        foreach (self::node($document, 'paths', '/widgets', 'get', 'parameters') as $candidate) {
            if (\is_array($candidate) && ($candidate['name'] ?? null) === 'filter[status]') {
                $parameter = $candidate;
            }
        }
        self::assertIsArray($parameter);
        self::assertSame(['type' => 'string', 'enum' => ['draft'], 'allOf' => [['$ref' => self::STATUS]]], $parameter['schema'] ?? null);
        self::assertSame(self::WHOLE_STATUS['enum'], self::node($document, 'components', 'schemas', 'Status', 'enum'));
        self::assertSame(['contract' => GeneratorContract::NARROWED_ENUMS], self::node($document, 'info', 'x-generator'));
    }

    #[Test]
    public function onlyADocumentNarrowingAnEnumCarriesTheNarrowedContract(): void
    {
        $narrowed = $this->document([], Str::make('stage')->in([Status::Draft])->build());
        $whole = $this->document([], Str::make('stage')->in([Status::Archived, Status::Published, Status::Draft])->build());

        self::assertSame(['contract' => GeneratorContract::NARROWED_ENUMS], self::node($narrowed, 'info', 'x-generator'));
        self::assertSame(['contract' => GeneratorContract::BASELINE], self::node($whole, 'info', 'x-generator'));
        self::assertSame(GeneratorContract::CONTRACT, GeneratorContract::NARROWED_ENUMS);
    }

    /**
     * @return array<string, mixed>
     */
    private function project(FieldInterface $field, RepresentationContext $context, ?EnumComponentCollector $collector = new EnumComponentCollector()): array
    {
        $schema = self::node((new SchemaProjector())->projectAttributes([$field], $context, $collector)->toArray(), 'properties', $field->name());

        /** @var array<string, mixed> */
        return self::decoded($schema);
    }

    /**
     * Each field's schema and the components, projected together into one collector.
     *
     * @param list<FieldInterface> $fields
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function projectAll(array $fields, RepresentationContext $context): array
    {
        $collector = new EnumComponentCollector();
        $attributes = (new SchemaProjector())->projectAttributes($fields, $context, $collector)->toArray();
        self::assertIsArray($attributes['properties'] ?? null);

        /** @var array<string, mixed> $properties */
        $properties = self::decoded($attributes['properties']);

        return [$properties, $this->components($collector)];
    }

    /**
     * @return array<string, mixed>
     */
    private function components(EnumComponentCollector $collector): array
    {
        /** @var array<string, mixed> */
        return self::decoded(\array_map(static fn(\haddowg\JsonApi\OpenApi\Schema $schema): array => $schema->toArray(), $collector->components()));
    }

    /**
     * @param list<FilterInterface> $filters
     *
     * @return array<string, mixed>
     */
    private function document(array $filters, ?FieldInterface $field = null): array
    {
        $server = new FakeServerMetadata(
            title: 'Widgets',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'widgets', fields: [
                    Id::make()->build(),
                    Str::make('status')->enum(Status::class)->build(),
                    ...($field === null ? [] : [$field]),
                ], filters: $filters),
            ],
        );

        /** @var array<string, mixed> */
        return self::decoded((new OpenApiProjector())->project($server)->toArray());
    }

    /**
     * The array at `$keys` below `$node`.
     *
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private static function node(array $node, string ...$keys): array
    {
        foreach ($keys as $key) {
            $node = $node[$key] ?? null;
            self::assertIsArray($node, $key);
        }

        return $node;
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private static function decoded(array $node): array
    {
        $decoded = \json_decode(\json_encode($node, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function hydrate(FieldInterface $field, mixed $value, bool $creating): mixed
    {
        \assert($field instanceof AbstractFieldValue);

        return $field->hydrate([], $value, [], new StubJsonApiRequest(), $creating);
    }
}
