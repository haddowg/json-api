<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\Internal\IdentifiedLinkage;
use haddowg\JsonApi\Resource\Field\Internal\ToOneTarget;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A host supplies a relation's linkage as identifier-only members, as a data layer
 * projecting the related type's alternate key does: the linkage renders without the
 * related objects, and anything that needs an object gets the member's target or the
 * object on the parent with the same type and id, or fails loudly.
 */
#[CoversClass(IdentifiedLinkage::class)]
#[CoversClass(ToOneTarget::class)]
#[CoversClass(ToOneRelationshipLinkage::class)]
#[CoversClass(IdentifiedMember::class)]
final class IdentifiedLinkageTest extends TestCase
{
    #[Test]
    public function aToOneMemberRendersItsLinkageWithoutReadingTheParent(): void
    {
        $album = self::album();
        $album->artist = new ThrowsOnRead();
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'a1b2'))]);

        $body = $this->get($album, $seam, withName: false);

        self::assertSame(['type' => 'artists', 'id' => 'a1b2'], $body['data']['relationships']['artist']['data']);
    }

    #[Test]
    public function aMemberIdRendersThroughItsTypesEncoder(): void
    {
        $seam = new MemberLinkage(toMany: ['tracks' => new RelationshipLinkage([new IdentifiedMember('tracks', 'x9'), new IdentifiedMember('tracks', 'trk-y8')])]);

        $body = $this->get(self::album(), $seam);

        self::assertSame(
            [['type' => 'tracks', 'id' => 'trk-x9'], ['type' => 'tracks', 'id' => 'trk-y8']],
            $body['data']['relationships']['tracks']['data'],
        );
    }

    #[Test]
    public function anIncludedToOneMemberRendersTheMatchingObjectOnTheParent(): void
    {
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'a1b2'))]);

        $body = $this->get(self::album(), $seam, 'artist');

        self::assertSame(['type' => 'artists', 'id' => 'a1b2'], $body['data']['relationships']['artist']['data']);
        self::assertSame([['type' => 'artists', 'id' => 'a1b2', 'name' => 'Radiohead']], self::included($body));
    }

    #[Test]
    public function aMemberCarryingItsTargetRendersAsTheTarget(): void
    {
        $target = self::artist('c3d4', 'Portishead');
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'ignored', $target))]);

        $body = $this->get(self::album(), $seam, 'artist');

        self::assertSame(['type' => 'artists', 'id' => 'c3d4'], $body['data']['relationships']['artist']['data']);
        self::assertSame([['type' => 'artists', 'id' => 'c3d4', 'name' => 'Portishead']], self::included($body));
    }

    #[Test]
    public function anIncludedMemberWhoseObjectIsNowhereIsRefused(): void
    {
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'zz99'))]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "artist" needs the "artists" resource "zz99" for included');

        $this->get(self::album(), $seam, 'artist', withName: false);
    }

    #[Test]
    public function aFlattenedAttributeHopsThroughTheMembersObject(): void
    {
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'a1b2'))]);
        self::assertSame('Radiohead', $this->get(self::album(), $seam)['data']['attributes']['artistName']);

        $missing = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'zz99'))]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('for the related object');
        $this->get(self::album(), $missing);
    }

    #[Test]
    public function anIdentifierMetaResolverReceivesTheObject(): void
    {
        $seam = new MemberLinkage(
            toOne: ['producer' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'a1b2'))],
            toMany: ['guests' => new RelationshipLinkage([new IdentifiedMember('artists', 'a1b2')])],
        );

        $body = $this->get(self::album(), $seam);

        self::assertSame(['type' => 'artists', 'id' => 'a1b2', 'meta' => ['name' => 'Radiohead']], $body['data']['relationships']['producer']['data']);
        self::assertSame([['type' => 'artists', 'id' => 'a1b2', 'meta' => ['name' => 'Radiohead']]], $body['data']['relationships']['guests']['data']);
    }

    #[Test]
    public function anIdentifierMetaResolverRefusesAMemberWithNoObject(): void
    {
        $seam = new MemberLinkage(toOne: ['producer' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'zz99'))]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('for its identifierMeta() resolver');

        $this->get(self::album(), $seam);
    }

    #[Test]
    public function aToManyMemberListRendersAndIncludesFromTargetsOrTheParent(): void
    {
        $supplied = self::track('y8', 'Roads');
        $seam = new MemberLinkage(toMany: ['tracks' => new RelationshipLinkage([new IdentifiedMember('tracks', 'x9'), new IdentifiedMember('tracks', 'y8', $supplied)])]);

        $body = $this->get(self::album(), $seam, 'tracks');

        self::assertSame(
            [['type' => 'tracks', 'id' => 'trk-x9'], ['type' => 'tracks', 'id' => 'trk-y8']],
            $body['data']['relationships']['tracks']['data'],
        );
        self::assertSame(
            [['type' => 'tracks', 'id' => 'trk-x9', 'title' => 'Airbag'], ['type' => 'tracks', 'id' => 'trk-y8', 'title' => 'Roads']],
            self::included($body),
        );
    }

    #[Test]
    public function aListMixingMembersAndObjectsIsRefused(): void
    {
        $seam = new MemberLinkage(toMany: ['tracks' => new RelationshipLinkage([new IdentifiedMember('tracks', 'x9'), self::track('y8', 'Roads')])]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('mixes');

        $this->get(self::album(), $seam);
    }

    #[Test]
    public function aMemberOfAnUndeclaredTypeIsRefused(): void
    {
        $seam = new MemberLinkage(toOne: ['artist' => ToOneRelationshipLinkage::identified(new IdentifiedMember('tracks', 'x9'))]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('names a member of type "tracks", which it does not declare');

        $this->get(self::album(), $seam);
    }

    #[Test]
    public function aComputedIdRendersFromTheTargetAndNeedsOne(): void
    {
        $seam = new MemberLinkage(toOne: ['label' => ToOneRelationshipLinkage::identified(new IdentifiedMember('labels', 7, (object) ['id' => 9, 'code' => 'XL']))]);
        self::assertSame(['type' => 'labels', 'id' => '9'], $this->get(self::album(), $seam)['data']['relationships']['label']['data']);

        $missing = new MemberLinkage(toMany: ['labels' => new RelationshipLinkage([new IdentifiedMember('labels', 7)])]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is computed or rendered by serializeUsing()');
        $this->get(self::album(), $missing);
    }

    #[Test]
    public function aPolymorphicToOneTakesAMemberOfAnyDeclaredType(): void
    {
        $seam = new MemberLinkage(toOne: ['featured' => ToOneRelationshipLinkage::identified(new IdentifiedMember('tracks', 'x9'))]);

        $body = $this->get(self::album(), $seam, 'featured');

        self::assertSame(['type' => 'tracks', 'id' => 'trk-x9'], $body['data']['relationships']['featured']['data']);
        self::assertSame([['type' => 'tracks', 'id' => 'trk-x9', 'title' => 'Airbag']], self::included($body));
    }

    #[Test]
    public function anIdentifiedMorphToTakesTheSuppliedMemberInPlaceOfItsPair(): void
    {
        $album = self::album();
        // The pair holds the artist's primary key; the host translated it to the alternate key.
        $album->creditType = 'artists';
        $album->creditId = 41;
        $seam = new MemberLinkage(toOne: ['credit' => ToOneRelationshipLinkage::identified(new IdentifiedMember('artists', 'a1b2'))]);

        $body = $this->get($album, $seam);

        self::assertSame(['type' => 'artists', 'id' => 'a1b2', 'meta' => ['member' => 'artists:a1b2']], $body['data']['relationships']['credit']['data']);
    }

    #[Test]
    public function aPolymorphicToManyTakesMembersOfEachDeclaredType(): void
    {
        $seam = new MemberLinkage(toMany: ['mentions' => new RelationshipLinkage([new IdentifiedMember('artists', 'a1b2'), new IdentifiedMember('tracks', 'x9')])]);

        $body = $this->get(self::album(), $seam, 'mentions');

        self::assertSame(
            [['type' => 'artists', 'id' => 'a1b2'], ['type' => 'tracks', 'id' => 'trk-x9']],
            $body['data']['relationships']['mentions']['data'],
        );
        self::assertSame(
            [['type' => 'artists', 'id' => 'a1b2', 'name' => 'Radiohead'], ['type' => 'tracks', 'id' => 'trk-x9', 'title' => 'Airbag']],
            self::included($body),
        );
    }

    #[Test]
    public function aTypeWhoseSerializerRendersIdentifierMetaNeedsTheObject(): void
    {
        $seam = new MemberLinkage(
            toOne: ['curator' => ToOneRelationshipLinkage::identified(new IdentifiedMember('curators', 'k1'))],
            toMany: ['curators' => new RelationshipLinkage([new IdentifiedMember('curators', 'k1')])],
        );

        $body = $this->get(self::album(), $seam);

        self::assertSame(['type' => 'curators', 'id' => 'k1', 'meta' => ['origin' => 'serializer']], $body['data']['relationships']['curator']['data']);
        self::assertSame([['type' => 'curators', 'id' => 'k1', 'meta' => ['origin' => 'serializer']]], $body['data']['relationships']['curators']['data']);

        $missing = new MemberLinkage(toMany: ['curators' => new RelationshipLinkage([new IdentifiedMember('curators', 'zz')])]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('for its identifier meta, which its serializer reads off the object');
        $this->get(self::album(), $missing);
    }

    #[Test]
    public function aPivotRelationsMembersRenderTheirPivotFromTheirRows(): void
    {
        $seam = new MemberLinkage(toMany: ['sessions' => new RelationshipLinkage([
            new IdentifiedMember('artists', 'a1b2', row: (object) ['role' => 'drums']),
            new IdentifiedMember('artists', 'c3d4', row: ['role' => 'bass']),
        ])]);

        $body = $this->get(self::album(), $seam);

        self::assertSame(
            [['type' => 'artists', 'id' => 'a1b2', 'meta' => ['pivot' => ['role' => 'drums']]], ['type' => 'artists', 'id' => 'c3d4', 'meta' => ['pivot' => ['role' => 'bass']]]],
            $body['data']['relationships']['sessions']['data'],
        );

        $rowless = new MemberLinkage(toMany: ['sessions' => new RelationshipLinkage([new IdentifiedMember('artists', 'a1b2')])]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs the row they are read from, or its target');
        $this->get(self::album(), $rowless);
    }

    #[Test]
    public function membersInAnyIterableRenderAsMembers(): void
    {
        $seam = new MemberLinkage(toMany: [
            'tracks' => new RelationshipLinkage(new \ArrayIterator([new IdentifiedMember('tracks', 'x9')])),
            'mentions' => new RelationshipLinkage((static function (): \Generator {
                yield new IdentifiedMember('artists', 'a1b2');
            })()),
        ]);

        $body = $this->get(self::album(), $seam);

        self::assertSame([['type' => 'tracks', 'id' => 'trk-x9']], $body['data']['relationships']['tracks']['data']);
        self::assertSame([['type' => 'artists', 'id' => 'a1b2']], $body['data']['relationships']['mentions']['data']);
    }

    #[Test]
    public function aParentObjectMatchesOnlyAsItsOwnType(): void
    {
        // A record and a tape share the id r1 on the parent; only the tape renders as one.
        foreach (['formats' => 'a supplied member', 'shelf' => 'a stored pair'] as $relation => $case) {
            $server = Server::make()->register(FormatOwnerResource::class)->register(RecordResource::class)->register(TapeResource::class)
                ->withRelationshipLinkage(new MemberLinkage(toMany: ['formats' => new RelationshipLinkage([new IdentifiedMember('tapes', 'r1')])]));
            $psr17 = new Psr17Factory();
            $server = $server->withPsr17($psr17, $psr17);
            $both = [new FormatRecord('r1', 'Vinyl'), new FormatTape('r1', 'Cassette')];
            $owner = (object) ['id' => '1', 'formats' => $both, 'shelf' => $both];

            $response = DataResponse::fromResource($owner, $server->serializerFor('owners'))
                ->toPsrResponse($server, new JsonApiRequest((new ServerRequest('GET', '/owners/1'))->withQueryParams(['include' => $relation])));
            /** @var array{included?: list<array{type: string, id: string, attributes?: array<string, mixed>}>} $body */
            $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);

            self::assertSame([['type' => 'tapes', 'id' => 'r1', 'label' => 'Cassette']], self::included($body), $case);
        }
    }

    #[Test]
    public function aMemberOfAnUnregisteredTypeRendersAnEmptyToOne(): void
    {
        $seam = new MemberLinkage(toOne: ['featured' => ToOneRelationshipLinkage::identified(new IdentifiedMember('ghosts', 'g1'))]);

        $body = $this->get(self::album(), $seam);

        self::assertArrayHasKey('data', $body['data']['relationships']['featured']);
        self::assertNull($body['data']['relationships']['featured']['data']);
    }

    #[Test]
    public function aToOneLinkageCannotCarryTwoTargets(): void
    {
        $member = new IdentifiedMember('artists', 'a1b2', (object) ['id' => 1]);
        self::assertSame($member->target, ToOneRelationshipLinkage::identified($member)->target);
        self::assertSame($member->target, (new ToOneRelationshipLinkage($member->target, $member))->target);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('carries a target other than the member');

        new ToOneRelationshipLinkage((object) ['id' => 2], $member);
    }

    #[Test]
    public function relatedObjectsStillRenderAsBefore(): void
    {
        $seam = new MemberLinkage(toMany: ['tracks' => new RelationshipLinkage([self::track('y8', 'Roads')])]);

        self::assertSame([['type' => 'tracks', 'id' => 'trk-y8']], $this->get(self::album(), $seam)['data']['relationships']['tracks']['data']);
    }

    /**
     * @return array{data: array{attributes: array<string, mixed>, relationships: array<string, array<string, mixed>>}, included?: list<array{type: string, id: string, attributes?: array<string, mixed>}>}
     */
    private function get(object $album, MemberLinkage $seam, ?string $include = null, bool $withName = true): array
    {
        $server = Server::make()
            ->register(MemberAlbumResource::class)
            ->register(MemberArtistResource::class)
            ->register(MemberTrackResource::class)
            ->register(MemberLabelResource::class)
            ->register(MemberCuratorResource::class)
            ->withRelationshipLinkage($seam);

        $request = new ServerRequest('GET', '/albums/1');
        $query = $include === null ? [] : ['include' => $include];
        if (!$withName) {
            $query['fields'] = ['albums' => 'title,artist'];
        }
        $request = $request->withQueryParams($query);
        $psr17 = new Psr17Factory();
        $server = $server->withPsr17($psr17, $psr17);
        $response = DataResponse::fromResource($album, $server->serializerFor('albums'))->toPsrResponse($server, new JsonApiRequest($request));

        /** @var array{data: array{attributes: array<string, mixed>, relationships: array<string, array<string, mixed>>}, included?: list<array{type: string, id: string, attributes?: array<string, mixed>}>} $body */
        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @param array{included?: list<array{type: string, id: string, attributes?: array<string, mixed>}>} $body
     *
     * @return list<array<string, mixed>>
     */
    private static function included(array $body): array
    {
        return \array_map(
            static fn(array $resource): array => ['type' => $resource['type'], 'id' => $resource['id'], ...($resource['attributes'] ?? [])],
            $body['included'] ?? [],
        );
    }

    private static function album(): \stdClass
    {
        $radiohead = self::artist('a1b2', 'Radiohead');

        return (object) [
            'id' => '1',
            'title' => 'OK Computer',
            'artist' => $radiohead,
            'producer' => $radiohead,
            'guests' => [$radiohead],
            'tracks' => [self::track('x9', 'Airbag')],
            'label' => (object) ['id' => 7, 'code' => 'OK'],
            'labels' => [],
            'featured' => self::track('x9', 'Airbag'),
            'mentions' => [$radiohead, self::track('x9', 'Airbag')],
            'credit' => null,
            'curator' => (object) ['id' => 3, 'identifier' => 'k1', 'name' => 'Kim'],
            'curators' => [(object) ['id' => 3, 'identifier' => 'k1', 'name' => 'Kim']],
            'sessions' => [],
            'creditType' => null,
            'creditId' => null,
        ];
    }

    private static function artist(string $identifier, string $name): \stdClass
    {
        return (object) ['id' => 41, 'identifier' => $identifier, 'name' => $name, 'kind' => 'artist'];
    }

    private static function track(string $identifier, string $title): \stdClass
    {
        return (object) ['id' => 90, 'identifier' => $identifier, 'title' => $title, 'kind' => 'track'];
    }
}

final class MemberLinkage implements ToOneRelationshipLinkageInterface
{
    /**
     * @param array<string, ToOneRelationshipLinkage> $toOne
     * @param array<string, RelationshipLinkage>      $toMany
     */
    public function __construct(private readonly array $toOne = [], private readonly array $toMany = []) {}

    public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?RelationshipLinkage
    {
        return $this->toMany[$relation->name()] ?? null;
    }

    public function toOneLinkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?ToOneRelationshipLinkage
    {
        return $this->toOne[$relation->name()] ?? null;
    }
}

final class ThrowsOnRead
{
    public function __get(string $name): never
    {
        throw new \LogicException('The parent was read.');
    }

    public function __isset(string $name): bool
    {
        throw new \LogicException('The parent was read.');
    }
}

final class MemberAlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            Str::make('artistName')->on('artist')->storedAs('name'),
            BelongsTo::make('artist', 'artists'),
            BelongsTo::make('producer', 'artists')->identifierMeta(static fn(object $album, object $artist): array => ['name' => $artist->name ?? null]),
            HasMany::make('guests', 'artists')->identifierMeta(static fn(object $album, object $artist): array => ['name' => $artist->name ?? null]),
            HasMany::make('tracks', 'tracks'),
            BelongsTo::make('label', 'labels'),
            HasMany::make('labels', 'labels'),
            MorphTo::make('featured', ['artists', 'tracks', 'ghosts']),
            BelongsTo::make('curator', 'curators'),
            HasMany::make('curators', 'curators'),
            BelongsToMany::make('sessions', 'artists')->fields(Str::make('role')),
            MorphTo::make('credit', ['artists', 'tracks'])
                ->identifiedByColumns(type: 'creditType', id: 'creditId')
                ->identifierMeta(static fn(object $album, IdentifiedMember $member): array => ['member' => $member->type . ':' . $member->id]),
            MorphToMany::make('mentions', ['artists', 'tracks']),
        ];
    }
}

final class MemberArtistResource extends AbstractResource
{
    public static string $type = 'artists';

    public function getType(mixed $object): string
    {
        return \is_object($object) && ($object->kind ?? null) === 'artist' ? 'artists' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make('identifier'),
            Str::make('name'),
        ];
    }
}

