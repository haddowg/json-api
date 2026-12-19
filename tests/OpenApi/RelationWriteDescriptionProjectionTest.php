<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\OperationProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeAtomicOperationsMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A relation's write text, its `describedAsOnWrite()` or else its `describedAs()`, shows
 * wherever the relation is written. Reads keep the `describedAs()` text.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(OperationProjector::class)]
#[CoversClass(RelationFacts::class)]
final class RelationWriteDescriptionProjectionTest extends TestCase
{
    private const NON_NULL = ['properties' => ['data' => ['type' => 'object']]];

    #[Test]
    public function aCreateOrUpdateDescribesTheRelationBesideItsReference(): void
    {
        foreach (['ArticlesCreateRequest', 'ArticlesUpdateRequest'] as $request) {
            $relationships = $this->relationships($request);

            self::assertSame(['$ref' => '#/components/schemas/ArticlesAuthorRelationship'], $relationships['author'], 'no text, no description');
            self::assertSame(
                ['$ref' => '#/components/schemas/ArticlesEditorRelationship', 'description' => 'Who edits it.'],
                $relationships['editor'],
                'the description serves a write that declares no text of its own',
            );
            self::assertSame(
                ['$ref' => '#/components/schemas/ArticlesOwnerRelationship', 'description' => 'Send the new owner.'],
                $relationships['owner'],
            );
            self::assertSame(
                ['$ref' => '#/components/schemas/ArticlesTracksWriteRelationship', 'description' => 'Send each track with its position.'],
                $relationships['tracks'],
                'a write component is referenced the same way',
            );
        }
    }

    #[Test]
    public function aNarrowedSiteCarriesTheDescriptionBesideItsAllOf(): void
    {
        $update = $this->relationships('ArticlesUpdateRequest');
        self::assertSame(
            ['description' => 'Send the keeper.', 'allOf' => [['$ref' => '#/components/schemas/ArticlesKeptRelationship'], self::NON_NULL]],
            $update['kept'],
        );
        self::assertSame(
            ['allOf' => [['$ref' => '#/components/schemas/ArticlesHeldRelationship'], self::NON_NULL]],
            $update['held'],
            'a narrowing with no text gains no description',
        );

        $create = $this->relationships('ArticlesCreateRequest');
        self::assertSame(
            ['description' => 'Send at least one topic.', 'allOf' => [['$ref' => '#/components/schemas/ArticlesTopicsRelationship'], ['properties' => ['data' => ['minItems' => 1]]]]],
            $create['topics'],
        );
        foreach ([...\array_values($create), ...\array_values($update)] as $property) {
            $entries = $property['allOf'] ?? [];
            self::assertIsArray($entries);
            foreach ($entries as $entry) {
                self::assertIsArray($entry);
                self::assertArrayNotHasKey('description', $entry);
            }
        }
    }

    #[Test]
    public function theComponentsOnlyWritesUseTakeTheWriteText(): void
    {
        $schemas = $this->schemas();

        self::assertSame('Send each track with its position.', $schemas['ArticlesTracksWriteRelationship']['description'] ?? null);
        self::assertSame('Send each track with its position.', $schemas['ArticlesTracksRelationshipRequest']['description'] ?? null);
        self::assertSame('Who publishes it.', $schemas['ArticlesPublisherWriteRelationship']['description'] ?? null, 'the description serves when no write text is declared');
        self::assertSame('Who publishes it.', $schemas['ArticlesPublisherRelationshipRequest']['description'] ?? null);
    }

    #[Test]
    public function theReadSideKeepsTheDescription(): void
    {
        $schemas = $this->schemas();
        $paths = $this->arrAt($this->document(), 'paths');

        self::assertSame('Who owns it.', $schemas['ArticlesOwnerRelationship']['description'] ?? null);
        self::assertSame('The tracks on it.', $schemas['ArticlesTracksRelationship']['description'] ?? null);
        self::assertArrayNotHasKey('description', $this->arrAt($schemas, 'ArticlesAuthorRelationship'));
        self::assertArrayNotHasKey('description', $this->arrAt($schemas, 'ArticlesOwnerRelationshipDocument'));
        self::assertStringNotContainsString('Send the new owner.', \json_encode($schemas['ArticlesResource'] ?? null, \JSON_THROW_ON_ERROR));

        self::assertSame('Who owns it.', $this->arrAt($paths, '/articles/{id}/owner', 'get')['description'] ?? null);
        self::assertSame('Who owns it.', $this->arrAt($paths, '/articles/{id}/relationships/owner', 'get')['description'] ?? null);
        self::assertSame('Returns the related `author` resource of an article.', $this->arrAt($paths, '/articles/{id}/author', 'get')['description'] ?? null);
        self::assertSame('Returns the `author` relationship linkage of an article.', $this->arrAt($paths, '/articles/{id}/relationships/author', 'get')['description'] ?? null);
    }

    #[Test]
    public function aRelationshipWriteLeadsWithItsGeneratedSentence(): void
    {
        $paths = $this->arrAt($this->document(), 'paths');
        $description = fn(string $relation, string $method): mixed => $this->arrAt($paths, '/articles/{id}/relationships/' . $relation, $method)['description'] ?? null;

        // Neither text.
        self::assertSame('Fully replaces the `tags` relationship of an article with the supplied linkage.', $description('tags', 'patch'));
        self::assertSame('Adds the supplied members to the `tags` relationship of an article.', $description('tags', 'post'));
        self::assertSame('Removes the supplied members from the `tags` relationship of an article.', $description('tags', 'delete'));

        // Only a description.
        self::assertSame('Fully replaces the `labels` relationship of an article with the supplied linkage. Its labels.', $description('labels', 'patch'));
        self::assertSame('Adds the supplied members to the `labels` relationship of an article. Its labels.', $description('labels', 'post'));
        self::assertSame('Removes the supplied members from the `labels` relationship of an article. Its labels.', $description('labels', 'delete'));

        // Both: the write text follows, and the description stays on the reads.
        self::assertSame('Fully replaces the `topics` relationship of an article with the supplied linkage. Send at least one topic.', $description('topics', 'patch'));
        self::assertSame('Adds the supplied members to the `topics` relationship of an article. Send at least one topic.', $description('topics', 'post'));
        self::assertSame('Removes the supplied members from the `topics` relationship of an article. Send at least one topic.', $description('topics', 'delete'));
        self::assertSame('Its topics.', $description('topics', 'get'));

        self::assertSame('Fully replaces the `owner` relationship of an article with the supplied linkage. Send the new owner.', $description('owner', 'patch'));
    }

