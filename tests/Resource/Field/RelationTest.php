<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship as InputToMany;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship as InputToOne;
use haddowg\JsonApi\Pagination\PageBasedPage;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\RelationshipType;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\DateTime as DateTimeField;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PolymorphicRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Relationship\RelationshipPagination;
use haddowg\JsonApi\Schema\Relationship\ToManyRelationship as OutputToMany;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationship as OutputToOne;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApi\Tests\Double\DummyData;
use haddowg\JsonApi\Tests\Double\FakeRelationshipCount;
use haddowg\JsonApi\Tests\Double\FakeRelationshipLoadState;
use haddowg\JsonApi\Tests\Double\FakeRelationshipPagination;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use haddowg\JsonApi\Tests\Double\StubResource;
use haddowg\JsonApi\Tests\Double\StubSerializerResolver;
use haddowg\JsonApi\Transformer\ResourceTransformation;
use haddowg\JsonApi\Transformer\ResourceTransformer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(\haddowg\JsonApi\Resource\Field\AbstractRelationValue::class)]
#[CoversClass(\haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::class)]
#[CoversClass(BelongsTo::class)]
#[CoversClass(HasOne::class)]
#[CoversClass(HasMany::class)]
#[CoversClass(BelongsToMany::class)]
#[CoversClass(MorphTo::class)]
#[CoversClass(MorphToMany::class)]
final class RelationTest extends TestCase
{
    /**
     * `?withCount` is gated behind the Countable profile, so a request that
     * exercises a count negotiates the profile URI in its `Accept`.
     *
     * @var array<string, string>
     */
    private const array COUNTS_ACCEPT = ['Accept' => 'application/vnd.api+json;profile="' . CountableProfile::URI . '"'];

    #[Test]
    public function belongsToIsToOneAndBuildsToOneRelationship(): void
    {
        $relation = BelongsTo::make('author', 'users')->build();
        $model = ['author' => ['id' => '7', 'type' => 'users']];

        self::assertFalse($relation->isToMany());
        self::assertSame(['users'], $relation->relatedTypes());

        try {
            $built = $relation->buildRelationship($model, $this->request(), $this->resolver());
        } catch (\Throwable $e) {
            \fwrite(\STDERR, "TR\n" . $e->getTraceAsString() . "\n");
            throw $e;
        }
        self::assertInstanceOf(OutputToOne::class, $built);
    }

