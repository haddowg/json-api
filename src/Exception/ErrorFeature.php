<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

/**
 * The server capability an error depends on: without it, the error cannot be raised.
 *
 * An {@see ErrorDescriptor} names one (or `null` for an error any JSON:API server can
 * raise), and the OpenAPI projection drops the described code from a document whose
 * server does not offer the capability — the same registration-awareness that already
 * gates `?withCount`, the cursor `x-profile` marker and the write components. A client
 * generated from a read-only server has no use for a typed
 * `RESOURCE_TYPE_UNACCEPTABLE`. Where the server does offer it, the code is offered only on
 * the operations that can raise it, such as the cursor codes on the reads that page by cursor.
 *
 * Each case states the condition it tests, because an over-eager gate hides an error a
 * client will actually meet.
 */
enum ErrorFeature: string
{
    /**
     * The server registered the Atomic Operations extension. Local-id resolution and
     * the `atomic:operations` document only exist inside a batch.
     */
    case AtomicOperations = 'atomic-operations';

    /**
     * At least one collection paginates by cursor, so a `page[after]` / `page[before]`
     * token can be sent and therefore rejected.
     */
    case CursorPagination = 'cursor-pagination';

    /**
     * At least one collection offers a {@see \haddowg\JsonApi\Pagination\MultiPaginator}
     * menu, so `page[kind]` can name a strategy the menu does not hold.
     */
    case PaginationMenu = 'pagination-menu';

    /**
     * At least one relation declares `cannotChangeMembership()`, so a replacement that
     * changes its members can be refused.
     */
    case FixedMembership = 'fixed-membership';

    /**
     * At least one relation says a write through it can be refused for moving a member
     * whose own relationship to its parent cannot be replaced
     * ({@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresMemberMoveRefusal}).
     */
    case MemberMoveRefusal = 'member-move-refusal';

    /**
     * The Countable profile is registered, so `?withCount` is honoured and can name an
     * uncountable relationship.
     */
    case RelationshipCounts = 'relationship-counts';

    /**
     * At least one type permits a client-generated id, so an id can arrive in a create
     * body and collide, and a type can insist on one.
     */
    case ClientGeneratedIds = 'client-generated-ids';

    /**
     * The server exposes at least one write (create, update, delete, an action taking
     * a document, or an atomic batch). Everything that parses or hydrates a request document hangs off this.
     */
    case Writes = 'writes';

    /**
     * The server rejects a read-only attribute sent in a write body instead of ignoring
     * it, and exposes at least one write. Off unless the server metadata opts in through
     * {@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresReadOnlyAttributeRejection}.
     */
    case ReadOnlyAttributeRejection = 'read-only-attribute-rejection';

    /**
     * The server rejects a read-only relationship sent in a create or update body instead
     * of ignoring it, and exposes at least one write. Off unless the server metadata opts
     * in through
     * {@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresReadOnlyRelationshipRejection}.
     */
    case ReadOnlyRelationshipRejection = 'read-only-relationship-rejection';

    /** The server's operations require OAuth scopes. */
    case OperationScopes = 'operation-scopes';

    /**
     * The server answers a method one of its paths does not accept with a JSON:API error
     * document. Off unless the server metadata opts in through
     * {@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresMethodNotAllowed}: core routes
     * nothing, so only an adapter that owns routing can raise it.
     */
    case MethodNotAllowed = 'method-not-allowed';
}
