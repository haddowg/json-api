<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Filter;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\Filter\Internal\IdFilterColumn;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Tests\Double\ReversingIdEncoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An id filter declared with no column compares the column the type's `Id` reads, so a
 * type whose wire id is an alternate key filters by it. A declared column, a filter keyed
 * by a relation and an `Id` whose wire id is no column's value keep what they had.
 */
#[CoversClass(IdFilterColumn::class)]
#[CoversClass(WhereIdIn::class)]
#[CoversClass(WhereIdNotIn::class)]
#[CoversClass(ThroughPathResolver::class)]
final class IdFilterColumnTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldInterface, string}>
     */
    public static function ids(): iterable
    {
        yield 'the default id' => [Id::make()->build(), 'id'];
        yield 'an id named for its column' => [Id::make('identifier')->build(), 'identifier'];
        yield 'an id stored in another column' => [Id::make()->storedAs('identifier')->build(), 'identifier'];
        yield 'a hooked read of a column' => [Id::make()->storedAs('identifier')->extractUsing(static fn(mixed $row): mixed => $row)->build(), 'identifier'];
        yield 'a computed id' => [Id::make()->computed()->build(), 'id'];
        yield 'an id rendered by a hook' => [Id::make('identifier')->serializeUsing(static fn(mixed $row): string => 'x')->build(), 'id'];
    }

    #[Test]
    #[DataProvider('ids')]
    public function anUndeclaredColumnFollowsTheId(FieldInterface $id, string $column): void
    {
        foreach ([WhereIdIn::make()->build(), WhereIdNotIn::make()->build(), WhereIdIn::make('identifiers')->build()] as $filter) {
            $applied = IdFilterColumn::apply($filter, [$id]);
            self::assertInstanceOf($filter::class, $applied);
            self::assertSame($column, $applied->targetColumn());
            self::assertFalse($applied->columnDeclared);
        }
    }

    #[Test]
    public function aDeclaredColumnIsKept(): void
    {
        $fields = [Id::make('identifier')->build()];

        foreach ([WhereIdIn::make('id', 'id')->build(), WhereIdNotIn::make('id', 'pk')->build()] as $filter) {
            $applied = IdFilterColumn::apply($filter, $fields);
            self::assertInstanceOf($filter::class, $applied);
            self::assertSame($filter->column, $applied->column);
            self::assertTrue($applied->columnDeclared);
        }
    }

    #[Test]
    public function aFilterKeyedByARelationComparesItsIdsThroughIt(): void
    {
        $fields = [Id::make('identifier')->build(), BelongsTo::make('artist', 'artists')->build()];
        $resolver = new ThroughPathResolver(static fn(string $type): ?array => $type === 'artists' ? [Id::make('identifier')->build(), Str::make('name')->build()] : null);

        $filter = $resolver->resolve(WhereIdIn::make('artist')->build(), $fields);

        self::assertInstanceOf(WhereIdIn::class, $filter);
        self::assertSame('artist', $filter->throughRelations());
        self::assertSame('id', $filter->column);
        self::assertSame('identifier', $filter->resolvedThrough()?->leafColumn());
    }

    #[Test]
    public function aThroughIdLeafIsTheReachedIdWhateverItsName(): void
    {
        $fields = [Id::make()->build(), BelongsTo::make('artist', 'artists')->build()];

        foreach ([Id::make('identifier')->build(), Id::make()->storedAs('identifier')->build()] as $artistId) {
            $resolver = new ThroughPathResolver(static fn(string $type): ?array => $type === 'artists' ? [$artistId, Str::make('name')->build()] : null);

            foreach ([WhereIdIn::make('by')->through('artist')->build(), WhereIdNotIn::make('artist')->build()] as $filter) {
                $resolved = $resolver->resolve($filter, $fields);
                self::assertInstanceOf(WhereIdIn::class === $filter::class ? WhereIdIn::class : WhereIdNotIn::class, $resolved);
                self::assertSame($artistId, $resolved->resolvedThrough()?->leafId());
                self::assertSame('identifier', $resolved->resolvedThrough()->leafColumn());
            }
        }
    }

    #[Test]
    public function aSortThroughToTheRelatedIdFindsItWhateverItsName(): void
    {
        $fields = [Id::make()->build(), BelongsTo::make('artist', 'artists')->build()];

        foreach ([Id::make('identifier')->build(), Id::make()->storedAs('identifier')->build()] as $artistId) {
            $resolver = new ThroughPathResolver(static fn(string $type): ?array => $type === 'artists' ? [$artistId, Str::make('name')->build()] : null);

            $sort = $resolver->resolveSort(SortByField::make('artistId', 'id')->through('artist'), $fields);
            self::assertInstanceOf(SortByField::class, $sort);
            self::assertSame('identifier', $sort->resolvedThrough()?->leafColumn());
        }
    }

    #[Test]
    public function anIdWhoseWireIdIsNoColumnIsComparedByPrimaryKeyThroughARelationToo(): void
    {
        $fields = [Id::make()->build(), BelongsTo::make('artist', 'artists')->build()];

        foreach ([Id::make()->storedAs('identifier')->serializeUsing(static fn(mixed $row): string => 'x')->build(), Id::make()->computed()->build()] as $artistId) {
            $resolver = new ThroughPathResolver(static fn(string $type): ?array => $type === 'artists' ? [$artistId] : null);

            $own = $resolver->resolve(WhereIdIn::make()->build(), [$artistId]);
            self::assertInstanceOf(WhereIdIn::class, $own);
            self::assertSame('id', $own->column);

            $leaf = $resolver->resolve(WhereIdIn::make('artist')->build(), $fields);
            self::assertInstanceOf(WhereIdIn::class, $leaf);
            self::assertSame('id', $leaf->atLeaf()->column);

            $sort = $resolver->resolveSort(SortByField::make('artistId', 'id')->through('artist'), $fields);
            self::assertInstanceOf(SortByField::class, $sort);
            self::assertSame('id', $sort->resolvedThrough()?->leafColumn());
        }
    }

    #[Test]
    public function aFilterConstructedDirectlyFollowsTheIdAsABuiltOneDoes(): void
    {
        $fields = [Id::make('identifier')->build()];

        $column = static function (FilterInterface $filter): string {
            self::assertTrue($filter instanceof WhereIdIn || $filter instanceof WhereIdNotIn);

            return $filter->column;
        };

        self::assertSame('identifier', $column(IdFilterColumn::apply(new WhereIdIn(), $fields)));
        self::assertSame('identifier', $column(IdFilterColumn::apply(new WhereIdNotIn('exclude'), $fields)));
        self::assertSame('pk', $column(IdFilterColumn::apply(new WhereIdIn('id', 'pk'), $fields)));
        self::assertSame('id', $column(IdFilterColumn::apply(new WhereIdIn('id', 'id', columnDeclared: true), $fields)));
    }

    /**
     * @return iterable<string, array{FieldInterface, string}>
     */
    public static function sortableIds(): iterable
    {
        yield 'named for its column' => [Id::make('identifier')->sortable()->build(), 'identifier'];
        yield 'stored in another column' => [Id::make()->storedAs('identifier')->sortable()->build(), 'identifier'];
        yield 'named for another column' => [Id::make('uuid')->sortable()->build(), 'uuid'];
        yield 'the default id' => [Id::make()->sortable()->build(), 'id'];
        yield 'a computed id' => [Id::make()->computed()->sortable()->build(), 'id'];
        yield 'an id rendered by a hook' => [Id::make('identifier')->serializeUsing(static fn(mixed $row): string => 'x')->sortable()->build(), 'id'];
    }

    #[Test]
    #[DataProvider('sortableIds')]
    public function aSortableIdIsSortedAsIdByItsLookupColumn(FieldInterface $id, string $column): void
    {
        $resource = new SortableIdResource($id);

        $sorts = $resource->allSorts();
        self::assertCount(1, $sorts);
        self::assertInstanceOf(SortByField::class, $sorts[0]);
        self::assertSame(['id', $column], [$sorts[0]->key(), $sorts[0]->column]);
    }

    #[Test]
    public function aResourceBuildsItsIdFiltersOntoItsIdsColumn(): void
    {
        $filters = (new AlternateKeyArtistResource())->allFilters();

        self::assertInstanceOf(WhereIdIn::class, $filters[0]);
        self::assertSame('identifier', $filters[0]->column);
        self::assertInstanceOf(WhereIdNotIn::class, $filters[1]);
        self::assertSame('identifier', $filters[1]->column);
        self::assertInstanceOf(WhereIdIn::class, $filters[2]);
        self::assertSame('id', $filters[2]->column);
    }

    #[Test]
    public function theResolverPointsAFamilysIdFilterAtTheIdsColumn(): void
    {
        $resolver = new ThroughPathResolver(static fn(string $type): ?array => null);

        $filter = $resolver->resolve(WhereIdIn::make('mine')->build(), (new AlternateKeyArtistResource())->allFields());

        self::assertInstanceOf(WhereIdIn::class, $filter);
        self::assertSame('identifier', $filter->column);
    }

    /**
     * @return iterable<string, array{FieldInterface, string, list<object>}>
     */
    public static function encodedIds(): iterable
    {
        $rows = [(object) ['id' => 12, 'code' => 'ab12'], (object) ['id' => 34, 'code' => 'cd34']];

        yield 'an encoded alternate key' => [Id::make('code')->encodeUsing(new ReversingIdEncoder())->build(), '43dc', $rows];
        yield 'an encoded primary key' => [Id::make()->encodeUsing(new ReversingIdEncoder())->build(), '43', $rows];
        yield 'an encoded uuid kept in capitals' => [
            Id::make('code')->encodeUsing(new ReversingIdEncoder())->build(),
            \strrev('0193a5c2-7d1e-7c3a-9b1f-2a4e6c8d0f12'),
            [(object) ['id' => 1, 'code' => 'ab12'], (object) ['id' => 2, 'code' => '0193A5C2-7D1E-7C3A-9B1F-2A4E6C8D0F12']],
        ];
    }

    /**
     * @param list<object> $rows
     */
    #[Test]
    #[DataProvider('encodedIds')]
    public function theInMemoryHandlerDecodesAnEncodedIdBeforeComparing(FieldInterface $id, string $wireId, array $rows): void
    {
        $handler = new ArrayFilterHandler();

        $in = IdFilterColumn::apply(WhereIdIn::make()->build(), [$id]);
        self::assertSame([$rows[1]], $handler->apply($in, $rows, $wireId));

        $notIn = IdFilterColumn::apply(WhereIdNotIn::make()->build(), [$id]);
        self::assertSame([$rows[0]], $handler->apply($notIn, $rows, $wireId));

        // A declared column that isn't the id's compares the values as sent.
        $declared = IdFilterColumn::apply(WhereIdIn::make('id', 'other')->build(), [$id]);
        self::assertSame([], $handler->apply($declared, [(object) ['other' => 'x']], \strrev('x') . 'z'));
    }

    #[Test]
    public function theInMemoryHandlerMatchesTheAlternateKey(): void
    {
        $rows = [(object) ['id' => 1, 'identifier' => 'a1b2'], (object) ['id' => 2, 'identifier' => 'c3d4']];
        $filter = (new AlternateKeyArtistResource())->allFilters()[0];
        self::assertInstanceOf(FilterInterface::class, $filter);

        self::assertSame([$rows[1]], (new ArrayFilterHandler())->apply($filter, $rows, 'c3d4'));
        self::assertSame([], (new ArrayFilterHandler())->apply($filter, $rows, '2'));
    }
}

final class AlternateKeyArtistResource extends AbstractResource
{
    public static string $type = 'artists';

    public function fields(): array
    {
        return [
            Id::make('identifier'),
            Str::make('name'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereIdIn::make(),
            WhereIdNotIn::make('exclude'),
            WhereIdIn::make('pk', 'id'),
        ];
    }
}

final class SortableIdResource extends AbstractResource
{
    public static string $type = 'artists';

    public function __construct(private readonly FieldInterface $id) {}

    public function fields(): array
    {
        return [$this->id];
    }
}