final class MemberCuratorResource extends AbstractResource
{
    public static string $type = 'curators';

    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return ['origin' => 'serializer'];
    }

    public function fields(): array
    {
        return [
            Id::make('identifier'),
            Str::make('name'),
        ];
    }
}

final class MemberTrackResource extends AbstractResource
{
    public static string $type = 'tracks';

    public function getType(mixed $object): string
    {
        return \is_object($object) && ($object->kind ?? null) === 'track' ? 'tracks' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make()->storedAs('identifier')->encodeUsing(new TrackCodeEncoder()),
            Str::make('title'),
        ];
    }
}

final class MemberLabelResource extends AbstractResource
{
    public static string $type = 'labels';

    public function fields(): array
    {
        return [
            Id::make()->serializeUsing(static fn(mixed $label): string => \is_object($label) && \is_string($label->code ?? null) ? $label->code : ''),
        ];
    }
}

final class TrackCodeEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return 'trk-' . (\is_scalar($storageKey) ? (string) $storageKey : '');
    }

    public function decode(string $wireId): mixed
    {
        return \str_starts_with($wireId, 'trk-') ? \substr($wireId, 4) : null;
    }
}

final class FormatOwnerResource extends AbstractResource
{
    public static string $type = 'owners';

    public function fields(): array
    {
        return [
            Id::make(),
            MorphToMany::make('formats', ['records', 'tapes']),
            MorphToMany::make('shelf', ['records', 'tapes'])->identifiedBy(static fn(mixed $owner): array => [['tapes', 'r1']]),
        ];
    }
}

final class FormatRecord
{
    public function __construct(public string $id, public string $label) {}
}

final class FormatTape
{
    public function __construct(public string $id, public string $label) {}
}

final class RecordResource extends AbstractResource
{
    public static string $type = 'records';

    public function getType(mixed $object): string
    {
        return $object instanceof FormatRecord ? 'records' : 'unknown';
    }

    public function fields(): array
    {
        return [Id::make(), Str::make('label')];
    }
}

final class TapeResource extends AbstractResource
{
    public static string $type = 'tapes';

    public function getType(mixed $object): string
    {
        return $object instanceof FormatTape ? 'tapes' : 'unknown';
    }

    public function fields(): array
    {
        return [Id::make(), Str::make('label')];
    }
}
