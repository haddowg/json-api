<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AdditionalProperties;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Server\ResourceRegistry;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Server\Fixture\InverseEpisodeResource;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows as Fixture;
use haddowg\JsonApi\Tests\Server\Fixture\InversePlaylistResource;
use haddowg\JsonApi\Tests\Server\Fixture\InverseTrackResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A server hands out each inverse bound to its forward relation, on every route a data
 * layer reads a relation through.
 */
#[CoversClass(AbstractResource::class)]
#[CoversClass(BelongsToMany::class)]
#[CoversClass(InverseLinkRows::class)]
#[CoversClass(ResourceRegistry::class)]
#[CoversClass(Server::class)]
#[CoversClass(RelationSorts::class)]
final class InverseRelationBindingTest extends TestCase
{
    #[Test]
    public function everyResourceLookupReturnsTheSameBoundCopy(): void
    {
        $resource = Fixture::server()->resourceFor('tracks');
        $relation = $resource->relationNamed('playlists');

        self::assertInstanceOf(BelongsToMany::class, $relation);
        self::assertTrue($relation->isBound());
        self::assertSame($relation, $resource->relationNamedIncludingHidden('playlists'));
        self::assertSame($relation, $resource->relationAtUriFieldName('playlists'));
        self::assertContains($relation, $resource->allFields());
        self::assertSame($resource->allFields(), $resource->allFields());
    }

    #[Test]
    public function theLinkRowsComeFromTheForwardRelation(): void
    {
        $rows = Fixture::inverse(Fixture::server())->inverseLinkRows();

        self::assertNotNull($rows);
        self::assertSame(\ArrayObject::class, $rows->through());
        self::assertSame(['playlist', 'itemType', 'itemId'], [$rows->ownerField(), $rows->typeField(), $rows->idField()]);
        self::assertSame(['track', 'song'], $rows->storedTypes());
        self::assertSame(['playlists', 'tracks'], [$rows->ownerType, $rows->memberType]);
        self::assertFalse($rows->storesAlternateKeys());
        self::assertSame([7], $rows->keyForms(7));

        $alternate = Fixture::inverse(Fixture::server(playlist: [Id::make(), Fixture::items()->storesAlternateKeys()]))->inverseLinkRows();
        self::assertTrue($alternate?->storesAlternateKeys());
    }

    #[Test]
    public function thePivotFieldsSortsAndFiltersAreInherited(): void
    {
        $server = Fixture::server(playlist: [
            Id::make(),
            Str::make('name')->sortable(),
            Fixture::items()
                ->fields(Integer::make('position'), Str::make('note')->storedAs('comment'), Str::make('label')->computedUsing(static fn(): string => 'x'), AdditionalProperties::make())
                ->withFilters(Where::make('minPosition', 'pivot.position', '>='), Where::make('note', 'pivot.comment'), Where::make('name', 'name')),
        ], track: [
            Id::make(),
            Fixture::playlists()->withFilters(Where::make('note', 'name'))->withSorts(SortByField::make('own')),
        ]);
        $relation = Fixture::inverse($server);

        self::assertSame(['position', 'note', 'label'], \array_map(static fn(FieldInterface $field): string => $field->name(), $relation->pivotFields()));
        self::assertSame(['position', 'note'], \array_map(static fn(FieldInterface $field): string => $field->name(), $relation->storedPivotFields()));
        self::assertSame([], $relation->writablePivotFields(true));
        self::assertNotNull($relation->pivotAdditionalProperties());
        self::assertSame(\ArrayObject::class, $relation->pivotThrough());
        self::assertSame('playlist', $relation->pivotRelatedSide());

        // The forward relation accepts only its pivot filters, so only those are inherited,
        // and the inverse's own wins a shared key.
        $filters = $relation->allFilters();
        self::assertSame(['minPosition', 'note'], \array_map(static fn(FilterInterface $filter): string => $filter->key(), $filters));
        self::assertInstanceOf(Where::class, $filters[1]);
        self::assertSame('name', $filters[1]->column);

        self::assertSame(['name', 'own', 'position', 'note'], \array_map(static fn(SortInterface $sort): string => $sort->key(), RelationSorts::vocabulary($relation, $server)));
    }

    #[Test]
    public function theForwardOrderIsIgnored(): void
    {
        $playlist = [Id::make(), Str::make('name')->sortable(), Fixture::items()->positionedBy('position')->defaultSort(new SortDirective(SortByField::make('addedAt'), true))];
        $plain = Fixture::server(playlist: $playlist);
        self::assertSame([], RelationSorts::defaultFor(Fixture::inverse($plain), $plain));
        self::assertNull(Fixture::inverse($plain)->positionField());

        $own = new SortDirective(SortByField::make('position'), false);
        $sorted = Fixture::server(playlist: $playlist, track: [Id::make(), Fixture::playlists()->defaultSort($own)]);
        self::assertSame([$own], RelationSorts::defaultFor(Fixture::inverse($sorted), $sorted));
    }

