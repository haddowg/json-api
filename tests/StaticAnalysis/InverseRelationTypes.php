<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\StaticAnalysis;

use haddowg\JsonApi\Collection\LinkRows\InMemoryInverseLinkRows;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\RelationInverseValidator;
use haddowg\JsonApi\Server\Server;

/**
 * The closures a host passes for inverse relations, analysed as a consuming project would.
 */
final class InverseRelationTypes
{
    public static function relation(): BelongsToMany
    {
        return BelongsToMany::make('playlists', 'playlists')->inverseOf('items')->countable()->security(read: true)->build();
    }

    /**
     * @param array<string, list<RelationInterface>> $relations
     */
    public static function server(array $relations): Server
    {
        return Server::make()->withStandaloneRelations(static fn(string $type): ?array => $relations[$type] ?? null);
    }

    public static function validator(SerializerResolverInterface $resolver): RelationInverseValidator
    {
        return new RelationInverseValidator($resolver, static fn(string $type, RelationInterface $forward): bool => $type . '.' . $forward->name() === 'playlists.items');
    }

    /**
     * @param array<string, list<\stdClass>> $store
     */
    public static function handler(SerializerResolverInterface $resolver, array $store, JsonApiRequestInterface $request): ArrayFilterHandler
    {
        $rows = new InMemoryInverseLinkRows($resolver, static fn(string $type): array => $store[$type] ?? [], $request);

        return (new ArrayFilterHandler())->withRelationReader($rows->relationReader('tracks', static fn(string $type, mixed $row, InverseLinkRows $rows): ?string => \is_array($row) && \is_string($row['id'] ?? null) ? $row['id'] : null));
    }
}
