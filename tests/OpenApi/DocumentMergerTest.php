<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\DocumentMergeConflict;
use haddowg\JsonApi\OpenApi\DocumentMergeInputInvalid;
use haddowg\JsonApi\OpenApi\DocumentMerger;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use haddowg\JsonApi\Tests\Remote\Fixture\ReadsDocuments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DocumentMerger::class)]
#[CoversClass(DocumentMergeConflict::class)]
#[CoversClass(DocumentMergeInputInvalid::class)]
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
        self::assertSame($copy, self::at($merged, 'components', 'schemas', 'ContactsResource'));

        $conflict = self::conflict(['a' => self::document(components: ['schemas' => ['ContactsResource' => $copy]]), 'b' => self::document(components: ['schemas' => ['ContactsResource' => [...$copy, 'x-remote' => 'sales']]])]);
        self::assertSame(['a', 'b'], [$conflict->first, $conflict->second]);
    }

    #[Test]
    public function theErrorCatalogueIsUnioned(): void
    {
        $document = static fn(array $refs): array => ['type' => 'object', 'properties' => ['errors' => ['type' => 'array', 'items' => ['description' => 'An error.', 'anyOf' => \array_map(static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name], $refs)]]], 'required' => ['errors']];
        $shape = static fn(array $codes): array => ['title' => 'A 409 error', 'allOf' => [['$ref' => '#/components/schemas/Error'], ['type' => 'object', 'properties' => ['code' => ['anyOf' => \array_map(static fn(string $code): array => ['type' => 'string', 'const' => $code], $codes)]]]]];
        $jsonApi = static fn(?array $profiles): array => ['type' => 'object', 'properties' => ['profile' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uri', ...($profiles === null ? [] : ['enum' => $profiles])]]]];
        $response = static fn(string $schema): array => ['description' => 'Conflict', 'content' => ['application/vnd.api+json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]];

        $merged = self::merge([
            'a' => self::document(components: [
                'schemas' => ['ErrorDocument' => $document(['Error', 'Error409']), 'Error409' => $shape(['A', 'B']), 'JsonApi' => $jsonApi(['https://a.test/profile'])],
                'responses' => ['Conflict' => $response('ErrorDocument')],
            ]),
            'b' => self::document(components: [
                'schemas' => ['ErrorDocument' => $document(['Error', 'Error409', 'Error500']), 'Error409' => $shape(['B', 'C']), 'JsonApi' => $jsonApi(null)],
                'responses' => ['Conflict' => $response('ErrorDocument409')],
            ]),
        ]);
        $schemas = self::arrayAt($merged, 'components', 'schemas');

        self::assertSame(
            ['#/components/schemas/Error', '#/components/schemas/Error409', '#/components/schemas/Error500'],
            \array_column(self::arrayAt($schemas, 'ErrorDocument', 'properties', 'errors', 'items', 'anyOf'), '$ref'),
        );
        self::assertSame(['A', 'B', 'C'], \array_column(self::arrayAt($schemas, 'Error409', 'allOf', 1, 'properties', 'code', 'anyOf'), 'const'));
        self::assertSame(['type' => 'string', 'format' => 'uri'], self::at($schemas, 'JsonApi', 'properties', 'profile', 'items'), 'a server listing no profiles leaves the enum open');
        self::assertSame('#/components/schemas/ErrorDocument409', self::at($merged, 'components', 'responses', 'Conflict', 'content', 'application/vnd.api+json', 'schema', '$ref'));

        $differentDescription = $document(['Error']);
        $differentDescription['properties']['errors']['items']['description'] = 'Something else.';
        self::conflict(['a' => self::document(components: ['schemas' => ['ErrorDocument' => $document(['Error'])]]), 'b' => self::document(components: ['schemas' => ['ErrorDocument' => $differentDescription]])]);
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
