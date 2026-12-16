<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\ActionInputMode;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\ProjectedTypes;
use haddowg\JsonApi\OpenApi\RelatedTypeNotRegistered;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\ContractWitnessServer;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeActionMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the invariant {@see ProjectedTypes} exists to hold: the type set it reports is
 * **exactly** the set the projected document gives a `<Type>Resource` component to.
 *
 * A framework integration emits a second artifact — the per-type JSON Schema bundle —
 * from the same metadata, and derives its keys from this class. If the two ever drift,
 * one server ships two artifacts that disagree about which types it describes, which is
 * the failure these assertions exist to catch.
 *
 * {@see ProjectedTypes::relatedOnly()} is the other half: it reports the types that would
 * need a resource object the server cannot back, and a non-empty result is precisely the
 * server the projector refuses.
 */
#[CoversClass(ProjectedTypes::class)]
final class ProjectedTypesTest extends TestCase
{
    /**
     * The document's `<Type>Resource` components, as the JSON:API types they pin via
     * their `type` const — read back out of the projected document rather than
     * recomputed, so the assertion compares two independent derivations.
     *
     * @return list<string>
     */
    private function resourceObjectTypes(ServerMetadataInterface $server): array
    {
        $document = (new OpenApiProjector())->project($server)->toArray();
        $schemas = $this->arrAt($document, 'components', 'schemas');

        $types = [];
        foreach (\array_keys($schemas) as $name) {
            // Exact suffix, so `<Type>ResourceIdentifier` and `<Type>CreateRequest` stay
            // out — only the resource object is the contract this class enumerates.
            if (!\is_string($name) || !\str_ends_with($name, 'Resource')) {
                continue;
            }
            $types[] = $this->strAt($schemas, $name, 'properties', 'type', 'const');
        }

        \sort($types);

        return $types;
    }

    /**
     * Walks a nested array by key path, narrowing at each step (the idiom the sibling
     * projector tests use).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function arrAt(array $schema, string ...$keys): array
    {
        $cursor = $schema;
        foreach ($keys as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor);
            $cursor = $cursor[$key];
        }
        self::assertIsArray($cursor);

        return $cursor;
    }

    /**
     * Like {@see arrAt()} but asserts (and types) the leaf as a string.
     *
     * @param array<array-key, mixed> $schema
     */
    private function strAt(array $schema, string ...$keys): string
    {
        $cursor = $schema;
        foreach ($keys as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor);
            $cursor = $cursor[$key];
        }
        self::assertIsString($cursor);

