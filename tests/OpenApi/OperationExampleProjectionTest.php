<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\Exception\CoreErrorSource;
use haddowg\JsonApi\Exception\ErrorCatalog;
use haddowg\JsonApi\OpenApi\ExampleDocumentBuilder;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\LinkSchemaProjector;
use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\MissingExample;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationExampleProjector;
use haddowg\JsonApi\OpenApi\Paths;
use haddowg\JsonApi\OpenApi\Projection;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\OffsetPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Url;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ContributingServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeActionMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\LinkDeclaringServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\QuotaParameterRejected;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OperationExampleProjector::class)]
#[CoversClass(ExampleDocumentBuilder::class)]
#[CoversClass(MissingExample::class)]
#[CoversClass(Projection::class)]
final class OperationExampleProjectionTest extends TestCase
{
    #[Test]
    public function aWriteCarriesTheWritableFieldsAndAReadTheReadableOnes(): void
    {
        $document = $this->project([$this->articles()]);

        $create = self::requestExample($document, '/articles', 'post');
        self::assertSame(
            ['type' => 'articles', 'attributes' => ['title' => 'Hello', 'secret' => 'hunter2', 'summary' => 'Short']],
            self::at($create, 'data'),
            'a create sets no read-only field, sends its write-only one, and carries no id the server assigns',
        );

        $update = self::requestExample($document, '/articles/{id}', 'patch');
        self::assertSame(['type' => 'articles', 'id' => 'art-1', 'attributes' => ['title' => 'Hello', 'secret' => 'hunter2', 'summary' => 'Short']], self::at($update, 'data'));

        $read = self::responseExample($document, '/articles/{id}', 'get', '200');
        // A sparse-by-default member renders only when a fieldset names it.
        self::assertSame(['title' => 'Hello', 'views' => 10], self::at($read, 'data', 'attributes'));
        self::assertSame(['self' => ['href' => 'https://api.example.com/articles/art-1']], self::at($read, 'data', 'links'));
        self::assertSame(['self' => ['href' => 'https://api.example.com/articles/art-1']], self::at($read, 'links'));
        self::assertSame(['version' => '1.1'], self::at($read, 'jsonapi'));

        // A create answers with the created resource; its document's `self` is the URL
        // the request went to.
        $created = self::responseExample($document, '/articles', 'post', '201');
        self::assertSame(['self' => ['href' => 'https://api.example.com/articles']], self::at($created, 'links'));
    }

    #[Test]
    public function aCreateCarriesTheIdOnlyWhereAClientMaySupplyOne(): void
    {
        $fields = [Id::make()->example('p-1')->build(), Str::make('name')->example('Ada')->build()];
        $document = $this->project([
            FakeTypeMetadata::resource('optional', $fields, allowsClientId: true),
            FakeTypeMetadata::resource('mandatory', $fields, allowsClientId: true, requiresClientId: true),
        ]);

        self::assertSame('p-1', self::at(self::requestExample($document, '/optional', 'post'), 'data', 'id'));
        self::assertSame('p-1', self::at(self::requestExample($document, '/mandatory', 'post'), 'data', 'id'));
    }

    #[Test]
    public function aNestedObjectIsBuiltFromItsChildrenAndADeclaredNullStaysNull(): void
    {
        $type = FakeTypeMetadata::resource('places', [
            Id::make()->example('pl-1')->build(),
            Obj::make('address')->fields(
                Str::make('street')->example('1 Main St')->build(),
                Str::make('pin')->writeOnly()->example('1234')->build(),
                Obj::make('geo')->fields(Integer::make('lat')->example(51)->build())->build(),
            )->build(),
            Str::make('nickname')->example(null)->build(),
            Obj::make('settings')->example(['theme' => 'dark'])->fields(Str::make('theme')->build())->build(),
        ]);
        $document = $this->project([$type]);

        $read = self::responseExample($document, '/places/{id}', 'get', '200');
        self::assertSame([
            'address' => ['street' => '1 Main St', 'geo' => ['lat' => 51]],
            'nickname' => null,
            'settings' => ['theme' => 'dark'],
        ], self::at($read, 'data', 'attributes'));

        $create = self::requestExample($document, '/places', 'post');
        self::assertSame(['street' => '1 Main St', 'pin' => '1234', 'geo' => ['lat' => 51]], self::at($create, 'data', 'attributes', 'address'));
    }

    #[Test]
    public function aComputedNullableObjectIsBuiltFromItsChildren(): void
    {
        // A computed value still renders through the declared children, so their examples
        // describe it; only a serialize hook shapes the value itself.
        $type = FakeTypeMetadata::resource('uploads', [
            Id::make()->example('up-1')->build(),
            Obj::make('upload')->nullable()->computedUsing(static fn(mixed $model): array => [])->fields(
                Url::make('url')->example('https://uploads.example.com/abc')->build(),
                Str::make('method')->example('PUT')->build(),
                ArrayHash::make('headers')->example(['Content-Type' => 'text/csv'])->build(),
                DateTime::make('expiresAt')->example('2026-01-01T00:00:00+00:00')->build(),
            )->build(),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));

        self::assertSame([
            'url' => 'https://uploads.example.com/abc',
            'method' => 'PUT',
            'headers' => ['Content-Type' => 'text/csv'],
            'expiresAt' => '2026-01-01T00:00:00+00:00',
        ], self::at(self::responseExample($projection->document->toArray(), '/uploads/{id}', 'get', '200'), 'data', 'attributes', 'upload'));
        self::assertSame([], $projection->missingExamples);
    }

