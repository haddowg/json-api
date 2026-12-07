<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote\Fixture;

use haddowg\JsonApi\Exception\ErrorCatalogSourceInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\OAuthFlow;
use haddowg\JsonApi\OpenApi\OAuthFlows;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\SecurityScheme;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\RemoteTypeImporter;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ContributingServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ScopeDeclaringServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ScopeTables;

/**
 * Two servers that federate: `crm` owns `contacts` and `organisations` and holds
 * `campaigns` as a remote type, and `marketing` owns `campaigns` and holds the other two
 * as remote types.
 *
 * The crm document is projected from metadata and the marketing server's descriptors are
 * imported from it, as `remote:import` would; the campaigns descriptor crm holds is
 * written by hand.
 */
final class Federation
{
    /**
     * The descriptor crm registers `campaigns` from.
     */
    public static function campaigns(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'marketing',
            relations: [
                new RemoteRelation('contacts', true, ['contacts'], true, []),
                new RemoteRelation('lead', false, ['contacts'], true, []),
            ],
            components: [
                'CampaignsResource' => self::object([
                    'type' => 'object',
                    'properties' => (object) [
                        'type' => (object) ['type' => 'string', 'const' => 'campaigns'],
                        'id' => (object) ['type' => 'string'],
                        'attributes' => (object) ['$ref' => '#/components/schemas/CampaignsAttributes'],
                    ],
                    'required' => ['type', 'id'],
                ]),
                'CampaignsAttributes' => self::object([
                    'type' => 'object',
                    'properties' => (object) ['name' => (object) ['type' => 'string']],
                    'additionalProperties' => false,
                ]),
                'CampaignsResourceIdentifier' => self::object([
                    'type' => 'object',
                    'properties' => (object) [
                        'type' => (object) ['type' => 'string', 'const' => 'campaigns'],
                        'id' => (object) ['type' => 'string'],
                        'meta' => (object) ['type' => 'object'],
                    ],
                    'required' => ['type', 'id'],
                ]),
            ],
            idFilter: 'id',
            listFilters: ['id'],
            fetchOneScopes: ['campaigns:read'],
            fetchCollectionScopes: ['campaigns:list'],
        );
    }

    /**
     * The crm server's metadata: `contacts`, filtered by id and by the campaigns that
     * target them, and `organisations`, with each read scoped. `$campaigns` replaces the
     * hand-written campaigns descriptor, and `$errorSources` add codes of crm's own.
     */
    public static function crm(?RemoteTypeDescriptor $campaigns = null, ErrorCatalogSourceInterface ...$errorSources): ServerMetadataInterface
    {
        $page = PagePaginator::make()->describePageSchema();
        $reads = [OperationType::FetchCollection, OperationType::FetchOne];
        $server = new FakeServerMetadata(
            title: 'CRM',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(
                    type: 'contacts',
                    fields: [Id::make()->build(), Str::make('name')->build(), Str::make('email')->build()],
                    relations: [
                        new FakeRelationMetadata('organisation', ['organisations'], false, relatedEndpoint: false, relationshipEndpoint: false, allowsReplace: false, allowsAdd: false, allowsRemove: false),
                        new FakeRelationMetadata('campaign', ['campaigns'], false, relatedEndpoint: false, relationshipEndpoint: false, allowsReplace: false, allowsAdd: false, allowsRemove: false),
                        new FakeRelationMetadata('notes', ['notes'], true, includable: false, relatedEndpoint: false, relationshipEndpoint: false, allowsReplace: false, allowsAdd: false, allowsRemove: false),
                    ],
                    operations: $reads,
                    pageSchema: $page,
                    filters: [WhereIdIn::make()->build(), WhereIn::make('targetedBy')->build(), WhereIn::make('name')->build()],
                    includablePaths: ['organisation', 'campaign'],
                ),
                FakeTypeMetadata::resource(
                    type: 'organisations',
                    fields: [Id::make()->build(), Str::make('name')->build()],
                    operations: $reads,
                    pageSchema: $page,
                    filters: [WhereIdIn::make()->build()],
                ),
            ],
            remoteTypes: [$campaigns ?? self::campaigns()],
        );

        return new ScopeDeclaringServerMetadata(
            $errorSources === [] ? $server : new ContributingServerMetadata($server, ...$errorSources),
            ScopeTables::of($server, static fn(string $type, OperationKey $operation): array => match ($operation->kind) {
                OperationKind::FetchOne => [$type . ':read'],
                OperationKind::FetchCollection => [$type . ':list'],
                default => [],
            }),
            schemes: ['oauth2' => SecurityScheme::oauth2(new OAuthFlows(clientCredentials: new OAuthFlow([], tokenUrl: 'https://auth.example.com/token')))],
        );
    }

    /**
     * The crm server's OpenAPI document, as it would serve it.
     */
    public static function crmDocument(?RemoteTypeDescriptor $campaigns = null, ErrorCatalogSourceInterface ...$errorSources): string
    {
        return (new OpenApiProjector())->project(self::crm($campaigns, ...$errorSources))->toJsonString();
    }

    /**
     * The marketing server's OpenAPI document, as it would serve it.
     */
    public static function marketingDocument(bool $strictQueryParameters = true): string
    {
        return (new OpenApiProjector())->project(self::marketing($strictQueryParameters))->toJsonString();
    }

    /**
     * The campaigns descriptor imported from marketing's document, which unlike the
     * hand-written one matches what marketing emits.
     */
    public static function importedCampaigns(): RemoteTypeDescriptor
    {
        [$campaigns] = (new RemoteTypeImporter())->import(self::marketingDocument(), ['campaigns'], 'marketing');

        return $campaigns;
    }

    /**
     * The descriptors the marketing server imports from crm's document.
     *
     * @return list<RemoteTypeDescriptor>
     */
    public static function marketingDescriptors(): array
    {
        return (new RemoteTypeImporter())->import(self::crmDocument(), ['contacts', 'organisations'], 'crm');
    }

    /**
     * The marketing server's metadata: `campaigns`, relating read-only to the remote
     * `contacts`. Without `$strictQueryParameters` it ignores an unknown fieldset member.
     */
    public static function marketing(bool $strictQueryParameters = true): ServerMetadataInterface
    {
        return new FakeServerMetadata(
            title: 'Marketing',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(
                    type: 'campaigns',
                    fields: [Id::make()->build(), Str::make('name')->build()],
                    relations: [
                        new FakeRelationMetadata('contacts', ['contacts'], true, relationshipEndpoint: false, allowsReplace: false, allowsAdd: false, allowsRemove: false),
                        new FakeRelationMetadata('lead', ['contacts'], false, relatedEndpoint: false, relationshipEndpoint: false, allowsReplace: false, allowsAdd: false, allowsRemove: false),
                    ],
                    operations: [OperationType::FetchCollection, OperationType::FetchOne],
                    includablePaths: ['contacts', 'lead', 'contacts.organisation', 'contacts.campaign', 'lead.organisation'],
                ),
            ],
            strictQueryParameters: $strictQueryParameters,
            remoteTypes: self::marketingDescriptors(),
        );
    }

    /**
     * @param array<string, mixed> $members
     */
    private static function object(array $members): \stdClass
    {
        return (object) $members;
    }
}
