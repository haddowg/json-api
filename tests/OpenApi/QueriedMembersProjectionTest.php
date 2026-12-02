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
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\NamedExtensionsTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A `MorphToMany` declared with `queriedBy()` keeps an identified relation's relationship
 * endpoint, with every filter and sort it declares, while its relationship object in a
 * parent's document neither shows nor describes `data`, and its relationship read tells an
 * MCP server so with `x-mcp.parentLinkage: false`, as does its related read.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(\haddowg\JsonApi\OpenApi\OperationProjector::class)]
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

        // The relationship read's `x-mcp` says the parent never renders the data.
        $queriedPath = $this->arrAt($queried, 'paths', '/articles/{id}/relationships/options');
        $queriedGet = $this->arrAt($queriedPath, 'get');
        unset($queriedGet['x-mcp']);
        $queriedPath['get'] = $queriedGet;
        self::assertEquals($this->arrAt($identified, 'paths', '/articles/{id}/relationships/options'), $queriedPath);
        self::assertSame($this->arrAt($identified, 'components', 'schemas', 'ArticlesOptionsPivot'), $this->arrAt($queried, 'components', 'schemas', 'ArticlesOptionsPivot'));
        self::assertSame(
            $this->arrAt($identified, 'components', 'schemas', 'ArticlesOptionsRelationship', 'properties'),
            $this->arrAt($queried, 'components', 'schemas', 'ArticlesOptionsRelationship', 'properties'),
        );
    }

    #[Test]
    public function theRelationshipReadTellsAnMcpServerTheParentNeverRendersTheLinkage(): void
    {
        $document = $this->document(queried: true);

        self::assertSame(['parentLinkage' => false], $this->arrAt($document, 'paths', '/articles/{id}/relationships/options', 'get', 'x-mcp'));
        foreach (['patch', 'post', 'delete'] as $method) {
            self::assertArrayNotHasKey('x-mcp', $this->arrAt($document, 'paths', '/articles/{id}/relationships/options', $method), $method);
        }
        self::assertArrayNotHasKey('x-mcp', $this->arrAt($this->document(queried: false), 'paths', '/articles/{id}/relationships/options', 'get'));
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function declaredMcp(): iterable
    {
        yield 'a dropped tool' => [false, false];
        yield 'an object' => [['name' => 'article_options'], ['parentLinkage' => false, 'name' => 'article_options']];
        yield 'an object setting parentLinkage' => [['parentLinkage' => true, 'title' => 'Options'], ['parentLinkage' => true, 'title' => 'Options']];
    }

    #[Test]
    #[DataProvider('declaredMcp')]
    public function aDeclaredXMcpMergesWithTheParentLinkage(mixed $declared, mixed $emitted): void
    {
        $document = $this->document(queried: true, named: ['fetchRelationship.options' => ['x-mcp' => $declared]]);

        self::assertSame($emitted, $this->arrAt($document, 'paths', '/articles/{id}/relationships/options', 'get')['x-mcp'] ?? null);
    }

    #[Test]
    public function aRelationExposingOnlyItsRelatedEndpointCarriesTheMarkerThere(): void
    {
        $document = $this->document(queried: true, relatedEndpoint: true, relationshipEndpoint: false);

        self::assertArrayNotHasKey('/articles/{id}/relationships/options', $this->arrAt($document, 'paths'));
        self::assertSame(['parentLinkage' => false], $this->arrAt($document, 'paths', '/articles/{id}/options', 'get', 'x-mcp'));
    }

    #[Test]
    public function bothReadsCarryTheMarkerWhenBothAreExposed(): void
    {
        $document = $this->document(queried: true, relatedEndpoint: true);

        self::assertSame(['parentLinkage' => false], $this->arrAt($document, 'paths', '/articles/{id}/relationships/options', 'get', 'x-mcp'));
        self::assertSame(['parentLinkage' => false], $this->arrAt($document, 'paths', '/articles/{id}/options', 'get', 'x-mcp'));
        self::assertArrayNotHasKey('x-mcp', $this->arrAt($this->document(queried: false, relatedEndpoint: true), 'paths', '/articles/{id}/options', 'get'));
    }

    #[Test]
    #[DataProvider('declaredMcp')]
    public function aDeclaredXMcpOnTheRelatedReadMergesTheSameWay(mixed $declared, mixed $emitted): void
    {
        $document = $this->document(queried: true, named: ['fetchRelated.options' => ['x-mcp' => $declared]], relatedEndpoint: true, relationshipEndpoint: false);

        self::assertSame($emitted, $this->arrAt($document, 'paths', '/articles/{id}/options', 'get')['x-mcp'] ?? null);
    }

    /**
     * @param array<string, array<string, mixed>> $named extensions declared by operation name
     *
     * @return array<array-key, mixed>
     */
    private function document(bool $queried, array $named = [], bool $relatedEndpoint = false, bool $relationshipEndpoint = true): array
    {
        $relation = new FakeRelationMetadata(
            'options',
            ['people', 'robots'],
            true,
            includable: false,
            relatedEndpoint: $relatedEndpoint,
            relationshipEndpoint: $relationshipEndpoint,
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

        $articles = FakeTypeMetadata::resource(type: 'articles', fields: [Id::make()->example('art-1')->build(), Str::make('title')->example('Hello')->build()], relations: [$relation]);

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                $named === [] ? $articles : new NamedExtensionsTypeMetadata($articles, $named),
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