    #[Test]
    public function hasManyIsToManyAndBuildsToManyRelationship(): void
    {
        $relation = HasMany::make('comments', 'comments')->build();
        $model = ['comments' => [['id' => '1'], ['id' => '2']]];

        self::assertTrue($relation->isToMany());

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());
        self::assertInstanceOf(OutputToMany::class, $built);
    }

    #[Test]
    public function hasOneInheritsBelongsToBehaviour(): void
    {
        $relation = HasOne::make('profile', 'profiles')->build();

        self::assertFalse($relation->isToMany());
        self::assertInstanceOf(OutputToOne::class, $relation->buildRelationship(['profile' => null], $this->request(), $this->resolver()));
    }

    #[Test]
    public function relatedTypeAppendsRelationshipTypeConstraint(): void
    {
        $relation = BelongsTo::make('author', 'users')->required()->build();
        $constraintTypes = \array_map(static fn(object $c): string => $c::class, $relation->constraints());

        self::assertContains(RelationshipType::class, $constraintTypes);
        self::assertContains(\haddowg\JsonApi\Resource\Constraint\Required::class, $constraintTypes);
    }

    #[Test]
    public function hasManyItemConstraints(): void
    {
        $relation = HasMany::make('tags', 'tags')->maxItems(5)->build();
        $constraintTypes = \array_map(static fn(object $c): string => $c::class, $relation->constraints());

        self::assertContains(MaxItems::class, $constraintTypes);
    }

    #[Test]
    public function uriFieldNameDefaultsToNameAndCanBeOverridden(): void
    {
        $relation = BelongsTo::make('author', 'users');
        self::assertSame('author', $relation->build()->uriFieldName());

        $relation->withUriFieldName('writer');
        self::assertSame('writer', $relation->build()->uriFieldName());
    }

    #[Test]
    public function monomorphicRelationRejectsAnEmptyType(): void
    {
        // The single type is a plain `string`, so an empty one is caught at
        // construction (the polymorphic list is a `non-empty-list` enforced
        // statically — passing `[]` there is a static-analysis error).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('author');

        BelongsTo::make('author', '');
    }

    #[Test]
    public function polymorphicRelationDeclaresItsCandidateTypesViaMake(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();

        self::assertSame(['posts', 'videos'], $relation->relatedTypes());
    }

    #[Test]
    public function onlyTheMorphRelationsArePolymorphicByDeclarationWhateverTheirTypeCount(): void
    {
        self::assertInstanceOf(PolymorphicRelationInterface::class, MorphTo::make('commentable', ['posts'])->build());
        self::assertInstanceOf(PolymorphicRelationInterface::class, MorphToMany::make('items', ['posts'])->build());

        foreach ([BelongsTo::make('author', 'users'), HasOne::make('profile', 'profiles'), HasMany::make('comments', 'comments'), BelongsToMany::make('tags', 'tags')] as $builder) {
            self::assertNotInstanceOf(PolymorphicRelationInterface::class, $builder->build());
        }
    }

    #[Test]
    public function includesLinksByDefaultAndWithoutLinksOptsOut(): void
    {
        $relation = BelongsTo::make('author', 'users')->build();
        self::assertTrue($relation->includesLinks());

        self::assertFalse(BelongsTo::make('author', 'users')->withoutLinks()->build()->includesLinks());
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function buildRelationshipStampsConventionLinksByDefault(): void
    {
        $relation = BelongsTo::make('author', 'users')->withUriFieldName('writer')->build();
        $model = ['author' => ['id' => '7', 'type' => 'users']];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());

        $relationshipObject = $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                new StubJsonApiRequest(),
                '',
                '',
                '',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            [
                'self' => 'https://api.example.com/articles/42/relationships/writer',
                'related' => 'https://api.example.com/articles/42/writer',
            ],
            $relationshipObject['links'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function buildRelationshipOmitsLinksWhenWithoutLinks(): void
    {
        $relation = HasMany::make('comments', 'comments')->withoutLinks()->build();
        $model = ['comments' => [['id' => '1', 'type' => 'comments']]];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());

        $relationshipObject = $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                new StubJsonApiRequest(),
                '',
                '',
                '',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertArrayNotHasKey('links', (array) $relationshipObject);
    }

    #[Test]
    public function hydrateToOneStoresRelatedId(): void
    {
        $relation = BelongsTo::make('author', 'users')->storedAs('author_id')->build();
        $model = ['author_id' => null];

        $input = new InputToOne(new ResourceIdentifier('users', '99'));
        $result = $relation->hydrateRelationship($model, $input);

        self::assertIsArray($result);
        self::assertSame('99', $result['author_id']);
    }

    #[Test]
    public function hydrateToManyStoresRelatedIds(): void
    {
        $relation = HasMany::make('tags', 'tags')->storedAs('tag_ids')->build();
        $model = ['tag_ids' => []];

        $input = new InputToMany([
            new ResourceIdentifier('tags', '1'),
            new ResourceIdentifier('tags', '2'),
        ]);
        $result = $relation->hydrateRelationship($model, $input);

        self::assertIsArray($result);
        self::assertSame(['1', '2'], $result['tag_ids']);
    }

    #[Test]
    public function mutabilityFlagsDefaultToAllowedAndOptOut(): void
    {
        $relation = HasMany::make('tags', 'tags')->build();
        self::assertTrue($relation->allowsReplace());
        self::assertTrue($relation->allowsRemove());

        $restricted = HasMany::make('tags', 'tags')->cannotReplace()->cannotRemove()->build();
        self::assertFalse($restricted->allowsReplace());
        self::assertFalse($restricted->allowsRemove());
    }

    #[Test]
    #[Group('spec:inclusion-of-related-resources')]
    public function includabilityDefaultsToIncludableAndOptsOut(): void
    {
        $relation = HasMany::make('comments', 'comments')->build();
        self::assertTrue($relation->isIncludable());

        $restricted = HasMany::make('comments', 'comments')->cannotBeIncluded()->build();
        self::assertFalse($restricted->isIncludable());
    }

    #[Test]
    public function endpointExposureFlagsDefaultToExposedAndOptOut(): void
    {
        $relation = HasMany::make('tags', 'tags')->build();
        self::assertTrue($relation->exposesRelatedEndpoint());
        self::assertTrue($relation->exposesRelationshipEndpoint());
        self::assertTrue($relation->allowsAdd());

        $restricted = HasMany::make('tags', 'tags')
            ->withoutRelatedEndpoint()
            ->withoutRelationshipEndpoint()
            ->cannotAdd()
            ->build();
        self::assertFalse($restricted->exposesRelatedEndpoint());
        self::assertFalse($restricted->exposesRelationshipEndpoint());
        self::assertFalse($restricted->allowsAdd());
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function buildRelationshipOmitsSelfLinkWhenRelationshipEndpointSuppressed(): void
    {
        $relation = BelongsTo::make('author', 'users')->withoutRelationshipEndpoint()->build();
        $model = ['author' => ['id' => '7', 'type' => 'users']];

        $links = $this->buildLinks($relation, $model);

        self::assertSame(
            ['related' => 'https://api.example.com/articles/42/author'],
            $links,
        );
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function buildRelationshipOmitsRelatedLinkWhenRelatedEndpointSuppressed(): void
    {
        $relation = HasMany::make('comments', 'comments')->withoutRelatedEndpoint()->build();
        $model = ['comments' => [['id' => '1', 'type' => 'comments']]];

        $links = $this->buildLinks($relation, $model);

        self::assertSame(
            ['self' => 'https://api.example.com/articles/42/relationships/comments'],
            $links,
        );
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function morphToOmitsRelatedLinkWhenRelatedEndpointSuppressed(): void
    {
        // Regression: a polymorphic MorphTo must thread its endpoint-exposure flags
        // into its convention links like every sibling relation, so suppressing the
        // related endpoint stops it advertising a link to a host the handler 404s.
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->withoutRelatedEndpoint()->build();
        $model = ['commentable' => ['kind' => 'videos', 'id' => '9']];

        $links = $this->buildLinks($relation, $model);

        self::assertSame(
            ['self' => 'https://api.example.com/articles/42/relationships/commentable'],
            $links,
        );
    }

    /**
     * Builds the relation's relationship object and returns its `links` member
     * (an empty array when none are emitted).
     *
     * @param array<string, mixed> $model
     *
     * @return array<string, mixed>
     */
    private function buildLinks(RelationInterface $relation, array $model): array
    {
        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                new StubJsonApiRequest(),
                '',
                '',
                '',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        /** @var array<string, mixed> $links */
        $links = $relationshipObject['links'] ?? [];

        return $links;
    }

    #[Test]
    public function applyToManyReplaceSetsTheWholeColumn(): void
    {
        $relation = HasMany::make('tags', 'tags')->storedAs('tag_ids')->build();
        $input = new InputToMany([new ResourceIdentifier('tags', '5'), new ResourceIdentifier('tags', '6')]);

        $result = $relation->applyToMany(['tag_ids' => ['1', '2']], $input, \haddowg\JsonApi\Resource\Field\Mode::Replace);

        self::assertIsArray($result);
        self::assertSame(['5', '6'], $result['tag_ids']);
    }

    #[Test]
    public function applyToManyAddAppendsIdsIdempotently(): void
    {
        $relation = HasMany::make('tags', 'tags')->storedAs('tag_ids')->build();
        $input = new InputToMany([new ResourceIdentifier('tags', '2'), new ResourceIdentifier('tags', '3')]);

        $result = $relation->applyToMany(['tag_ids' => ['1', '2']], $input, \haddowg\JsonApi\Resource\Field\Mode::Add);

        self::assertIsArray($result);
        self::assertSame(['1', '2', '3'], $result['tag_ids']);
    }

    #[Test]
    public function applyToManyAddAndRemoveMatchAUuidInEitherCase(): void
    {
        $relation = HasMany::make('tags', 'tags')->storedAs('tag_ids')->build();
        $upper = '5F0C3B2D-1E00-4A4E-9C55-7A4E0000AAAA';
        $lower = \strtolower($upper);
        $stored = ['tag_ids' => [$upper, 'Plain']];

        $added = $relation->applyToMany($stored, new InputToMany([new ResourceIdentifier('tags', $lower), new ResourceIdentifier('tags', 'plain')]), \haddowg\JsonApi\Resource\Field\Mode::Add);
        self::assertIsArray($added);
        self::assertSame([$upper, 'Plain', 'plain'], $added['tag_ids']);

        $removed = $relation->applyToMany($stored, new InputToMany([new ResourceIdentifier('tags', $lower), new ResourceIdentifier('tags', 'plain')]), \haddowg\JsonApi\Resource\Field\Mode::Remove);
        self::assertIsArray($removed);
        self::assertSame(['Plain'], $removed['tag_ids']);
    }

    #[Test]
    public function applyToManyRemoveSubtractsIds(): void
    {
        $relation = HasMany::make('tags', 'tags')->storedAs('tag_ids')->build();
        $input = new InputToMany([new ResourceIdentifier('tags', '2')]);

        $result = $relation->applyToMany(['tag_ids' => ['1', '2', '3']], $input, \haddowg\JsonApi\Resource\Field\Mode::Remove);

        self::assertIsArray($result);
        self::assertSame(['1', '3'], $result['tag_ids']);
    }

    #[Test]
    public function hydrateRelationshipRespectsFillUsing(): void
    {
        $relation = BelongsTo::make('author', 'users')->fillUsing(
            static function (mixed $model, mixed $rel): array {
                self::assertIsArray($model);
                self::assertInstanceOf(InputToOne::class, $rel);
                $model['filled'] = $rel->resourceIdentifier?->id;

                return $model;
            },
        )->build();

        $result = $relation->hydrateRelationship(['filled' => null], new InputToOne(new ResourceIdentifier('users', '5')));
        self::assertIsArray($result);
        self::assertSame('5', $result['filled']);
    }

    #[Test]
    public function aWholeResourceWriteHandsAToManyFillHookTheReplaceModeAndAToOneNone(): void
    {
        $seen = [];
        $record = static function (mixed $model, mixed $linkage, array $data) use (&$seen): mixed {
            $seen[] = $data;

            return $model;
        };

        HasMany::make('comments', 'comments')->fillUsing($record)->build()->hydrateRelationship([], new InputToMany([new ResourceIdentifier('comments', '1')]));
        BelongsTo::make('author', 'users')->fillUsing($record)->build()->hydrateRelationship([], new InputToOne(new ResourceIdentifier('users', '5')));

        self::assertSame([['mode' => Mode::Replace], []], $seen);
    }

    #[Test]
    public function belongsToManyDeclaresPivotFieldDefinitions(): void
    {
        $position = Integer::make('position')->required()->min(1)->build();
        $addedAt = DateTimeField::make('addedAt')->readOnly()->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position, $addedAt)->build();

        self::assertTrue($relation->isToMany());
        self::assertSame([$position, $addedAt], $relation->pivotFields());
    }

    #[Test]
    public function belongsToManyHasNoPivotFieldsByDefault(): void
    {
        $relation = BelongsToMany::make('roles', 'roles')->build();

        self::assertSame([], $relation->pivotFields());
    }

    #[Test]
    public function belongsToManyLooksUpAPivotFieldByName(): void
    {
        $position = Integer::make('position')->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position)->build();

        self::assertSame($position, $relation->pivotField('position'));
        self::assertNull($relation->pivotField('missing'));
    }

    #[Test]
    public function belongsToManyPivotFieldCarriesItsConstraints(): void
    {
        $position = Integer::make('position')->required()->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position)->build();

        $constraints = $relation->pivotFields()[0]->constraints();
        self::assertCount(1, $constraints);
        self::assertInstanceOf(Required::class, $constraints[0]);
    }

    #[Test]
    public function belongsToManyPivotFieldsAreWritableUnlessReadOnly(): void
    {
        $position = Integer::make('position')->build();
        $addedAt = DateTimeField::make('addedAt')->readOnly()->build();
        $note = Str::make('note')->readOnlyOnUpdate()->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position, $addedAt, $note)->build();

        // On create: position + note are writable, addedAt is read-only.
        self::assertSame([$position, $note], $relation->writablePivotFields(true));
        // On update: only position is writable (note is read-only on update).
        self::assertSame([$position], $relation->writablePivotFields(false));
    }

    #[Test]
    public function belongsToManyRendersEveryPivotFieldButHiddenAndWriteOnlyOnes(): void
    {
        $position = Integer::make('position')->build();
        $addedAt = DateTimeField::make('addedAt')->readOnly()->build();
        $secret = Str::make('secret')->writeOnly()->build();
        $internal = Str::make('internal')->hidden()->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position, $addedAt, $secret, $internal)->build();

        self::assertSame([$position, $addedAt], $relation->readablePivotFields());
    }

    #[Test]
    public function belongsToManyReadablePivotFieldsForAppliesWriteOnlyPerRequest(): void
    {
        $position = Integer::make('position')->build();
        $secret = Str::make('secret')->writeOnly()->build();
        $note = Str::make('note')->writeOnly(
            static fn(JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Role') !== 'admin',
        )->build();

        $relation = BelongsToMany::make('roles', 'roles')->fields($position, $secret, $note)->build();
        $admin = StubJsonApiRequest::create([], ['X-Role' => 'admin']);

        // The static superset keeps the conditionally write-only field.
        self::assertSame([$position, $note], $relation->readablePivotFields());
        self::assertSame([$position], $relation->readablePivotFieldsFor(new StubJsonApiRequest(), null));
        self::assertSame([$position, $note], $relation->readablePivotFieldsFor($admin, null));
    }

    #[Test]
    public function belongsToManyPivotHiddenPredicateReceivesTheRelatedMember(): void
    {
        $seen = [];
        $position = Integer::make('position')->build();
        $internal = Str::make('internal')->hidden()->build();
        $rating = Integer::make('rating')->hidden(
            static function (mixed $model, JsonApiRequestInterface $request) use (&$seen): bool {
                $seen[] = $model;

                return \is_array($model) && ($model['private'] ?? false) === true;
            },
        )->build();

        $relation = BelongsToMany::make('tracks', 'tracks')->fields($position, $internal, $rating)->build();
        $request = new StubJsonApiRequest();
        $public = ['id' => '7', 'private' => false];
        $private = ['id' => '9', 'private' => true];

        self::assertSame([$position, $rating], $relation->readablePivotFieldsFor($request, $public));
        self::assertSame([$position], $relation->readablePivotFieldsFor($request, $private));
        self::assertSame([$public, $private], $seen);
        self::assertSame([$position, $rating], $relation->readablePivotFields());
    }

    #[Test]
    public function belongsToManyHasNoPivotThroughByDefault(): void
    {
        $relation = BelongsToMany::make('roles', 'roles')->build();

        self::assertNull($relation->pivotThrough());
    }

    #[Test]
    public function belongsToManyNamesPivotThroughAssociationEntity(): void
    {
        $relation = BelongsToMany::make('roles', 'roles')->through('App\\Entity\\UserRole')->build();

        self::assertSame('App\\Entity\\UserRole', $relation->pivotThrough());
    }

    #[Test]
    public function belongsToManyNamesTheSidesOfItsThroughClass(): void
    {
        $relation = BelongsToMany::make('peers', 'owners')->through('App\\Entity\\Seat', parent: 'owner', related: 'peer')->build();

        self::assertSame('App\\Entity\\Seat', $relation->pivotThrough());
        self::assertSame('owner', $relation->pivotParentSide());
        self::assertSame('peer', $relation->pivotRelatedSide());
    }

    #[Test]
    public function belongsToManyNamesOneSideAndLeavesTheOtherToTheAdapter(): void
    {
        $relation = BelongsToMany::make('peers', 'owners')->through('App\\Entity\\Seat', related: 'peer')->build();

        self::assertNull($relation->pivotParentSide());
        self::assertSame('peer', $relation->pivotRelatedSide());
        self::assertNull(BelongsToMany::make('roles', 'roles')->through('App\\Entity\\UserRole')->build()->pivotRelatedSide());
    }

    #[Test]
    public function clearingTheThroughClassClearsItsSides(): void
    {
        $relation = BelongsToMany::make('peers', 'owners')->through('App\\Entity\\Seat', parent: 'owner', related: 'peer')->through(null)->build();

        self::assertNull($relation->pivotParentSide());
        self::assertNull($relation->pivotRelatedSide());
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string, string}>
     */
    public static function badSides(): iterable
    {
        yield 'a side without a class' => [null, 'owner', null, 'Relation "peers" names a side of its link rows without naming their class.'];
        yield 'an empty side' => ['App\\Entity\\Seat', '', null, 'Relation "peers" names a side of its link rows with an empty string.'];
        yield 'one member on both sides' => ['App\\Entity\\Seat', 'owner', 'owner', 'Relation "peers" names "owner" as both the parent and the related side of its link rows.'];
    }

    #[Test]
    #[DataProvider('badSides')]
    public function belongsToManyRefusesSidesItCannotUse(?string $through, ?string $parent, ?string $related, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        BelongsToMany::make('peers', 'owners')->through($through, parent: $parent, related: $related);
    }

    #[Test]
    public function aMorphToManyTakesNoThroughSides(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MorphToMany relation "links" names a side of its link rows in through(); name its owner, type and id fields with identifiedByRows() instead.');

        MorphToMany::make('links', ['notes'])->through('App\\Entity\\Link', parent: 'board')->build();
    }

    #[Test]
    public function belongsToManyClearsPivotThrough(): void
    {
        $relation = BelongsToMany::make('roles', 'roles')->through('App\\Entity\\UserRole')->through(null)->build();

        self::assertNull($relation->pivotThrough());
    }

    #[Test]
    public function readValueReadsToOneRelatedValueWithoutSerializing(): void
    {
        $relation = BelongsTo::make('author', 'users')->build();
        $author = ['id' => '7', 'type' => 'users'];
        $model = ['author' => $author];

        self::assertSame($author, $relation->readValue($model, $this->request()));
    }

    #[Test]
    public function readValueReadsToManyRelatedValuesWithoutSerializing(): void
    {
        $relation = HasMany::make('comments', 'comments')->build();
        $comments = [['id' => '1'], ['id' => '2']];
        $model = ['comments' => $comments];

        self::assertSame($comments, $relation->readValue($model, $this->request()));
    }

    #[Test]
    public function readValueHonoursTheBackingColumn(): void
    {
        $relation = BelongsTo::make('author', 'users')->storedAs('author_account')->build();
        $account = ['id' => '99', 'type' => 'users'];
        $model = ['author_account' => $account];

        self::assertSame($account, $relation->readValue($model, $this->request()));
    }

    #[Test]
    public function readValueHonoursACustomExtractor(): void
    {
        $relation = BelongsTo::make('author', 'users')->extractUsing(
            static fn(): array => ['id' => 'extracted', 'type' => 'users'],
        )->build();

        self::assertSame(['id' => 'extracted', 'type' => 'users'], $relation->readValue(['author' => null], $this->request()));
    }

    #[Test]
    public function morphToDeclaresMultipleTypes(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();

        self::assertFalse($relation->isToMany());
        self::assertSame(['posts', 'videos'], $relation->relatedTypes());
    }

    #[Test]
    public function morphToResolvesSerializerByRelatedType(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();
        $model = ['commentable' => ['kind' => 'videos']];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());
        self::assertInstanceOf(OutputToOne::class, $built);
    }

    #[Test]
    public function resolveSerializerReturnsTheSingleRegisteredSerializerForAMonomorphicRelation(): void
    {
        $relation = BelongsTo::make('author', 'users')->build();
        $resolver = $this->resolver();

        $serializer = $relation->resolveSerializer(['id' => '7'], $resolver);

        self::assertSame($resolver->serializerFor('users'), $serializer);
    }

    #[Test]
    public function resolveSerializerSelectsTheMatchingSerializerForAPolymorphicRelation(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();
        $resolver = $this->resolver();
        $related = ['kind' => 'videos', 'id' => '9'];

        $serializer = $relation->resolveSerializer($related, $resolver);

        self::assertNotNull($serializer);
        self::assertSame($resolver->serializerFor('videos'), $serializer);
        self::assertNotSame($resolver->serializerFor('posts'), $serializer);
        self::assertSame('videos', $serializer->getType($related));
    }

    #[Test]
    public function resolveSerializerReturnsTheFirstDeclaredSerializerForANullRelatedValue(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();
        $resolver = $this->resolver();

        $serializer = $relation->resolveSerializer(null, $resolver);

        self::assertSame($resolver->serializerFor('posts'), $serializer);
    }

    #[Test]
    public function resolveSerializerReturnsNullWhenNoDeclaredTypeMatchesThePolymorphicObject(): void
    {
        $relation = MorphTo::make('commentable', ['posts', 'videos'])->build();

        $serializer = $relation->resolveSerializer(['kind' => 'tags'], $this->resolver());

        self::assertNull($serializer);
    }

    #[Test]
    public function morphToManyIsToManyAndDeclaresMultipleTypes(): void
    {
        $relation = MorphToMany::make('items', ['posts', 'videos'])->build();

        self::assertTrue($relation->isToMany());
        self::assertSame(['posts', 'videos'], $relation->relatedTypes());
    }

    #[Test]
    public function morphToManyBuildsToManyRelationshipWithPerMemberTypes(): void
    {
        $relation = MorphToMany::make('items', ['posts', 'videos'])->build();
        $model = ['items' => [['kind' => 'posts', 'id' => '1'], ['kind' => 'videos', 'id' => '2']]];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());
        self::assertInstanceOf(OutputToMany::class, $built);

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $this->request(),
                '',
                '',
                'items',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        // Each member's `type` came from its own object — proof that the bound
        // PolymorphicSerializer resolved a serializer per member.
        self::assertSame(
            [
                ['type' => 'posts', 'id' => '1'],
                ['type' => 'videos', 'id' => '2'],
            ],
            $relationshipObject['data'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:document-resource-identifier-objects')]
    public function belongsToIdentifierMetaIsBoundToTheParentRelatedAndRequest(): void
    {
        $captured = null;
        $relation = BelongsTo::make('author', 'users')
            ->identifierMeta(static function (mixed $parent, mixed $related, JsonApiRequestInterface $request) use (&$captured): array {
                $captured = ['parent' => $parent, 'related' => $related, 'request' => $request];

                return [
                    'parentId' => \is_array($parent) ? $parent['id'] : null,
                    'relatedId' => \is_array($related) ? $related['id'] : null,
                ];
            })->build();
        $model = ['id' => '42', 'author' => ['id' => '7']];
        $request = $this->request();

        $relationshipObject = (array) $relation->buildRelationship($model, $request, $this->resolver())->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $request,
                '',
                '',
                'author',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            ['type' => 'users', 'id' => '7', 'meta' => ['parentId' => '42', 'relatedId' => '7']],
            $relationshipObject['data'] ?? null,
        );
        self::assertSame($model, $captured['parent'] ?? null, 'the owning model is passed as the parent');
        self::assertSame(['id' => '7'], $captured['related'] ?? null, 'the related object is passed');
        self::assertSame($request, $captured['request'] ?? null, 'the request is threaded through');
    }

    #[Test]
    #[Group('spec:document-resource-identifier-objects')]
    public function hasManyIdentifierMetaIsResolvedPerMember(): void
    {
        $relation = HasMany::make('comments', 'comments')
            ->identifierMeta(static fn(mixed $parent, mixed $related, JsonApiRequestInterface $request): array => [
                'relatedId' => \is_array($related) ? $related['id'] : null,
                'parentId' => \is_array($parent) ? $parent['id'] : null,
            ])->build();
        $model = ['id' => '42', 'comments' => [['id' => '1'], ['id' => '2']]];

        $relationshipObject = (array) $relation->buildRelationship($model, $this->request(), $this->resolver())->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $this->request(),
                '',
                '',
                'comments',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            [
                ['type' => 'comments', 'id' => '1', 'meta' => ['relatedId' => '1', 'parentId' => '42']],
                ['type' => 'comments', 'id' => '2', 'meta' => ['relatedId' => '2', 'parentId' => '42']],
            ],
            $relationshipObject['data'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:document-resource-identifier-objects')]
    public function morphToIdentifierMetaIsApplied(): void
    {
        $relation = MorphTo::make('owner', ['users', 'posts'])
            ->identifierMeta(static fn(mixed $parent, mixed $related, JsonApiRequestInterface $request): array => ['via' => 'morphTo'])->build();
        $model = ['id' => '42', 'owner' => ['kind' => 'users', 'id' => '9']];

        $relationshipObject = (array) $relation->buildRelationship($model, $this->request(), $this->resolver())->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $this->request(),
                '',
                '',
                'owner',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            ['type' => 'users', 'id' => '9', 'meta' => ['via' => 'morphTo']],
            $relationshipObject['data'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:document-resource-identifier-objects')]
    public function morphToManyIdentifierMetaIsResolvedPerMixedMember(): void
    {
        $relation = MorphToMany::make('items', ['posts', 'videos'])
            ->identifierMeta(static fn(mixed $parent, mixed $related, JsonApiRequestInterface $request): array => ['kind' => \is_array($related) ? $related['kind'] : null])->build();
        $model = ['id' => '42', 'items' => [['kind' => 'posts', 'id' => '1'], ['kind' => 'videos', 'id' => '2']]];

        $relationshipObject = (array) $relation->buildRelationship($model, $this->request(), $this->resolver())->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $this->request(),
                '',
                '',
                'items',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            [
                ['type' => 'posts', 'id' => '1', 'meta' => ['kind' => 'posts']],
                ['type' => 'videos', 'id' => '2', 'meta' => ['kind' => 'videos']],
            ],
            $relationshipObject['data'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableMorphToManyEmitsMetaTotalWhenRequestedAndResolverSupplies(): void
    {
        // The countable seam reaches a polymorphic to-many too: countable() + ?withCount
        // names it + resolver supplies a count => meta.total on the morph relationship.
        $relation = MorphToMany::make('items', ['posts', 'videos'])->countable()->build();
        $model = ['items' => [['kind' => 'posts', 'id' => '1'], ['kind' => 'videos', 'id' => '2']]];
        $count = new FakeRelationshipCount(5);

        $resolver = (new StubSerializerResolver())->withRelationshipCount($count);
        $built = $relation->buildRelationship($model, new StubJsonApiRequest(['withCount' => 'items'], self::COUNTS_ACCEPT), $resolver);

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                new StubJsonApiRequest(['withCount' => 'items'], self::COUNTS_ACCEPT),
                '',
                '',
                'items',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(['total' => 5], $relationshipObject['meta'] ?? null);
        self::assertNotSame([], $count->askedAbout, 'count seam must be consulted for a morph-to-many');
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function toManyEmitsPlainFormPaginationLinksWhenTheResolverSupplies(): void
    {
        // Count-free page 1 of size 2 with a further page (hasMore) — the relation
        // is not countable, so no `last`. The plain-form query string mirrors the
        // client-supplied sort/filter on the relationship's OWN endpoint.
        $relation = HasMany::make('tracks', 'tracks')->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks'], ['id' => '2', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: null, page: 1, size: 2, hasMore: true);
        $pagination = new RelationshipPagination($page, 'sort=-duration&filter%5BlongerThan%5D=300');
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination($pagination));

        $built = $relation->buildRelationship($model, $this->request(), $resolver);

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('albums', '1'),
                $model,
                'albums',
                new StubJsonApiRequest(),
                '',
                '',
                'tracks',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        $links = $relationshipObject['links'] ?? [];
        self::assertIsArray($links);

        // self/related are the convention links (plain endpoint, no query); the
        // page's own `self` is dropped in favour of the convention self.
        self::assertSame('https://api.example.com/albums/1/relationships/tracks', $links['self'] ?? null);
        self::assertSame('https://api.example.com/albums/1/tracks', $links['related'] ?? null);

        // first/next carry the plain-form sort + filter + page[number] against the
        // relationship-linkage endpoint — never the profile relatedQuery[…] form.
        self::assertIsString($links['first'] ?? null);
        self::assertStringStartsWith('https://api.example.com/albums/1/relationships/tracks?', $links['first']);
        $firstParams = [];
        \parse_str((string) \parse_url($links['first'], \PHP_URL_QUERY), $firstParams);
        self::assertSame('-duration', $firstParams['sort'] ?? null);
        self::assertSame(['longerThan' => '300'], $firstParams['filter'] ?? null);
        self::assertSame(['number' => '1', 'size' => '2'], $firstParams['page'] ?? null);

        self::assertIsString($links['next'] ?? null);
        $nextParams = [];
        \parse_str((string) \parse_url($links['next'], \PHP_URL_QUERY), $nextParams);
        self::assertSame(['number' => '2', 'size' => '2'], $nextParams['page'] ?? null);

        // Count-free: no `last`, and `prev` is null on page 1 (so it is dropped).
        self::assertArrayNotHasKey('last', $links);
        self::assertArrayNotHasKey('prev', $links);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableToManyEmitsLastPaginationLink(): void
    {
        // A counted page (totalItems known) emits `last` — the countable vs
        // count-free distinction carries through to the links.
        $relation = HasMany::make('tracks', 'tracks')->countable()->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: 5, page: 1, size: 2);
        $pagination = new RelationshipPagination($page, 'sort=title');
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination($pagination));

        $built = $relation->buildRelationship($model, $this->request(), $resolver);

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('albums', '1'),
                $model,
                'albums',
                new StubJsonApiRequest(),
                '',
                '',
                'tracks',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        $links = $relationshipObject['links'] ?? [];
        self::assertIsArray($links);
        self::assertIsString($links['last'] ?? null);
        $lastParams = [];
        \parse_str((string) \parse_url($links['last'], \PHP_URL_QUERY), $lastParams);
        self::assertSame('3', $lastParams['page']['number'] ?? null, 'ceil(5/2) = 3');
        self::assertSame('title', $lastParams['sort'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function aCountableRelationsCountedFirstPageRendersItsTotalAsMeta(): void
    {
        $relation = HasMany::make('tracks', 'tracks')->countable()->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: 5, page: 1, size: 2);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page, total: 5)));

        $relationshipObject = $this->transformTracks($relation, $model, $resolver);

        self::assertSame(['total' => 5], $relationshipObject['meta'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function aRelationThatIsNotCountableRendersNoTotalFromItsPage(): void
    {
        $relation = HasMany::make('tracks', 'tracks')->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: 5, page: 1, size: 2);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page, total: 5)));

        $relationshipObject = $this->transformTracks($relation, $model, $resolver);

        self::assertArrayNotHasKey('meta', $relationshipObject);
        self::assertIsArray($relationshipObject['links'] ?? null);
        self::assertArrayHasKey('last', $relationshipObject['links']);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function aCountFreeFirstPageRendersNoTotal(): void
    {
        $relation = HasMany::make('tracks', 'tracks')->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: null, page: 1, size: 2, hasMore: true);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page)));

        $relationshipObject = $this->transformTracks($relation, $model, $resolver);

        self::assertArrayNotHasKey('meta', $relationshipObject);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function theCountSeamsTotalWinsOverTheFirstPagesTotal(): void
    {
        $relation = HasMany::make('items', 'items')->countable()->build();
        $model = ['items' => [['id' => '1', 'type' => 'items']]];

        $page = new PageBasedPage($model['items'], totalItems: 4, page: 1, size: 2);
        $resolver = (new StubSerializerResolver())
            ->withRelationshipCount(new FakeRelationshipCount(7))
            ->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page, total: 4)));

        $request = new StubJsonApiRequest(['withCount' => 'items'], self::COUNTS_ACCEPT);
        $built = $relation->buildRelationship($model, $request, $resolver);
        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(new StubResource('articles', '42'), $model, 'articles', $request, '', '', 'items', 'https://api.example.com'),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(['total' => 7], $relationshipObject['meta'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function pagesAddressTheRelatedEndpointWhenTheRelationshipEndpointIsWithheld(): void
    {
        $relation = HasMany::make('tracks', 'tracks')->withoutRelationshipEndpoint()->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: null, page: 1, size: 1, hasMore: true);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page)));

        $links = $this->transformTracks($relation, $model, $resolver)['links'] ?? [];
        self::assertIsArray($links);

        self::assertArrayNotHasKey('self', $links);
        self::assertSame('https://api.example.com/albums/1/tracks', $links['related'] ?? null);
        self::assertIsString($links['next'] ?? null);
        self::assertStringStartsWith('https://api.example.com/albums/1/tracks?', $links['next']);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function aPolymorphicToManysPagesAddressItsRelatedEndpoint(): void
    {
        // Its relationship endpoint renders the whole linkage, so the pages are the related
        // endpoint's. An empty page keeps the members out of the way.
        $relation = MorphToMany::make('tracks', ['tracks', 'playlists'])->build();
        $model = ['tracks' => []];

        $page = new PageBasedPage([], totalItems: null, page: 1, size: 1, hasMore: true);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page)));

        $links = $this->transformTracks($relation, $model, $resolver)['links'] ?? [];
        self::assertIsArray($links);

        self::assertSame('https://api.example.com/albums/1/relationships/tracks', $links['self'] ?? null);
        self::assertIsString($links['next'] ?? null);
        self::assertStringStartsWith('https://api.example.com/albums/1/tracks?', $links['next']);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function noPagesWhenNeitherEndpointIsExposed(): void
    {
        $relation = HasMany::make('tracks', 'tracks')->withoutRelationshipEndpoint()->withoutRelatedEndpoint()->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $page = new PageBasedPage($model['tracks'], totalItems: null, page: 1, size: 1, hasMore: true);
        $resolver = (new StubSerializerResolver())->withRelationshipPagination(new FakeRelationshipPagination(new RelationshipPagination($page)));

        $links = $this->transformTracks($relation, $model, $resolver)['links'] ?? [];
        self::assertIsArray($links);
        self::assertArrayNotHasKey('next', $links);
        self::assertArrayNotHasKey('first', $links);
    }

    /**
     * @param array<string, mixed> $model
     *
     * @return array<string, mixed>
     */
    private function transformTracks(RelationInterface $relation, array $model, StubSerializerResolver $resolver): array
    {
        $built = $relation->buildRelationship($model, $this->request(), $resolver);

        return (array) $built->transform(
            new ResourceTransformation(
                new StubResource('albums', '1'),
                $model,
                'albums',
                new StubJsonApiRequest(),
                '',
                '',
                'tracks',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function noPaginationLinksWithoutAResolver(): void
    {
        // Standalone core (no resolver injected): no relationship-object pagination
        // links, only the convention self/related.
        $relation = HasMany::make('tracks', 'tracks')->build();
        $model = ['tracks' => [['id' => '1', 'type' => 'tracks']]];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('albums', '1'),
                $model,
                'albums',
                new StubJsonApiRequest(),
                '',
                '',
                'tracks',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertSame(
            [
                'self' => 'https://api.example.com/albums/1/relationships/tracks',
                'related' => 'https://api.example.com/albums/1/tracks',
            ],
            $relationshipObject['links'] ?? null,
        );
    }

    #[Test]
    #[Group('spec:pagination')]
    public function paginationDefaultsToTheFallbackAndPaginateSetsIt(): void
    {
        $relation = HasMany::make('comments', 'comments');

        // No own paginator and no fallback → null; a fallback is returned verbatim.
        self::assertNull($relation->build()->pagination(null));
        $fallback = \haddowg\JsonApi\Pagination\PagePaginator::make()->withDefaultPerPage(9);
        self::assertSame($fallback, $relation->build()->pagination($fallback));

        $paginator = \haddowg\JsonApi\Pagination\PagePaginator::make();
        $returned = $relation->paginate($paginator);

        // paginate() mutates and returns the same builder (not a clone), and its own
        // paginator now wins over any fallback.
        self::assertSame($relation, $returned);
        self::assertSame($paginator, $relation->build()->pagination(null));
        self::assertSame($paginator, $relation->build()->pagination($fallback));
    }

    #[Test]
    #[Group('spec:pagination')]
    public function withoutPaginationReturnsNullRegardlessOfTheFallback(): void
    {
        $fallback = \haddowg\JsonApi\Pagination\PagePaginator::make();

        // withoutPagination() short-circuits before the fallback: the opt-out wins
        // even over a relation's own paginator and any resolved fallback.
        $relation = HasMany::make('comments', 'comments')
            ->paginate(\haddowg\JsonApi\Pagination\OffsetPaginator::make())
            ->withoutPagination()
            ->build();

        self::assertNull($relation->pagination($fallback));
        self::assertNull($relation->pagination(null));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function filtersDefaultToEmptyAndWithFiltersDeclaresThem(): void
    {
        $relation = HasMany::make('tracks', 'tracks');
        self::assertSame([], $relation->build()->filters());

        $byPosition = Where::make('position', 'pivot_position');
        $byName = Where::make('name');
        $returned = $relation->withFilters($byPosition, $byName);

        // withFilters() mutates and returns the same builder (not a clone).
        self::assertSame($relation, $returned);
        self::assertSame([$byPosition, $byName], $relation->build()->filters());
    }

    #[Test]
    public function withFiltersAppendsAcrossCalls(): void
    {
        $first = Where::make('a');
        $second = Where::make('b');

        $relation = HasMany::make('tracks', 'tracks')
            ->withFilters($first)
            ->withFilters($second);

        self::assertSame([$first, $second], $relation->build()->filters());
    }

    #[Test]
    #[Group('spec:fetching-sorting')]
    public function sortsDefaultToEmptyAndWithSortsDeclaresThem(): void
    {
        $relation = HasMany::make('tracks', 'tracks');
        self::assertSame([], $relation->build()->sorts());

        $byPosition = SortByField::make('position', 'pivot_position');
        $byName = SortByField::make('name');
        $returned = $relation->withSorts($byPosition, $byName);

        // withSorts() mutates and returns the same builder (not a clone).
        self::assertSame($relation, $returned);
        self::assertSame([$byPosition, $byName], $relation->build()->sorts());
    }

    #[Test]
    public function withSortsAppendsAcrossCalls(): void
    {
        $first = SortByField::make('a');
        $second = SortByField::make('b');

        $relation = HasMany::make('tracks', 'tracks')
            ->withSorts($first)
            ->withSorts($second);

        self::assertSame([$first, $second], $relation->build()->sorts());
    }

    #[Test]
    public function dataLoadedPolicyDefaultsPerTypeAndWithDataOptsOut(): void
    {
        // Owner-side to-one (FK on the owner) is eager by default; HasOne (FK on the
        // related model) is lazy by default. withData() forces a lazy relation eager.
        self::assertFalse(BelongsTo::make('author', 'users')->build()->emitsDataOnlyWhenLoaded());
        self::assertFalse(MorphTo::make('owner', ['users'])->build()->emitsDataOnlyWhenLoaded());
        self::assertTrue(HasOne::make('profile', 'profiles')->build()->emitsDataOnlyWhenLoaded());
        self::assertTrue(HasMany::make('comments', 'comments')->build()->emitsDataOnlyWhenLoaded());
        self::assertFalse(HasOne::make('profile', 'profiles')->withData()->build()->emitsDataOnlyWhenLoaded());
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function lazyRelationOmitsDataWhenNotLoadedAndNotIncluded(): void
    {
        // (1) lazy + predicate=false + not included + has links => data omitted, links present.
        $relation = HasOne::make('author', 'users')->build();
        $loadState = new FakeRelationshipLoadState(false);

        $relationshipObject = $this->buildAndTransform($relation, $loadState);

        self::assertArrayNotHasKey('data', $relationshipObject);
        self::assertArrayHasKey('links', $relationshipObject);
        self::assertNotSame([], $loadState->askedAbout, 'predicate must be consulted');
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function lazyRelationEmitsDataWhenLoaded(): void
    {
        // (2) lazy + predicate=true => data present.
        $relation = HasOne::make('author', 'users')->build();

        $relationshipObject = $this->buildAndTransform($relation, new FakeRelationshipLoadState(true));

        self::assertSame(['type' => 'users', 'id' => '7'], $relationshipObject['data'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function lazyRelationEmitsDataWhenIncludedDespiteNotLoaded(): void
    {
        // (3) lazy + included => data present (include-wins).
        $relation = HasOne::make('author', 'users')->build();

        $relationshipObject = $this->buildAndTransform(
            $relation,
            new FakeRelationshipLoadState(false),
            new StubJsonApiRequest(['include' => 'author']),
        );

        self::assertSame(['type' => 'users', 'id' => '7'], $relationshipObject['data'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function lazyRelationEmitsDataWithoutLinksDespiteNotLoaded(): void
    {
        // (4) lazy + withoutLinks + predicate=false => data present (validity guard:
        // no links and no meta would otherwise be an empty relationship object).
        $relation = HasOne::make('author', 'users')->withoutLinks()->build();

        $relationshipObject = $this->buildAndTransform($relation, new FakeRelationshipLoadState(false));

        self::assertSame(['type' => 'users', 'id' => '7'], $relationshipObject['data'] ?? null);
        self::assertArrayNotHasKey('links', $relationshipObject);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function policyOffEmitsDataRegardlessOfPredicate(): void
    {
        // (5) eager (the owner-side to-one default) => data always present regardless
        // of predicate, without consulting the load-state.
        $relation = BelongsTo::make('author', 'users')->build();

        $relationshipObject = $this->buildAndTransform($relation, new FakeRelationshipLoadState(false));

        self::assertSame(['type' => 'users', 'id' => '7'], $relationshipObject['data'] ?? null);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function anEmptyToOneBindsItsSerializerAndEmitsNullData(): void
    {
        // A null to-one (no related object) still binds its serializer, so the
        // relationship carries `data: null` rather than omitting the data member —
        // the precondition the relationship-linkage endpoint relies on to render
        // `data: null` per the spec.
        $relation = BelongsTo::make('author', 'users')->build();
        $model = ['author' => null];

        $built = $relation->buildRelationship($model, $this->request(), $this->resolver());

        $relationshipObject = (array) $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $this->request(),
                '',
                '',
                'author',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        self::assertArrayHasKey('data', $relationshipObject);
        self::assertNull($relationshipObject['data']);
    }

    #[Test]
    public function countableOffByDefaultAndOptsIn(): void
    {
        self::assertFalse(HasMany::make('comments', 'comments')->build()->isCountable());
        self::assertTrue(HasMany::make('comments', 'comments')->countable()->build()->isCountable());
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableEmitsMetaTotalWhenRequestedAndResolverSupplies(): void
    {
        // countable() + ?withCount names it + resolver supplies a count => meta.total.
        $relation = HasMany::make('comments', 'comments')->countable()->build();
        $count = new FakeRelationshipCount(7);

        $relationshipObject = $this->buildToManyAndTransform(
            $relation,
            new StubJsonApiRequest(['withCount' => 'comments'], self::COUNTS_ACCEPT),
            $count,
        );

        self::assertSame(['total' => 7], $relationshipObject['meta'] ?? null);
        self::assertNotSame([], $count->askedAbout, 'count seam must be consulted');
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableOmitsMetaTotalWhenNotNamedInWithCount(): void
    {
        // countable() but ?withCount does not name it => no count, seam not consulted.
        $relation = HasMany::make('comments', 'comments')->countable()->build();
        $count = new FakeRelationshipCount(7);

        $relationshipObject = $this->buildToManyAndTransform(
            $relation,
            new StubJsonApiRequest(),
            $count,
        );

        self::assertArrayNotHasKey('meta', $relationshipObject);
        self::assertSame([], $count->askedAbout, 'count seam must not be consulted when not requested');
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function nonCountableRelationNamedInWithCountEmitsNoMetaTotal(): void
    {
        // Not countable(), yet named in ?withCount => the relation-level gate stays
        // shut (the document-level 400 is the request-validation layer, tested there).
        $relation = HasMany::make('comments', 'comments')->build();
        $count = new FakeRelationshipCount(7);

        $relationshipObject = $this->buildToManyAndTransform(
            $relation,
            new StubJsonApiRequest(['withCount' => 'comments'], self::COUNTS_ACCEPT),
            $count,
        );

        self::assertArrayNotHasKey('meta', $relationshipObject);
        self::assertSame([], $count->askedAbout);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableOmitsMetaTotalWithNoResolverInjected(): void
    {
        // countable() + named, but no count resolver injected (standalone) => no meta.
        $relation = HasMany::make('comments', 'comments')->countable()->build();

        $relationshipObject = $this->buildToManyAndTransform(
            $relation,
            new StubJsonApiRequest(['withCount' => 'comments'], self::COUNTS_ACCEPT),
            null,
        );

        self::assertArrayNotHasKey('meta', $relationshipObject);
    }

    #[Test]
    #[Group('spec:document-resource-object-relationships')]
    public function countableOmitsMetaTotalWhenResolverReturnsNull(): void
    {
        // countable() + named + resolver injected but returns null (no count for this
        // parent) => no meta.total emitted (never a guessed/zero value).
        $relation = HasMany::make('comments', 'comments')->countable()->build();
        $count = new FakeRelationshipCount(null);

        $relationshipObject = $this->buildToManyAndTransform(
            $relation,
            new StubJsonApiRequest(['withCount' => 'comments'], self::COUNTS_ACCEPT),
            $count,
        );

        self::assertArrayNotHasKey('meta', $relationshipObject);
        self::assertNotSame([], $count->askedAbout, 'count seam is consulted even when it returns null');
    }

    /**
     * Builds a to-many relation through build + transform with a count resolver
     * wired onto the resolver, returning the transformed relationship object.
     *
     * @return array<string, mixed>
     */
    private function buildToManyAndTransform(
        HasMany $relation,
        StubJsonApiRequest $request,
        ?FakeRelationshipCount $count,
    ): array {
        $model = ['comments' => [['id' => '1', 'type' => 'comments'], ['id' => '2', 'type' => 'comments']]];

        $resolver = (new StubSerializerResolver())->withRelationshipCount($count);

        $built = $relation->buildRelationship($model, $request, $resolver);

        $relationshipObject = $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $request,
                '',
                '',
                'comments',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        return (array) $relationshipObject;
    }

    /**
     * Runs the relation through build + transform with a load-state predicate
     * wired onto the resolver, returning the transformed relationship object.
     *
     * @return array<string, mixed>
     */
    private function buildAndTransform(
        BelongsTo $relation,
        FakeRelationshipLoadState $loadState,
        ?StubJsonApiRequest $request = null,
    ): array {
        $request ??= new StubJsonApiRequest();
        $model = ['author' => ['id' => '7', 'type' => 'users']];

        $resolver = (new StubSerializerResolver())->withRelationshipLoadState($loadState);

        $built = $relation->buildRelationship($model, $request, $resolver);

        $relationshipObject = $built->transform(
            new ResourceTransformation(
                new StubResource('articles', '42'),
                $model,
                'articles',
                $request,
                '',
                '',
                'author',
                'https://api.example.com',
            ),
            new ResourceTransformer(),
            new DummyData(),
            [],
        );

        return (array) $relationshipObject;
    }

    private function request(): StubJsonApiRequest
    {
        return new StubJsonApiRequest();
    }

    private function resolver(): \haddowg\JsonApi\Resource\SerializerResolverInterface
    {
        return new StubSerializerResolver();
    }
}