    #[Test]
    public function anAdditionToAWritablePivotSaysItUpdatesAPresentMember(): void
    {
        $paths = $this->arrAt($this->document(), 'paths');

        self::assertSame(
            'Adds the supplied members to the `tracks` relationship of an article. A member already in the relationship has its writable pivot values updated. Send each track with its position.',
            $this->arrAt($paths, '/articles/{id}/relationships/tracks', 'post')['description'] ?? null,
        );
        self::assertSame(
            'Adds the supplied members to the `credits` relationship of an article.',
            $this->arrAt($paths, '/articles/{id}/relationships/credits', 'post')['description'] ?? null,
            'a pivot no update may write is not updated',
        );
        self::assertSame(
            'Fully replaces the `tracks` relationship of an article with the supplied linkage. Send each track with its position.',
            $this->arrAt($paths, '/articles/{id}/relationships/tracks', 'patch')['description'] ?? null,
        );
    }

    #[Test]
    public function anAtomicBodyDescribesTheRelationWithItsWriteText(): void
    {
        foreach (['ArticlesAtomicAdd', 'ArticlesAtomicUpdate'] as $component) {
            $relationships = $this->arrAt($this->schemas(), $component, 'properties', 'relationships', 'properties');

            self::assertArrayNotHasKey('description', $this->arrAt($relationships, 'author'));
            self::assertSame('Who edits it.', $this->arrAt($relationships, 'editor')['description'] ?? null);
            self::assertSame('Send the new owner.', $this->arrAt($relationships, 'owner')['description'] ?? null);
            self::assertSame('Send each track with its position.', $this->arrAt($relationships, 'tracks')['description'] ?? null);
        }
    }

    #[Test]
    public function anEmptyWriteTextFallsBackToTheDescription(): void
    {
        $relation = new FakeRelationMetadata('owner', ['people'], false, 'Who owns it.', writeDescription: '');

        self::assertSame('Who owns it.', RelationFacts::writeDescription($relation));
        self::assertNull(RelationFacts::writeDescription(new FakeRelationMetadata('owner', ['people'], false, '')));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function relationships(string $request): array
    {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $this->arrAt($this->schemas(), $request, 'properties', 'data', 'properties', 'relationships', 'properties');

        return $properties;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function schemas(): array
    {
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $this->arrAt($this->document(), 'components', 'schemas');

        return $schemas;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(): array
    {
        /** @var list<AbstractRelationBuilder<mixed>> $builders */
        $builders = [
            BelongsTo::make('author', 'people'),
            BelongsTo::make('editor', 'people')->describedAs('Who edits it.'),
            BelongsTo::make('owner', 'people')->describedAs('Who owns it.')->describedAsOnWrite('Send the new owner.'),
            BelongsTo::make('kept', 'people')->cannotRemove()->describedAsOnWrite('Send the keeper.'),
            BelongsTo::make('held', 'people')->cannotRemove(),
            BelongsTo::make('publisher', 'people')->guaranteed()->describedAs('Who publishes it.'),
            HasMany::make('tags', 'people'),
            HasMany::make('labels', 'people')->describedAs('Its labels.'),
            HasMany::make('topics', 'people')->minItems(1)->describedAs('Its topics.')->describedAsOnWrite('Send at least one topic.'),
            BelongsToMany::make('tracks', 'people')->fields(Integer::make('position'))
                ->describedAs('The tracks on it.')->describedAsOnWrite('Send each track with its position.'),
            BelongsToMany::make('credits', 'people')->fields(Integer::make('order')->readOnlyOnUpdate()),
        ];

        $fields = [Id::make()->example('1')->build(), Str::make('title')->example('Hello')->build()];
        $relations = [];
        foreach ($builders as $builder) {
            $field = $builder->build();
            self::assertInstanceOf(WriteDescribedRelationInterface::class, $field);
            $fields[] = $field;
            $relations[] = new FakeRelationMetadata(
                $field->name(),
                ['people'],
                $field->isToMany(),
                $field->getDescription(),
                allowsRemove: $field->allowsRemove(),
                pivotFields: $field instanceof BelongsToMany ? \array_values($field->pivotFields()) : [],
                canRefuseDetachment: false,
                writeDescription: $field->getWriteDescription(),
            );
        }

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'articles', fields: $fields, relations: $relations),
                FakeTypeMetadata::resource(type: 'people', fields: [Id::make()->example('7')->build(), Str::make('name')->example('Ada')->build()]),
            ],
            atomicOperations: new FakeAtomicOperationsMetadata(),
        ))->toArray();
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function arrAt(array $value, string ...$keys): array
    {
        $cursor = $value;
        foreach ($keys as $key) {
            self::assertIsArray($cursor);
            self::assertArrayHasKey($key, $cursor, \implode(' > ', $keys));
            $cursor = $cursor[$key];
        }
        self::assertIsArray($cursor);

        return $cursor;
    }
}