    #[Test]
    public function everyCompositeIsBuiltFromItsChildrenOrItsOwnExample(): void
    {
        $type = FakeTypeMetadata::resource('composites', [
            Id::make()->example('c-1')->build(),
            ArrayList::make('keywords')->example(['php', 'json'])->build(),
            ArrayHash::make('labels')->nullable()->example(['en' => 'Hello'])->build(),
            Map::make('address')->nullable()->fields(Str::make('city')->example('Leeds')->build())->build(),
            Map::make('computedAddress')->computedUsing(static fn(mixed $model): array => [])->fields(Str::make('city')->example('York')->build())->build(),
            Obj::make('geo')->nullable()->fields(Integer::make('lat')->example(53)->build())->build(),
            OneOf::make('block')->discriminator('kind')
                ->variant('heading', Str::make('text')->example('Intro')->build())
                ->variant('image', Url::make('src')->example('https://cdn.example.com/a.png')->build())
                ->build(),
            Obj::make('settings')->example(['theme' => 'dark'])->build(),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));

        self::assertSame([
            'keywords' => ['php', 'json'],
            'labels' => ['en' => 'Hello'],
            'address' => ['city' => 'Leeds'],
            'computedAddress' => ['city' => 'York'],
            'geo' => ['lat' => 53],
            'block' => ['kind' => 'heading', 'text' => 'Intro'],
            'settings' => ['theme' => 'dark'],
        ], self::at(self::responseExample($projection->document->toArray(), '/composites/{id}', 'get', '200'), 'data', 'attributes'));
        self::assertSame([], $projection->missingExamples);
    }

    #[Test]
    public function aCompositeWithNothingToBuildFromIsMissing(): void
    {
        $type = FakeTypeMetadata::resource('composites', [
            Id::make()->example('c-1')->build(),
            ArrayList::make('keywords')->build(),
            ArrayHash::make('labels')->build(),
            // A serialize hook shapes the value itself, so its children say nothing about it.
            Obj::make('summary')->serializeUsing(static fn(mixed $model): array => [])->fields(Str::make('text')->example('Hi')->build())->build(),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));
        $missing = \array_map(static fn(MissingExample $m): string => $m->field, \array_filter(
            $projection->missingExamples,
            static fn(MissingExample $m): bool => $m->operation === 'fetchOne.composites',
        ));

        self::assertSame(['keywords', 'labels', 'summary'], \array_values($missing));
    }

