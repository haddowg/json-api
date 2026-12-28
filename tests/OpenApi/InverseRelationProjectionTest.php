<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\RelationFilters;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows as Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An inverse relation documents as the read-only `BelongsToMany` that declares the same
 * pivot itself: its pivot schema, filters and sorts, and no operation that writes it.
 */
#[CoversClass(BelongsToMany::class)]
#[CoversClass(OpenApiProjector::class)]
final class InverseRelationProjectionTest extends TestCase
{
    #[Test]
    public function itDocumentsAsTheReadOnlyRelationDeclaringTheSamePivot(): void
    {
        $inverse = self::document(Fixture::playlists()->countable());
        $written = self::document(
            BelongsToMany::make('playlists', 'playlists')
                ->fields(Integer::make('position'), DateTime::make('addedAt')->readOnly())
                ->withFilters(Where::make('minPosition', 'pivot.position', '>=')->integer())
                ->readOnly()
                ->countable(),
        );

        self::assertSame(\json_encode($written, \JSON_THROW_ON_ERROR), \json_encode($inverse, \JSON_THROW_ON_ERROR));
        self::assertSame(['contract' => GeneratorContract::BASELINE], self::at($inverse, 'info', 'x-generator'));
    }

    #[Test]
    public function itOffersReadsWithTheInheritedPivotAndNoWrites(): void
    {
        $document = self::document(Fixture::playlists());
        $paths = self::at($document, 'paths');

        foreach (['/tracks/{id}/playlists', '/tracks/{id}/relationships/playlists'] as $path) {
            self::assertSame([], \array_intersect(['post', 'patch', 'delete'], \array_keys(self::at($paths, $path))), $path);
            $parameters = \array_column(self::at($paths, $path, 'get', 'parameters'), 'schema', 'name');
            self::assertArrayHasKey('filter[minPosition]', $parameters, $path);
            $sorts = self::at($parameters, 'sort', 'items', 'enum');
            self::assertContains('-position', $sorts, $path);
            self::assertContains('name', $sorts, $path);
        }

        self::assertSame(['position', 'addedAt'], \array_keys(self::at($document, 'components', 'schemas', 'TracksPlaylistsPivot', 'properties')));
        $update = \json_encode(self::at($document, 'components', 'schemas', 'TracksUpdateRequest'), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('playlists', $update);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function document(FieldBuilderInterface $relation): array
    {
        $server = Fixture::server(
            playlist: [Id::make()->example('1'), Str::make('name')->sortable()->example('Morning'), Fixture::items()->withFilters(Where::make('minPosition', 'pivot.position', '>=')->integer())],
            track: [Id::make()->example('7'), Str::make('title')->example('Seven'), $relation],
        );

        return (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [self::type($server, $server->resourceFor('tracks')), self::type($server, $server->resourceFor('playlists'), relations: false)],
        ))->toArray();
    }

    private static function type(Server $server, AbstractResource $resource, bool $relations = true): FakeTypeMetadata
    {
        $metadata = [];
        foreach ($relations ? $resource->allFields() : [] as $relation) {
            if (!$relation instanceof RelationInterface) {
                continue;
            }
            self::assertInstanceOf(BelongsToMany::class, $relation);
            $related = $server->resourceFor($relation->relatedTypes()[0]);
            $metadata[] = new FakeRelationMetadata(
                $relation->name(),
                $relation->relatedTypes(),
                true,
                allowsReplace: $relation->allowsReplace(),
                allowsAdd: $relation->allowsAdd(),
                allowsRemove: $relation->allowsRemove(),
                countable: $relation->isCountable(),
                pageSchema: PagePaginator::make()->describePageSchema(),
                filters: RelationFilters::vocabulary($relation, $related->allFilters()),
                sorts: RelationSorts::vocabulary($relation, $server),
                pivotFields: $relation->pivotFields(),
            );
        }

        return FakeTypeMetadata::resource(
            type: $resource::$type,
            fields: $resource->allFields(),
            relations: $metadata,
            filters: $resource->allFilters(),
            sorts: $resource->allSorts(),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function at(array $data, string ...$keys): array
    {
        $value = $data;
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }
        self::assertIsArray($value);

        return $value;
    }
}
