<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Remote\RemoteDescriptorInvalid;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteTypeImporter;
use haddowg\JsonApi\Tests\OpenApi\Fixture\ContractWitness;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RemoteTypeImporter::class)]
final class RemoteTypeImporterTest extends TestCase
{
    #[Test]
    public function itReadsEachRelationAndWhetherTheOwnerServesItsTypes(): void
    {
        [$contacts] = Federation::marketingDescriptors();

        self::assertSame('contacts', $contacts->type);
        self::assertSame('crm', $contacts->owner);
        self::assertEquals([
            new RemoteRelation('organisation', false, ['organisations'], true, ['organisations']),
            // crm holds campaigns as a remote type, so it can't include them itself.
            new RemoteRelation('campaign', false, ['campaigns'], true, []),
            // A linkage-only type the owner registers nothing for, never includable.
            new RemoteRelation('notes', true, ['notes'], false, []),
        ], $contacts->relations);
    }

    #[Test]
    public function itReadsTheListFiltersScopesPaginatorAndFieldset(): void
    {
        [$contacts, $organisations] = Federation::marketingDescriptors();

        self::assertSame('id', $contacts->idFilter);
        self::assertSame(['id', 'targetedBy', 'name'], $contacts->listFilters);
        self::assertSame([], $contacts->partitions);
        self::assertSame(['strategy' => 'page', 'keys' => ['number' => 'number', 'size' => 'size']], $contacts->paginator);
        self::assertSame(['contacts:read'], $contacts->fetchOneScopes);
        self::assertSame(['contacts:list'], $contacts->fetchCollectionScopes);
        self::assertSame(['organisations:list'], $organisations->fetchCollectionScopes);
        self::assertSame(['name', 'email', 'organisation', 'campaign', 'notes'], $contacts->fieldset?->items->enum ?? null);
    }

    #[Test]
    public function itCopiesEveryComponentTheResourceReachesVerbatim(): void
    {
        [$contacts] = Federation::marketingDescriptors();
        $document = \json_decode(Federation::crmDocument(), false, flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $document);

        self::assertSame([
            'CampaignsResourceIdentifier',
            'ContactsAttributes',
            'ContactsCampaignRelationship',
            'ContactsNotesRelationship',
            'ContactsOrganisationRelationship',
            'ContactsResource',
            'ContactsResourceIdentifier',
            'LinkObject',
            'Meta',
            'NotesResourceIdentifier',
            'OrganisationsResourceIdentifier',
            'RelationshipLinks',
            'RenderedLink',
            'ResourceLinks',
        ], \array_keys($contacts->components));
        foreach ($contacts->components as $name => $component) {
            self::assertEquals($document->components->schemas->{$name}, $component, $name);
        }
        // The owner's own stamp on a type it holds remotely is kept.
        self::assertSame('marketing', $contacts->components['CampaignsResourceIdentifier']->{'x-remote'} ?? null);
    }

    #[Test]
    public function itReadsEveryFilterAndSortTheCollectionTakes(): void
    {
        [$contacts] = Federation::marketingDescriptors();
        [$articles] = (new RemoteTypeImporter())->import(ContractWitness::project(), ['articles'], 'witness');

        self::assertSame(['id', 'targetedBy', 'name'], $contacts->filterKeys());
        self::assertSame([], $contacts->sorts);
        self::assertNotSame([], $articles->sorts);
        self::assertNotContains('-' . $articles->sorts[0], $articles->sorts);
        self::assertGreaterThanOrEqual(\count($articles->listFilters), \count($articles->filterKeys()));
    }

    #[Test]
    public function itReadsTheOwnersPathsForTheType(): void
    {
        $document = \str_replace(['"/contacts"', '"/contacts/{id}"'], ['"/people"', '"/people/{id}"'], Federation::crmDocument());

        [$contacts] = (new RemoteTypeImporter())->import($document, ['contacts'], 'crm');

        self::assertSame('/people', $contacts->collectionPath());
        self::assertSame('/people/c%2F1', $contacts->resourcePath('c/1'));
        self::assertSame('/organisations', (new RemoteTypeImporter())->import(Federation::crmDocument(), ['organisations'], 'crm')[0]->collectionPath());
    }

    #[Test]
    public function itReadsThePartitionKeysOfThePaginatorStamp(): void
    {
        $document = \str_replace('"x-paginator":{"strategy":"page"', '"x-paginator":{"partitions":["targetedBy"],"strategy":"page"', Federation::crmDocument());

        [$contacts] = (new RemoteTypeImporter())->import($document, ['contacts'], 'crm');

        self::assertSame(['targetedBy'], $contacts->partitions);
    }

    #[Test]
    public function itReadsThePartitionKeysAPartitionedWitnessStamps(): void
    {
        // Articles partition a page-or-cursor menu by categories, each arm stamping the keys;
        // tags partition their cursor pages by label on the stamp itself.
        [$articles, $tags] = (new RemoteTypeImporter())->import(ContractWitness::project(), ['articles', 'tags'], 'witness');

        self::assertSame(['categories'], $articles->partitions);
        self::assertContains('categories', $articles->listFilters);
        self::assertSame(['strategy' => 'multi', 'default' => 'page'], $articles->paginator);
        // Each arm keeps its own stamp, so a read knows the keys of the strategy it selects.
        self::assertSame(['page', 'cursor'], \array_keys($articles->paginatorArms));
        self::assertSame('page', $articles->paginatorFor()['strategy'] ?? null);
        self::assertSame(['categories'], $articles->paginatorFor('cursor')['partitions'] ?? null);
        self::assertSame('cursor', $articles->paginatorFor('cursor')['strategy'] ?? null);
        self::assertSame(['label'], $tags->partitions);
        self::assertSame([], $tags->paginatorArms);
        self::assertSame(['label'], $tags->paginator['partitions'] ?? null);
    }

    #[Test]
    public function aDocumentBelowTheMinimumContractIsRefused(): void
    {
        $document = \str_replace('"x-generator":{"contract":51}', '"x-generator":{"contract":47}', Federation::crmDocument());

        $this->expectException(RemoteDescriptorInvalid::class);
        $this->expectExceptionMessage('carries generator contract 47');

        (new RemoteTypeImporter())->import($document, ['contacts'], 'crm');
    }

    #[Test]
    public function aDocumentWithNoStampIsContractOne(): void
    {
        self::assertSame(1, RemoteTypeImporter::contract([]));
    }

    #[Test]
    public function aTypeTheOwnerOnlyHoldsRemotelyIsRefused(): void
    {
        $this->expectException(RemoteDescriptorInvalid::class);
        $this->expectExceptionMessage('does not describe type "campaigns" as a resource it serves');

        (new RemoteTypeImporter())->import(Federation::crmDocument(), ['campaigns'], 'crm');
    }

    #[Test]
    public function aTypeWithoutACollectionReadIsRefused(): void
    {
        $document = \str_replace('"fetchCollection.contacts"', '"listContacts"', Federation::crmDocument());

        $this->expectException(RemoteDescriptorInvalid::class);
        $this->expectExceptionMessage('serves no collection of type "contacts"');

        (new RemoteTypeImporter())->import($document, ['contacts'], 'crm');
    }

    #[Test]
    public function anInvalidDocumentIsRefused(): void
    {
        $this->expectException(RemoteDescriptorInvalid::class);

        (new RemoteTypeImporter())->import('[1]', ['contacts'], 'crm');
    }
}