    #[Test]
    public function twoServersDeclaringTheForwardRelationDifferentlyBindTheirOwn(): void
    {
        $first = Fixture::server();
        $second = Fixture::server(playlist: [Id::make(), Fixture::items()->identifiedByRows(owner: 'list', type: 'kind', id: 'key')->fields(Str::make('note'))]);

        self::assertSame('playlist', Fixture::inverse($first)->inverseLinkRows()?->ownerField());
        self::assertSame('list', Fixture::inverse($second)->inverseLinkRows()?->ownerField());
        self::assertSame(['note'], \array_map(static fn(FieldInterface $field): string => $field->name(), Fixture::inverse($second)->pivotFields()));
    }

    #[Test]
    public function aResourceClonedForAnotherServerBindsThere(): void
    {
        $first = Fixture::server();
        $second = Fixture::server(playlist: [Id::make(), Fixture::items()->identifiedByRows(owner: 'list', type: 'kind', id: 'key')]);
        $resource = $first->resourceFor('tracks');
        $resource->allFields();

        $clone = clone $resource;
        $clone->setSerializerResolver($second);
        $relation = $clone->relationNamed('playlists');

        self::assertInstanceOf(BelongsToMany::class, $relation);
        self::assertSame('list', $relation->inverseLinkRows()?->ownerField());
        self::assertSame('playlist', Fixture::inverse($first)->inverseLinkRows()?->ownerField());
    }

    #[Test]
    public function aResourceWithNoServerOrNoForwardRelationLeavesTheInverseUnbound(): void
    {
        $standalone = new InverseTrackResource([Id::make(), Fixture::playlists()]);
        $relation = $standalone->relationNamed('playlists');
        self::assertInstanceOf(BelongsToMany::class, $relation);
        self::assertFalse($relation->isBound());

        self::assertFalse(Fixture::inverse(Fixture::server(playlist: [Id::make()]))->isBound());
    }

    #[Test]
    public function aResourceWithoutAnInverseKeepsItsFields(): void
    {
        $resource = Fixture::server()->resourceFor('playlists');

        self::assertSame($resource->unboundFields(), $resource->allFields());
    }

    #[Test]
    public function relationsDeclaredOutsideAResourceBindEitherWay(): void
    {
        $forward = Fixture::items()->build();
        $inverse = Fixture::playlists()->build();
        $declared = ['playlists' => [$forward], 'tracks' => [$inverse, BelongsToMany::make('charts', 'charts')->build()]];

        // Both ends standalone, on a server with neither Resource.
        $server = Server::make()->withStandaloneRelations(static fn(string $type): ?array => $declared[$type] ?? null);
        self::assertSame([$forward], $server->standaloneRelations('playlists'));
        self::assertSame([], $server->standaloneRelations('episodes'));
        $bound = $server->bindRelations('tracks', $declared['tracks']);

        self::assertInstanceOf(BelongsToMany::class, $bound[0]);
        self::assertSame($forward, $bound[0]->inverseLinkRows()?->forward);
        self::assertSame($declared['tracks'][1], $bound[1]);
        self::assertSame($bound, $server->bindRelations('tracks', $declared['tracks']));
        self::assertSame($bound, $server->bindRelations('tracks', $bound));

        // A standalone inverse of a Resource's relation.
        $onResource = Fixture::server()->bindRelations('tracks', [$inverse]);
        self::assertInstanceOf(BelongsToMany::class, $onResource[0]);
        self::assertTrue($onResource[0]->isBound());

        // A Resource's inverse of a standalone relation.
        $mixed = Server::make()
            ->withContainer(static fn(string $class): object => new InverseTrackResource([Id::make(), Fixture::playlists()]))
            ->register(InverseTrackResource::class)
            ->withStandaloneRelations(static fn(string $type): ?array => $declared[$type] ?? null);
        self::assertSame($forward, Fixture::inverse($mixed)->inverseLinkRows()?->forward);
    }

    #[Test]
    public function oneInstanceDeclaredForTwoTypesBindsToEach(): void
    {
        $server = Fixture::server();
        $relation = Fixture::playlists()->build();
        $storedTypes = static function (RelationInterface $bound): array {
            self::assertInstanceOf(BelongsToMany::class, $bound);

            return $bound->inverseLinkRows()?->storedTypes() ?? [];
        };

        self::assertSame(['track', 'song'], $storedTypes($server->bindRelations('tracks', [$relation])[0]));
        self::assertSame(['episode'], $storedTypes($server->bindRelations('episodes', [$relation])[0]));
    }

    #[Test]
    public function anInverseBindsOnceItsOwnerTypeIsRegistered(): void
    {
        $fields = [
            InversePlaylistResource::class => [Id::make(), Fixture::items()],
            InverseTrackResource::class => [Id::make(), Fixture::playlists()],
            InverseEpisodeResource::class => [Id::make()],
        ];
        $registry = new ResourceRegistry();
        $registry->setResolver(static fn(string $class): object => new $class($fields[$class] ?? []));
        $registry->register(InverseTrackResource::class);
        $bound = static function () use ($registry): bool {
            $relation = $registry->resourceFor('tracks')->relationNamed('playlists');

            return $relation instanceof BelongsToMany && $relation->isBound();
        };

        self::assertFalse($bound());
        $registry->register(InversePlaylistResource::class);
        self::assertTrue($bound());
    }

    #[Test]
    public function theForwardRelationIsUntouched(): void
    {
        $forward = Fixture::server()->resourceFor('playlists')->relationNamed('items');

        self::assertInstanceOf(MorphToMany::class, $forward);
        self::assertNotSame([], $forward->writablePivotFields(true));
    }
}
