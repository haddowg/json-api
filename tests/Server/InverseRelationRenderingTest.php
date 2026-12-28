<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Collection\LinkRows\InMemoryInverseLinkRows;
use haddowg\JsonApi\Exception\AdditionProhibited;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\RemovalProhibited;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\AdditionalProperties;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\EdgePivotRelationInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use haddowg\JsonApi\Resource\Field\PivotEdge;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\IdentifierResponse;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Server\Fixture\HexEncoder;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows as Fixture;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An inverse relation over in-memory rows: which owners it lists, how each link's pivot
 * reads from the member's side, and that nothing writes it or reads it off the parent.
 */
#[CoversClass(BelongsToMany::class)]
#[CoversClass(MorphToMany::class)]
#[CoversClass(InMemoryInverseLinkRows::class)]
final class InverseRelationRenderingTest extends TestCase
{
    #[Test]
    public function aBatchOfMembersListsItsOwnersInStorageOrder(): void
    {
        $server = Fixture::server();
        $scans = 0;
        $playlists = self::playlists();
        $rows = new InMemoryInverseLinkRows($server, static function (string $type) use (&$scans, $playlists): array {
            self::assertSame('playlists', $type);
            ++$scans;

            return $playlists;
        }, Fixture::request());

        $members = $rows->members(Fixture::inverse($server), [7, 8, 99]);

        self::assertSame([['1', '2'], ['2'], []], \array_map(self::ids(...), $members));
        self::assertSame(1, $scans);
        self::assertSame($playlists[0], $members[0][0]->target);
    }

    #[Test]
    public function everyStoredValueOfTheTypeMatchesAndAnotherTypesRowDoesNot(): void
    {
        $server = Fixture::server();
        $playlists = [
            Fixture::playlist('1', 'Legacy', [Fixture::row(1, 'song', 7)]),
            Fixture::playlist('2', 'Episode with the same id', [Fixture::row(2, 'episode', 7)]),
            Fixture::playlist('3', 'Unknown type', [Fixture::row(3, 'album', 7)]),
            Fixture::playlist('4', 'String key', [Fixture::row(4, 'track', '7')]),
        ];

        self::assertSame(['1', '4'], self::ids(Fixture::rows($server, $playlists)->members(Fixture::inverse($server), [7])[0]));
    }

    #[Test]
    public function severalRowsForOneOwnerListItOnceWithTheLowestRowsPivot(): void
    {
        $server = Fixture::server(linkage: null);
        $playlists = [Fixture::playlist('1', 'Twice', [Fixture::row(10, 'track', 7, 3), Fixture::row(9, 'song', 7, 5), Fixture::row(11, 'track', 7, 1)])];

        $members = Fixture::rows($server, $playlists)->members(Fixture::inverse($server), [7])[0];

        self::assertSame(['1'], self::ids($members));
        self::assertSame($playlists[0]->items[1], $members[0]->row);
    }

    #[Test]
    public function rowsWithoutAnIdKeepTheFirstTheOwnerHolds(): void
    {
        $server = Fixture::server();
        $first = (object) ['itemType' => 'track', 'itemId' => 7, 'position' => 4, 'addedAt' => null];
        $second = (object) ['itemType' => 'track', 'itemId' => 7, 'position' => 1, 'addedAt' => null];
        $members = Fixture::rows($server, [Fixture::playlist('1', 'Keyless', [$first, $second])])->members(Fixture::inverse($server), [7])[0];

        self::assertSame($first, $members[0]->row);
    }

    #[Test]
    public function encodedAndUuidKeysMatchInEveryStoredForm(): void
    {
        $server = Fixture::server(track: [Id::make()->encodeUsing(new HexEncoder()), Fixture::playlists()]);
        $playlists = [
            Fixture::playlist('1', 'Storage key', [Fixture::row(1, 'track', 26)]),
            Fixture::playlist('2', 'Wire id', [Fixture::row(2, 'track', 'x1a')]),
        ];
        self::assertSame(['1', '2'], self::ids(Fixture::rows($server, $playlists)->members(Fixture::inverse($server), [26])[0]));

        $uuid = '0f8fad5b-d9cb-469f-a165-70867728950e';
        $plain = Fixture::server();
        $cased = [Fixture::playlist('1', 'Upper', [Fixture::row(1, 'track', \strtoupper($uuid))])];
        self::assertSame(['1'], self::ids(Fixture::rows($plain, $cased)->members(Fixture::inverse($plain), [$uuid])[0]));
    }

