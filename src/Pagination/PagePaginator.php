<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * Page-number + page-size strategy (`page[number]` / `page[size]`).
 *
 * Fluent and immutable: {@see make()} then `with…()` to override the query-param
 * keys and the defaults used when a parameter is absent (or non-numeric, which
 * falls back to the default, matching the request-side parsing rule).
 *
 * The client-controlled `page[size]` is capped at {@see $maxPerPage} (default
 * {@see DEFAULT_MAX_PER_PAGE}) so an over-large request is silently clamped to the
 * cap rather than honoured — a `page[size]=1000000` returns the cap's worth of
 * items with `200`, in keeping with the clamp-don't-`400` pagination stance. Pass
 * `0` to {@see withMaxPerPage()} to disable the cap (unlimited).
 *
 * Its {@see kind()} is `page`; rename it with {@see withKind()} when composing two
 * page strategies in one {@see MultiPaginator} menu.
 *
 * {@see partitionableBy()} lets a request cut one page per value of a list filter with
 * `page[partition]`; later pages of every partition are `page[number]` as usual.
 */
final readonly class PagePaginator implements PartitionablePaginatorInterface, SelectableFromMenuInterface
{
    use PartitionsPagesTrait;

    /**
     * The default page-size cap, applied unless overridden with
     * {@see withMaxPerPage()}. Protects every store against an over-large
     * `page[size]` without any configuration.
     */
    public const int DEFAULT_MAX_PER_PAGE = 100;

    /**
     * @param list<string> $partitionKeys the list filter keys a page can be partitioned by
     */
    public function __construct(
        public string $pageKey = 'number',
        public string $perPageKey = 'size',
        public int $defaultPage = 1,
        public int $defaultPerPage = 15,
        public int $maxPerPage = self::DEFAULT_MAX_PER_PAGE,
        public bool $wantsCount = false,
        public string $kind = 'page',
        public bool $linksCarryKind = false,
        public array $partitionKeys = [],
    ) {}

    public static function make(): self
    {
        return new self();
    }

    public function withPageKey(string $pageKey): self
    {
        return new self($pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withPerPageKey(string $perPageKey): self
    {
        return new self($this->pageKey, $perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withDefaultPage(int $defaultPage): self
    {
        return new self($this->pageKey, $this->perPageKey, $defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function withDefaultPerPage(int $defaultPerPage): self
    {
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Caps the resolved page size at `$max` items. The cap clamps an over-large
     * `page[size]` down to `$max` (the requested size is honoured up to it), so it
     * never *raises* a smaller request. Pass `0` to disable the cap (unlimited).
     */
    public function withMaxPerPage(int $max): self
    {
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, \max(0, $max), $this->wantsCount, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Opts this paginator into counting: it runs the `COUNT` on **every** paged
     * request, so `meta.page.total` and the `last` link are always present. The
     * author-always counterpart of the client's `?withCount=_self_`; no profile or
     * param needed. Count-free remains the default (omit this).
     */
    public function withCount(): self
    {
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, true, $this->kind, $this->linksCarryKind, $this->partitionKeys);
    }

    /**
     * Renames the strategy's {@see kind()} discriminator — the `page[kind]` value
     * (and OpenAPI `oneOf` branch `const`) that selects it in a {@see MultiPaginator}
     * menu. Use it to compose two page strategies without a collision.
     */
    public function withKind(string $kind): self
    {
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $kind, $this->linksCarryKind, $this->partitionKeys);
    }

    public function partitionableBy(string ...$keys): static
    {
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, $this->linksCarryKind, self::normalisePartitionKeys($keys));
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
        return new self($this->pageKey, $this->perPageKey, $this->defaultPage, $this->defaultPerPage, $this->maxPerPage, $this->wantsCount, $this->kind, true, $this->partitionKeys);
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
        $size = Schema::ofType('integer')->withMinimum(1)->withDescription('The number of resources per page.');
        $size = $this->maxPerPage > 0
            ? $size->withDefault(\min(\max(0, $this->defaultPerPage), $this->maxPerPage))->withMaximum($this->maxPerPage)
            : $size->withDefault(\max(0, $this->defaultPerPage));

        return PartitionSchema::describe(
            Schema::ofType('object')
                ->withProperty($this->pageKey, Schema::ofType('integer')->withMinimum(1)->withDefault(\max(1, $this->defaultPage))->withDescription('The page number to retrieve.'))
                ->withProperty($this->perPageKey, $size),
            ['strategy' => 'page', 'keys' => ['number' => $this->pageKey, 'size' => $this->perPageKey]],
            $this->partitionKeys,
            $this->describePageMetaSchema(),
        );
    }

    public function describePageMetaSchema(): Schema
    {
        return PartitionSchema::integers(['currentPage', 'perPage', 'from', 'to', 'total', 'lastPage'], ['currentPage', 'perPage', 'from']);
    }

    public function resolve(JsonApiRequestInterface $request): PaginatorInterface
    {
        return $this;
    }

    public function window(JsonApiRequestInterface $request): OffsetWindow
    {
        [$page, $size] = $this->resolvePage($request);

        return new OffsetWindow(($page - 1) * $size, $size);
    }

    public function partitionedWindow(JsonApiRequestInterface $request): ?PartitionedWindow
    {
        return $this->partitionedWindowAround($request, fn(): OffsetWindow => $this->window($request));
    }

    public function paginatePartitions(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage
    {
        return $this->partitionedPage($request, $result, fn(CollectionResult $partition): PageBasedPage => $partition->total !== null
            ? $this->paginate($request, $partition->items, $partition->total)
            : $this->paginateWithoutCount($request, $partition->items, $partition->hasMore));
    }

    public function paginatePartitionsWithoutCount(JsonApiRequestInterface $request, PartitionedCollectionResult $result, ?\Closure $id = null): PartitionedPage
    {
        return $this->partitionedPage($request, $result, fn(CollectionResult $partition): PageBasedPage => $this->paginateWithoutCount($request, $partition->items, $partition->hasMore));
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return PageBasedPage<mixed>
     */
    public function paginate(JsonApiRequestInterface $request, iterable $items, int $totalItems): PageBasedPage
    {
        [$page, $size] = $this->resolvePage($request);

        return new PageBasedPage($items, $totalItems, $page, $size, false, $this->pageKey, $this->perPageKey, $this->linkKind());
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return PageBasedPage<mixed>
     */
    public function paginateWithoutCount(JsonApiRequestInterface $request, iterable $items, bool $hasMore): PageBasedPage
    {
        [$page, $size] = $this->resolvePage($request);

        return new PageBasedPage($items, null, $page, $size, $hasMore, $this->pageKey, $this->perPageKey, $this->linkKind());
    }

    /**
     * The normalised `[page, size]` for the request — page clamped to `>= 1`,
     * size to `>= 0` and then to at most {@see $maxPerPage} (when the cap is
     * enabled). One derivation shared by {@see window()} and {@see paginate()}, so
     * the items a data layer fetches and the page meta/links that describe them
     * always agree, even for garbage input.
     *
     * @return array{int, int}
     */
    private function resolvePage(JsonApiRequestInterface $request): array
    {
        $pagination = $request->getPagination();

        $size = \max(0, QueryParam::int($pagination, $this->perPageKey, $this->defaultPerPage));

        return [
            \max(1, QueryParam::int($pagination, $this->pageKey, $this->defaultPage)),
            $this->maxPerPage > 0 ? \min($size, $this->maxPerPage) : $size,
        ];
    }
}
