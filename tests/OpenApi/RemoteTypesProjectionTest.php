<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\ErrorCoverage;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\IncludeReachability;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RemoteRelationMetadata;
use haddowg\JsonApi\OpenApi\RemoteTypeMetadata;
use haddowg\JsonApi\OpenApi\RemoteTypes;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use haddowg\JsonApi\Tests\Remote\Fixture\ReadsDocuments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A server rendering types another server owns: their components copied and stamped, no
 * operations of their own, and relations to them projected as to a related-only type.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RemoteTypes::class)]
#[CoversClass(RemoteTypeMetadata::class)]
#[CoversClass(RemoteRelationMetadata::class)]
#[CoversClass(IncludeReachability::class)]
#[CoversClass(ErrorCoverage::class)]
final class RemoteTypesProjectionTest extends TestCase
{
    use ReadsDocuments;

    /** @var array<string, mixed> */
    private array $document;

    protected function setUp(): void
    {
        $this->document = self::project(Federation::marketing());
    }

    #[Test]
    public function theOwnersComponentsAreCopiedAndStamped(): void
    {
        $schemas = self::at($this->document, 'components', 'schemas');
        $owner = \json_decode(Federation::crmDocument(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($owner);

        self::assertSame([...self::arrayAt($owner, 'components', 'schemas', 'ContactsResource'), 'x-remote' => 'crm'], self::at($schemas, 'ContactsResource'));
        self::assertSame('crm', self::at($schemas, 'OrganisationsResource', 'x-remote'));
        self::assertSame('crm', self::at($schemas, 'ContactsAttributes', 'x-remote'));
        // This server's own components win over a copy of the same name.
        self::assertArrayNotHasKey('x-remote', self::arrayAt($schemas, 'CampaignsResourceIdentifier'));
        self::assertArrayNotHasKey('x-remote', self::arrayAt($schemas, 'Meta'));
        self::assertSame(['contract' => GeneratorContract::REMOTE_TYPES], self::at($this->document, 'info', 'x-generator'));
    }

    #[Test]
    public function aRemoteTypeHasNoOperations(): void
    {
        $paths = \array_keys(self::arrayAt($this->document, 'paths'));

        self::assertSame(['/campaigns', '/campaigns/{id}', '/campaigns/{id}/contacts'], $paths);
        self::assertArrayNotHasKey('ContactsCollection', self::arrayAt($this->document, 'components', 'schemas'));
    }

    #[Test]
    public function relationsToARemoteTypeReachItsResourceAndFieldset(): void
    {
        $schemas = self::at($this->document, 'components', 'schemas');

        self::assertSame(
            // A path that leaves the owner and comes back reaches this server's own campaigns.
            ['#/components/schemas/ContactsResource', '#/components/schemas/OrganisationsResource', '#/components/schemas/CampaignsResource'],
            \array_column(self::arrayAt($schemas, 'CampaignsDocument', 'properties', 'included', 'items', 'oneOf'), '$ref'),
        );
        self::assertSame('#/components/schemas/ContactsResourceIdentifier', self::at($schemas, 'CampaignsLeadRelationship', 'properties', 'data', 'anyOf', 0, '$ref'));
        self::assertSame('#/components/schemas/ContactsResource', self::at($schemas, 'CampaignsContactsRelatedCollection', 'properties', 'data', 'items', '$ref'));

        $parameters = [];
        foreach (self::arrayAt($this->document, 'paths', '/campaigns/{id}', 'get', 'parameters') as $parameter) {
            if (\is_array($parameter) && \is_string($parameter['name'] ?? null)) {
                $parameters[$parameter['name']] = $parameter;
            }
        }
        self::assertSame(['name', 'email', 'organisation', 'campaign', 'notes'], self::at($parameters, 'fields[contacts]', 'schema', 'items', 'enum'));
        self::assertArrayHasKey('fields[organisations]', $parameters);
        self::assertSame(['contacts', 'lead', 'contacts.organisation', 'contacts.campaign', 'lead.organisation'], self::at($parameters, 'include', 'schema', 'items', 'enum'));
    }

    #[Test]
    public function everyReferenceResolves(): void
    {
        $json = (string) \json_encode($this->document);
        \preg_match_all('~"#/components/schemas/([^"]+)"~', $json, $matches);

        foreach (\array_unique($matches[1]) as $name) {
            self::assertArrayHasKey(\stripslashes($name), self::arrayAt($this->document, 'components', 'schemas'), $name);
        }
    }

    #[Test]
    public function theRemoteCodesAreOfferedWhereAReadReachesARemoteType(): void
    {
        $responses = static fn(string $path): array => \array_keys(self::arrayAt(self::project(Federation::marketing()), 'paths', $path, 'get', 'responses'));

        self::assertContains(502, $responses('/campaigns/{id}'));
        self::assertContains(502, $responses('/campaigns/{id}/contacts'));

        $plain = self::project(new FakeServerMetadata(title: 'API', version: '1', types: [FakeTypeMetadata::resource(type: 'campaigns', fields: [Id::make()->build()])]));
        self::assertNotContains(502, \array_keys(self::arrayAt($plain, 'paths', '/campaigns/{id}', 'get', 'responses')));
        self::assertStringNotContainsString('REMOTE_UNAVAILABLE', (string) \json_encode($plain));
    }

    #[Test]
    public function aWritableRelationToARemoteTypeIsRefused(): void
    {
        $server = new FakeServerMetadata(
            title: 'API',
            version: '1',
            types: [FakeTypeMetadata::resource(type: 'leads', fields: [Id::make()->build()], relations: [FakeRelationMetadata::toOne('contact', ['contacts'])])],
            remoteTypes: Federation::marketingDescriptors(),
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "contact" on type "leads" relates to the remote type "contacts"');

        (new OpenApiProjector())->project($server);
    }

    #[Test]
    public function aDescriptorWithoutItsResourceComponentIsRefused(): void
    {
        $server = new FakeServerMetadata(title: 'API', version: '1', types: [], remoteTypes: [new RemoteTypeDescriptor('contacts', 'crm')]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('holds no "ContactsResource" component');

        (new OpenApiProjector())->project($server);
    }

    #[Test]
    public function aRemoteTypeIsRelatedOnlyAndReadOnlyToTheIncludeWalk(): void
    {
        $metadata = RemoteTypes::metadata(Federation::marketing())['contacts'];
        self::assertInstanceOf(RemoteTypeMetadata::class, $metadata);

        self::assertTrue($metadata->isRelatedOnly());
        self::assertSame('contacts', $metadata->uriType());
        self::assertSame([], $metadata->operations());
        self::assertSame([], $metadata->fields());
        self::assertTrue($metadata->hasFields());
        self::assertSame(['organisation', 'campaign', 'notes'], \array_map(static fn($relation): string => $relation->name(), $metadata->relations()));

        $relation = $metadata->relations()[2];
        self::assertTrue($relation->isToMany());
        self::assertFalse($relation->isIncludable());
        self::assertFalse($relation->exposesRelatedEndpoint());
        self::assertFalse($relation->allowsReplace() || $relation->allowsAdd() || $relation->allowsRemove());
        self::assertSame(['contacts', 'organisations'], IncludeReachability::includedTypes(['campaigns'], ['contacts', 'contacts.organisation'], IncludeReachability::byType(Federation::marketing())));
    }

    /**
     * @return array<string, mixed>
     */
    private static function project(\haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface $server): array
    {
        $document = \json_decode((new OpenApiProjector())->project($server)->toJsonString(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        /** @var array<string, mixed> */
        return $document;
    }
}
