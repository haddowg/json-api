<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Collection\Keyset;

use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\InMemoryKeyset;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Rows sorted by a `DateInterval` in memory: the cursor pages hold each row once, in both
 * directions, and a plain sort gives the same order.
 */
#[CoversClass(CursorTokenMinter::class)]
#[CoversClass(InMemoryKeyset::class)]
#[CoversClass(ArraySortHandler::class)]
#[Group('spec:pagination')]
final class IntervalKeysetTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<int>, int<1, max>}>
     */
    public static function walks(): iterable
    {
        // An interval orders by its text, whose `+` comes before `-`.
        $ascending = [4, 1, 6, 2, 8, 3, 5, 7, 9];
        // The id breaks ties in the direction of the sort.
        $descending = \array_reverse($ascending);

        foreach ([1, 2, 3, 4] as $limit) {
            yield 'ascending by ' . $limit => ['length', $ascending, $limit];
            yield 'descending by ' . $limit => ['-length', $descending, $limit];
        }
    }

    /**
     * @param list<int>   $expected
     * @param int<1, max> $limit
     */
    #[Test]
    #[DataProvider('walks')]
    public function everyPageForwardAndBackHoldsEachRowOnce(string $sort, array $expected, int $limit): void
    {
        $page = self::fetch(new CursorWindow($limit), $sort);
        $forward = [self::ids($page)];
        while ($page->hasMore) {
            self::assertLessThan(\count($expected), \count($forward), 'The forward walk does not end.');
            $page = self::fetch(new CursorWindow($limit, after: (new CursorCodec())->decode((string) $page->cursorAfter, 'page[after]')), $sort);
            $forward[] = self::ids($page);
        }
        self::assertSame(\array_chunk($expected, $limit), $forward);

        $back = [self::ids($page)];
        while ($page->hasPrevious) {
            self::assertLessThanOrEqual(\count($expected), \count($back), 'The backward walk does not end.');
            $page = self::fetch(new CursorWindow($limit, before: (new CursorCodec())->decode((string) $page->cursorBefore, 'page[before]')), $sort);
            if (self::ids($page) !== []) {
                \array_unshift($back, self::ids($page));
            }
        }
        self::assertSame($expected, \array_merge(...$back));
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('walks')]
    public function aPlainSortGivesTheOrderOfTheCursorPages(string $sort, array $expected, int $limit): void
    {
        $sorted = (new ArraySortHandler())->apply([
            new SortDirective(SortByField::make('length'), \str_starts_with($sort, '-')),
            new SortDirective(SortByField::make('id'), \str_starts_with($sort, '-')),
        ], self::tracks());

        self::assertIsArray($sorted);
        self::assertSame($expected, \array_map(static fn(mixed $track): mixed => Accessor::get($track, 'id'), $sorted));
    }

    #[Test]
    public function anIntervalIsItsFixedWidthText(): void
    {
        $negative = new \DateInterval('P1Y2M3DT4H5M6S');
        $negative->invert = 1;

        self::assertSame('+P00Y00M00DT00H03M30S', CursorTokenMinter::coerce(new \DateInterval('PT3M30S')));
        self::assertSame('-P01Y02M03DT04H05M06S', CursorTokenMinter::coerce($negative));
        self::assertNull(CursorTokenMinter::coerce(new \stdClass()));
    }

    /**
     * @return list<object>
     */
    private static function tracks(): array
    {
        $track = static function (int $id, ?string $length, bool $negative = false): object {
            $interval = $length === null ? null : new \DateInterval($length);
            if ($interval !== null && $negative) {
                $interval->invert = 1;
            }

            return (object) ['id' => $id, 'length' => $interval];
        };

        return [
            $track(8, 'PT10M'),
            $track(1, 'PT3M30S'),
            $track(5, 'PT2M', true),
            $track(9, null),
            $track(2, 'PT10M'),
            $track(4, 'PT45S'),
            $track(3, 'PT1M', true),
            $track(7, null),
            $track(6, 'PT3M30S'),
        ];
    }

    /**
     * @return CursorCollectionResult<object>
     */
    private static function fetch(CursorWindow $window, string $sort): CursorCollectionResult
    {
        $keyset = new InMemoryKeyset();
        $columns = (new KeysetResolver())->resolve([$sort], [SortByField::make('length')], [], 'id');
        $backward = $window->before !== null;
        $order = $backward ? \array_map(static fn(KeysetColumn $column): KeysetColumn => $column->flipped(), $columns) : $columns;

        $rows = $keyset->sort(self::tracks(), $order);
        $boundary = $window->before ?? $window->after;
        if ($boundary !== null) {
            $rows = $keyset->after($rows, $boundary, $order);
        }
        $page = \array_slice($rows, 0, $window->limit);

        return (new CursorTokenMinter(new CursorCodec()))->mint(
            $window,
            $columns,
            $backward ? \array_reverse($page) : $page,
            \count($rows) > $window->limit,
            static fn(object $row, string $column): string|int|float|bool|null => CursorTokenMinter::coerce(Accessor::get($row, $column)),
        );
    }

    /**
     * @param CursorCollectionResult<object> $result
     *
     * @return list<int>
     */
    private static function ids(CursorCollectionResult $result): array
    {
        $ids = [];
        foreach ($result->items as $item) {
            $id = Accessor::get($item, 'id');
            self::assertIsInt($id);
            $ids[] = $id;
        }

        return $ids;
    }
}
