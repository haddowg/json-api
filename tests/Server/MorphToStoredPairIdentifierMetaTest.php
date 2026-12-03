<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToBuilder;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\IdentifierResponse;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An `identifierMeta()` resolver on a `MorphTo` whose linkage renders from a stored pair
 * receives the pair as an {@see IdentifiedMember} and never loads the target.
 */
#[CoversClass(MorphTo::class)]
#[CoversClass(MorphToBuilder::class)]
#[CoversClass(AbstractRelationship::class)]
final class MorphToStoredPairIdentifierMetaTest extends TestCase
{
    protected function setUp(): void
    {
        MetaCampaignResource::$reads = 0;
        MetaCampaignResource::$received = [];
    }

    #[Test]
    public function theLinkageCarriesTheMetaWithoutReadingTheTarget(): void
    {
        $body = $this->get(self::campaign('metaAgencies', 7), null);

        self::assertSame(
            ['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]],
            $body['data']['relationships']['target']['data'],
        );
        self::assertSame(0, MetaCampaignResource::$reads);
    }

    #[Test]
    public function theResolverReceivesTheStoredPairWithNoTargetOrRow(): void
    {
        $this->get(self::campaign('metaAgencies', 7), null);

        $member = MetaCampaignResource::$received['target'] ?? null;
        self::assertInstanceOf(IdentifiedMember::class, $member);
        self::assertSame('metaAgencies', $member->type);
        self::assertSame(7, $member->id);
        self::assertNull($member->target);
        self::assertNull($member->row);
    }

    #[Test]
    public function theResolverReceivesTheStoredIdNotTheEncodedOne(): void
    {
        $body = $this->get(self::campaign('metaAdvertisers', 3), null);

        self::assertSame(
            ['type' => 'metaAdvertisers', 'id' => 'adv-3', 'meta' => ['kind' => 'metaAdvertisers', 'storedId' => 3]],
            $body['data']['relationships']['target']['data'],
        );
    }

    #[Test]
    public function anIncludedTargetLeavesTheMetaAsItIs(): void
    {
        $body = $this->get(self::campaign('metaAgencies', 7), 'target');

        self::assertSame(
            ['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]],
            $body['data']['relationships']['target']['data'],
        );
        self::assertSame('Agency 7', $body['included'][0]['attributes']['name'] ?? null);
        self::assertSame(1, MetaCampaignResource::$reads);
    }

    #[Test]
    public function anIncludedTargetCoreReadsIsNotPassedToTheResolver(): void
    {
        $this->get(self::campaign('metaAgencies', 7), 'target');

        $member = MetaCampaignResource::$received['target'] ?? null;
        self::assertInstanceOf(IdentifiedMember::class, $member);
        self::assertNull($member->target);
        self::assertSame(1, MetaCampaignResource::$reads);
    }

    #[Test]
    public function aHostSuppliedTargetIsPassedToTheResolver(): void
    {
        $agency = (object) ['id' => 7, 'name' => 'Loaded in a batch', 'kind' => 'agency'];

        $body = $this->get(self::campaign('metaAgencies', 7), null, new MetaSuppliedTargetLinkage(ToOneRelationshipLinkage::to($agency)));

        self::assertSame(
            ['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]],
            $body['data']['relationships']['target']['data'],
        );
        $member = MetaCampaignResource::$received['target'] ?? null;
        self::assertInstanceOf(IdentifiedMember::class, $member);
        self::assertSame($agency, $member->target);
        self::assertSame(7, $member->id);
        self::assertSame(0, MetaCampaignResource::$reads);
    }

    #[Test]
    public function aRelationThatCannotBeIncludedCarriesTheMeta(): void
    {
        $body = $this->get(self::campaign('metaAgencies', 7), null);

        self::assertSame(
            ['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]],
            $body['data']['relationships']['privateTarget']['data'],
        );
        self::assertSame(0, MetaCampaignResource::$reads);
    }

    #[Test]
    public function aPairReadFromColumnsCarriesTheMeta(): void
    {
        $body = $this->get(self::campaign('metaAgencies', 7), null);

        self::assertSame(
            ['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]],
            $body['data']['relationships']['subject']['data'],
        );
        $member = MetaCampaignResource::$received['subject'] ?? null;
        self::assertInstanceOf(IdentifiedMember::class, $member);
        self::assertNull($member->target);
        self::assertSame(0, MetaCampaignResource::$reads);
    }

    #[Test]
    public function anEmptyResultAddsNoMetaMember(): void
    {
        $body = $this->get(self::campaign('metaAgencies', 7), null);

        self::assertSame(['type' => 'metaAgencies', 'id' => '7'], $body['data']['relationships']['quiet']['data']);
    }

    #[Test]
    public function anEmptyPairNeverCallsTheResolver(): void
    {
        $body = $this->get(self::campaign(null, null), null);

        self::assertNull($body['data']['relationships']['target']['data']);
        self::assertSame([], MetaCampaignResource::$received);
    }

    #[Test]
    public function theRelationshipEndpointCarriesTheMeta(): void
    {
        $body = $this->handle(
            self::campaign('metaAgencies', 7),
            '/metaCampaigns/1/relationships/target',
            static fn(object $campaign, Server $server): IdentifierResponse => IdentifierResponse::forRelationship($campaign, $server->serializerFor('metaCampaigns'), 'target'),
        );

        self::assertSame(['type' => 'metaAgencies', 'id' => '7', 'meta' => ['kind' => 'metaAgencies', 'storedId' => 7]], $body['data']);
        self::assertSame(0, MetaCampaignResource::$reads);
    }

    /**
     * @return array{data: array{relationships: array<string, array<string, mixed>>}, included?: list<array{attributes?: array<string, mixed>}>}
     */
    private function get(object $campaign, ?string $include, ?RelationshipLinkageInterface $seam = null): array
    {
        /** @var array{data: array{relationships: array<string, array<string, mixed>>}, included?: list<array{attributes?: array<string, mixed>}>} */
        return $this->handle(
            $campaign,
            '/metaCampaigns/1',
            static fn(object $campaign, Server $server): DataResponse => DataResponse::fromResource($campaign, $server->serializerFor('metaCampaigns')),
            $include,
            $seam,
        );
    }

    /**
     * @param \Closure(object, Server): (DataResponse|IdentifierResponse) $respond
     *
     * @return array<string, mixed>
     */
    private function handle(object $campaign, string $uri, \Closure $respond, ?string $include = null, ?RelationshipLinkageInterface $seam = null): array
    {
        $psr17 = new Psr17Factory();
        $server = Server::make()
            ->register(MetaCampaignResource::class)
            ->register(MetaAgencyResource::class)
            ->register(MetaAdvertiserResource::class)
            ->withRelationshipLinkage($seam);

        $handler = new class ($campaign, $respond) implements OperationHandlerInterface {
            /**
             * @param \Closure(object, Server): (DataResponse|IdentifierResponse) $respond
             */
            public function __construct(private object $campaign, private \Closure $respond) {}

            public function handle(JsonApiOperationInterface $operation): DataResponse|IdentifierResponse
            {
                $server = $operation->context()->server;
                \assert($server instanceof Server);

                return ($this->respond)($this->campaign, $server);
            }
        };

        $target = \str_contains($uri, '/relationships/')
            ? new Target('metaCampaigns', '1', \explode('/relationships/', $uri)[1], true)
            : new Target('metaCampaigns', '1');

        $request = (new ServerRequest('GET', $include === null ? $uri : $uri . '?include=' . $include))->withAttribute(Target::class, $target);
        if ($include !== null) {
            $request = $request->withQueryParams(['include' => $include]);
        }

        $response = $server->withPsr17($psr17, $psr17)->withHandler($handler)->handle($request);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        /** @var array<string, mixed> $body */
        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }

    private static function campaign(?string $type, ?int $id): \stdClass
    {
        $target = match ($type) {
            'metaAgencies' => (object) ['id' => $id, 'name' => 'Agency ' . $id, 'kind' => 'agency'],
            'metaAdvertisers' => (object) ['id' => $id, 'kind' => 'advertiser'],
            default => null,
        };

        return (object) ['id' => '1', 'targetType' => $type, 'targetId' => $id, 'target' => $target];
    }
}

final class MetaCampaignResource extends AbstractResource
{
    public static string $type = 'metaCampaigns';

    public static int $reads = 0;

    /** @var array<string, IdentifiedMember> */
    public static array $received = [];

    public function fields(): array
    {
        $pair = static fn(mixed $campaign): ?array => $campaign instanceof \stdClass && \is_string($campaign->targetType) && \is_int($campaign->targetId)
            ? [$campaign->targetType, $campaign->targetId]
            : null;
        $read = static function (mixed $campaign): mixed {
            ++self::$reads;

            return $campaign instanceof \stdClass ? $campaign->target : null;
        };
        $meta = static fn(string $relation): \Closure => static function (mixed $campaign, IdentifiedMember $related, JsonApiRequestInterface $request) use ($relation): array {
            self::$received[$relation] = $related;

            return ['kind' => $related->type, 'storedId' => $related->id];
        };

        return [
            Id::make(),
            MorphTo::make('target', ['metaAdvertisers', 'metaAgencies'])
                ->identifiedBy($pair)
                ->extractUsing($read)
                ->identifierMeta($meta('target')),
            MorphTo::make('privateTarget', ['metaAdvertisers', 'metaAgencies'])
                ->identifiedBy($pair)
                ->extractUsing($read)
                ->cannotBeIncluded()
                ->identifierMeta($meta('privateTarget')),
            MorphTo::make('subject', ['metaAdvertisers', 'metaAgencies'])
                ->identifiedByColumns(type: 'targetType', id: 'targetId')
                ->extractUsing($read)
                ->identifierMeta($meta('subject')),
            MorphTo::make('quiet', ['metaAdvertisers', 'metaAgencies'])
                ->identifiedBy($pair)
                ->extractUsing($read)
                ->identifierMeta(static fn(): array => []),
        ];
    }
}

final class MetaAgencyResource extends AbstractResource
{
    public static string $type = 'metaAgencies';

    public function getType(mixed $object): string
    {
        return \is_object($object) && ($object->kind ?? null) === 'agency' ? 'metaAgencies' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
        ];
    }
}

final class MetaAdvertiserResource extends AbstractResource
{
    public static string $type = 'metaAdvertisers';

    public function getType(mixed $object): string
    {
        return \is_object($object) && ($object->kind ?? null) === 'advertiser' ? 'metaAdvertisers' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make()->encodeUsing(new MetaPrefixedIdEncoder()),
        ];
    }
}

final class MetaPrefixedIdEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return 'adv-' . (\is_scalar($storageKey) ? (string) $storageKey : '');
    }

    public function decode(string $wireId): mixed
    {
        return \str_starts_with($wireId, 'adv-') ? \substr($wireId, 4) : null;
    }
}

final class MetaSuppliedTargetLinkage implements ToOneRelationshipLinkageInterface
{
    public function __construct(private readonly ToOneRelationshipLinkage $target) {}

    public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?RelationshipLinkage
    {
        return null;
    }

    public function toOneLinkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?ToOneRelationshipLinkage
    {
        return $relation->name() === 'target' ? $this->target : null;
    }
}
