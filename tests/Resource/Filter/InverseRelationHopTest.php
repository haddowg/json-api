<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Filter;

use haddowg\JsonApi\Collection\LinkRows\InMemoryInverseLinkRows;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterBuilderInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Filter\ThroughReadAccess;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Through\RelationPath;
use haddowg\JsonApi\Resource\ThroughReadGateInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows as Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A filter crosses an inverse relation as one to-many hop, with the related type's scope and
 * read gate applied, and in no other way.
 */
#[CoversClass(ThroughPathResolver::class)]
#[CoversClass(ThroughReadAccess::class)]
#[CoversClass(RelationPath::class)]
#[CoversClass(ArrayFilterHandler::class)]
#[CoversClass(InMemoryInverseLinkRows::class)]
final class InverseRelationHopTest extends TestCase
{
    /**
     * @return iterable<string, array{FilterInterface|FilterBuilderInterface, string, list<string>}>
     */
    public static function crossing(): iterable
    {
        yield 'exists' => [WhereHas::make('inPlaylist', 'playlists'), 'true', ['7', '8']];
        yield 'does not exist' => [WhereDoesntHave::make('unlisted', 'playlists'), 'true', ['9']];
        yield 'a field of the owner' => [Where::make('playlistName', 'name')->through('playlists'), 'Evening', ['8']];
        yield 'the owner ids' => [WhereIdIn::make('playlists'), '1', ['7']];
        yield 'in a group' => [WhereAny::make('any', Where::make('a', 'title'), Where::make('b', 'name')->through('playlists')), 'Morning', ['7']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('crossing')]
    public function aFilterCrossesTheInverse(FilterInterface|FilterBuilderInterface $filter, string $value, array $expected): void
    {
        $server = Fixture::server();
        $handler = (new ArrayFilterHandler())->withRelationReader(self::reader($server, 'tracks'));

        self::assertSame($expected, self::ids($handler->apply(self::resolved($server, $filter), self::tracks(), $value)));
    }

    #[Test]
    public function aRowTheScopeHidesNeverMatches(): void
    {
        $server = Fixture::server();
        $handler = (new ArrayFilterHandler())
            ->withRelationReader(self::reader($server, 'tracks'))
            ->withRowAdmission(static fn(string $path, array $rows): array => \array_values(\array_filter($rows, static fn(mixed $row): bool => Accessor::get($row, 'name') !== 'Morning')));

        self::assertSame(['8'], self::ids($handler->apply(WhereHas::make('inPlaylist', 'playlists'), self::tracks(), 'true')));
        self::assertSame(['7', '9'], self::ids($handler->apply(WhereDoesntHave::make('unlisted', 'playlists'), self::tracks(), 'true')));
        self::assertSame([], self::ids($handler->apply(self::resolved($server, Where::make('playlistName', 'name')->through('playlists')), self::tracks(), 'Morning')));
    }

    #[Test]
    public function theInverseMayBeAnyHopOfThePath(): void
    {
        $server = Fixture::server(
            playlist: [Id::make(), Str::make('name'), BelongsTo::make('opener', 'tracks'), Fixture::items()],
        );
        $tracks = self::tracks();
        $playlists = [];
        foreach (self::playlists() as $index => $playlist) {
            $playlist->opener = $tracks[$index];
            $playlists[] = $playlist;
        }
        $access = ThroughReadAccess::forResolver($server);
        $resource = $server->resourceFor('playlists');

        // From a playlist, through its opening track, to the playlists that hold that track.
        $filter = ThroughPathResolver::forResolver($server)->resolve(Where::make('openerIn', 'name')->through('opener.playlists')->build(), $resource->allFields(), type: 'playlists');
        $exists = ThroughPathResolver::forResolver($server)->resolve(WhereHas::make('openerListed', 'playlists')->through('opener'), $resource->allFields(), type: 'playlists');

        $handler = (new ArrayFilterHandler())->withRelationReader(self::reader($server, 'playlists', $playlists));
        self::assertSame(['1'], self::ids($handler->apply($filter, $playlists, 'Morning')));
        self::assertSame(['1', '2'], self::ids($handler->apply($exists, $playlists, 'true')));
        self::assertSame(
            [['opener', 'playlists', 'opener'], ['playlists', 'tracks', 'opener.playlists']],
            \array_map(static fn(RelationHop $hop): array => [$hop->relation->name(), $hop->parentType, $hop->path], $access->hopsOf($filter, $resource->allFields(), 'playlists')),
        );
    }

    #[Test]
    public function theReadGateSeesTheBoundInverse(): void
    {
        $server = Fixture::server();
        $gate = new class implements ThroughReadGateInterface {
            /** @var list<RelationInterface> */
            public array $asked = [];

            public function canReadThrough(RelationHop $hop, JsonApiRequestInterface $request): bool
            {
                $this->asked[] = $hop->relation;

                return false;
            }
        };
        $access = new ThroughReadAccess(ThroughPathResolver::forResolver($server), $gate);
        $fields = $server->resourceFor('tracks')->allFields();

        foreach ([WhereHas::make('inPlaylist', 'playlists'), Where::make('playlistName', 'name')->through('playlists')->build()] as $filter) {
            self::assertCount(1, $access->refused($access->hopsOf($filter, $fields, 'tracks'), Fixture::request()));
        }
        self::assertSame([Fixture::inverse($server), Fixture::inverse($server)], $gate->asked);
    }

    /**
     * @return iterable<string, array{FilterInterface|FilterBuilderInterface, string}>
     */
    public static function refused(): iterable
    {
        yield 'a pivot after the hop' => [Where::make('added', 'addedAt')->through('playlists.pivot'), 'a path reads an inverse relation\'s pivot row only at its start'];
        yield 'WhereThrough' => [WhereThrough::make('name', 'playlists.name'), 'which WhereThrough and WhereThroughIn can\'t cross'];
        yield 'WhereThrough on the ids' => [WhereThrough::make('playlist', 'playlists'), 'which WhereThrough and WhereThroughIn can\'t cross'];
        yield 'WhereThroughIn' => [WhereThroughIn::make('playlist', 'playlists'), 'which WhereThrough and WhereThroughIn can\'t cross'];
        yield 'inside a group' => [WhereAny::make('any', WhereThrough::make('name', 'playlists.name')), 'which WhereThrough and WhereThroughIn can\'t cross'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aRefusedPathFailsResolution(FilterInterface|FilterBuilderInterface $filter, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        self::resolved(Fixture::server(), $filter);
    }

    #[Test]
    public function aSortCannotCrossIt(): void
    {
        $server = Fixture::server();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('crosses a to-many relation');
        ThroughPathResolver::forResolver($server)->resolveSort(SortByField::make('playlistName', 'name')->through('playlists'), $server->resourceFor('tracks')->allFields(), type: 'tracks');
    }

    #[Test]
    public function aFilterDeclaredOnTheInverseReachesItsOwnPivotRow(): void
    {
        $server = Fixture::server();
        $relation = Fixture::inverse($server);
        $filter = ThroughPathResolver::forResolver($server)->resolve(
            Where::make('from', 'position', '>=')->through('pivot')->build(),
            $server->resourceFor('playlists')->allFields(),
            new RelationHop($relation, 'tracks', 'playlists'),
            'playlists',
        );

        self::assertInstanceOf(Where::class, $filter);
        self::assertTrue($filter->resolvedThrough()?->startsWithPivot());
        self::assertSame('position', $filter->resolvedThrough()->leafColumn());
    }

    #[Test]
    public function withoutAReaderTheHopIsRefusedRatherThanReadOffTheRow(): void
    {
        $server = Fixture::server();
        $filter = self::resolved($server, Where::make('playlistName', 'name')->through('playlists'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('An in-memory row holds no members of the relation "playlists", the inverse of "items"');
        (new ArrayFilterHandler())->apply($filter, self::tracks(), 'Morning');
    }

    #[Test]
    public function theReaderLeavesEveryOtherRelationToTheHandler(): void
    {
        $server = Fixture::server();
        $reader = self::reader($server, 'tracks');

        self::assertNull($reader(self::tracks()[0], 'title', null));
        self::assertNull($reader(self::tracks()[0], 'items', Fixture::items()->build()));
    }

    /**
     * @param list<\stdClass>|null $playlists
     *
     * @return \Closure(mixed, string, ?RelationInterface): (list<mixed>|null)
     */
    private static function reader(Server $server, string $type, ?array $playlists = null): \Closure
    {
        return Fixture::rows($server, $playlists ?? self::playlists())->relationReader($type, static function (string $type, mixed $row): ?string {
            self::assertSame('tracks', $type);
            $id = Accessor::get($row, 'id');

            return \is_string($id) ? $id : null;
        });
    }

    private static function resolved(Server $server, FilterInterface|FilterBuilderInterface $filter): FilterInterface
    {
        return ThroughPathResolver::forResolver($server)->resolve(
            $filter instanceof FilterBuilderInterface ? $filter->build() : $filter,
            $server->resourceFor('tracks')->allFields(),
            type: 'tracks',
        );
    }

    /**
     * @return list<\stdClass>
     */
    private static function tracks(): array
    {
        return [(object) ['id' => '7', 'title' => 'Seven'], (object) ['id' => '8', 'title' => 'Eight'], (object) ['id' => '9', 'title' => 'Nine']];
    }

    /**
     * @return list<\stdClass>
     */
    private static function playlists(): array
    {
        return [
            Fixture::playlist('1', 'Morning', [Fixture::row(1, 'track', 7, 1), Fixture::row(2, 'episode', 9, 2)]),
            Fixture::playlist('2', 'Evening', [Fixture::row(3, 'song', 8, 1)]),
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function ids(mixed $rows): array
    {
        self::assertIsArray($rows);

        return \array_values(\array_map(static fn(mixed $row): mixed => Accessor::get($row, 'id'), $rows));
    }
}
