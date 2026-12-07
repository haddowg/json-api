<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Exception\NoResourceRegistered;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteRelationValidator;
use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Scope\OperationScopeResolverInterface;
use haddowg\JsonApi\Scope\ScopeTableBuilder;
use haddowg\JsonApi\Server\ResourceRegistry;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What registering a remote type changes outside rendering: the registry, the relation
 * validator, the scope table and relationship-leaf paths.
 */
#[CoversClass(Server::class)]
#[CoversClass(ResourceRegistry::class)]
#[CoversClass(RemoteRelationValidator::class)]
#[CoversClass(ScopeTableBuilder::class)]
#[CoversClass(ThroughPathResolver::class)]
final class RemoteRegistrationTest extends TestCase
{
    private static function campaignsByLead(): RemoteTypeDescriptor
    {
        $campaigns = Federation::campaigns();

        return new RemoteTypeDescriptor($campaigns->type, $campaigns->owner, $campaigns->relations, $campaigns->components, 'id', ['id', 'lead'], ['lead']);
    }

    #[Test]
    public function aRemoteTypeHasASerializerButNoResourceHydratorOrEndpoints(): void
    {
        $base = Server::make()->register(Lead::class);
        $server = $base->withRemoteType(Federation::campaigns());

        self::assertFalse($base->hasSerializerFor('campaigns'), 'registration never leaks into the original');
        self::assertTrue($server->hasSerializerFor('campaigns'));
        self::assertInstanceOf(RemoteSerializer::class, $server->serializerFor('campaigns'));
        self::assertSame($server->serializerFor('campaigns'), $server->serializerFor('campaigns'));
        self::assertFalse($server->hasResourceFor('campaigns'));
        self::assertFalse($server->hasHydratorFor('campaigns'));
        self::assertTrue($server->isRelatedOnly('campaigns'));
        self::assertTrue($server->resources()->isRelatedOnly('campaigns'));
        self::assertSame(['leads'], $server->resources()->types());
        self::assertEquals([Federation::campaigns()], $server->remoteTypes());
        self::assertEquals(Federation::campaigns(), $server->resources()->remoteType('campaigns'));
        self::assertNull($server->resources()->remoteType('leads'));

        $this->expectException(NoResourceRegistered::class);
        $server->resourceFor('campaigns');
    }

    #[Test]
    public function aTypeIsRegisteredOnceLocalOrRemote(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already registered for type "campaigns"');

        Server::make()->withRemoteType(Federation::campaigns())->register(LocalCampaign::class);
    }

    #[Test]
    public function aRemoteTypeCannotShadowALocalOne(): void
    {
        $this->expectException(\LogicException::class);

        Server::make()->register(LocalCampaign::class)->withRemoteType(Federation::campaigns());
    }

    #[Test]
    public function theTargetLoaderReachesTheRemoteSerializer(): void
    {
        $loader = new class implements TargetLoaderInterface {
            public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
            {
                return [];
            }
        };
        $server = Server::make()->withRemoteType(Federation::campaigns());
        $serializer = $server->serializerFor('campaigns');
        $loaded = $server->withRemoteTargetLoader($loader);

        self::assertSame($loader, $loaded->targetLoader());
        self::assertNull($server->targetLoader());
        self::assertInstanceOf(RemoteSerializer::class, $serializer);
        self::assertNotSame($serializer, $loaded->serializerFor('campaigns'), 'a cloned registry resolves its own');
        self::assertSame($loaded->resources(), $loaded->serializerFor('campaigns') instanceof RemoteSerializer ? $loaded->serializerFor('campaigns')->serializerResolver() : null);
    }

    #[Test]
    public function aReadOnlyRelationToARemoteTypePasses(): void
    {
        RemoteRelationValidator::validateServer(Server::make()->withRemoteType(Federation::campaigns())->register(Lead::class));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aWritableRelationToARemoteTypeIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "campaign" on type "drafts" relates to the remote type "campaigns"');

        RemoteRelationValidator::validateServer(Server::make()->withRemoteType(Federation::campaigns())->register(Draft::class));
    }

    #[Test]
    public function aForeignKeyIntoARemoteTypeIsOneOfItsOwnersListFilters(): void
    {
        $server = Server::make()->withRemoteType(self::campaignsByLead())->register(Owner::class);
        RemoteRelationValidator::validateServer($server);

        $relation = $server->resourceFor('owners')->allFields()[1];
        self::assertInstanceOf(HasMany::class, $relation);
        self::assertEquals(new ForeignKey('lead', 'lead'), ForeignKey::of($relation, $server));
    }

