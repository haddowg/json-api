<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * Offset + limit strategy (`page[offset]` / `page[limit]`).
 *
 * Fluent and immutable: {@see make()} then `with…()` to override the query-param
 * keys and the defaults used when a parameter is absent.
 *
 * The client-controlled `page[limit]` is capped at {@see $maxPerPage} (default
 * {@see PagePaginator::DEFAULT_MAX_PER_PAGE}) so an over-large request is silently
 * clamped to the cap rather than honoured — `page[limit]=1000000` returns the
 * cap's worth of items with `200`, in keeping with the clamp-don't-`400`
 * pagination stance. Pass `0` to {@see withMaxPerPage()} to disable the cap
 * (unlimited).
 *
 * Its {@see kind()} is `offset`; rename it with {@see withKind()} when composing
 * two offset strategies in one {@see MultiPaginator} menu.
 */
final readonly class OffsetPaginator implements PartitionablePaginatorInterface, SelectableFromMenuInterface
{
    use PartitionsPagesTrait;

    /**
     * @param list<string> $partitionKeys the list filter keys a page can be partitioned by
     */
    public function __construct(
        public string $offsetKey = 'offset',
        public string $limitKey = 'limit',
        public int $defaultOffset = 0,
        public int $defaultLimit = 15,
        public int $maxPerPage = PagePaginator::DEFAULT_MAX_PER_PAGE,
        public bool $wantsCount = false,
        public string $kind = 'offset',
        public bool $linksCarryKind = false,
        public array $partitionKeys = [],
    ) {}

    public static function make(): self
    {
        return new self();
    }

    public function withOffsetKey(string $offsetKey): self
    {
        return new self($offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withLimitKey(string $limitKey): self
    {
        return new self($this->offsetKey, $limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withDefaultOffset(int $defaultOffset): self
    {
        return new self($this->offsetKey, $this->limitKey, $defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withDefaultLimit(int $defaultLimit): self
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Caps the resolved limit at `$max` items. The cap clamps an over-large
     * `page[limit]` down to `$max` (the requested limit is honoured up to it), so
     * it never *raises* a smaller request. Pass `0` to disable the cap (unlimited).
     */
    public function withMaxPerPage(int $max): self
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, \max(0, $max), $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Opts this paginator into counting: it runs the `COUNT` on **every** paged
     * request, so `meta.page.total` and the `last` link are always present. The
     * author-always counterpart of the client's `?withCount=_self_`; no profile or
     * param needed. Count-free remains the default (omit this).
     */
    public function withCount(): self
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, true, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Renames the strategy's {@see kind()} discriminator — the `page[kind]` value
     * (and OpenAPI `oneOf` branch `const`) that selects it in a {@see MultiPaginator}
     * menu.
     */
    public function withKind(string $kind): self
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function partitionableBy(string ...$keys): static
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, self::normalisePartitionKeys($keys));
    }

    public function wantsCount(): bool
    {
        return $this->wantsCount;
    }

    /**
     * A copy whose page links carry `page[kind]`, so following one keeps selecting this
     * strategy. A {@see MultiPaginator} uses it when it selects this strategy over its
     * default, since otherwise a link made only of shared keys would fall back to the
     * default.
     */
    public function selectedFromMenu(): static
    {
        return new self($this->offsetKey, $this->limitKey, $this->defaultOffset, $this->defaultLimit, $this->maxPerPage, $this->wantsCount, $this->kind, true, $this->partitionKeys);
    }

    private function linkKind(): ?string
    {
        return $this->linksCarryKind ? $this->kind : null;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function describePageSchema(): Schema
    {
        $limit = Schema::ofType('integer')->withMinimum(1)->withDescription('The maximum number of resources to return.');
        $limit = $this->maxPerPage > 0
            ? $limit->withDefault(\min(\max(0, $this->defaultLimit), $this->maxPerPage))->withMaximum($this->maxPerPage)
            : $limit->withDefault(\max(0, $this->defaultLimit));

        return PartitionSchema::describe(
            Schema::ofType('object')
                ->withProperty($this->offsetKey, Schema::ofType('integer')->withMinimum(0)->withDefault(\max(0, $this->defaultOffset))->withDescription('The zero-based offset of the first resource.'))
                ->withProperty($this->limitKey, $limit),
            ['strategy' => 'offset', 'keys' => ['offset' => $this->offsetKey, 'limit' => $this->limitKey]],
            $this->partitionKeys,
            $this->describePageMetaSchema(),
        );
    }

    public function describePageMetaSchema(): Schema
    {
        return PartitionSchema::integers(['offset', 'limit', 'from', 'to', 'total'], ['offset', 'limit', 'from']);
    }

    public function resolve(JsonApiRequestInterface $request): PaginatorInterface
    {
        return $this;
    }

    public function window(JsonApiRequestInterface $request): OffsetWindow
    {
        $pagination = $request->getPagination();

        $limit = QueryParam::int($pagination, $this->limitKey, $this->defaultLimit);

        // OffsetWindow normalises to >= 0; the cap clamps an over-large limit down
        // to maxPerPage. paginate() reuses the same window so the fetched items and
        // the page meta/links always agree.
        return new OffsetWindow(
            QueryParam::int($pagination, $this->offsetKey, $this->defaultOffset),
            $this->maxPerPage > 0 ? \min(\max(0, $limit), $this->maxPerPage) : $limit,
        );
    }

    public function partitionedWindow(JsonApiRequestInterface $request): ?PartitionedWindow
    {
        return $this->partitionedWindowAround($request, fn(): OffsetWindow => $this->window($request));
    }

    public function paginatePartitions(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage
    {
        return $this->partitionedPage($request, $result, fn(CollectionResult $partition): OffsetBasedPage => $partition->total !== null
            ? $this->paginate($request, $partition->items, $partition->total)
            : $this->paginateWithoutCount($request, $partition->items, $partition->hasMore));
    }

    public function paginatePartitionsWithoutCount(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage
    {
        return $this->partitionedPage($request, $result, fn(CollectionResult $partition): OffsetBasedPage => $this->paginateWithoutCount($request, $partition->items, $partition->hasMore));
    }


    /**
     * @param iterable<mixed> $items
     *
     * @return OffsetBasedPage<mixed>
     */
    public function paginate(JsonApiRequestInterface $request, iterable $items, int $totalItems): OffsetBasedPage
    {
        $window = $this->window($request);

        return new OffsetBasedPage($items, $totalItems, $window->offset, $window->limit, false, $this->offsetKey, $this->limitKey, $this->linkKind());
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return OffsetBasedPage<mixed>
     */
    public function paginateWithoutCount(JsonApiRequestInterface $request, iterable $items, bool $hasMore): OffsetBasedPage
    {
        $window = $this->window($request);

        return new OffsetBasedPage($items, null, $window->offset, $window->limit, $hasMore, $this->offsetKey, $this->limitKey, $this->linkKind());
    }
}