        return $cursor;
    }

    /**
     * A server whose relation crosses its own boundary: `favorites` is registered and
     * points at `users`, which is registered on a *different* server. The related
     * endpoint is exposed, so `GET /favorites/{id}/user` really does return a `users`
     * resource object and the document synthesizes one for it.
     */
    private function crossServerBoundary(): FakeServerMetadata
    {
        $favorites = FakeTypeMetadata::resource(
            type: 'favorites',
            fields: [Id::make()->build(), Str::make('label')->required()->build()],
            relations: [FakeRelationMetadata::toOne('user', ['users'])],
        );

        return new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$favorites]);
    }

    #[Test]
    public function itReportsARelatedOnlyTypeTheServerDoesNotRegister(): void
    {
        $server = $this->crossServerBoundary();

        self::assertSame(['favorites'], ProjectedTypes::registered($server));
        self::assertSame(['users'], ProjectedTypes::relatedOnly($server));
        self::assertSame(['favorites', 'users'], ProjectedTypes::forServer($server));
    }

    /**
     * The reported related-only set and the projector's refusal are one rule seen from
     * two sides, so a caller can fail a build off the accessor and get the same verdict
     * the export would reach.
     */
    #[Test]
    public function aNonEmptyRelatedOnlySetIsExactlyTheServerTheProjectorRefuses(): void
    {
        $server = $this->crossServerBoundary();
        self::assertNotSame([], ProjectedTypes::relatedOnly($server));

        $this->expectException(RelatedTypeNotRegistered::class);
        (new OpenApiProjector())->project($server);
    }

    /**
     * A linkage-only related type gets a `ResourceIdentifier` and no resource object,
     * so it is deliberately **not** reported — there is no resource-object contract to
     * describe, and a bundle entry for it would validate nothing.
     */
    #[Test]
    public function itOmitsARelatedTypeReachedOnlyAsLinkage(): void
    {
        $articles = FakeTypeMetadata::resource(
            type: 'articles',
            fields: [Id::make()->build(), Str::make('title')->required()->build()],
            relations: [new FakeRelationMetadata('category', ['categories'], false, relatedEndpoint: false)],
        );

        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$articles]);

        self::assertSame([], ProjectedTypes::relatedOnly($server));
        self::assertSame(['articles'], ProjectedTypes::forServer($server));
        self::assertSame(['articles'], $this->resourceObjectTypes($server));
    }

    /**
     * A standalone-serializer type carries no field inventory but is registered, so it
     * is reported (and the document gives it a fieldless resource object) — "no fields"
     * was never the exclusion rule.
     */
    #[Test]
    public function itReportsAFieldlessRegisteredType(): void
    {
        $charts = FakeTypeMetadata::standalone('charts', operations: [OperationType::FetchOne]);
        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$charts]);

        self::assertSame(['charts'], ProjectedTypes::forServer($server));
        self::assertSame(['charts'], $this->resourceObjectTypes($server));
    }

    /**
     * A polymorphic relation contributes every unregistered member, deduped, and a
     * member that *is* registered is never double-counted.
     */
    #[Test]
    public function itDedupesAcrossRelationsAndSkipsRegisteredMembers(): void
    {
        $comments = FakeTypeMetadata::resource(
            type: 'comments',
            fields: [Id::make()->build()],
            relations: [
                FakeRelationMetadata::toOne('author', ['people', 'bots']),
                FakeRelationMetadata::toMany('mentions', ['people', 'comments']),
            ],
        );

        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$comments]);

        self::assertSame(['people', 'bots'], ProjectedTypes::relatedOnly($server));
        self::assertSame(['comments', 'people', 'bots'], ProjectedTypes::forServer($server));
    }

    /**
     * Once every related endpoint points somewhere registered, the two accessors
     * converge — which is the state every projectable server is in.
     */
    #[Test]
    public function registeringTheRelatedTypesCollapsesTheSetOntoTheDocument(): void
    {
        $comments = FakeTypeMetadata::resource(
            type: 'comments',
            fields: [Id::make()->build()],
            relations: [
                FakeRelationMetadata::toOne('author', ['people', 'bots']),
                FakeRelationMetadata::toMany('mentions', ['people', 'comments']),
            ],
        );
        $people = FakeTypeMetadata::resource(type: 'people', fields: [Id::make()->build()]);
        $bots = FakeTypeMetadata::resource(type: 'bots', fields: [Id::make()->build()]);

        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [$comments, $people, $bots]);

        self::assertSame([], ProjectedTypes::relatedOnly($server));
        self::assertSame(['comments', 'people', 'bots'], ProjectedTypes::forServer($server));

        $reported = ProjectedTypes::forServer($server);
        \sort($reported);
        self::assertSame($this->resourceObjectTypes($server), $reported);
    }

    /**
     * The set is the types the document keeps a resource object for, so the JSON Schema
     * bundle keyed from it has no entry for a type nothing renders or serves.
     */
    #[Test]
    public function itLeavesOutARegisteredTypeTheDocumentHasNoResourceObjectFor(): void
    {
        $fields = static fn(): array => [Id::make()->build(), Str::make('title')->build()];
        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [
            FakeTypeMetadata::resource(
                type: 'albums',
                fields: $fields(),
                relations: [new FakeRelationMetadata('label', ['labels'], false, includable: false, relatedEndpoint: false)],
                actions: [new FakeActionMetadata('reissue', ['POST'], ActionScope::Resource, ActionInputMode::Document, inputType: 'reissues')],
            ),
            // Only an action's document input.
            FakeTypeMetadata::resource(type: 'reissues', fields: $fields(), operations: []),
            // Only linked to.
            FakeTypeMetadata::resource(type: 'labels', fields: $fields(), operations: []),
            // Never rendered, but it has an operation of its own.
            FakeTypeMetadata::resource(type: 'sessions', fields: $fields(), operations: [OperationType::Delete]),
            // Nothing reaches it at all.
            FakeTypeMetadata::resource(type: 'drafts', fields: $fields(), operations: []),
        ]);

        self::assertSame(['albums', 'reissues', 'labels', 'sessions', 'drafts'], ProjectedTypes::registered($server));
        self::assertSame(['albums', 'sessions'], ProjectedTypes::forServer($server));
        self::assertSame(['albums', 'sessions'], $this->resourceObjectTypes($server));
    }

    #[Test]
    public function theContractWitnessLeavesOutItsInputOnlyType(): void
    {
        $server = ContractWitnessServer::build();

        self::assertContains('takedowns', ProjectedTypes::registered($server));
        self::assertNotContains('takedowns', ProjectedTypes::forServer($server));
        self::assertEqualsCanonicalizing($this->resourceObjectTypes($server), ProjectedTypes::forServer($server));
    }

    /**
     * The registered list preserves registration order — the bundle keys its entries in
     * the same order the document projects them.
     */
    #[Test]
    public function itPreservesRegistrationOrder(): void
    {
        $server = new FakeServerMetadata(title: 'API', version: '1.0.0', types: [
            FakeTypeMetadata::resource(type: 'zebras', fields: [Id::make()->build()]),
            FakeTypeMetadata::resource(type: 'apples', fields: [Id::make()->build()]),
        ]);

        self::assertSame(['zebras', 'apples'], ProjectedTypes::registered($server));
    }
}
