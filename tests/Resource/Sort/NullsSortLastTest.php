<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Sort;

use haddowg\JsonApi\Collection\Keyset\InMemoryKeyset;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\LinkRowFields;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortArmInterface;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Null is the largest value on every in-memory ordering path, as it is on a cursor page:
 * last when ascending, first when descending, with ties left to the next directive.
 */
#[CoversClass(ArraySortHandler::class)]
#[CoversClass(InMemoryLinkRows::class)]
final class NullsSortLastTest extends TestCase
{
    #[Test]
    public function aFieldSortPutsNullsLastAscendingAndFirstDescending(): void
    {
        $handler = new ArraySortHandler();

        self::assertSame(['c', 'a', 'd', 'b', 'e'], self::ids($handler->apply([new SortDirective(SortByField::make('rank'), false)], self::rows())));
        self::assertSame(['b', 'e', 'd', 'a', 'c'], self::ids($handler->apply([new SortDirective(SortByField::make('rank'), true)], self::rows())));
    }

    #[Test]
    public function aCascadeBreaksTiesAmongNullsWithTheNextDirective(): void
    {
        $handler = new ArraySortHandler();

        self::assertSame(['c', 'a', 'd', 'e', 'b'], self::ids($handler->apply([
            new SortDirective(SortByField::make('rank'), false),
            new SortDirective(SortByField::make('name'), true),
        ], self::rows())));
        self::assertSame(['e', 'b', 'd', 'a', 'c'], self::ids($handler->apply([
            new SortDirective(SortByField::make('rank'), true),
            new SortDirective(SortByField::make('name'), true),
        ], self::rows())));

        // A null secondary key sorts last among the primary's ties.
        self::assertSame(['a', 'd', 'c', 'b', 'e'], self::ids($handler->apply([
            new SortDirective(SortByField::make('group'), false),
            new SortDirective(SortByField::make('rank'), false),
        ], self::rows())));
    }

    #[Test]
    public function anArmsNullKeySortsTheSameWay(): void
    {
        $arm = new class implements ArraySortArmInterface {
            public function supports(SortInterface $sort): bool
            {
                return $sort->key() === 'weight';
            }

            public function value(SortInterface $sort, mixed $row): mixed
            {
                return \is_array($row) ? $row['rank'] ?? null : null;
            }
        };
        $weight = new class implements SortInterface {
            public function key(): string
            {
                return 'weight';
            }
        };

        self::assertSame(['c', 'a', 'd', 'b', 'e'], self::ids((new ArraySortHandler([$arm]))->apply([new SortDirective($weight, false)], self::rows())));
        self::assertSame(['b', 'e', 'd', 'a', 'c'], self::ids((new ArraySortHandler([$arm]))->apply([new SortDirective($weight, true)], self::rows())));
    }

    #[Test]
    public function theOffsetOrderMatchesTheCursorOrder(): void
    {
        $rows = \array_map(static fn(array $row): object => (object) $row, self::rows());
        $handler = new ArraySortHandler();

        foreach ([false, true] as $descending) {
            $offset = $handler->apply([new SortDirective(SortByField::make('rank'), $descending), new SortDirective(SortByField::make('id'), $descending)], $rows);
            $cursor = (new InMemoryKeyset())->sort($rows, [new KeysetColumn('rank', $descending), new KeysetColumn('id', $descending)]);

            self::assertSame($cursor, $offset);
        }
    }

    #[Test]
    public function linkRowsSortByAPivotFieldWithNullsLast(): void
    {
        $members = [
            new IdentifiedMember('tracks', 1, row: ['itemType' => 'tracks', 'itemId' => 1, 'rating' => null]),
            new IdentifiedMember('tracks', 2, row: ['itemType' => 'tracks', 'itemId' => 2, 'rating' => 4]),
            new IdentifiedMember('albums', 3, row: ['itemType' => 'albums', 'itemId' => 3, 'rating' => null]),
            new IdentifiedMember('albums', 4, row: ['itemType' => 'albums', 'itemId' => 4, 'rating' => 2]),
        ];
        $fields = new LinkRowFields(\stdClass::class, 'owner', 'itemType', 'itemId', ['tracks', 'albums']);
        $rows = new InMemoryLinkRows();
        $rating = SortByField::make('rating', 'pivot.rating');

        // Ties keep the tiebreak order, type then id.
        self::assertSame([4, 2, 3, 1], self::memberIds($rows->apply($members, new LinkRowQuery([new SortDirective($rating, false)], fields: $fields))->items));
        self::assertSame([3, 1, 2, 4], self::memberIds($rows->apply($members, new LinkRowQuery([new SortDirective($rating, true)], fields: $fields))->items));
    }

    #[Test]
    public function aLinkRowWithNoTypeOrIdBreaksTiesLast(): void
    {
        $members = [
            new IdentifiedMember('tracks', 7, row: ['itemType' => null, 'itemId' => 7]),
            new IdentifiedMember('tracks', 5, row: ['itemType' => 'tracks', 'itemId' => 5]),
            new IdentifiedMember('tracks', 6, row: ['itemType' => 'tracks', 'itemId' => null]),
        ];

        $ordered = (new InMemoryLinkRows())->apply($members, new LinkRowQuery(fields: new LinkRowFields(\stdClass::class, 'owner', 'itemType', 'itemId', ['tracks', 'albums'])))->items;

        self::assertSame([5, 6, 7], self::memberIds($ordered));
    }

    #[Test]
    public function anIdentifiedRelationsDefaultOrderPutsNullsLast(): void
    {
        $relation = MorphToMany::make('items', ['tracks'])
            ->identifiedBy(static fn(mixed $parent): array => \is_array($parent) && \is_array($parent['items'] ?? null) ? $parent['items'] : [])
            ->fields(Integer::make('rating'))
            ->defaultSort(new SortDirective(SortByField::make('rating'), false))
            ->build();
        $parent = ['items' => [['tracks', 1, ['rating' => null]], ['tracks', 2, ['rating' => 3]], ['tracks', 3, ['rating' => 1]]]];

        $request = new JsonApiRequest(new ServerRequest('GET', '/libraries/1'));
        $query = LinkRowQuery::resolve($relation, request: $request);
        $ordered = (new InMemoryLinkRows())->apply($relation->identifiedMembers($parent, $request), $query)->items;

        self::assertSame([3, 2, 1], self::memberIds($ordered));
    }

    /**
     * @return list<array{id: string, name: string, group: string, rank: int|null}>
     */
    private static function rows(): array
    {
        return [
            ['id' => 'a', 'name' => 'Ana', 'group' => 'x', 'rank' => 2],
            ['id' => 'b', 'name' => 'Ben', 'group' => 'y', 'rank' => null],
            ['id' => 'c', 'name' => 'Cal', 'group' => 'y', 'rank' => 1],
            ['id' => 'd', 'name' => 'Dee', 'group' => 'x', 'rank' => 3],
            ['id' => 'e', 'name' => 'Eve', 'group' => 'y', 'rank' => null],
        ];
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $rows): array
    {
        self::assertIsArray($rows);

        $ids = [];
        foreach ($rows as $row) {
            $id = \is_array($row) || \is_object($row) ? Accessor::get($row, 'id') : null;
            self::assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param iterable<IdentifiedMember> $members
     *
     * @return list<int|string>
     */
    private static function memberIds(iterable $members): array
    {
        $ids = [];
        foreach ($members as $member) {
            $ids[] = $member->id;
        }

        return $ids;
    }
}
