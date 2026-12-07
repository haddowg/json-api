<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\OpenApi\DocumentMergeConflict;
use haddowg\JsonApi\OpenApi\DocumentMergeGap;
use haddowg\JsonApi\OpenApi\DocumentMergeIncomplete;
use haddowg\JsonApi\OpenApi\DocumentMergeInputInvalid;
use haddowg\JsonApi\OpenApi\DocumentMerger;
use haddowg\JsonApi\OpenApi\ErrorCatalogueMerge;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\Tests\OpenApi\Fixture\LedgerUnavailable;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use haddowg\JsonApi\Tests\Remote\Fixture\ReadsDocuments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DocumentMerger::class)]
#[CoversClass(DocumentMergeConflict::class)]
#[CoversClass(DocumentMergeInputInvalid::class)]
#[CoversClass(DocumentMergeGap::class)]
#[CoversClass(DocumentMergeIncomplete::class)]
#[CoversClass(ErrorCatalogueMerge::class)]
final class DocumentMergerTest extends TestCase
{
    use ReadsDocuments;

    #[Test]
    public function twoFederatedServersMergeIntoOneDocument(): void
    {
        $crm = Federation::crmDocument(Federation::importedCampaigns());
        $merged = self::merge(['crm.json' => $crm, 'marketing.json' => Federation::marketingDocument()]);
        $owner = self::decode($crm);

        self::assertSame(
            ['/contacts', '/contacts/{id}', '/organisations', '/organisations/{id}', '/campaigns', '/campaigns/{id}', '/campaigns/{id}/contacts'],
            \array_keys(self::arrayAt($merged, 'paths')),
        );

        $schemas = self::arrayAt($merged, 'components', 'schemas');
        foreach (['ContactsResource', 'ContactsAttributes', 'OrganisationsResource', 'NotesResourceIdentifier', 'CampaignsResource', 'CampaignsAttributes', 'CampaignsResourceIdentifier'] as $name) {
            self::assertArrayNotHasKey('x-remote', self::arrayAt($schemas, $name), $name . ' is the owner\'s definition');
        }
        self::assertSame(self::at($owner, 'components', 'schemas', 'ContactsResource'), $schemas['ContactsResource']);
        self::assertSame([], \array_filter($schemas, static fn(mixed $schema): bool => \is_array($schema) && isset($schema['x-remote'])));

        // Each server's error catalogue joins the one document's.
        $errors = \array_column(self::arrayAt($schemas, 'ErrorDocument', 'properties', 'errors', 'items', 'anyOf'), '$ref');
        self::assertSame('#/components/schemas/Error', $errors[0]);
        self::assertContains('#/components/schemas/Error400ParameterFilterValueInvalid', $errors, 'crm filters');
        self::assertContains('#/components/schemas/Error404RelationshipNotExists', $errors, 'marketing serves a related endpoint');
        self::assertSame(\array_unique($errors), $errors);

        self::assertSame(['title' => 'CRM', 'version' => '1.0.0', 'x-generator' => ['contract' => GeneratorContract::REMOTE_TYPES]], self::at($merged, 'info'));
        self::assertArrayNotHasKey('servers', $merged);
        self::assertSame([], self::unresolvedReferences($merged));
    }

    #[Test]
    public function aStaleDescriptorFailsNamingBothDocuments(): void
    {
        // crm's hand-written campaigns descriptor doesn't match what marketing emits.
        $conflict = self::conflict(['crm.json' => Federation::crmDocument(), 'marketing.json' => Federation::marketingDocument()]);

        self::assertSame('components.schemas.CampaignsAttributes', $conflict->subject);
        self::assertSame(['marketing.json', 'crm.json'], [$conflict->first, $conflict->second]);
        self::assertStringContainsString('"CampaignsAttributes" in "crm.json" is a copy stamped x-remote that differs from the owner\'s in "marketing.json"', $conflict->getMessage());
        self::assertStringContainsString('run remote:import again', $conflict->getMessage());
    }

    #[Test]
    public function anAlteredVendoredComponentFails(): void
    {
        $marketing = self::decode(Federation::marketingDocument());
        $marketing = self::replaced($marketing, ['components', 'schemas', 'ContactsAttributes', 'description'], 'A contact, as marketing remembers it.');

        $conflict = self::conflict([
            'crm.json' => Federation::crmDocument(Federation::importedCampaigns()),
            'marketing.json' => \json_encode($marketing, \JSON_THROW_ON_ERROR),
        ]);

        self::assertSame('components.schemas.ContactsAttributes', $conflict->subject);
        self::assertSame(['crm.json', 'marketing.json'], [$conflict->first, $conflict->second]);
    }

    #[Test]
    public function aPathClaimedTwiceFails(): void
    {
        $conflict = self::conflict(['a' => self::document(paths: ['/contacts/{id}' => self::get('fetchOne.contacts')]), 'b' => self::document(paths: ['/contacts/{contact}' => self::get('readContact')])]);

        self::assertSame('paths./contacts/{contact}', $conflict->subject);
        self::assertSame('The path "/contacts/{contact}" is in both "a" and "b". Each path must belong to one server.', $conflict->getMessage());
    }