    #[Test]
    public function linkageIsBuiltFromTheRelatedTypesIdExample(): void
    {
        $articles = FakeTypeMetadata::resource('articles', [Id::make()->example('art-1')->build()], relations: [
            FakeRelationMetadata::toOne('author', ['people']),
            new FakeRelationMetadata('tags', ['tags'], true),
            // Polymorphic: the example shows its first type.
            FakeRelationMetadata::toOne('featured', ['tags', 'people']),
        ]);
        $people = FakeTypeMetadata::resource('people', [Id::make()->example('per-1')->build()]);
        $tags = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()]);
        $document = $this->project([$articles, $people, $tags]);

        $read = self::responseExample($document, '/articles/{id}', 'get', '200');

        self::assertSame(['type' => 'people', 'id' => 'per-1'], self::at($read, 'data', 'relationships', 'author', 'data'));
        self::assertSame([['type' => 'tags', 'id' => 'tag-1']], self::at($read, 'data', 'relationships', 'tags', 'data'));
        self::assertSame(['type' => 'tags', 'id' => 'tag-1'], self::at($read, 'data', 'relationships', 'featured', 'data'));
        self::assertSame([
            'self' => ['href' => 'https://api.example.com/articles/art-1/relationships/author'],
            'related' => ['href' => 'https://api.example.com/articles/art-1/author'],
        ], self::at($read, 'data', 'relationships', 'author', 'links'));

        self::assertSame(['data' => [['type' => 'tags', 'id' => 'tag-1']]], self::requestExample($document, '/articles/{id}/relationships/tags', 'post'));
        $linkage = self::responseExample($document, '/articles/{id}/relationships/author', 'get', '200');
        self::assertSame(['type' => 'people', 'id' => 'per-1'], self::at($linkage, 'data'));
        self::assertSame(['href' => 'https://api.example.com/articles/art-1/relationships/author'], self::at($linkage, 'links', 'self'));

        self::assertSame(['type' => 'people', 'id' => 'per-1'], self::at(self::requestExample($document, '/articles', 'post'), 'data', 'relationships', 'author', 'data'));
    }

    #[Test]
    public function aRelationsExampleIdFillsItsLinkage(): void
    {
        $people = FakeTypeMetadata::resource('people', [Id::make()->example('per-1')->build()], relations: [
            // Not registered on this server.
            new FakeRelationMetadata('company', ['companies'], false, relatedEndpoint: false, exampleId: 'co-1'),
            // Registered, with no Id example of its own.
            new FakeRelationMetadata('team', ['teams'], false, exampleId: 'team-1'),
            // Registered with an Id example, which the declared id wins over.
            new FakeRelationMetadata('manager', ['people'], false, exampleId: 'per-2'),
        ]);
        $teams = FakeTypeMetadata::resource('teams', [Id::make()->build()]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$people, $teams]));
        $document = $projection->document->toArray();

        $read = self::responseExample($document, '/people/{id}', 'get', '200');
        self::assertSame(['type' => 'companies', 'id' => 'co-1'], self::at($read, 'data', 'relationships', 'company', 'data'));
        self::assertSame(['type' => 'teams', 'id' => 'team-1'], self::at($read, 'data', 'relationships', 'team', 'data'));
        self::assertSame(['type' => 'people', 'id' => 'per-2'], self::at($read, 'data', 'relationships', 'manager', 'data'));
        self::assertSame(['type' => 'companies', 'id' => 'co-1'], self::at(self::requestExample($document, '/people', 'post'), 'data', 'relationships', 'company', 'data'));
        self::assertSame(['data' => ['type' => 'companies', 'id' => 'co-1']], self::requestExample($document, '/people/{id}/relationships/company', 'patch'));
        self::assertSame(['type' => 'companies', 'id' => 'co-1'], self::at(self::responseExample($document, '/people/{id}/relationships/company', 'get', '200'), 'data'));

        // The related endpoint renders the team resource with the relation's id too, so
        // nothing on people misses.
        self::assertSame('team-1', self::at(self::responseExample($document, '/people/{id}/team', 'get', '200'), 'data', 'id'));
        self::assertSame('per-2', self::at(self::responseExample($document, '/people/{id}/manager', 'get', '200'), 'data', 'id'));
        $people = \array_filter($projection->missingExamples, static fn(MissingExample $m): bool => \str_ends_with($m->operation, '.people') || \str_contains($m->operation, '.people.'));
        self::assertSame([], \array_values($people));
    }

    #[Test]
    public function aSelfReferencingRelationShowsItsExampleIdRatherThanTheOwnersId(): void
    {
        $folders = FakeTypeMetadata::resource('folders', [Id::make()->example('folder-1')->build()], relations: [
            new FakeRelationMetadata('parent', ['folders'], false, exampleId: 'folder-root'),
            new FakeRelationMetadata('ancestors', ['folders'], true, exampleId: 'folder-root'),
            // Declares no id, so it keeps the related type's own.
            FakeRelationMetadata::toOne('sibling', ['folders']),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$folders]));
        $document = $projection->document->toArray();
        $parent = ['type' => 'folders', 'id' => 'folder-root'];
        $own = ['type' => 'folders', 'id' => 'folder-1'];

        foreach ([self::responseExample($document, '/folders/{id}', 'get', '200'), self::responseExample($document, '/folders/{id}', 'patch', '200')] as $read) {
            self::assertSame('folder-1', self::at($read, 'data', 'id'));
            self::assertSame($parent, self::at($read, 'data', 'relationships', 'parent', 'data'));
            self::assertSame([$parent], self::at($read, 'data', 'relationships', 'ancestors', 'data'));
            self::assertSame($own, self::at($read, 'data', 'relationships', 'sibling', 'data'));
        }
        foreach (['/folders' => 'post', '/folders/{id}' => 'patch'] as $path => $method) {
            $write = self::requestExample($document, $path, $method);
            self::assertSame($parent, self::at($write, 'data', 'relationships', 'parent', 'data'), $path);
            self::assertSame([$parent], self::at($write, 'data', 'relationships', 'ancestors', 'data'), $path);
            self::assertSame($own, self::at($write, 'data', 'relationships', 'sibling', 'data'), $path);
        }

        self::assertSame(['data' => $parent], self::requestExample($document, '/folders/{id}/relationships/parent', 'patch'));
        self::assertSame($parent, self::at(self::responseExample($document, '/folders/{id}/relationships/parent', 'get', '200'), 'data'));
        self::assertSame($parent, self::at(self::responseExample($document, '/folders/{id}/relationships/parent', 'patch', '200'), 'data'));
        self::assertSame(['data' => [$parent]], self::requestExample($document, '/folders/{id}/relationships/ancestors', 'post'));
        self::assertSame([$parent], self::at(self::responseExample($document, '/folders/{id}/relationships/ancestors', 'get', '200'), 'data'));

        // The related endpoints render the resource the linkage names, never the owner.
        $related = self::responseExample($document, '/folders/{id}/parent', 'get', '200');
        self::assertSame('folder-root', self::at($related, 'data', 'id'));
        self::assertSame(['href' => 'https://api.example.com/folders/folder-root'], self::at($related, 'data', 'links', 'self'));
        self::assertSame(['href' => 'https://api.example.com/folders/folder-1/parent'], self::at($related, 'links', 'self'));
        $ancestors = self::at(self::responseExample($document, '/folders/{id}/ancestors', 'get', '200'), 'data');
        self::assertIsArray($ancestors);
        self::assertCount(1, $ancestors);
        self::assertSame('folder-root', self::at($ancestors[0], 'id'));
        self::assertSame('folder-1', self::at(self::responseExample($document, '/folders/{id}/sibling', 'get', '200'), 'data', 'id'));

        self::assertSame([['data' => $parent]], self::at($document, 'components', 'schemas', 'FoldersParentRelationship', 'examples'));
        self::assertSame([['data' => [$parent]]], self::at($document, 'components', 'schemas', 'FoldersAncestorsRelationship', 'examples'));
        self::assertSame([['data' => $own]], self::at($document, 'components', 'schemas', 'FoldersSiblingRelationship', 'examples'));
        self::assertSame([], $projection->missingExamples);
    }

    #[Test]
    public function linkageToAnUnregisteredTypeWithNoExampleIdIsReportedOnTheRelation(): void
    {
        $people = FakeTypeMetadata::resource('people', [Id::make()->example('per-1')->build()], relations: [
            new FakeRelationMetadata('company', ['companies'], false, relatedEndpoint: false),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$people]));

        self::assertContainsEquals(new MissingExample('fetchRelationship.people.company', 'people', 'company'), $projection->missingExamples);
        // A read renders the relation's links alone, as an unloaded linkage does.
        self::assertSame(['links'], \array_keys(self::arr(self::at(self::responseExample($projection->document->toArray(), '/people/{id}', 'get', '200'), 'data', 'relationships', 'company'))));
    }

    #[Test]
    public function aCountableCollectionShowsTheTotalItsCountedPageRenders(): void
    {
        $type = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()], countable: true);
        $document = $this->project([$type], profiles: [CountableProfile::URI]);

        $collection = self::responseExample($document, '/tags', 'get', '200');
        $page = static fn(int $number): array => ['href' => 'https://api.example.com/tags?page%5Bnumber%5D=' . $number . '&page%5Bsize%5D=15&withCount=_self_'];
        self::assertSame([
            'self' => $page(2),
            'first' => $page(1),
            'prev' => $page(1),
            'next' => $page(3),
            'last' => $page(5),
        ], self::at($collection, 'links'));
        self::assertSame([
            'total' => 75,
            'page' => ['currentPage' => 2, 'perPage' => 15, 'from' => 16, 'to' => 30, 'total' => 75, 'lastPage' => 5],
        ], self::at($collection, 'meta'));
        self::assertSame(['version' => '1.1', 'profile' => [CountableProfile::URI]], self::at($collection, 'jsonapi'));
    }

    #[Test]
    public function aCountableCursorCollectionShowsItsTotalOnlyAtTheTopLevel(): void
    {
        $type = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()], pageSchema: CursorPaginator::make()->describePageSchema(), countable: true);
        $collection = self::responseExample($this->project([$type], profiles: [CountableProfile::URI]), '/tags', 'get', '200');

        self::assertSame(['first', 'prev', 'next', 'self'], \array_keys(self::arr(self::at($collection, 'links'))));
        $next = self::at($collection, 'links', 'next', 'href');
        self::assertIsString($next);
        self::assertStringContainsString('withCount=_self_', $next);
        self::assertSame([
            'total' => 75,
            'page' => ['perPage' => 15, 'from' => 'tag-1', 'to' => 'tag-1', 'hasMore' => true],
        ], self::at($collection, 'meta'));
        self::assertContains(CountableProfile::URI, self::arr(self::at($collection, 'jsonapi', 'profile')));
    }

    #[Test]
    public function anAlwaysCountingCollectionShowsItsTotalWithoutBeingAsked(): void
    {
        // No Countable profile and no `withCount`: the paginator counts every request.
        $type = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()], alwaysCounts: true);
        $collection = self::responseExample($this->project([$type]), '/tags', 'get', '200');

        $page = static fn(int $number): array => ['href' => 'https://api.example.com/tags?page%5Bnumber%5D=' . $number . '&page%5Bsize%5D=15'];
        self::assertSame(['self' => $page(2), 'first' => $page(1), 'prev' => $page(1), 'next' => $page(3), 'last' => $page(5)], self::at($collection, 'links'));
        self::assertSame([
            'total' => 75,
            'page' => ['currentPage' => 2, 'perPage' => 15, 'from' => 16, 'to' => 30, 'total' => 75, 'lastPage' => 5],
        ], self::at($collection, 'meta'));
        self::assertSame(['version' => '1.1'], self::at($collection, 'jsonapi'));
    }

    #[Test]
    public function anAlwaysCountingRelationShowsItsRelatedTotal(): void
    {
        $articles = FakeTypeMetadata::resource('articles', [Id::make()->example('art-1')->build()], relations: [
            new FakeRelationMetadata('tags', ['tags'], true, pageSchema: OffsetPaginator::make()->describePageSchema(), alwaysCounts: true),
        ]);
        $tags = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()]);
        $related = self::responseExample($this->project([$articles, $tags]), '/articles/{id}/tags', 'get', '200');

        self::assertSame(['offset' => 15, 'limit' => 15, 'from' => 16, 'to' => 30, 'total' => 75], self::at($related, 'meta', 'page'));
        self::assertSame(75, self::at($related, 'meta', 'total'));
        self::assertArrayHasKey('last', self::arr(self::at($related, 'links')));
    }

    #[Test]
    public function aMenuCountsAsItsDefaultStrategyAndACursorNever(): void
    {
        $fields = [Id::make()->example('t-1')->build()];
        $document = $this->project([
            FakeTypeMetadata::resource('pages', $fields, pageSchema: (new MultiPaginator(PagePaginator::make(), CursorPaginator::make()))->describePageSchema(), alwaysCounts: true),
            FakeTypeMetadata::resource('cursors', $fields, pageSchema: (new MultiPaginator(CursorPaginator::make(), PagePaginator::make()))->describePageSchema(), alwaysCounts: true),
        ]);

        self::assertSame(5, self::at(self::responseExample($document, '/pages', 'get', '200'), 'meta', 'page', 'lastPage'));
        self::assertNull(self::at(self::responseExample($document, '/cursors', 'get', '200'), 'meta', 'total'));
        self::assertSame(['first', 'prev', 'next', 'self'], \array_keys(self::arr(self::at(self::responseExample($document, '/cursors', 'get', '200'), 'links'))));
    }

    #[Test]
    public function anUncountedCollectionRendersNoTotalAndNoLastPage(): void
    {
        $fields = [Id::make()->example('t-1')->build()];
        $document = $this->project([
            FakeTypeMetadata::resource('pages', $fields),
            FakeTypeMetadata::resource('offsets', $fields, pageSchema: OffsetPaginator::make()->describePageSchema()),
            FakeTypeMetadata::resource('cursors', $fields, pageSchema: CursorPaginator::make()->describePageSchema()),
            FakeTypeMetadata::resource('wholes', $fields, unpaginated: true),
        ]);

        $pages = self::responseExample($document, '/pages', 'get', '200');
        self::assertSame(['self', 'first', 'prev', 'next'], \array_keys(self::arr(self::at($pages, 'links'))));
        self::assertSame(['page' => ['currentPage' => 2, 'perPage' => 15, 'from' => 16, 'to' => 30]], self::at($pages, 'meta'));

        $offsets = self::responseExample($document, '/offsets', 'get', '200');
        self::assertSame(['offset', 'limit', 'from', 'to'], \array_keys(self::arr(self::at($offsets, 'meta', 'page'))));

        $cursors = self::responseExample($document, '/cursors', 'get', '200');
        self::assertSame(['first', 'prev', 'next', 'self'], \array_keys(self::arr(self::at($cursors, 'links'))));
        self::assertSame(['page' => ['perPage' => 15, 'from' => 't-1', 'to' => 't-1', 'hasMore' => true]], self::at($cursors, 'meta'));

        $wholes = self::responseExample($document, '/wholes', 'get', '200');
        self::assertSame(['self' => ['href' => 'https://api.example.com/wholes']], self::at($wholes, 'links'));
        self::assertSame(['total' => 1], self::at($wholes, 'meta'));
    }

    #[Test]
    public function linksTakeTheServersLinkObjectFormWithTheirDescribedBy(): void
    {
        $type = FakeTypeMetadata::resource('tags', [Id::make()->example('tag-1')->build()], unpaginated: true);
        $server = new LinkDeclaringServerMetadata($this->server([$type]), documentUrl: '/openapi.json');
        $document = (new OpenApiProjector())->project($server)->toArray();

        $read = self::responseExample($document, '/tags/{id}', 'get', '200');
        self::assertSame([
            'self' => ['href' => 'https://api.example.com/tags/tag-1', 'describedby' => '/openapi.json#/paths/~1tags~1%7Bid%7D/get'],
            'describedby' => ['href' => '/openapi.json#/paths/~1tags~1%7Bid%7D/get'],
        ], self::at($read, 'links'));
    }

    #[Test]
    public function anErrorResponseCarriesOneNamedExamplePerCode(): void
    {
        $document = $this->project([$this->articles()]);

        self::assertSame(['MEDIA_TYPE_UNACCEPTABLE'], \array_keys(self::arr(self::at($document, 'components', 'responses', 'NotAcceptable', 'content', 'application/vnd.api+json', 'examples'))));
        // Each code's example is one component, which every response offering the code references.
        self::assertSame(['$ref' => '#/components/examples/MEDIA_TYPE_UNACCEPTABLE'], self::at($document, 'components', 'responses', 'NotAcceptable', 'content', 'application/vnd.api+json', 'examples', 'MEDIA_TYPE_UNACCEPTABLE'));
        self::assertSame('The provided media type is unacceptable', self::at($document, 'components', 'examples', 'MEDIA_TYPE_UNACCEPTABLE', 'summary'));
        self::assertSame([
            'errors' => [[
                'status' => '406',
                'code' => 'MEDIA_TYPE_UNACCEPTABLE',
                'title' => 'The provided media type is unacceptable',
                'detail' => 'The media type \'application/vnd.api+json; version=2\' is unacceptable in the \'Accept\' header!',
                'source' => ['header' => 'Accept'],
            ]],
            'jsonapi' => ['version' => '1.1'],
        ], self::at($document, 'components', 'examples', 'MEDIA_TYPE_UNACCEPTABLE', 'value'));

        // A status catalogues many codes: each gets its own example, each showing one error.
        $badRequest = self::arr(self::at($document, 'components', 'responses', 'BadRequest', 'content', 'application/vnd.api+json', 'examples'));
        self::assertGreaterThan(1, \count($badRequest));
        foreach (\array_keys($badRequest) as $code) {
            $example = self::arr(self::at($document, 'components', 'examples', (string) $code));
            self::assertSame($code, self::at($example, 'value', 'errors', '0', 'code'));
            self::assertCount(1, self::arr(self::at($example, 'value', 'errors')));
        }
        self::assertArrayNotHasKey('example', self::arr(self::at($document, 'components', 'responses', 'BadRequest', 'content', 'application/vnd.api+json')));
    }

    #[Test]
    public function everyCoreCodeDeclaresAnExampleDetail(): void
    {
        $representative = (new \ReflectionClassConstant(OperationExampleProjector::class, 'REPRESENTATIVE_CODES'))->getValue();
        self::assertIsArray($representative);
        $codes = [];
        foreach ((new ErrorCatalog(new CoreErrorSource()))->descriptors() as $descriptor) {
            $codes[$descriptor->code] = $descriptor;
            self::assertNotNull($descriptor->exampleDetail, $descriptor->code . ' declares no exampleDetail.');
        }
        foreach ($representative as $preferred) {
            self::assertIsArray($preferred);
            foreach ($preferred as $code) {
                self::assertIsString($code);
                self::assertArrayHasKey($code, $codes, $code . ' is a representative code core does not catalogue.');
                self::assertNotNull($codes[$code]->exampleDetail, $code . ' is shown as a representative example but declares no exampleDetail.');
            }
        }
    }

    #[Test]
    public function anErrorResponsePrefersTheCodeAReaderMostLikelyMeets(): void
    {
        $document = $this->project([$this->articles()]);
        $code = static fn(string $response): mixed => \array_key_first(self::arr(self::at($document, 'components', 'responses', $response, 'content', 'application/vnd.api+json', 'examples')));

        self::assertSame('QUERY_PARAM_MALFORMED', $code('BadRequest'));
        self::assertSame('ACCESS_DENIED', $code('Forbidden'));
        // Every 404 code is an operation's own, so the fetch's response leads with its own.
        self::assertSame('RESOURCE_NOT_FOUND', \array_key_first(self::arr(self::at($document, 'paths', '/articles/{id}', 'get', 'responses', '404', 'content', 'application/vnd.api+json', 'examples'))));
        // The request-document codes are the create's own, so its responses lead with them.
        $created = static fn(string $status): mixed => \array_key_first(self::arr(self::at($document, 'paths', '/articles', 'post', 'responses', $status, 'content', 'application/vnd.api+json', 'examples')));
        self::assertSame('RESOURCE_TYPE_UNACCEPTABLE', $created('409'));
        self::assertSame('ATTRIBUTE_VALUE_INVALID', $created('422'));
        self::assertSame('QUERY_PARAM_MALFORMED', $created('400'));
        // A status with no preferred code leads with the first one catalogued.
        self::assertSame('MEDIA_TYPE_UNSUPPORTED', $code('UnsupportedMediaType'));
    }

    #[Test]
    public function aCodeMissingAnExampleValueDropsOnlyItsOwnExample(): void
    {
        $server = new ContributingServerMetadata($this->server([$this->articles()]), new ClassListErrorSource(QuotaParameterRejected::class));
        $projection = (new OpenApiProjector())->projectWithDiagnostics($server);

        $examples = self::arr(self::at($projection->document->toArray(), 'components', 'responses', 'BadRequest', 'content', 'application/vnd.api+json', 'examples'));
        self::assertArrayHasKey('QUERY_PARAM_MALFORMED', $examples);
        self::assertArrayNotHasKey('QUOTA_PARAMETER_REJECTED', $examples);
        self::assertContainsEquals(new MissingExample('BadRequest', 'QUOTA_PARAMETER_REJECTED', 'source'), $projection->missingExamples);
    }

    #[Test]
    public function aDeclaredMetaFeedsItsCodesExample(): void
    {
        $server = $this->server([]);
        $builder = new ExampleDocumentBuilder($server, new LinkSchemaProjector($server, new Paths()));

        self::assertSame(
            ['requiredScopes' => ['articles:read', 'articles:write'], 'missingScopes' => ['articles:write']],
            self::at($builder->errorDocument(\haddowg\JsonApi\Exception\InsufficientScope::describe()), 'errors', '0', 'meta'),
        );
        self::assertArrayNotHasKey('meta', self::arr(self::at($builder->errorDocument(\haddowg\JsonApi\Exception\RequestBodyInvalidJson::describe()), 'errors', '0')));
    }

    #[Test]
    public function anErrorCodeNamingASourceWithNoExampleOfOneBuildsNoExample(): void
    {
        $server = $this->server([]);
        $builder = new ExampleDocumentBuilder($server, new LinkSchemaProjector($server, new Paths()));

        [$example, $misses] = $builder->attempt(static fn(): array => $builder->errorDocument(QuotaParameterRejected::describe()));

        self::assertNull($example);
        self::assertSame([['QUOTA_PARAMETER_REJECTED', 'source']], $misses);
    }

    #[Test]
    public function aMissingExampleLeavesTheOperationWithoutOneAndSaysWhichField(): void
    {
        $type = FakeTypeMetadata::resource('notes', [
            Id::make()->example('n-1')->build(),
            Str::make('body')->build(),
            Str::make('draft')->readOnly()->build(),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));
        $document = $projection->document->toArray();

        self::assertNull(self::requestExample($document, '/notes', 'post'));
        self::assertNull(self::responseExample($document, '/notes/{id}', 'get', '200'));

        $missing = \array_map(static fn(MissingExample $m): string => (string) $m, $projection->missingExamples);
        self::assertContains('create.notes has no example: "notes" declares no example for "body".', $missing);
        self::assertContains('fetchOne.notes has no example: "notes" declares no example for "draft".', $missing);
        self::assertNotContains('update.notes has no example: "notes" declares no example for "id".', $missing);
    }

    #[Test]
    public function anOverrideReplacesOrSwitchesOffAnOperationsExample(): void
    {
        $type = FakeTypeMetadata::resource(
            'notes',
            [Id::make()->example('n-1')->build(), Str::make('body')->build()],
            actions: [
                new FakeActionMetadata('archive', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'notes', outputType: 'notes', example: false),
                new FakeActionMetadata('copy', ['POST'], ActionScope::Resource, ActionInputMode::None, outputType: 'notes', example: new OperationExample(responses: [200 => ['data' => ['type' => 'notes', 'id' => 'n-2']]])),
            ],
            operationExamples: [
                'create' => new OperationExample(request: ['data' => ['type' => 'notes', 'attributes' => ['body' => 'Hi']]]),
                'update' => false,
            ],
        );
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));
        $document = $projection->document->toArray();

        self::assertSame(['data' => ['type' => 'notes', 'attributes' => ['body' => 'Hi']]], self::requestExample($document, '/notes', 'post'));
        // The parts it does not name are generated, and still need their examples.
        self::assertNull(self::responseExample($document, '/notes', 'post', '201'));
        self::assertNull(self::requestExample($document, '/notes/{id}', 'patch'));
        self::assertSame(['data' => ['type' => 'notes', 'id' => 'n-2']], self::responseExample($document, '/notes/{id}/-actions/copy', 'post', '200'));

        $operations = \array_unique(\array_map(static fn(MissingExample $m): string => $m->operation, $projection->missingExamples));
        self::assertNotContains('update.notes', $operations, 'a switched-off operation reports nothing missing');
        self::assertNotContains('action.notes.archive', $operations);
        self::assertContains('create.notes', $operations);
    }

    #[Test]
    public function anOverrideReplacingEveryPartReportsNothingMissing(): void
    {
        // The linkage of a relation to a type this server does not register cannot be
        // generated, so only the overrides make these operations exemplified.
        $type = FakeTypeMetadata::resource(
            'people',
            [Id::make()->example('per-1')->build()],
            relations: [new FakeRelationMetadata('company', ['companies'], false, relatedEndpoint: false)],
            operationExamples: [
                'fetchRelationship.company' => new OperationExample(responses: [200 => ['data' => ['type' => 'companies', 'id' => 'c-1']]]),
                'updateRelationship.company' => new OperationExample(
                    request: ['data' => ['type' => 'companies', 'id' => 'c-2']],
                    responses: [200 => ['data' => ['type' => 'companies', 'id' => 'c-2']]],
                ),
            ],
        );
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));
        $document = $projection->document->toArray();

        self::assertSame(['data' => ['type' => 'companies', 'id' => 'c-1']], self::responseExample($document, '/people/{id}/relationships/company', 'get', '200'));
        self::assertSame(['data' => ['type' => 'companies', 'id' => 'c-2']], self::requestExample($document, '/people/{id}/relationships/company', 'patch'));
        $operations = \array_map(static fn(MissingExample $m): string => $m->operation, $projection->missingExamples);
        self::assertNotContains('fetchRelationship.people.company', $operations);
        self::assertNotContains('updateRelationship.people.company', $operations);
    }

    #[Test]
    public function anOverrideReplacingSomePartsStillReportsTheOnesItLeavesAlone(): void
    {
        $fields = [Id::make()->example('n-1')->build(), Str::make('views')->readOnly()->build()];
        $replaced = FakeTypeMetadata::resource('replaced', $fields, operationExamples: [
            'create' => new OperationExample(responses: [201 => ['data' => ['type' => 'replaced', 'id' => 'n-1']]]),
        ]);
        $untouched = FakeTypeMetadata::resource('untouched', $fields, operationExamples: [
            'create' => new OperationExample(request: ['data' => ['type' => 'untouched']]),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$replaced, $untouched]));
        $document = $projection->document->toArray();
        $missing = \array_map(static fn(MissingExample $m): string => (string) $m, $projection->missingExamples);

        // The create request never carries the read-only field, so once the response that
        // needs it is replaced, the request is generated and nothing is missing.
        self::assertSame(['data' => ['type' => 'replaced']], self::requestExample($document, '/replaced', 'post'));
        self::assertNotContains('create.replaced has no example: "replaced" declares no example for "views".', $missing);

        // Replacing only the request leaves the generated response, which still needs it.
        self::assertSame(['data' => ['type' => 'untouched']], self::requestExample($document, '/untouched', 'post'));
        self::assertNull(self::responseExample($document, '/untouched', 'post', '201'));
        self::assertContains('create.untouched has no example: "untouched" declares no example for "views".', $missing);
    }

    #[Test]
    public function anOverrideRemovingAPartReportsNothingMissingForIt(): void
    {
        $type = FakeTypeMetadata::resource('notes', [Id::make()->example('n-1')->build(), Str::make('views')->readOnly()->build()], operationExamples: [
            'create' => new OperationExample(responses: [201 => false]),
        ]);
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$type]));
        $document = $projection->document->toArray();

        self::assertSame(['data' => ['type' => 'notes']], self::requestExample($document, '/notes', 'post'));
        self::assertNull(self::responseExample($document, '/notes', 'post', '201'));
        $operations = \array_map(static fn(MissingExample $m): string => $m->operation, $projection->missingExamples);
        self::assertNotContains('create.notes', $operations);
        self::assertContains('fetchOne.notes', $operations);
    }

    #[Test]
    public function anOverrideNamingAnOperationTheTypeDoesNotExposeFails(): void
    {
        $type = FakeTypeMetadata::resource('notes', [Id::make()->example('n-1')->build()], operationExamples: ['remove' => false]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"remove"');

        (new OpenApiProjector())->project($this->server([$type]));
    }

    #[Test]
    public function aServerCanSwitchGenerationOff(): void
    {
        $projection = (new OpenApiProjector())->projectWithDiagnostics($this->server([$this->articles()], examples: false));
        $document = $projection->document->toArray();

        self::assertNull(self::requestExample($document, '/articles', 'post'));
        self::assertNull(self::at($document, 'components', 'responses', 'NotAcceptable', 'content', 'application/vnd.api+json', 'example'));
        self::assertSame([], $projection->missingExamples);
        self::assertSame(['contract' => GeneratorContract::BASELINE], self::at($document, 'info', 'x-generator'));
    }

    #[Test]
    public function aDocumentWithAnExampleCarriesTheExamplesContract(): void
    {
        self::assertSame(GeneratorContract::toArray(examples: true), self::at($this->project([$this->articles()]), 'info', 'x-generator'));
    }

    private function articles(): TypeMetadataInterface
    {
        return FakeTypeMetadata::resource('articles', [
            Id::make()->example('art-1')->build(),
            Str::make('title')->example('Hello')->build(),
            Integer::make('views')->readOnly()->example(10)->build(),
            Str::make('secret')->writeOnly()->example('hunter2')->build(),
            Str::make('internal')->hidden()->build(),
            Str::make('summary')->sparseByDefault()->example('Short')->build(),
        ], pageSchema: PagePaginator::make()->describePageSchema());
    }

    /**
     * @param list<TypeMetadataInterface> $types
     * @param list<string>                $profiles
     */
    private function server(array $types, array $profiles = [], bool $examples = true): FakeServerMetadata
    {
        return new FakeServerMetadata(
            'Examples',
            '1',
            $types,
            servers: [new Server('https://api.example.com')],
            profiles: $profiles,
            generatesExamples: $examples,
        );
    }

    /**
     * @param list<TypeMetadataInterface> $types
     * @param list<string>                $profiles
     *
     * @return array<string, mixed>
     */
    private function project(array $types, array $profiles = []): array
    {
        /** @var array<string, mixed> */
        return (new OpenApiProjector())->project($this->server($types, $profiles))->toArray();
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>|null
     */
    private static function requestExample(array $document, string $path, string $method): ?array
    {
        $example = self::at($document, 'paths', $path, $method, 'requestBody', 'content', 'application/vnd.api+json', 'example');

        return $example === null ? null : self::arr($example);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>|null
     */
    private static function responseExample(array $document, string $path, string $method, string $status): ?array
    {
        $example = self::at($document, 'paths', $path, $method, 'responses', $status, 'content', 'application/vnd.api+json', 'example');

        return $example === null ? null : self::arr($example);
    }

    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }
}
