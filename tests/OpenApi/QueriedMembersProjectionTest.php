<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A `MorphToMany` declared with `queriedBy()` keeps an identified relation's relationship
 * endpoint, with every filter and sort it declares, while its relationship object in a
 * parent's document neither shows nor describes `data`.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
#[CoversClass(RelationFacts::class)]
final class QueriedMembersProjectionTest extends TestCase
{
    #[Test]
    public function theRelationshipEndpointTakesTheDeclaredFiltersSortsAndPage(): void
    {
        $operation = $this->arrAt($this->document(queried: true), 'paths', '/articles/{id}/relationships/options', 'get');

        $names = [];
        foreach ($this->arrAt($operation, 'parameters') as $parameter) {
            self::assertIsArray($parameter);
            $names[] = $parameter['name'] ?? null;
        }

        self::assertSame(['filter[search]', 'sort', 'page'], $names);
    }

    #[Test]
    public function theRelationshipObjectDescribesNoDataAndShowsNone(): void
    {
        $document = $this->document(queried: true);
        $object = $this->arrAt($document, 'components', 'schemas', 'ArticlesOptionsRelationship');

        self::assertSame(RelationFacts::ENDPOINT_ONLY_LINKAGE, $object['description'] ?? null);
        self::assertArrayNotHasKey('examples', $object);
        self::assertArrayNotHasKey('required', $object);
        self::assertSame(
            ['links' => ['self' => ['href' => '/articles/art-1/relationships/options']]],
            $this->arrAt($document, 'paths', '/articles/{id}', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example', 'data', 'relationships', 'options'),
        );
    }

    #[Test]
    public function theLinkageItemsStillCarryThePivotMeta(): void
    {
        $document = $this->document(queried: true);

        self::assertArrayHasKey('ArticlesOptionsPivot', $this->arrAt($document, 'components', 'schemas'));
        self::assertSame(['contract' => \max(GeneratorContract::BASELINE, GeneratorContract::IDENTIFIED_PIVOTS)], $this->arrAt($document, 'info', 'x-generator'));
    }

    #[Test]
    public function onlyThePartsAboutDataDifferFromAnIdentifiedRelation(): void
    {
        $identified = $this->document(queried: false);
        $queried = $this->document(queried: true);

        self::assertEquals($this->arrAt($identified, 'paths', '/articles/{id}/relationships/options'), $this->arrAt($queried, 'paths', '/articles/{id}/relationships/options'));
        self::assertSame($this->arrAt($identified, 'components', 'schemas', 'ArticlesOptionsPivot'), $this->arrAt($queried, 'components', 'schemas', 'ArticlesOptionsPivot'));
        self::assertSame(
            $this->arrAt($identified, 'components', 'schemas', 'ArticlesOptionsRelationship', 'properties'),
            $this->arrAt($queried, 'components', 'schemas', 'ArticlesOptionsRelationship', 'properties'),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(bool $queried): array
    {
        $relation = new FakeRelationMetadata(
            'options',
            ['people', 'robots'],
            true,
            includable: false,
            relatedEndpoint: false,
            countable: true,
            pageSchema: PagePaginator::make()->describePageSchema(),
            filters: [Where::make('search')->example('north')->build()],
            sorts: [SortByField::make('label')],
            pivotFields: [Str::make('label')->readOnly()->example('Northwind Media')->build()],
            polymorphic: true,
            identifiesMembers: true,
            queried: $queried,
        );
        $person = static fn(string $type, string $id): FakeTypeMetadata => FakeTypeMetadata::resource(
            type: $type,
            fields: [Id::make()->example($id)->build(), Str::make('name')->example('Ada')->build()],
        );

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'articles', fields: [Id::make()->example('art-1')->build(), Str::make('title')->example('Hello')->build()], relations: [$relation]),
                $person('people', 'per-1'),
                $person('robots', 'bot-1'),
            ],
        ))->toArray();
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
