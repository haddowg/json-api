<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server\Fixture;

use haddowg\JsonApi\Collection\LinkRows\InMemoryInverseLinkRows;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

/**
 * Playlists holding tracks and episodes through link rows, and the inverse from a track to
 * its playlists. A playlist is a `stdClass` with its rows on `items`; a row's `itemType`
 * is `track`, the legacy `song`, or `episode`.
 */
final class InverseLinkRows
{
    public const array TYPES = ['track' => 'tracks', 'song' => 'tracks', 'episode' => 'episodes'];

    /**
     * `playlists.items`, whose type map has two stored values for tracks, so a hook writes it.
     */
    public static function items(): MorphToManyBuilder
    {
        return MorphToMany::make('items', ['tracks', 'episodes'])
            ->through(\ArrayObject::class)
            ->identifiedByRows(owner: 'playlist', type: 'itemType', id: 'itemId', typeMap: self::TYPES)
            ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
            ->fields(Integer::make('position'), DateTime::make('addedAt')->readOnly());
    }

    public static function playlists(): BelongsToManyBuilder
    {
        return BelongsToMany::make('playlists', 'playlists')->inverseOf('items');
    }

    /**
     * @param list<FieldInterface|FieldBuilderInterface>|null $playlist the playlists type's fields, else its default ones
     * @param list<FieldInterface|FieldBuilderInterface>|null $track    the tracks type's fields, else its default ones
     */
    public static function server(?array $playlist = null, ?array $track = null, ?RelationshipLinkageInterface $linkage = null): Server
    {
        $fields = [
            InversePlaylistResource::class => $playlist ?? [Id::make(), Str::make('name')->sortable(), self::items()],
            InverseTrackResource::class => $track ?? [Id::make(), Str::make('title'), self::playlists()],
            InverseEpisodeResource::class => [Id::make(), Str::make('title')],
        ];
        $psr17 = new Psr17Factory();

        return Server::make()
            ->withPsr17($psr17, $psr17)
            ->withContainer(static fn(string $class): object => new $class($fields[$class] ?? []))
            ->register(InversePlaylistResource::class)
            ->register(InverseTrackResource::class)
            ->register(InverseEpisodeResource::class)
            ->withRelationshipLinkage($linkage);
    }

    public static function inverse(Server $server, string $name = 'playlists'): BelongsToMany
    {
        $relation = $server->resourceFor('tracks')->relationNamedIncludingHidden($name);
        \assert($relation instanceof BelongsToMany);

        return $relation;
    }

    public static function row(int $id, string $type, int|string $itemId, int $position = 0): \stdClass
    {
        return (object) ['id' => $id, 'itemType' => $type, 'itemId' => $itemId, 'position' => $position, 'addedAt' => new \DateTimeImmutable('2026-01-0' . \max(1, $position) . 'T00:00:00+00:00')];
    }

    /**
     * @param list<\stdClass> $rows
     */
    public static function playlist(string $id, string $name, array $rows): \stdClass
    {
        return (object) ['id' => $id, 'name' => $name, 'items' => $rows];
    }

    /**
     * @param list<\stdClass> $playlists
     */
    public static function rows(Server $server, array $playlists, string $uri = '/tracks/7'): InMemoryInverseLinkRows
    {
        return new InMemoryInverseLinkRows($server, static fn(string $type): array => $type === 'playlists' ? $playlists : [], self::request($uri));
    }

    public static function request(string $uri = '/tracks/7'): JsonApiRequestInterface
    {
        \parse_str(\parse_url($uri, \PHP_URL_QUERY) ?: '', $query);

        return new JsonApiRequest((new ServerRequest('GET', $uri))->withQueryParams($query));
    }
}
