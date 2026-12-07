<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Pagination;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\Exception\PagePartitionCursorUnsupported;
use haddowg\JsonApi\Exception\PagePartitionFilterMissing;
use haddowg\JsonApi\Exception\PagePartitionUnrecognized;
use haddowg\JsonApi\Pagination\CursorBasedPage;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\FixedPagePaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\OffsetPaginator;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PageBasedPage;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionedPage;
use haddowg\JsonApi\Pagination\PartitionedWindow;
use haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PagePaginator::class)]
#[CoversClass(OffsetPaginator::class)]
#[CoversClass(FixedPagePaginator::class)]
#[CoversClass(CursorPaginator::class)]
#[CoversClass(MultiPaginator::class)]
#[CoversClass(PartitionedPage::class)]
#[CoversClass(PartitionedWindow::class)]
#[CoversClass(PartitionedCollectionResult::class)]
final class PartitionedPageTest extends TestCase
{
    /**
     * @return iterable<string, array{PartitionablePaginatorInterface, class-string<object>}>
     */
    public static function strategies(): iterable
    {
        yield 'page' => [PagePaginator::make()->partitionableBy('campaign'), OffsetWindow::class];
        yield 'offset' => [OffsetPaginator::make()->partitionableBy('campaign'), OffsetWindow::class];
        yield 'fixed' => [FixedPagePaginator::make(10)->partitionableBy('campaign'), OffsetWindow::class];
        yield 'cursor' => [CursorPaginator::make()->partitionableBy('campaign'), CursorWindow::class];
    }

    /**
     * @param class-string<object> $inner
     */
    #[Test]
    #[DataProvider('strategies')]
    public function aPartitionedRequestWrapsTheStrategysOwnWindow(PartitionablePaginatorInterface $paginator, string $inner): void
    {
        $window = $paginator->partitionedWindow(StubJsonApiRequest::create([
            'page' => ['partition' => 'campaign'],
            'filter' => ['campaign' => '3, 1,3,,2'],
        ]));

        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertSame('campaign', $window->key);
        self::assertSame(['3', '1', '2'], $window->values);
        self::assertInstanceOf($inner, $window->window);
    }

    /**
     * @param class-string<object> $inner
     */
    #[Test]
    #[DataProvider('strategies')]
    public function windowNeverPartitions(PartitionablePaginatorInterface $paginator, string $inner): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign'], 'filter' => ['campaign' => '1,2']]);