    #[Test]
    public function aRelationThatIsNotAnInverseHasNoOwners(): void
    {
        $server = Fixture::server();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('was not declared with inverseOf()');
        Fixture::rows($server, [])->members(BelongsToMany::make('charts', 'charts')->build(), [7]);
    }

    #[Test]
    public function oneRowRendersTheSamePivotFromBothEnds(): void
    {
        $edges = [];
        $hiddenFrom = [];
        $items = Fixture::items()->fields(
            Integer::make('position'),
            Str::make('label')->computedUsing(static function (PivotEdge $edge) use (&$edges): string {
                self::assertInstanceOf(\stdClass::class, $edge->parent);
                self::assertInstanceOf(\stdClass::class, $edge->related);
                $edges[] = [$edge->parent, $edge->related];

                return $edge->parent->name . ' > ' . $edge->related->title;
            }),
            Str::make('secret')->storedAs('position')->hidden(static function (\stdClass $track) use (&$hiddenFrom): bool {
                $hiddenFrom[] = $track;

                return $track->title === 'Seven';
            }),
            AdditionalProperties::make()->extractUsing(static fn(PivotEdge $edge): array => ['of' => $edge->parent instanceof \stdClass ? $edge->parent->name : null]),
        );
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $playlist = Fixture::playlist('1', 'Morning', [Fixture::row(1, 'track', 7, 2)]);
        $server = self::rendering($items, Fixture::playlists(), [$playlist], [$track]);

        $forward = self::linkage($server, $playlist, 'playlists', 'items');
        $inverse = self::linkage($server, $track, 'tracks', 'playlists');

        self::assertSame(['position' => 2, 'label' => 'Morning > Seven'], \array_intersect_key(self::pivot($forward), ['position' => 1, 'label' => 1]));
        self::assertSame(self::pivot($forward), self::pivot($inverse));
        self::assertArrayNotHasKey('secret', self::pivot($inverse));
        self::assertSame([['type' => 'playlists', 'id' => '1']], [\array_intersect_key($inverse[0], ['type' => 1, 'id' => 1])]);
        foreach ($edges as $edge) {
            self::assertSame([$playlist, $track], $edge);
        }
        foreach ($hiddenFrom as $seen) {
            self::assertSame($track, $seen);
        }
    }

    #[Test]
    public function aHostReadsThePivotFieldsBetweenTheTwoEnds(): void
    {
        $server = Fixture::server(playlist: [Id::make(), Fixture::items()->fields(
            Integer::make('position'),
            Integer::make('internal')->hidden(static fn(mixed $member): bool => $member === 'track'),
        )]);
        $names = static fn(array $fields): array => \array_map(static fn(mixed $field): string => $field instanceof FieldInterface ? $field->name() : '', $fields);
        $inverse = Fixture::inverse($server);
        $forward = $server->resourceFor('playlists')->relationNamed('items');
        self::assertInstanceOf(EdgePivotRelationInterface::class, $forward);

        self::assertSame(['position'], $names($inverse->readablePivotFieldsBetween(Fixture::request(), 'track', 'playlist')));
        self::assertSame(['position'], $names($forward->readablePivotFieldsBetween(Fixture::request(), 'playlist', 'track')));
        self::assertSame(['position', 'internal'], $names($forward->readablePivotFieldsBetween(Fixture::request(), 'playlist', 'episode')));
        self::assertSame(['position', 'addedAt'], $names(Fixture::inverse(Fixture::server())->readablePivotFieldsFor(Fixture::request(), 'playlist')));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Call readablePivotFieldsBetween() with both ends of the link');
        $inverse->readablePivotFieldsFor(Fixture::request(), 'playlist');
    }

