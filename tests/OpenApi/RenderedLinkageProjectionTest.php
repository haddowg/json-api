<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\WriteOnlyRelationMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A to-many's relationship object requires `data` when a parent's document renders the
 * linkage every time it renders the relationship, and only then.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RelationFacts::class)]
#[CoversClass(GeneratorContract::class)]
final class RenderedLinkageProjectionTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldInterface, RelationMetadataInterface, bool, bool}>
     */
    public static function relations(): iterable
    {
        $toMany = new FakeRelationMetadata('members', ['people'], true);
        $identified = FakeRelationMetadata::identifiedMorphToMany('members', ['people', 'robots']);

        yield 'withData() to-many' => [HasMany::make('members', 'people')->withData()->build(), $toMany, false, true];
        yield 'withData() to-many a caller can be refused' => [HasMany::make('members', 'people')->withData()->build(), $toMany, true, false];
        yield 'lazy to-many' => [HasMany::make('members', 'people')->build(), $toMany, false, false];
        yield 'lazy to-many without links' => [HasMany::make('members', 'people')->withoutLinks()->build(), $toMany, true, true];
        yield 'identifiedBy() MorphToMany' => [MorphToMany::make('members', ['people', 'robots'])->identifiedBy(static fn(): array => [])->build(), $identified, false, true];
        yield 'identifiedByRows() MorphToMany' => [MorphToMany::make('members', ['people', 'robots'])->through(\stdClass::class)->identifiedByRows('owner', 'type', 'id')->build(), $identified, false, true];
        yield 'identified MorphToMany a caller can be refused' => [MorphToMany::make('members', ['people', 'robots'])->identifiedBy(static fn(): array => [])->build(), $identified, true, false];
        yield 'queriedBy() MorphToMany' => [
            MorphToMany::make('members', ['people', 'robots'])->queriedBy(static fn(): CollectionResult => new CollectionResult([]))->build(),
            new FakeRelationMetadata('members', ['people', 'robots'], true, includable: false, polymorphic: true, identifiesMembers: true, queried: true),
            false,
            false,
        ];
        yield 'write-only withData() to-many' => [HasMany::make('members', 'people')->withData()->build(), new WriteOnlyRelationMetadata($toMany), false, false];
        yield 'eager to-one' => [BelongsTo::make('members', 'people')->build(), new FakeRelationMetadata('members', ['people'], false), false, false];
    }

    #[Test]
    #[DataProvider('relations')]
    public function theRelationshipObjectRequiresDataOnlyWhenItAlwaysRendersIt(FieldInterface $field, RelationMetadataInterface $relation, bool $withheld, bool $required): void
    {
        $document = $this->document([$field], $relation, $withheld);
        $object = $this->arrAt($document, 'components', 'schemas', 'ArticlesMembersRelationship');

        if ($required) {
            self::assertSame(['data'], $object['required'] ?? null);
            self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::RENDERED_LINKAGE)], $this->arrAt($document, 'info', 'x-generator'));
        } else {
            self::assertArrayNotHasKey('required', $object);
            self::assertSame(['contract' => GeneratorContract::BASELINE], $this->arrAt($document, 'info', 'x-generator'));
        }
    }

    #[Test]
    public function aPagedRelationshipObjectRequiringDataDescribesItsDataAsAlwaysThere(): void
    {
        $paged = static fn(): FakeRelationMetadata => new FakeRelationMetadata('members', ['people'], true, pageSchema: PagePaginator::make()->describePageSchema());

        $required = $this->arrAt($this->document([HasMany::make('members', 'people')->withData()->build()], $paged(), false), 'components', 'schemas', 'ArticlesMembersRelationship');
        $optional = $this->arrAt($this->document([HasMany::make('members', 'people')->build()], $paged(), false), 'components', 'schemas', 'ArticlesMembersRelationship');

        self::assertSame(RelationFacts::RENDERED_FIRST_PAGE_LINKAGE, $required['description'] ?? null);
        self::assertSame(RelationFacts::FIRST_PAGE_LINKAGE, $optional['description'] ?? null);
    }

    #[Test]
    public function aRelationWithNoDefinitionAmongTheFieldsRequiresNothing(): void
    {
        $document = $this->document([], new FakeRelationMetadata('members', ['people'], true), false);

        self::assertArrayNotHasKey('required', $this->arrAt($document, 'components', 'schemas', 'ArticlesMembersRelationship'));
    }

    #[Test]
    public function theWithholdingFactIsAskedAboutTheOwningTypeAndRelation(): void
    {
        $asked = [];
        $this->document([HasMany::make('members', 'people')->withData()->build()], new FakeRelationMetadata('members', ['people'], true), static function (TypeMetadataInterface $type, RelationMetadataInterface $relation) use (&$asked): bool {
            $asked[] = $type->type() . '.' . $relation->name();

            return false;
        });

        self::assertContains('articles.members', $asked);
    }

    /**
     * @param list<FieldInterface>                                                        $fields
     * @param bool|(\Closure(TypeMetadataInterface, RelationMetadataInterface): bool) $withheld
     *
     * @return array<array-key, mixed>
     */
    private function document(array $fields, RelationMetadataInterface $relation, bool|\Closure $withheld): array
    {
        $type = static fn(string $name): FakeTypeMetadata => FakeTypeMetadata::resource(type: $name, fields: [Id::make()->build(), Str::make('name')->build()]);

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'articles', fields: [Id::make()->build(), ...$fields], relations: [$relation]),
                $type('people'),
                $type('robots'),
            ],
            canWithholdRelationData: $withheld instanceof \Closure ? $withheld : static fn(): bool => $withheld,
        ))->toArray();
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private function arrAt(array $node, string ...$path): array
    {
        foreach ($path as $segment) {
            self::assertIsArray($node);
            self::assertArrayHasKey($segment, $node);
            $node = $node[$segment];
        }
        self::assertIsArray($node);

        return $node;
    }
}
