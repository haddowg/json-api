<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * Reads the `page[…]` query parameters from a request and produces the matching
 * {@see Page} for a count-based pagination strategy.
 *
 * Implemented by {@see PagePaginator}, {@see OffsetPaginator} and
 * {@see FixedPagePaginator} (the count-based strategies, whose page boundaries
 * derive from a known total item count) and by {@see CursorPaginator} (the
 * keyset strategy). It is therefore the single pagination seam: {@see window()}
 * may return any {@see WindowInterface} — an {@see OffsetWindow} for the
 * count-based strategies or a {@see CursorWindow} for cursor — and a data layer
 * narrows on the concrete window type it knows how to execute. Cursor pagination
 * is inherently **count-free**: its {@see paginate()} ignores the `$totalItems`
 * argument (a keyset page never derives a total), and its real builder takes the
 * caller-minted boundary cursors directly ({@see CursorPaginator::fromBoundaries()}),
 * so the cursor path runs through {@see paginateWithoutCount()}-shaped, count-free
 * book-keeping. Consumers can supply their own strategy by implementing this
 * contract and returning whatever {@see Page} subtype is appropriate. A strategy that
 * can cut one page per value of a list filter also implements
 * {@see PartitionablePaginatorInterface}, as every built-in does.
 *
 * @see https://jsonapi.org/format/1.1/#fetching-pagination
 */
interface PaginatorInterface
{
    /**
     * The fetch window this strategy derives from the request's `page[…]`
     * parameters, exposed **before** any items are materialized so a data layer
     * can push it down to its store (SQL `LIMIT`/`OFFSET`, a keyset `WHERE`, an
     * `array_slice`, …). The count-based strategies return an {@see OffsetWindow}
     * and {@see paginate()} then expects exactly the items of that window; the
     * cursor strategy returns a {@see CursorWindow} (the decoded keyset boundaries
     * + limit) which a keyset-capable data layer executes instead.
     */
    public function window(JsonApiRequestInterface $request): \haddowg\JsonApi\Pagination\WindowInterface;

    /**
     * Builds the page for the **pre-windowed** `$items` (the slice described by
     * {@see window()} — pages never slice) and the separately-computed
     * `$totalItems` of the whole filtered collection.
     *
     * @param iterable<mixed> $items
     *
     * @return \haddowg\JsonApi\Pagination\PageInterface<mixed>
     */
    public function paginate(JsonApiRequestInterface $request, iterable $items, int $totalItems): \haddowg\JsonApi\Pagination\PageInterface;

    /**
     * Builds the page **without a total count** — the "do not count" mode — for the
     * pre-windowed `$items`. The total of the whole collection is left unknown, so
     * the page omits `meta.page.total` and the `last` link; whether a further page
     * follows is signalled by `$hasMore` (a data layer typically fetches one item
     * past the window to determine this), which drives the `next` link. This lets a
     * data layer paginate a non-countable related collection without ever running a
     * `COUNT` query. The cursor strategy is count-free by nature; this brings the same
     * shape to the count-based strategies on demand.
     *
     * @param iterable<mixed> $items
     *
     * @return \haddowg\JsonApi\Pagination\PageInterface<mixed>
     */
    public function paginateWithoutCount(JsonApiRequestInterface $request, iterable $items, bool $hasMore): \haddowg\JsonApi\Pagination\PageInterface;

    /**
     * Whether this strategy runs the `COUNT` on every paged request (the author
     * opt-in: count-free by default, `true` only when {@see PagePaginator::withCount()}
     * (or its sibling on the other count-based strategies) flipped it; the cursor
     * strategy returns `false`). A client's `?withCount=_self_` counts a countable
     * collection under any strategy, this one included. The bundle handler
     * reads this to decide {@see paginate()} vs {@see paginateWithoutCount()} and
     * whether to issue the `COUNT`.
     */
    public function wantsCount(): bool;

    /**
     * The free-form identifier this strategy answers to as a `page[kind]`
     * discriminator value in a {@see MultiPaginator} menu (and the OpenAPI `oneOf`
     * branch `const`). The built-ins name themselves — `page`, `offset`, `cursor`,
     * `fixed` — and each exposes a `withKind()` wither so a custom strategy (or a
     * second instance of a built-in) can adopt a distinct name and never collide.
     * A menu rejects two children that report the same {@see kind()}.
     */
    public function kind(): string;

    /**
     * Self-describes this strategy's `page[…]` value as an OpenAPI **object**
     * {@see Schema} — one property per `page[<key>]` parameter the strategy reads,
     * keyed by the strategy's configured key names (so a re-keyed paginator
     * documents its real wire form). The projector emits the whole `page` group as a
     * single `deepObject` query parameter carrying this schema; a {@see MultiPaginator}
     * composes its children's schemas into a `oneOf`. This replaces the projector's
     * former hardcoded per-kind `match`, so a custom paginator projects its own keys
     * with no central switch.
     *
     * The built-in strategies also stamp a schema-level `x-paginator` naming their
     * strategy and which configured key fills each role, e.g.
     * `{"strategy": "page", "keys": {"number": "p", "size": "size"}}`, so a code
     * generator need not guess either from key names. A custom paginator may stamp
     * the same shape for a built-in strategy it reimplements; one without it is
     * left to the generator's name-based fallback.
     *
     * Each built-in member also carries its own `default` (the value assumed when the
     * key is absent) and, for a client-sized member with the cap enabled, the cap as
     * `maximum`, so the schema states what the paginator actually serves.
     */
    public function describePageSchema(): Schema;

    /**
     * Resolves this strategy to the concrete paginator that will run the request.
     * A single strategy returns `$this`; a {@see MultiPaginator} selects one child
     * from its menu by the request's `page[kind]` discriminator (or a
     * strategy-unique `page[…]` key, or its declared default) and returns that
     * child. A handler calls this **once up front** — before any
     * `instanceof CursorPaginator` render/count branching — so the wrapper is never
     * mistaken for a concrete strategy.
     *
     * @throws \haddowg\JsonApi\Exception\PaginationKindUnknown when `page[kind]`
     *   names a strategy the menu does not offer
     */
    public function resolve(JsonApiRequestInterface $request): PaginatorInterface;
}