    #[Test]
    public function aForeignKeyIntoARemoteTypeItsOwnerCannotFilterByIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "campaigns" on type "owners" reads the remote type "campaigns" through the foreign key "lead", but its owner takes no list filter of that name');

        RemoteRelationValidator::validateServer(Server::make()->withRemoteType(Federation::campaigns())->register(Owner::class));
    }

    #[Test]
    public function admittingLinkageNeedsARemoteType(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares admitsLinkage(), but it relates to no remote type');

        RemoteRelationValidator::validateServer(Server::make()->register(Lead::class)->register(LocalCampaign::class)->register(Admitting::class));
    }

    #[Test]
    public function admittingLinkageIsCarriedOnTheRelation(): void
    {
        $relation = BelongsTo::make('campaign', 'campaigns')->readOnly()->admitsLinkage()->build();

        self::assertTrue($relation->admitsLinkage());
        self::assertFalse(BelongsTo::make('campaign', 'campaigns')->build()->admitsLinkage());
        RemoteRelationValidator::validateServer(Server::make()->withRemoteType(Federation::campaigns())->register(Admitting::class));
    }

    #[Test]
    public function theScopeTableTakesARemoteTypesReadsFromItsDescriptor(): void
    {
        $builder = new ScopeTableBuilder(Federation::marketing(), new class implements OperationScopeResolverInterface {
            public function requiredScopes(?TypeMetadataInterface $type, OperationKey $operation): array
            {
                return $operation->kind === OperationKind::FetchRelated ? ['related'] : [];
            }
        });
        $table = $builder->build();

        self::assertSame(['fetchOne' => ['contacts:read'], 'fetchCollection' => ['contacts:list']], $table->types['contacts']);
        self::assertSame(['organisations:read'], $table->for('organisations', 'fetchOne'));
        self::assertSame(['related', 'contacts:list'], $table->for('campaigns', 'fetchRelated.contacts'));
        self::assertTrue($builder->hasType('contacts'));
        self::assertSame(['contacts:list'], $builder->resolve('contacts', OperationKey::crud(OperationKind::FetchCollection)));
    }

    #[Test]
    public function aRemoteScopeThatIsNotAScopeTokenFailsTheBuild(): void
    {
        $server = new FakeServerMetadata(
            title: 'API',
            version: '1',
            types: [FakeTypeMetadata::resource(type: 'leads', fields: [Id::make()->build()], relations: [FakeRelationMetadata::toOne('campaign', ['campaigns'])])],
            remoteTypes: [new RemoteTypeDescriptor('campaigns', 'marketing', fetchOneScopes: ['has space'])],
        );

        $this->expectException(\LogicException::class);

        (new ScopeTableBuilder($server))->build();
    }

    #[Test]
    public function aRelationshipLeafMayNameARemoteType(): void
    {
        $server = Server::make()->withRemoteType(Federation::campaigns())->register(Lead::class);
        $lead = $server->resourceFor('leads');

        $path = ThroughPathResolver::forResolver($server)->relationPath('campaign', 'campaign', $lead->allFields(), 'leads');

        self::assertSame('campaign', $path->path);
    }

    #[Test]
    public function aPathCannotGoPastARemoteType(): void
    {
        $server = Server::make()->withRemoteType(Federation::campaigns())->register(Lead::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"lead" is not a relation of the type it reaches');

        ThroughPathResolver::forResolver($server)->relationPath('campaign.lead', 'campaign.lead', $server->resourceFor('leads')->allFields(), 'leads');
    }

    #[Test]
    public function aRemoteRelationKnowsItsCardinality(): void
    {
        self::assertTrue((new RemoteRelation('contacts', true, ['contacts']))->toMany);
    }
}

final class Lead extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [Id::make(), BelongsTo::make('campaign', 'campaigns')->readOnly()];
    }
}

final class Draft extends AbstractResource
{
    public static string $type = 'drafts';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('campaigns', 'campaigns')->readOnly(), BelongsTo::make('campaign', 'campaigns')];
    }
}

final class LocalCampaign extends AbstractResource
{
    public static string $type = 'campaigns';

    public function fields(): array
    {
        return [Id::make()];
    }
}

final class Admitting extends AbstractResource
{
    public static string $type = 'admitting';

    public function fields(): array
    {
        return [Id::make(), BelongsTo::make('campaign', 'campaigns')->readOnly()->admitsLinkage()];
    }
}

final class Owner extends AbstractResource
{
    public static string $type = 'owners';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('campaigns', 'campaigns', 'lead')->readOnly()];
    }
}