    #[Test]
    public function anOperationIdClaimedTwiceFails(): void
    {
        $conflict = self::conflict(['a' => self::document(paths: ['/contacts' => self::get('fetch')]), 'b' => self::document(paths: ['/campaigns' => self::get('fetch')])]);

        self::assertSame('The operationId "fetch" is in both "a" and "b". Each operation must belong to one server.', $conflict->getMessage());
    }

    #[Test]
    public function securitySchemesMustAgree(): void
    {
        $scheme = static fn(string $tokenUrl): array => ['oauth2' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => $tokenUrl, 'scopes' => new \stdClass()]]]];

        $merged = self::merge(['a' => self::document(components: ['securitySchemes' => $scheme('https://auth.test/token')]), 'b' => self::document(components: ['securitySchemes' => $scheme('https://auth.test/token')])]);
        self::assertSame('https://auth.test/token', self::at($merged, 'components', 'securitySchemes', 'oauth2', 'flows', 'clientCredentials', 'tokenUrl'));

        $conflict = self::conflict(['a' => self::document(components: ['securitySchemes' => $scheme('https://auth.test/token')]), 'b' => self::document(components: ['securitySchemes' => $scheme('https://other.test/token')])]);
        self::assertSame('components.securitySchemes.oauth2', $conflict->subject);
        self::assertSame('The securitySchemes component "oauth2" in "a" differs from the one in "b". A component of the same name must be the same in every document.', $conflict->getMessage());
    }

    #[Test]
    public function componentsCompareWithTheirMembersInAnyOrderButNotTheirDescriptions(): void
    {
        $merged = self::merge([
            'a' => self::document(components: ['schemas' => ['Tag' => ['type' => 'object', 'description' => 'A tag.']]]),
            'b' => self::document(components: ['schemas' => ['Tag' => ['description' => 'A tag.', 'type' => 'object']]]),
        ]);
        self::assertSame(['type' => 'object', 'description' => 'A tag.'], self::at($merged, 'components', 'schemas', 'Tag'));

        self::conflict([
            'a' => self::document(components: ['schemas' => ['Tag' => ['type' => 'object', 'description' => 'A tag.']]]),
            'b' => self::document(components: ['schemas' => ['Tag' => ['type' => 'object', 'description' => 'A label.']]]),
        ]);
    }

    #[Test]
    public function aSchemasOwnExamplesAreNotCompared(): void
    {
        $link = static fn(string $href): array => ['type' => 'object', 'properties' => ['href' => ['type' => 'string', 'examples' => ['/x']]], 'examples' => [['href' => $href]]];

        $merged = self::merge(['a' => self::document(components: ['schemas' => ['LinkObject' => $link('/contacts/1')]]), 'b' => self::document(components: ['schemas' => ['LinkObject' => $link('/campaigns/1')]])]);
        self::assertSame([['href' => '/contacts/1']], self::at($merged, 'components', 'schemas', 'LinkObject', 'examples'));

        $nested = $link('/contacts/1');
        $nested['properties']['href']['examples'] = ['/y'];
        self::conflict(['a' => self::document(components: ['schemas' => ['LinkObject' => $link('/contacts/1')]]), 'b' => self::document(components: ['schemas' => ['LinkObject' => $nested]])]);
    }

    #[Test]
    public function theOwnersDefinitionWinsOverACopyWhicheverComesFirst(): void
    {
        $owned = ['type' => 'object', 'description' => 'A contact.'];
        $copy = [...$owned, 'x-remote' => 'crm'];

        foreach ([['a' => $copy, 'b' => $owned], ['a' => $owned, 'b' => $copy]] as $pair) {
            $merged = self::merge(\array_map(static fn(array $schema): string => self::document(components: ['schemas' => ['ContactsResource' => $schema]]), $pair));
            self::assertSame($owned, self::at($merged, 'components', 'schemas', 'ContactsResource'));
        }
    }

    #[Test]
    public function withOnlyCopiesOneIsKeptAndTheyMustAgree(): void
    {
        $copy = ['type' => 'object', 'x-remote' => 'crm'];

        $merged = self::merge(['a' => self::document(components: ['schemas' => ['ContactsResource' => $copy]]), 'b' => self::document(components: ['schemas' => ['ContactsResource' => $copy]])]);
        self::assertSame(['type' => 'object'], self::at($merged, 'components', 'schemas', 'ContactsResource'));

        $conflict = self::conflict(['a' => self::document(components: ['schemas' => ['ContactsResource' => $copy]]), 'b' => self::document(components: ['schemas' => ['ContactsResource' => [...$copy, 'x-remote' => 'sales']]])]);
        self::assertSame(['a', 'b'], [$conflict->first, $conflict->second]);
    }

    #[Test]
    public function theMergedDocumentNamesNoOwner(): void
    {
        $merged = (new DocumentMerger())->merge(['marketing.json' => Federation::marketingDocument()]);

        self::assertStringContainsString('x-remote', Federation::marketingDocument());
        self::assertStringNotContainsString('x-remote', $merged);
    }

    #[Test]
    public function theFederatedServersKeepTheirOwnCodes(): void
    {
        $documents = ['crm.json' => Federation::crmDocument(Federation::importedCampaigns()), 'marketing.json' => Federation::marketingDocument()];

        self::assertOperationsKeepTheirCodes($documents, self::merge($documents));
    }

    #[Test]
    public function anUnscopedCodeOfOneServerStaysOnThatServersOperations(): void
    {
        $documents = [
            'crm.json' => Federation::crmDocument(Federation::importedCampaigns(), new ClassListErrorSource(LedgerUnavailable::class)),
            'marketing.json' => Federation::marketingDocument(),
        ];
        $merged = self::merge($documents);
        $schemas = self::arrayAt($merged, 'components', 'schemas');

        self::assertNotContains('LEDGER_UNAVAILABLE', self::codesOf($schemas, 'Error500'));
        self::assertSame(['LEDGER_UNAVAILABLE'], self::codesOf($schemas, 'Error500LedgerUnavailable'));
        self::assertSame('Ledger unavailable', self::at($schemas, 'Error500LedgerUnavailable', 'title'));
        self::assertNotContains('#/components/schemas/Error500LedgerUnavailable', self::branches($schemas, 'ErrorDocument500'));
        self::assertContains('#/components/schemas/Error500LedgerUnavailable', self::branches($schemas, 'ErrorDocument'), 'the generic document still lists every code');

        // crm's operations answer 500 with a document of their own; marketing's keep the shared response.
        self::assertSame('#/components/schemas/ContactsFetchOne500', self::at($merged, 'paths', '/contacts/{id}', 'get', 'responses', '500', 'content', 'application/vnd.api+json', 'schema', '$ref'));
        self::assertContains('#/components/schemas/Error500LedgerUnavailable', self::branches($schemas, 'ContactsFetchOne500'));
        self::assertSame(['$ref' => '#/components/responses/InternalServerError'], self::at($merged, 'paths', '/campaigns/{id}', 'get', 'responses', '500'));
        self::assertArrayNotHasKey('LEDGER_UNAVAILABLE', self::arrayAt($merged, 'components', 'responses', 'InternalServerError', 'content', 'application/vnd.api+json', 'examples'));

        self::assertOperationsKeepTheirCodes($documents, $merged);
        self::assertSame([], self::unresolvedReferences($merged));
    }

    #[Test]
    public function strictFieldsetsOnOneServerStayOnThatServersOperations(): void
    {
        $documents = ['crm.json' => Federation::crmDocument(Federation::importedCampaigns()), 'marketing.json' => Federation::marketingDocument(strictQueryParameters: false)];
        $merged = self::merge($documents);
        $schemas = self::arrayAt($merged, 'components', 'schemas');

        self::assertNotContains('FIELDSET_MEMBER_UNRECOGNIZED', self::codesOf($schemas, 'Error400Parameter'));
        self::assertSame(['FIELDSET_MEMBER_UNRECOGNIZED'], self::codesOf($schemas, 'Error400ParameterFieldsetMemberUnrecognized'));

        // Operations with documents of their own gain the shape or don't.
        self::assertContains('#/components/schemas/Error400ParameterFieldsetMemberUnrecognized', self::branches($schemas, 'ContactsFetchOne400'));
        self::assertNotContains('#/components/schemas/Error400ParameterFieldsetMemberUnrecognized', self::branches($schemas, 'CampaignsFetchOne400'));

        self::assertOperationsKeepTheirCodes($documents, $merged);
        self::assertSame([], self::unresolvedReferences($merged));
    }

    #[Test]
    public function aResponseGenericOnOneServerAndNarrowedOnAnotherStaysGeneric(): void
    {
        $documents = [
            'a' => self::catalogue(['/orders/{id}' => ['patch' => self::operation('update.orders', ['409' => ['$ref' => '#/components/responses/Conflict']])]], responses: ['Conflict' => 'ErrorDocument']),
            'b' => self::catalogue(
                ['/invoices/{id}' => ['patch' => self::operation('update.invoices', ['409' => ['$ref' => '#/components/responses/Conflict', 'description' => 'The invoice is stale.']])]],
                shapes: ['Error409' => ['INVOICE_STALE']],
                narrowings: ['ErrorDocument409' => ['Error409']],
                responses: ['Conflict' => 'ErrorDocument409'],
            ),
        ];
        $merged = self::merge($documents);

        self::assertSame(self::errorResponse('ErrorDocument', []), self::at($merged, 'components', 'responses', 'Conflict'));
        self::assertSame(['$ref' => '#/components/responses/Conflict'], self::at($merged, 'paths', '/orders/{id}', 'patch', 'responses', '409'));
        self::assertSame(
            ['description' => 'The invoice is stale.', 'content' => ['application/vnd.api+json' => ['schema' => ['$ref' => '#/components/schemas/InvoicesUpdate409'], 'examples' => ['INVOICE_STALE' => ['$ref' => '#/components/examples/INVOICE_STALE']]]]],
            self::at($merged, 'paths', '/invoices/{id}', 'patch', 'responses', '409'),
        );
        self::assertSame(['#/components/schemas/Error', '#/components/schemas/Error409'], self::branches(self::arrayAt($merged, 'components', 'schemas'), 'InvoicesUpdate409'));
        self::assertArrayNotHasKey('description', self::arrayAt($merged, 'components', 'schemas', 'InvoicesUpdate409', 'properties', 'errors', 'items'));

        self::assertOperationsKeepTheirCodes($documents, $merged);
        self::assertSame([], self::unresolvedReferences($merged));
    }

    #[Test]
    public function aShapeWithNoCodeInCommonGivesEachServerItsOwn(): void
    {
        $conflict = ['$ref' => '#/components/responses/Conflict'];
        $documents = [
            'a' => self::catalogue(
                [
                    '/orders/{id}' => ['patch' => self::operation('update.orders', ['409' => $conflict])],
                    '/orders/{id}/-actions/cancel' => ['post' => self::operation('action.orders.cancel.post', ['409' => $conflict])],
                    '/orders/{id}/relationships/lines' => ['patch' => self::operation('updateRelationship.orders.lines', ['409' => $conflict])],
                    '/operations' => ['post' => self::operation('atomic.operations', ['409' => $conflict])],
                ],
                shapes: ['Error409' => ['ORDER_LOCKED', 'ORDER_SHIPPED']],
                narrowings: ['ErrorDocument409' => ['Error409']],
                responses: ['Conflict' => 'ErrorDocument409'],
            ),
            'b' => self::catalogue(
                [
                    '/invoices/{id}' => ['patch' => self::operation('update.invoices', ['409' => $conflict])],
                    // Named after its own document at another status rather than its id.
                    '/invoices/{id}/-actions/void' => ['post' => self::operation('voidInvoice', ['400' => self::errorResponse('InvoicesVoidAction400', []), '409' => $conflict])],
                ],
                shapes: ['Error409' => ['INVOICE_PAID']],
                narrowings: ['ErrorDocument409' => ['Error409'], 'InvoicesVoidAction400' => []],
                responses: ['Conflict' => 'ErrorDocument409'],
            ),
        ];
        $merged = self::merge($documents);
        $schemas = self::arrayAt($merged, 'components', 'schemas');

        self::assertArrayNotHasKey('Error409', $schemas);
        self::assertSame(['ORDER_LOCKED', 'ORDER_SHIPPED'], self::codesOf($schemas, 'Error409OrderLocked'));
        self::assertSame(['INVOICE_PAID'], self::codesOf($schemas, 'Error409InvoicePaid'));
        self::assertSame(['#/components/schemas/Error'], self::branches($schemas, 'ErrorDocument409'));
        self::assertSame(['#/components/schemas/Error', '#/components/schemas/Error409OrderLocked', '#/components/schemas/Error409InvoicePaid'], self::branches($schemas, 'ErrorDocument'));
        self::assertArrayNotHasKey('examples', self::arrayAt($merged, 'components', 'responses', 'Conflict', 'content', 'application/vnd.api+json'));

        foreach (['OrdersUpdate409', 'OrdersCancelActionPost409', 'OrdersLinesUpdateRelationship409', 'AtomicOperations409'] as $document) {
            self::assertSame(['#/components/schemas/Error', '#/components/schemas/Error409OrderLocked'], self::branches($schemas, $document), $document);
        }
        self::assertSame(['#/components/schemas/Error', '#/components/schemas/Error409InvoicePaid'], self::branches($schemas, 'InvoicesVoidAction409'));

        self::assertOperationsKeepTheirCodes($documents, $merged);
        self::assertSame([], self::unresolvedReferences($merged));
    }

    #[Test]
    public function twoServersOwnCodesUnderOneNameMustMatch(): void
    {
        $code = static fn(string $title): array => ['type' => 'string', 'const' => 'ORDER_LOCKED', 'title' => $title];
        $conflict = self::conflict([
            'a' => self::catalogue(shapes: ['Error409' => ['INVOICE_PAID', $code('Order locked')]]),
            'b' => self::catalogue(shapes: ['Error409' => ['INVOICE_PAID', $code('The order is locked')]]),
        ]);

        self::assertSame('components.schemas.Error409OrderLocked', $conflict->subject);
        self::assertSame(['a', 'b'], [$conflict->first, $conflict->second]);
        self::assertStringContainsString('would each go in an error shape named "Error409OrderLocked"', $conflict->getMessage());
    }

    #[Test]
    public function anOperationsOwnDocumentMustNotTakeAnotherComponentsName(): void
    {
        $conflict = self::conflict([
            'a' => self::catalogue(
                ['/orders/{id}' => ['patch' => self::operation('update.orders', ['409' => ['$ref' => '#/components/responses/Conflict']])]],
                shapes: ['Error409' => ['ORDER_LOCKED']],
                narrowings: ['ErrorDocument409' => ['Error409']],
                responses: ['Conflict' => 'ErrorDocument409'],
            ),
            'b' => self::catalogue(narrowings: ['ErrorDocument409' => [], 'OrdersUpdate409' => []]),
        ]);

        self::assertSame('components.schemas.OrdersUpdate409', $conflict->subject);
        self::assertSame(['b', 'a'], [$conflict->first, $conflict->second]);
    }

    #[Test]
    public function theGenericErrorDocumentAndJsonApiAreUnioned(): void
    {
        $jsonApi = static fn(?array $profiles): array => ['type' => 'object', 'properties' => ['profile' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uri', ...($profiles === null ? [] : ['enum' => $profiles])]]]];

        $merged = self::merge([
            'a' => self::catalogue(shapes: ['Error409' => ['A']], extra: ['JsonApi' => $jsonApi(['https://a.test/profile'])]),
            'b' => self::catalogue(shapes: ['Error500' => ['B']], extra: ['JsonApi' => $jsonApi(null)]),
        ]);
        $schemas = self::arrayAt($merged, 'components', 'schemas');

        self::assertSame(['#/components/schemas/Error', '#/components/schemas/Error409', '#/components/schemas/Error500'], self::branches($schemas, 'ErrorDocument'));
        self::assertSame(['type' => 'string', 'format' => 'uri'], self::at($schemas, 'JsonApi', 'properties', 'profile', 'items'), 'a server listing no profiles leaves the enum open');

        $differentDescription = self::decode(self::catalogue());
        $differentDescription = self::replaced($differentDescription, ['components', 'schemas', 'ErrorDocument', 'properties', 'errors', 'items', 'description'], 'Something else.');
        self::conflict(['a' => self::catalogue(), 'b' => \json_encode($differentDescription, \JSON_THROW_ON_ERROR)]);
    }

    #[Test]
    public function gapsListTheTypesNoGivenDocumentServes(): void
    {
        $crm = Federation::crmDocument(Federation::importedCampaigns());
        $marketing = Federation::marketingDocument();

        self::assertSame(
            [
                ['contacts', ['marketing.json'], 'crm'],
                ['organisations', ['marketing.json'], 'crm'],
                ['notes', ['marketing.json'], null],
            ],
            self::described((new DocumentMerger())->gaps(['marketing.json' => $marketing])),
        );
        self::assertSame([['notes', ['crm.json', 'marketing.json'], null]], self::described((new DocumentMerger())->gaps(['crm.json' => $crm, 'marketing.json' => $marketing])));
        self::assertSame('Type "notes" is the target of a relation in "crm.json", "marketing.json", but no document describes it as a resource.', (new DocumentMerger())->gaps(['crm.json' => $crm, 'marketing.json' => $marketing])[0]->message);
    }

    #[Test]
    public function aChainMergedWithoutItsLastServerHasAGap(): void
    {
        $resource = static fn(string $type, ?string $owner = null, ?string $relatesTo = null): array => [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'const' => $type],
                ...($relatesTo === null ? [] : ['relationships' => ['properties' => ['next' => ['$ref' => '#/components/schemas/' . \ucfirst($type) . 'NextRelationship']]]]),
            ],
            ...($owner === null ? [] : ['x-remote' => $owner]),
        ];
        $relationship = static fn(string $target): array => ['type' => 'object', 'properties' => ['data' => ['oneOf' => [['$ref' => '#/components/schemas/' . \ucfirst($target) . 'ResourceIdentifier'], ['type' => 'null']]]]];
        $identifier = static fn(string $type): array => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'const' => $type], 'id' => ['type' => 'string']]];

        // a relates to b's type, and b to c's.
        $documents = [
            'a' => self::document(components: ['schemas' => [
                'AsResource' => $resource('as', relatesTo: 'bs'),
                'AsNextRelationship' => $relationship('bs'),
                'BsResource' => $resource('bs', 'b', relatesTo: 'cs'),
                'BsNextRelationship' => $relationship('cs') + ['x-remote' => 'b'],
                'BsResourceIdentifier' => $identifier('bs') + ['x-remote' => 'b'],
                'CsResourceIdentifier' => $identifier('cs') + ['x-remote' => 'c'],
            ]]),
            'b' => self::document(components: ['schemas' => ['BsResource' => $resource('bs', relatesTo: 'cs'), 'BsNextRelationship' => $relationship('cs'), 'BsResourceIdentifier' => $identifier('bs'), 'CsResourceIdentifier' => $identifier('cs') + ['x-remote' => 'c'], 'CsResource' => $resource('cs', 'c')]]),
        ];

        // a holds only cs's identifier; b holds cs's resource schema, copied from c.
        self::assertSame([['cs', ['b'], 'c']], self::described((new DocumentMerger())->gaps($documents)));
        self::assertArrayHasKey('CsResource', self::arrayAt(self::merge($documents), 'components', 'schemas'), 'a merge that isn\'t strict still writes the document');

        try {
            (new DocumentMerger(strict: true))->merge($documents);
            self::fail('Expected a DocumentMergeIncomplete.');
        } catch (DocumentMergeIncomplete $incomplete) {
            self::assertSame([['cs', ['b'], 'c']], self::described($incomplete->gaps));
            self::assertSame("The merge is missing a server:\n- Type \"cs\" is described only by copies stamped x-remote in \"b\". Its owner \"c\" is missing from the merge.", $incomplete->getMessage());
        }

        $relationshipToNothing = $documents;
        $relationshipToNothing['a'] = self::document(components: ['schemas' => ['AsResource' => $resource('as', relatesTo: 'ds'), 'AsNextRelationship' => $relationship('ds'), 'DsResourceIdentifier' => $identifier('ds')]]);
        self::assertSame([['cs', ['b'], 'c'], ['ds', ['a'], null]], self::described((new DocumentMerger())->gaps($relationshipToNothing)));
        self::assertSame([], (new DocumentMerger(strict: true))->gaps(['b' => self::document()]));
    }

    #[Test]
    public function aConflictWinsOverAGap(): void
    {
        $this->expectException(DocumentMergeConflict::class);
        (new DocumentMerger(strict: true))->merge(['crm.json' => Federation::crmDocument(), 'marketing.json' => Federation::marketingDocument()]);
    }

    #[Test]
    public function infoIsTheFirstDocumentsWithTheHighestContract(): void
    {
        $merged = self::merge([
            'a' => self::document(info: ['title' => 'A', 'version' => '1.0.0', 'description' => 'The A server.', 'x-generator' => ['contract' => 48]]),
            'b' => self::document(info: ['title' => 'B', 'version' => '2.0.0', 'x-generator' => ['contract' => 51]]),
            'c' => self::document(info: ['title' => 'C', 'version' => '3.0.0']),
        ]);
        self::assertSame(['title' => 'A', 'version' => '1.0.0', 'description' => 'The A server.', 'x-generator' => ['contract' => 51]], self::at($merged, 'info'));

        $merged = self::merge(['a' => self::document(info: ['title' => 'A', 'version' => '1.0.0'])], new DocumentMerger(title: 'Acme', version: '4.0.0'));
        self::assertSame(['title' => 'Acme', 'version' => '4.0.0'], self::at($merged, 'info'), 'no input stamps a contract, so neither does the merge');
    }

    #[Test]
    public function serversAreTheOneBaseUrlOrMustAgree(): void
    {
        $servers = static fn(string $url): array => [['url' => $url]];

        $merged = self::merge(['a' => self::document(servers: $servers('https://a.test')), 'b' => self::document(servers: $servers('https://b.test'))], new DocumentMerger(serverUrl: 'https://api.test'));
        self::assertSame($servers('https://api.test'), self::at($merged, 'servers'));

        $merged = self::merge(['a' => self::document(servers: $servers('https://api.test')), 'b' => self::document(servers: $servers('https://api.test'))]);
        self::assertSame($servers('https://api.test'), self::at($merged, 'servers'));

        $conflict = self::conflict(['a' => self::document(servers: $servers('https://a.test')), 'b' => self::document(servers: $servers('https://b.test'))]);
        self::assertSame('"servers" in "a" differs from "servers" in "b". Give the merged document its one base URL instead (--server).', $conflict->getMessage());
    }

    #[Test]
    public function differingTopLevelSecurityMovesOntoTheOperations(): void
    {
        $oauth = [['oauth2' => []]];

        $merged = self::merge(['a' => self::document(paths: ['/a' => self::get('a')], security: $oauth), 'b' => self::document(paths: ['/b' => self::get('b')], security: $oauth)]);
        self::assertSame($oauth, self::at($merged, 'security'));

        $own = self::get('c');
        $own['get']['security'] = [];
        $merged = self::merge(['a' => self::document(paths: ['/a' => self::get('a'), '/c' => $own], security: $oauth), 'b' => self::document(paths: ['/b' => self::get('b')])]);
        self::assertArrayNotHasKey('security', $merged);
        self::assertSame($oauth, self::at($merged, 'paths', '/a', 'get', 'security'));
        self::assertSame([], self::at($merged, 'paths', '/c', 'get', 'security'));
        self::assertArrayNotHasKey('security', self::arrayAt($merged, 'paths', '/b', 'get'));
    }

    #[Test]
    public function tagsAreUnionedByName(): void
    {
        $merged = self::merge(['a' => self::document(tags: [['name' => 'contacts'], ['name' => 'shared', 'description' => 'S']]), 'b' => self::document(tags: [['name' => 'shared', 'description' => 'S'], ['name' => 'campaigns']])]);
        self::assertSame([['name' => 'contacts'], ['name' => 'shared', 'description' => 'S'], ['name' => 'campaigns']], self::at($merged, 'tags'));

        $conflict = self::conflict(['a' => self::document(tags: [['name' => 'shared', 'description' => 'S']]), 'b' => self::document(tags: [['name' => 'shared', 'description' => 'T']])]);
        self::assertSame('tags.shared', $conflict->subject);
    }

    #[Test]
    public function theOpenApiVersionMustAgree(): void
    {
        $other = self::decode(self::document());
        $other['openapi'] = '3.0.3';

        self::assertSame('openapi', self::conflict(['a' => self::document(), 'b' => \json_encode($other, \JSON_THROW_ON_ERROR)])->subject);
    }

    #[Test]
    public function anUnreadableDocumentFails(): void
    {
        foreach (['{' => 'is not valid JSON', '[]' => 'has no "openapi" version', '{"info": {}}' => 'has no "openapi" version'] as $json => $problem) {
            try {
                (new DocumentMerger())->merge(['a' => self::document(), 'broken.json' => $json]);
                self::fail('Expected a DocumentMergeInputInvalid.');
            } catch (DocumentMergeInputInvalid $exception) {
                self::assertSame('broken.json', $exception->source);
                self::assertStringContainsString($problem, $exception->getMessage());
            }
        }

        $this->expectException(DocumentMergeInputInvalid::class);
        (new DocumentMerger())->merge([]);
    }

    /**
     * @param array<string, mixed>       $paths
     * @param array<string, mixed>       $components
     * @param array<string, mixed>|null  $info
     * @param list<array<string, mixed>> $servers
     * @param list<array<string, mixed>> $security
     * @param list<array<string, mixed>> $tags
     */
    private static function document(array $paths = [], array $components = [], ?array $info = null, array $servers = [], array $security = [], array $tags = []): string
    {
        $document = ['openapi' => '3.1.0', 'info' => $info ?? ['title' => 'T', 'version' => '1.0.0']];
        if ($servers !== []) {
            $document['servers'] = $servers;
        }
        if ($paths !== []) {
            $document['paths'] = $paths;
        }
        $document['components'] = $components === [] ? new \stdClass() : $components;
        if ($security !== []) {
            $document['security'] = $security;
        }
        if ($tags !== []) {
            $document['tags'] = $tags;
        }

        return \json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function get(string $operationId): array
    {
        return ['get' => ['operationId' => $operationId, 'responses' => ['200' => ['description' => 'OK']]]];
    }

    /**
     * @param array<string, string> $documents
     *
     * @return array<mixed>
     */
    private static function merge(array $documents, DocumentMerger $merger = new DocumentMerger()): array
    {
        return self::decode($merger->merge($documents));
    }

    /**
     * Fails unless every operation of the merged document advertises, at each error status,
     * the codes its own document advertised, and shows examples of the same codes. A
     * response carrying the generic `ErrorDocument` advertises no code.
     *
     * @param array<string, string> $documents
     * @param array<mixed>          $merged
     */
    private static function assertOperationsKeepTheirCodes(array $documents, array $merged): void
    {
        foreach ($documents as $source => $json) {
            $document = self::decode($json);
            foreach (\is_array($document['paths'] ?? null) ? $document['paths'] : [] as $path => $item) {
                foreach (self::arrayAt($document, 'paths', $path) as $method => $operation) {
                    if (!\is_array($operation) || !isset($operation['responses'])) {
                        continue;
                    }
                    self::assertSame(
                        self::advertised($document, $operation),
                        self::advertised($merged, self::arrayAt($merged, 'paths', $path, $method)),
                        \sprintf('%s %s of "%s"', \strtoupper((string) $method), $path, $source),
                    );
                }
            }
        }
    }

    /**
     * An operation's codes and example names by error status, each sorted.
     *
     * @param array<mixed> $document
     * @param array<mixed> $operation
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    private static function advertised(array $document, array $operation): array
    {
        $advertised = [];
        foreach (self::arrayAt($operation, 'responses') as $status => $response) {
            if ((int) $status < 400) {
                continue;
            }
            $response = self::arrayAt($response);
            if (isset($response['$ref'])) {
                $response = self::arrayAt($document, 'components', 'responses', \substr(self::scalar($response, '$ref'), \strlen('#/components/responses/')));
            }
            $media = self::arrayAt($response, 'content', 'application/vnd.api+json');
            $errorDocument = \substr(self::scalar($media, 'schema', '$ref'), \strlen('#/components/schemas/'));

            $codes = [];
            if ($errorDocument !== 'ErrorDocument') {
                $schemas = self::arrayAt($document, 'components', 'schemas');
                foreach (self::branches($schemas, $errorDocument) as $branch) {
                    if ($branch !== '#/components/schemas/Error') {
                        $codes = [...$codes, ...self::codesOf($schemas, \substr($branch, \strlen('#/components/schemas/')))];
                    }
                }
            }
            \sort($codes);
            $examples = \array_map(\strval(...), \array_keys(\is_array($media['examples'] ?? null) ? $media['examples'] : []));
            \sort($examples);
            $advertised[(string) $status] = [$codes, $examples];
        }

        return $advertised;
    }

    /**
     * @param array<mixed> $schemas
     *
     * @return list<string>
     */
    private static function codesOf(array $schemas, string $shape): array
    {
        return \array_map(\strval(...), \array_column(self::arrayAt($schemas, $shape, 'allOf', 1, 'properties', 'code', 'anyOf'), 'const'));
    }

    /**
     * @param array<mixed> $schemas
     *
     * @return list<string>
     */
    private static function branches(array $schemas, string $document): array
    {
        return \array_map(\strval(...), \array_column(self::arrayAt($schemas, $document, 'properties', 'errors', 'items', 'anyOf'), '$ref'));
    }

    /**
     * A document holding an error catalogue as the projector shapes one: `$shapes` lists
     * each shape's codes, `$narrowings` each error document's shapes after the generic
     * `Error`, and `$responses` the error document each `409` response carries, with an
     * example of each of its codes. The generic `ErrorDocument` lists every shape.
     *
     * @param array<string, mixed>                    $paths
     * @param array<string, list<string|array<mixed>>> $shapes
     * @param array<string, list<string>>             $narrowings
     * @param array<string, string>                   $responses
     * @param array<string, mixed>                    $extra
     */
    private static function catalogue(array $paths = [], array $shapes = [], array $narrowings = [], array $responses = [], array $extra = []): string
    {
        $codes = [];
        $schemas = ['Error' => ['type' => 'object']];
        foreach ($shapes as $name => $shapeCodes) {
            $branches = \array_map(static fn(string|array $code): array => \is_array($code) ? $code : ['type' => 'string', 'const' => $code, 'title' => \ucfirst(\strtolower(\str_replace('_', ' ', $code)))], $shapeCodes);
            $status = \substr($name, 5, 3);
            $schemas[$name] = ['title' => 'A ' . $status . ' error', 'allOf' => [['$ref' => '#/components/schemas/Error'], ['type' => 'object', 'properties' => ['code' => ['anyOf' => $branches], 'status' => ['type' => 'string', 'const' => $status]], 'required' => ['code', 'status']]]];
            $codes[$name] = \array_column($branches, 'const');
        }
        $schemas['ErrorDocument'] = self::errorDocument(\array_keys($shapes), 'A JSON:API error object.');
        foreach ($narrowings as $name => $narrowing) {
            $schemas[$name] = self::errorDocument($narrowing, \str_starts_with($name, 'ErrorDocument') ? 'An error in a narrowed document.' : null);
        }

        $components = ['schemas' => [...$schemas, ...$extra]];
        foreach ($responses as $name => $document) {
            $components['responses'][$name] = self::errorResponse($document, $document === 'ErrorDocument' ? [] : \array_merge([], ...\array_map(static fn(string $shape): array => $codes[$shape], $narrowings[$document])));
        }
        foreach (\array_merge([], ...\array_values($codes)) as $code) {
            $components['examples'][$code] = ['summary' => $code, 'value' => ['errors' => [['code' => $code]]]];
        }

        return self::document(paths: $paths, components: $components);
    }

    /**
     * @param list<string> $shapes
     *
     * @return array<string, mixed>
     */
    private static function errorDocument(array $shapes, ?string $description): array
    {
        $items = $description === null ? [] : ['description' => $description];
        $items['anyOf'] = \array_map(static fn(string $shape): array => ['$ref' => '#/components/schemas/' . $shape], ['Error', ...$shapes]);

        return ['type' => 'object', 'properties' => ['errors' => ['type' => 'array', 'minItems' => 1, 'items' => $items]], 'required' => ['errors']];
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string, mixed>
     */
    private static function errorResponse(string $document, array $codes): array
    {
        $media = ['schema' => ['$ref' => '#/components/schemas/' . $document]];
        foreach ($codes as $code) {
            $media['examples'][$code] = ['$ref' => '#/components/examples/' . $code];
        }

        return ['description' => 'Conflict', 'content' => ['application/vnd.api+json' => $media]];
    }

    /**
     * @param array<int, mixed> $responses keyed by status
     *
     * @return array<string, mixed>
     */
    private static function operation(string $operationId, array $responses): array
    {
        return ['operationId' => $operationId, 'responses' => ['200' => ['description' => 'OK']] + $responses];
    }

    /**
     * @param list<DocumentMergeGap> $gaps
     *
     * @return list<array{string, list<string>, ?string}>
     */
    private static function described(array $gaps): array
    {
        return \array_map(static fn(DocumentMergeGap $gap): array => [$gap->type, $gap->sources, $gap->owner], $gaps);
    }

    /**
     * @param array<string, string> $documents
     */
    private static function conflict(array $documents): DocumentMergeConflict
    {
        try {
            (new DocumentMerger())->merge($documents);
        } catch (DocumentMergeConflict $conflict) {
            return $conflict;
        }

        self::fail('Expected a DocumentMergeConflict.');
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        $document = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    /**
     * `$value` with the member at `$path` set to `$replacement`.
     *
     * @param array<mixed>     $value
     * @param list<string|int> $path
     *
     * @return array<mixed>
     */
    private static function replaced(array $value, array $path, mixed $replacement): array
    {
        $key = \array_shift($path);
        self::assertNotNull($key);
        $value[$key] = $path === [] ? $replacement : self::replaced(self::arrayAt($value, $key), $path, $replacement);

        return $value;
    }

    /**
     * Every local `$ref` in `$document` that names nothing in it.
     *
     * @param array<mixed> $document
     *
     * @return list<string>
     */
    private static function unresolvedReferences(array $document): array
    {
        $references = [];
        \array_walk_recursive($document, static function (mixed $value, string|int $key) use (&$references): void {
            if ($key === '$ref' && \is_string($value) && \str_starts_with($value, '#/')) {
                $references[$value] = true;
            }
        });

        $unresolved = [];
        foreach (\array_keys($references) as $reference) {
            $target = $document;
            foreach (\explode('/', \substr($reference, 2)) as $segment) {
                if (!\is_array($target) || !\array_key_exists($segment, $target)) {
                    $unresolved[] = $reference;

                    continue 2;
                }
                $target = $target[$segment];
            }
        }

        return $unresolved;
    }
}