        self::assertInstanceOf($inner, $paginator->window($request));
        self::assertNull($paginator->partitionedWindow(StubJsonApiRequest::create(['filter' => ['campaign' => '1,2']])));
    }

    #[Test]
    public function theArrayFormOfTheFilterIsReadToo(): void
    {
        $window = PagePaginator::make()->partitionableBy('campaign')->partitionedWindow(StubJsonApiRequest::create([
            'page' => ['partition' => 'campaign'],
            'filter' => ['campaign' => ['2', 1]],
        ]));

        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertSame(['2', '1'], $window->values);
    }

    #[Test]
    public function aLaterPageOfEveryPartitionIsCutByTheStrategy(): void
    {
        $window = PagePaginator::make()->partitionableBy('campaign')->partitionedWindow(StubJsonApiRequest::create([
            'page' => ['partition' => 'campaign', 'number' => '3', 'size' => '5'],
            'filter' => ['campaign' => '1'],
        ]));

        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertInstanceOf(OffsetWindow::class, $window->window);
        self::assertSame(10, $window->window->offset);
        self::assertSame(5, $window->window->limit);
    }

    #[Test]
    public function aKeyTheStrategyDoesNotPartitionByIsRefused(): void
    {
        try {
            PagePaginator::make()->partitionableBy('campaign')->partitionedWindow(StubJsonApiRequest::create([
                'page' => ['partition' => 'owner'],
                'filter' => ['owner' => '1'],
            ]));
            self::fail('Expected PagePartitionUnrecognized');
        } catch (PagePartitionUnrecognized $e) {
            self::assertSame('owner', $e->partition);
            self::assertSame(['campaign'], $e->keys);
            self::assertSame('page[partition]', $e->getErrors()[0]->source?->parameter);
        }
    }

    #[Test]
    public function aStrategyNotOptedInIgnoresThePartition(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'after' => 'abc'], 'filter' => ['campaign' => '1']]);

        foreach ([OffsetPaginator::make(), PagePaginator::make(), FixedPagePaginator::make(), CursorPaginator::make(), MultiPaginator::make(PagePaginator::make(), CursorPaginator::make())] as $paginator) {
            self::assertNull($paginator->partitionedWindow($request));
        }
    }

    #[Test]
    public function aMenuWithKeysRefusesAPartitionItsSelectedChildCannotCut(): void
    {
        $menu = MultiPaginator::make(PagePaginator::make()->partitionableBy('campaign'), CursorPaginator::make());

        $this->expectException(PagePartitionUnrecognized::class);

        $menu->partitionedWindow(StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'kind' => 'cursor'], 'filter' => ['campaign' => '1']]));
    }

    /**
     * @return iterable<string, array{PartitionablePaginatorInterface}>
     */
    public static function paginators(): iterable
    {
        foreach (self::strategies() as $name => [$paginator]) {
            yield $name => [$paginator];
        }
    }

    #[Test]
    #[DataProvider('paginators')]
    public function thePartitionFilterIsRequired(PartitionablePaginatorInterface $paginator): void
    {
        foreach ([[], ['campaign' => ''], ['campaign' => ' , ']] as $filter) {
            try {
                $paginator->partitionedWindow(StubJsonApiRequest::create(['page' => ['partition' => 'campaign'], 'filter' => $filter]));
                self::fail('Expected PagePartitionFilterMissing');
            } catch (PagePartitionFilterMissing $e) {
                self::assertSame('filter[campaign]', $e->getErrors()[0]->source?->parameter);
            }
        }
    }

    #[Test]
    public function aCursorWorksOnTheFirstPageOnly(): void
    {
        foreach (['after', 'before'] as $cursor) {
            try {
                CursorPaginator::make()->partitionableBy('campaign')->partitionedWindow(StubJsonApiRequest::create([
                    'page' => ['partition' => 'campaign', $cursor => 'abc'],
                    'filter' => ['campaign' => '1'],
                ]));
                self::fail('Expected PagePartitionCursorUnsupported');
            } catch (PagePartitionCursorUnsupported $e) {
                self::assertSame("page[$cursor]", $e->parameter);
            }
        }
    }

    #[Test]
    public function theCursorWindowOfAPartitionHasNoBoundaries(): void
    {
        $window = CursorPaginator::make()->partitionableBy('campaign')->partitionedWindow(StubJsonApiRequest::create([
            'page' => ['partition' => 'campaign', 'size' => '4'],
            'filter' => ['campaign' => '1'],
        ]));

        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertInstanceOf(CursorWindow::class, $window->window);
        self::assertSame(4, $window->window->limit);
        self::assertNull($window->window->after);
        self::assertNull($window->window->before);
    }

    #[Test]
    public function everyRequestedValueGetsAPartitionInRequestOrder(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'size' => '2'], 'filter' => ['campaign' => '1,3,2']]);
        $a = (object) ['id' => 'a'];
        $b = (object) ['id' => 'b'];

        $page = PagePaginator::make()->partitionableBy('campaign')->paginatePartitions($request, new PartitionedCollectionResult([
            '1' => new CollectionResult([$a, $b], total: 5, windowed: true),
            '3' => new CollectionResult([$b], total: 1, windowed: true),
        ]));

        self::assertSame(['1', '3', '2'], $page->values());
        self::assertInstanceOf(PageBasedPage::class, $page->partition('2'));
        self::assertSame([], \iterator_to_array($page->partition('2')));
        self::assertSame([$a, $b], $page->union(static fn(mixed $member): string => \is_object($member) && \property_exists($member, 'id') && \is_string($member->id) ? $member->id : ''));

        $meta = \json_decode(\json_encode($page->partitionsMeta(static fn(mixed $member): string => \is_object($member) && \property_exists($member, 'id') && \is_string($member->id) ? $member->id : ''), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([
            '1' => ['ids' => ['a', 'b'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 2, 'total' => 5, 'lastPage' => 3]],
            '3' => ['ids' => ['b'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 1, 'total' => 1, 'lastPage' => 1]],
            '2' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 0, 'total' => 0, 'lastPage' => 0]],
        ], $meta);
        self::assertInstanceOf(PartitionedPagesProfile::class, $page->profile());
        self::assertSame([], $page->pageMeta());
        self::assertSame(['self'], \array_keys($page->linkSet('https://api.example/contacts', 'page[partition]=campaign')));
    }

    #[Test]
    public function partitionValuesThatLookLikeAListStillRenderAsAnObject(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign'], 'filter' => ['campaign' => '0,1']]);

        $page = OffsetPaginator::make()->partitionableBy('campaign')->paginatePartitionsWithoutCount($request, new PartitionedCollectionResult([]));

        self::assertSame('{"0":{"ids":[],"page":{"offset":0,"limit":15,"from":1}},"1":{"ids":[],"page":{"offset":0,"limit":15,"from":1}}}', \json_encode($page->partitionsMeta(static fn(): string => ''), \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function withoutCountEveryPartitionIsCountFree(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'size' => '1'], 'filter' => ['campaign' => '1']]);

        $page = PagePaginator::make()->partitionableBy('campaign')->paginatePartitionsWithoutCount($request, new PartitionedCollectionResult([
            1 => new CollectionResult([(object) []], total: 9, windowed: true, hasMore: true),
        ]));

        $partition = $page->partition('1');
        self::assertInstanceOf(PageBasedPage::class, $partition);
        self::assertNull($partition->totalItems);
        self::assertTrue($partition->hasMore);
    }

    #[Test]
    public function aCursorPartitionIsBuiltFromItsMintedBoundaries(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'size' => '1'], 'filter' => ['campaign' => '1']]);

        $page = CursorPaginator::make()->partitionableBy('campaign')->paginatePartitions($request, new PartitionedCollectionResult([
            '1' => new CursorCollectionResult([(object) []], 'before-token', 'after-token', hasMore: true),
        ]));

        $partition = $page->partition('1');
        self::assertInstanceOf(CursorBasedPage::class, $partition);
        self::assertSame('after-token', $partition->cursorAfter);
        self::assertSame(['perPage' => 1, 'hasMore' => true], $partition->pageMeta());
        self::assertNotNull($page->strategyProfile());
    }

    #[Test]
    public function aCursorPartitionTakesItsFromAndToFromTheMembersIds(): void
    {
        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'size' => '2'], 'filter' => ['campaign' => '1,2']]);

        $page = CursorPaginator::make()->partitionableBy('campaign')->paginatePartitions($request, new PartitionedCollectionResult([
            '1' => new CursorCollectionResult([(object) ['id' => 'c9'], (object) ['id' => 'c4']], 'before-token', 'after-token', hasPrevious: false, hasMore: true),
            '2' => new CursorCollectionResult([]),
        ]), static fn(mixed $member): string => \is_object($member) && \is_string($member->id ?? null) ? $member->id : '');

        self::assertSame(['perPage' => 2, 'from' => 'c9', 'to' => 'c4', 'hasMore' => true], $page->partition('1')->pageMeta());
        self::assertSame(['perPage' => 2, 'hasMore' => false], $page->partition('2')->pageMeta());
    }

    #[Test]
    public function aPartitionedPageNeedsAPartitionedRequest(): void
    {
        $this->expectException(\LogicException::class);

        PagePaginator::make()->partitionableBy('campaign')->paginatePartitions(StubJsonApiRequest::create(), new PartitionedCollectionResult([]));
    }

    #[Test]
    public function partitionKeysAreDistinctAndNoKeysTurnsPartitioningOff(): void
    {
        $paginator = PagePaginator::make()->partitionableBy('campaign', '', 'owner', 'campaign');

        self::assertSame(['campaign', 'owner'], $paginator->partitionKeys());
        self::assertSame([], $paginator->partitionableBy()->partitionKeys());
        self::assertSame(['campaign', 'owner'], $paginator->withDefaultPerPage(5)->withKind('p')->selectedFromMenu()->partitionKeys());
    }

    #[Test]
    public function aStrategyNotPartitioningDescribesTheSamePageSchema(): void
    {
        foreach ([PagePaginator::make(), OffsetPaginator::make(), FixedPagePaginator::make(), CursorPaginator::make()] as $paginator) {
            self::assertEquals($paginator->describePageSchema()->toArray(), $paginator->partitionableBy('x')->partitionableBy()->describePageSchema()->toArray());
            $properties = $paginator->describePageSchema()->toArray()['properties'] ?? null;
            self::assertIsArray($properties);
            self::assertArrayNotHasKey('partition', $properties);
        }
    }

    #[Test]
    public function aPartitioningStrategyDescribesTheKeyAndStampsThem(): void
    {
        $schema = PagePaginator::make()->partitionableBy('campaign', 'owner')->describePageSchema()->toArray();

        self::assertSame(['campaign', 'owner'], self::dig($schema, 'properties', 'partition', 'enum'));
        self::assertSame(['campaign', 'owner'], self::dig($schema, 'x-paginator', 'partitions'));
        self::assertSame(['currentPage', 'perPage', 'from'], self::dig($schema, 'x-page-meta', 'required'));
    }

    #[Test]
    public function aMenuPartitionsThroughTheChildItSelects(): void
    {
        $menu = MultiPaginator::make(PagePaginator::make(), CursorPaginator::make())->partitionableBy('campaign');
        self::assertSame(['campaign'], $menu->partitionKeys());

        // `page[partition]` alone never selects a strategy: the default answers.
        $window = $menu->partitionedWindow(StubJsonApiRequest::create(['page' => ['partition' => 'campaign'], 'filter' => ['campaign' => '1']]));
        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertInstanceOf(OffsetWindow::class, $window->window);

        $request = StubJsonApiRequest::create(['page' => ['partition' => 'campaign', 'kind' => 'cursor'], 'filter' => ['campaign' => '1']]);
        $window = $menu->partitionedWindow($request);
        self::assertInstanceOf(PartitionedWindow::class, $window);
        self::assertInstanceOf(CursorWindow::class, $window->window);
        self::assertInstanceOf(CursorBasedPage::class, $menu->paginatePartitions($request, new PartitionedCollectionResult([]))->partition('1'));

        $anyOf = $menu->describePageMetaSchema()->toArray()['anyOf'] ?? null;
        self::assertIsArray($anyOf);
        self::assertCount(2, $anyOf);
    }

    private static function dig(mixed $value, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
