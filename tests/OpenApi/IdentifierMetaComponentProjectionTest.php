<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\OpenApi\StandaloneResourceObject;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A relation's `identifierMeta()` can name a shared component, and a member it declares
 * `required()` or `guaranteed()` makes the read identifier's `meta` required.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RelationFacts::class)]
#[CoversClass(StandaloneResourceObject::class)]
#[CoversClass(GeneratorContract::class)]
final class IdentifierMetaComponentProjectionTest extends TestCase
{
    #[Test]
    public function relationsNamingOneComponentShareIt(): void
    {
        $schemas = $this->schemas(
            BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => ['role' => 'writer'], [Str::make('role')], component: 'AuthorRoleMeta')->build(),
            BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => ['role' => 'writer'], [Str::make('role')], component: 'AuthorRoleMeta')->build(),
        );

        self::assertSame(
            ['type' => 'object', 'properties' => ['role' => ['type' => ['string', 'null']]], 'required' => ['role'], 'additionalProperties' => false],
            $schemas['AuthorRoleMeta'] ?? null,
        );
        foreach (['ArticlesAuthorRelationship', 'CommentsAuthorRelationship', 'ArticlesAuthorRelationshipDocument'] as $component) {
            self::assertSame(
                ['$ref' => '#/components/schemas/AuthorRoleMeta'],
                self::at($schemas, $component, 'properties', 'data', 'anyOf', '0', 'allOf', '1', 'properties', 'meta'),
                $component,
            );
        }
        self::assertArrayNotHasKey('ArticlesAuthorIdentifierMeta', $schemas);
        self::assertArrayNotHasKey('CommentsAuthorIdentifierMeta', $schemas);
    }

    #[Test]
    public function twoShapesUnderOneNameFailTheDocument(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Fields "articles.author" and "comments.author" both name the schema component "AuthorRoleMeta" but project different shapes for a response.');

        $this->schemas(
            BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')], component: 'AuthorRoleMeta')->build(),
            BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Boolean::make('role')], component: 'AuthorRoleMeta')->build(),
        );
    }

    #[Test]
    public function aNameAGeneratedComponentTakesFailsTheDocument(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('names the schema component "PeopleResource", which the document already generates');

        $this->schemas(
            BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')], component: 'PeopleResource')->build(),
        );
    }

    #[Test]
    public function aComponentNameTakesOnlyComponentKeyCharacters(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "author" cannot name its identifier meta component "Author Role": a component name takes only letters, digits, ".", "-" and "_".');

        BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')], component: 'Author Role');
    }

    #[Test]
    public function aPivotRelationKeepsItsOwnComponentBesideItsPivot(): void
    {
        $tags = BelongsToMany::make('tags', 'people')
            ->fields(Integer::make('position'))
            ->identifierMeta(static fn(): array => [], [Str::make('addedVia')], component: 'AddedViaMeta')
            ->build();
        $schemas = $this->schemas($tags);

        self::assertArrayNotHasKey('AddedViaMeta', $schemas);
        self::assertSame(
            ['$ref' => '#/components/schemas/ArticlesTagsIdentifierMeta'],
            self::at($schemas, 'ArticlesTagsRelationship', 'properties', 'data', 'items', 'allOf', '1', 'properties', 'meta'),
        );
        self::assertSame(['addedVia', 'pivot'], self::at($schemas, 'ArticlesTagsIdentifierMeta', 'required'));
    }

    #[Test]
    public function aRequiredOrGuaranteedMemberRequiresTheReadMetaOnly(): void
    {
        foreach ([Str::make('role')->required(), Str::make('role')->guaranteed()] as $member) {
            $schemas = $this->schemas(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => ['role' => 'writer'], [$member])->build());

            self::assertSame(['meta'], self::at($schemas, 'ArticlesAuthorRelationship', 'properties', 'data', 'anyOf', '0', 'allOf', '1', 'required'));
            self::assertSame(['meta'], self::at($schemas, 'ArticlesAuthorRelationshipDocument', 'properties', 'data', 'anyOf', '0', 'allOf', '1', 'required'));

            // A write never carries the read-only meta, so it gets request shapes of its own.
            self::assertSame(['$ref' => '#/components/schemas/PeopleResourceIdentifier'], self::at($schemas, 'ArticlesAuthorWriteRelationship', 'properties', 'data', 'anyOf', '0'));
            self::assertSame(['$ref' => '#/components/schemas/PeopleResourceIdentifier'], self::at($schemas, 'ArticlesAuthorRelationshipRequest', 'properties', 'data', 'anyOf', '0'));
            self::assertSame(
                ['$ref' => '#/components/schemas/ArticlesAuthorWriteRelationship'],
                self::at($schemas, 'ArticlesCreateRequest', 'properties', 'data', 'properties', 'relationships', 'properties', 'author'),
            );
        }
    }

    #[Test]
    public function theRelationshipMutationsTakeTheRequestDocument(): void
    {
        $document = $this->document(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => ['role' => 'writer'], [Str::make('role')->guaranteed()])->build());

        self::assertSame(
            ['$ref' => '#/components/schemas/ArticlesAuthorRelationshipRequest'],
            self::at($document, 'paths', '/articles/{id}/relationships/author', 'patch', 'requestBody', 'content', 'application/vnd.api+json', 'schema'),
        );
    }

    #[Test]
    public function anOptionalMemberLeavesTheMetaOptional(): void
    {
        $schemas = $this->schemas(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role'), Boolean::make('primary')->hidden(static fn(): bool => true)->guaranteed()])->build());

        self::assertNull(self::at($schemas, 'ArticlesAuthorRelationship', 'properties', 'data', 'anyOf', '0', 'allOf', '1', 'required'));
        self::assertArrayNotHasKey('ArticlesAuthorWriteRelationship', $schemas);
    }

    #[Test]
    public function aDocumentCarriesEachTierOnlyWhenItUsesItsStructure(): void
    {
        $stamp = fn(AbstractRelationValue $relation): mixed => self::at($this->document($relation), 'info', 'x-generator', 'contract');

        self::assertSame(\max(GeneratorContract::BASELINE, GeneratorContract::REQUIRED_IDENTIFIER_META), $stamp(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')->required()])->build()));
        self::assertSame(\max(GeneratorContract::BASELINE, GeneratorContract::NAMED_IDENTIFIER_META), $stamp(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')], component: 'AuthorRoleMeta')->build()));
        self::assertSame(GeneratorContract::BASELINE, $stamp(BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => [], [Str::make('role')])->build()));
    }

    #[Test]
    public function theStandaloneResourceObjectRequiresTheMetaToo(): void
    {
        $author = BelongsTo::make('author', 'people')->identifierMeta(static fn(): array => ['role' => 'writer'], [Str::make('role')->guaranteed()])->build();
        $server = $this->server($author);

        $schema = StandaloneResourceObject::project($server, 'articles', [Id::make()->build(), $author], new SchemaProjector())->toArray();

        self::assertSame(['meta'], self::at($schema, 'properties', 'relationships', 'properties', 'author', 'properties', 'data', 'required'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function schemas(AbstractRelationValue $articles, ?AbstractRelationValue $comments = null): array
    {
        $schemas = self::at($this->document($articles, $comments), 'components', 'schemas');
        self::assertIsArray($schemas);

        return $schemas;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(AbstractRelationValue $articles, ?AbstractRelationValue $comments = null): array
    {
        return (new OpenApiProjector())->project($this->server($articles, $comments))->toArray();
    }

    private function server(AbstractRelationValue $articles, ?AbstractRelationValue $comments = null): FakeServerMetadata
    {
        $type = static fn(string $type, ?AbstractRelationValue $relation): FakeTypeMetadata => FakeTypeMetadata::resource(
            type: $type,
            fields: [Id::make()->build(), ...($relation === null ? [] : [$relation])],
            relations: $relation === null ? [] : [new FakeRelationMetadata(
                $relation->name(),
                $relation->relatedTypes(),
                $relation->isToMany(),
                pivotFields: $relation instanceof BelongsToMany ? $relation->pivotFields() : [],
                identifierMetaFields: $relation->identifierMetaFields(),
            )],
        );

        return new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                $type('articles', $articles),
                ...($comments === null ? [] : [$type('comments', $comments)]),
                $type('people', null),
            ],
        );
    }

    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (\is_array($value) && \array_is_list($value) && \ctype_digit($key)) {
                $key = (int) $key;
            }
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
