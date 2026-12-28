<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource;

use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * A {@see SerializerResolverInterface} that also binds the inverse relations of a type with
 * no {@see AbstractResource}, whose relations a host keeps elsewhere. The
 * {@see \haddowg\JsonApi\Server\Server} and its registry implement it.
 *
 * A relation declared with {@see Field\BelongsToManyBuilder::inverseOf()} reads everything
 * about its link rows from another type's relation, which only a server can look up. A
 * Resource hands out its own inverse relations already bound. A host, or a bare serializer
 * rendering its own relation list, passes any other list through {@see bindRelations()}.
 */
interface BindsInverseRelationsInterface
{
    /**
     * The relations the host declares for `$type` outside a Resource, or `[]` when it
     * declares none.
     *
     * @return list<RelationInterface>
     */
    public function standaloneRelations(string $type): array;

    /**
     * `$relations`, declared for `$type`, with each inverse bound to its forward relation on
     * this server and every other relation unchanged. The same instance binds to the same
     * copy each time. An inverse nothing can back is returned unbound;
     * {@see \haddowg\JsonApi\Serializer\RelationInverseValidator} reports it.
     *
     * @param iterable<RelationInterface> $relations
     *
     * @return list<RelationInterface>
     */
    public function bindRelations(string $type, iterable $relations): array;
}