    #[Test]
    public function includedOwnersRenderFromTheSuppliedMembers(): void
    {
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $server = self::rendering(Fixture::items(), Fixture::playlists(), self::playlists(), [$track]);
        $body = self::body(DataResponse::fromResource($track, $server->serializerFor('tracks')), $server, '/tracks/7?include=playlists');

        $included = $body['included'] ?? null;
        self::assertIsArray($included);
        self::assertSame(['1', '2'], \array_column($included, 'id'));
    }

    #[Test]
    public function identifierMetaReceivesTheResourceDeclaringIt(): void
    {
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $inverse = Fixture::playlists()->identifierMeta(static fn(\stdClass $parent, \stdClass $related): array => ['from' => $parent->title, 'to' => $related->name]);
        $server = self::rendering(Fixture::items(), $inverse, self::playlists(), [$track]);

        $meta = self::linkage($server, $track, 'tracks', 'playlists')[0]['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertSame(['from' => 'Seven', 'to' => 'Morning'], \array_diff_key($meta, ['pivot' => 1]));
    }

    #[Test]
    public function withNoSuppliedLinkageALazyInverseRendersItsLinksAndNeverTheParentsMember(): void
    {
        $server = Fixture::server();
        $track = (object) ['id' => '7', 'title' => 'Seven', 'playlists' => [Fixture::playlist('9', 'Not this', [])]];
        $body = self::body(DataResponse::fromResource($track, $server->serializerFor('tracks')), $server, '/tracks/7');

        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['relationships']);
        self::assertIsArray($data['relationships']['playlists']);
        self::assertSame(['links'], \array_keys($data['relationships']['playlists']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('its members come from that relation\'s link rows and not from the parent');
        self::linkage($server, $track, 'tracks', 'playlists');
    }

    #[Test]
    public function aMemberSuppliedWithoutItsRowIsRefused(): void
    {
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $server = Fixture::server(linkage: self::host(static fn(): array => [new IdentifiedMember('playlists', '1')]));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs the row they are read from');
        self::linkage($server, $track, 'tracks', 'playlists');
    }

    #[Test]
    public function anIncludedMemberWithoutItsTargetIsRefusedWithoutReadingTheParent(): void
    {
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $server = Fixture::server(linkage: self::host(static fn(): array => [new IdentifiedMember('playlists', '1', row: Fixture::row(1, 'track', 7, 1))]));

        self::assertSame('1', self::linkage($server, $track, 'tracks', 'playlists')[0]['id']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Supply the member with its target');
        self::body(DataResponse::fromResource($track, $server->serializerFor('tracks')), $server, '/tracks/7?include=playlists');
    }

    #[Test]
    public function anUnboundInverseRefusesToRender(): void
    {
        $server = Fixture::server(playlist: [Id::make()]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('RelationInverseValidator says why');
        self::body(DataResponse::fromResource((object) ['id' => '7', 'title' => 'Seven'], $server->serializerFor('tracks')), $server, '/tracks/7');
    }

    #[Test]
    public function noRequestWritesIt(): void
    {
        $resource = Fixture::server()->resourceFor('tracks');
        $track = (object) ['id' => '7', 'title' => 'Seven'];
        $body = ['data' => [['type' => 'playlists', 'id' => '1']]];

        foreach (['PATCH' => FullReplacementProhibited::class, 'POST' => AdditionProhibited::class, 'DELETE' => RemovalProhibited::class] as $method => $refusal) {
            $request = new JsonApiRequest((new ServerRequest($method, '/tracks/7/relationships/playlists'))->withParsedBody($body));
            try {
                $resource->hydrateRelationship('playlists', $request, $track);
                self::fail($method . ' was accepted.');
            } catch (\haddowg\JsonApi\Exception\AbstractJsonApiException $e) {
                self::assertSame($refusal, $e::class);
            }
        }

        $update = new JsonApiRequest((new ServerRequest('PATCH', '/tracks/7'))->withParsedBody(['data' => ['type' => 'tracks', 'id' => '7', 'relationships' => ['playlists' => $body]]]));
        $resource->hydrate($update, $track);
        self::assertObjectNotHasProperty('playlists', $track);
    }

    /**
     * @return list<\stdClass>
     */
    private static function playlists(): array
    {
        return [
            Fixture::playlist('1', 'Morning', [Fixture::row(1, 'episode', 7, 1), Fixture::row(2, 'track', 7, 2)]),
            Fixture::playlist('2', 'Evening', [Fixture::row(3, 'track', 8, 1), Fixture::row(4, 'song', 7, 2)]),
            Fixture::playlist('3', 'Empty', []),
        ];
    }

    /**
     * A server whose host supplies both relations' members with their targets.
     *
     * @param list<\stdClass> $playlists
     * @param list<\stdClass> $tracks
     */
    private static function rendering(MorphToManyBuilder $items, BelongsToManyBuilder $inverse, array $playlists, array $tracks): Server
    {
        $server = null;
        $server = Fixture::server(
            playlist: [Id::make(), Str::make('name'), $items],
            track: [Id::make(), Str::make('title'), $inverse],
            linkage: self::host(static function (mixed $model, RelationInterface $relation, JsonApiRequestInterface $request) use (&$server, $playlists, $tracks): ?array {
                self::assertInstanceOf(Server::class, $server);
                self::assertInstanceOf(\stdClass::class, $model);
                if ($relation instanceof BelongsToMany) {
                    self::assertIsString($model->id);

                    return Fixture::rows($server, $playlists)->members($relation, [$model->id])[0];
                }
                if (!$relation instanceof MorphToMany) {
                    return null;
                }
                $members = [];
                foreach ($relation->identifiedMembers($model, $request) as $member) {
                    foreach ($tracks as $track) {
                        if ($member->type === 'tracks' && (string) $member->id === $track->id) {
                            $members[] = $member->withTarget($track);
                        }
                    }
                }

                return $members;
            }),
        );

        return $server;
    }

    /**
     * @param \Closure(mixed, RelationInterface, JsonApiRequestInterface): (list<IdentifiedMember>|null) $members
     */
    private static function host(\Closure $members): RelationshipLinkageInterface
    {
        return new readonly class ($members) implements RelationshipLinkageInterface {
            /**
             * @param \Closure(mixed, RelationInterface, JsonApiRequestInterface): (list<IdentifiedMember>|null) $members
             */
            public function __construct(private \Closure $members) {}

            public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?RelationshipLinkage
            {
                $members = ($this->members)($model, $relation, $request);

                return $members === null ? null : new RelationshipLinkage($members);
            }
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function linkage(Server $server, \stdClass $parent, string $type, string $relation): array
    {
        self::assertIsString($parent->id);
        $body = self::body(IdentifierResponse::forRelationship($parent, $server->serializerFor($type), $relation), $server, \sprintf('/%s/%s/relationships/%s', $type, $parent->id, $relation));
        $data = $body['data'] ?? null;
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    /**
     * @param list<array<string, mixed>> $linkage
     *
     * @return array<array-key, mixed>
     */
    private static function pivot(array $linkage): array
    {
        $meta = $linkage[0]['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertIsArray($meta['pivot']);

        return $meta['pivot'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(DataResponse|IdentifierResponse $response, Server $server, string $uri): array
    {
        $psr17 = new Psr17Factory();
        \parse_str(\parse_url($uri, \PHP_URL_QUERY) ?: '', $query);
        $rendered = $response->toPsrResponse($server->withPsr17($psr17, $psr17), (new ServerRequest('GET', $uri))->withQueryParams($query));

        /** @var array<string, mixed> $body */
        $body = \json_decode((string) $rendered->getBody(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @param list<IdentifiedMember> $members
     *
     * @return list<string|int>
     */
    private static function ids(array $members): array
    {
        return \array_map(static fn(IdentifiedMember $member): string|int => $member->id, $members);
    }
}
