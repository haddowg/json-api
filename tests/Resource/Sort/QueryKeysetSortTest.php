<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Sort;

use haddowg\JsonApi\Collection\Keyset\InMemoryKeyset;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortArmInterface;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\UnsupportedSort;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sort ordering by a query expression can order a cursor page, its value read back
 * from the query, and nothing in memory can evaluate it.
 */
#[CoversClass(KeysetResolver::class)]
#[CoversClass(KeysetColumn::class)]
#[CoversClass(InMemoryKeyset::class)]
#[CoversClass(ArraySortHandler::class)]
final class QueryKeysetSortTest extends TestCase
{
    #[Test]
    public function theKeysetResolverTakesItAsALevelNamedByItsKey(): void
    {
        $sort = new PlayCountSort();

        $columns = (new KeysetResolver())->resolve(['-plays', 'title'], [$sort, SortByField::make('title')], [], 'id');

        self::assertEquals([
            new KeysetColumn('plays', true, $sort),
            new KeysetColumn('title', false),
            new KeysetColumn('id', false),
        ], $columns);
    }

    #[Test]
    public function itsCursorValueIsReadBackUnderItsKey(): void
    {
        $column = new KeysetColumn('plays', false, new PlayCountSort());

        $read = [];
        $value = $column->valueOf((object) ['id' => 1], static function (object $row, string $key) use (&$read): int {
            $read[] = $key;

            return 42;
        });

        self::assertSame(42, $value);
        self::assertSame(['plays'], $read);
    }

    #[Test]
    public function theInMemorySortHandlerRefusesItBeforeAnyArm(): void
    {
        $arm = new class implements ArraySortArmInterface {
            public function supports(SortInterface $sort): bool
            {
                return true;
            }

            public function value(SortInterface $sort, mixed $row): mixed
            {
                return 0;
            }
        };

        $this->expectException(UnsupportedSort::class);

        (new ArraySortHandler([$arm]))->apply([new SortDirective(new PlayCountSort(), false)], [(object) ['id' => 1]]);
    }

    #[Test]
    public function theInMemoryKeysetRefusesIt(): void
    {
        $this->expectException(UnsupportedSort::class);
        $this->expectExceptionCode(500);

        (new InMemoryKeyset())->sort([(object) ['id' => 1], (object) ['id' => 2]], [new KeysetColumn('plays', false, new PlayCountSort()), new KeysetColumn('id', false)]);
    }
}

final class PlayCountSort implements QueryKeysetSortInterface
{
    public function key(): string
    {
        return 'plays';
    }
}
