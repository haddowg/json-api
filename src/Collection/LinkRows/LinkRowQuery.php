<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Collection\LinkRows;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Pagination\WindowInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\LinkRowFields;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Filter\FilterDirective;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\TargetsColumn;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;

/**
 * What to read of an identified {@see MorphToMany}'s link rows: the filters that select
 * them, the order they come in and the page of them to return. A data layer executes
 * it through a {@see LinkRowQueryInterface}; {@see InMemoryLinkRows} is the reference.
 *
 * Every key resolves against the relation's own vocabulary, which is its link rows'
 * pivot fields only, since its members span types and share nothing else: the sorts
 * its stored pivot fields derive ({@see sorts()}) and the filters it declares with
 * `withFilters()` on a `pivot.`-prefixed column ({@see filters()}). A sort's column and
 * a filter's column with the prefix stripped name a column of the link row.
 *
 * Which rows count, and in what order, is fixed here so every data layer agrees. A
 * relation declared with `identifiedByRows()` carries its {@see LinkRowFields}, and a row
 * of the parent counts when its stored type names a declared type ({@see typeValues()})
 * and it has an id. A type the host narrows with {@see withAdmitted()}, such as one a
 * scope hides rows of, counts only the rows whose id it admits ({@see admittedIds()}).
 * Both apply before the filters, the sorts and the page. After the sorts, ties break by
 * {@see tiebreak()}, ascending. {@see member()} turns a row the query returns into its
 * member. {@see InMemoryLinkRows} applies the same rules.
 *
 * A relation declared with `queriedBy()` hands the query to its closure instead
 * ({@see MorphToMany::queryMembers()}). Its vocabulary is every filter and sort the
 * relation declares, not only those on its pivot fields, and a filter need not compare
 * a column. The closure reads each {@see FilterDirective}'s key and value and each
 * {@see SortDirective}'s key and direction, and owns the rest: which members count,
 * ordering ties so pages don't overlap (the query carries no {@see tiebreak()}), the
 * window and the count. Nothing is narrowed for it.
 */
final readonly class LinkRowQuery
{
    /**
     * The prefix a filter's column carries to target a pivot field of the link row.
     */
    public const string PIVOT_PREFIX = 'pivot.';

    /**
     * @param list<SortDirective>   $sorts     the order, most significant first; `[]` orders by the tiebreak alone, or keeps the closure's order
     * @param list<FilterDirective> $filters   the filters every returned row must pass
     * @param WindowInterface|null  $window    the page to return, or `null` for every row
     * @param bool                  $countable whether a page also counts the rows the filters select
     * @param LinkRowFields|null    $fields    the relation's declared link-row fields, `null` for one declared with `identifiedBy()`
     * @param array<string, list<string|int>> $admitted the storage keys each narrowed JSON:API type admits; a type not listed admits every row
     */
    public function __construct(
        public array $sorts = [],
        public array $filters = [],
        public ?WindowInterface $window = null,
        public bool $countable = false,
        public ?LinkRowFields $fields = null,
        public array $admitted = [],
    ) {}

    /**
     * The same query with the rows of `$type` narrowed to the storage keys `$ids`, every
     * other row of that type left out before the filters and the page. Hosts narrow a
     * type whose rows a scope may hide, after reading which of the parent's ids it
     * admits. An empty `$ids` leaves out every row of the type.
     *
     * @param iterable<string|int> $ids
     */
    public function withAdmitted(string $type, iterable $ids): self
    {
        $admitted = $this->admitted;
        $admitted[$type] = [];
        foreach ($ids as $id) {
            $admitted[$type][] = $id;
        }

        return new self($this->sorts, $this->filters, $this->window, $this->countable, $this->fields, $admitted);
    }

    /**
     * This query narrowed for each of `$parents`, in their order: each of `$guarded`
     * narrowed to the members its provider admits. It is the one way hosts narrow, so
     * every data layer does it alike, a single parent being a list of one. It reads every
     * parent's keys of the guarded types through `$keys` in one call, asks `$admit` once
     * per guarded type with the union of that type's keys across the parents, and narrows
     * each parent's query to the admitted keys it holds ({@see withAdmitted()}). A guarded
     * type no parent links is narrowed to none without asking. Run it before the queries
     * reach the data layer, so the narrowing applies ahead of the filters and the page.
     *
     * @param list<mixed>                                                      $parents
     * @param list<string>                                                     $guarded the declared types a scope may hide rows of
     * @param \Closure(string, non-empty-list<string|int>): iterable<string|int> $admit   receives a type and the parents' keys of it, returns the keys it admits
     *
     * @return list<self>
     */
    public function narrowed(array $parents, MorphToMany $relation, LinkRowKeysInterface $keys, array $guarded, \Closure $admit, JsonApiRequestInterface $request): array
    {
        if ($guarded === [] || $parents === []) {
            return \array_fill(0, \count($parents), $this);
        }

        $stored = $keys->linkRowKeys(\array_values($parents), $relation, $guarded, $request);

        $admitted = [];
        foreach ($guarded as $type) {
            $union = [];
            foreach ($stored as $byType) {
                foreach ($byType[$type] ?? [] as $id) {
                    $union[StoredIdForms::comparable($id)] ??= $id;
                }
            }
            $admitted[$type] = [];
            if ($union !== []) {
                foreach ($admit($type, \array_values($union)) as $id) {
                    $admitted[$type][StoredIdForms::comparable($id)] = true;
                }
            }
        }

        $queries = [];
        foreach (\array_keys(\array_values($parents)) as $index) {
            $query = $this;
            foreach ($guarded as $type) {
                $query = $query->withAdmitted($type, \array_values(\array_filter(
                    $stored[$index][$type] ?? [],
                    static fn(string|int $id): bool => isset($admitted[$type][StoredIdForms::comparable($id)]),
                )));
            }
            $queries[] = $query;
        }

        return $queries;
    }

    /**
     * Whether `$member` survives the narrowing: its type is not narrowed, or its id is one
     * the type admits.
     */
    public function admits(IdentifiedMember $member): bool
    {
        if (!isset($this->admitted[$member->type])) {
            return true;
        }

        $id = StoredIdForms::comparable($member->id);
        foreach ($this->admitted[$member->type] as $admitted) {
            if (StoredIdForms::comparable($admitted) === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The member a row the query returned links to, or `null` when the row doesn't count:
     * its stored type names no declared type, it has no id, or its type is narrowed and
     * the id isn't admitted.
     *
     * @throws \LogicException when the relation was not declared with identifiedByRows()
     */
    public function member(mixed $row): ?IdentifiedMember
    {
        $member = $this->declared()->member($row);

        return $member !== null && $this->admits($member) ? $member : null;
    }

    /**
     * The stored type values whose rows count whatever their id: those of every declared
     * type the query doesn't narrow. A data layer selects a row when its type field holds
     * one of these, or matches {@see admittedIds()}.
     *
     * @return list<string>
     *
     * @throws \LogicException when the relation was not declared with identifiedByRows()
     */
    public function typeValues(): array
    {
        $fields = $this->declared();
        $values = [];
        foreach ($fields->types as $type) {
            if (!isset($this->admitted[$type])) {
                \array_push($values, ...$fields->storedValues($type));
            }
        }

        return $values;
    }

    /**
     * The storage keys counted for each stored type value of a narrowed type, keyed by
     * that value. A data layer selects a row when its type field holds the key and its id
     * field one of the ids. A narrowed type that admits no id is absent.
     *
     * @return array<string, non-empty-list<string|int>>
     *
     * @throws \LogicException when the relation was not declared with identifiedByRows()
     */
    public function admittedIds(): array
    {
        $fields = $this->declared();
        $ids = [];
        foreach ($this->admitted as $type => $admitted) {
            if ($admitted === []) {
                continue;
            }
            foreach ($fields->storedValues($type) as $value) {
                $ids[$value] = $admitted;
            }
        }

        return $ids;
    }

    /**
     * The row fields that order rows the sorts leave tied, each ascending, applied after
     * every sort: the stored type, then the id. `[]` for a relation declared with
     * `identifiedBy()`, whose ties keep the closure's order.
     *
     * @return list<string>
     */
    public function tiebreak(): array
    {
        return $this->fields?->tiebreak() ?? [];
    }

    /**
     * The query a request makes of `$relation`'s link rows. `$sort` and `$filter` are the
     * request's values for the relation: an endpoint's `sort` and `filter`, a Relationship
     * Queries `relatedQuery[<path>]` entry, or nothing when the relation renders as
     * linkage in another resource's document. Without a requested sort the relation's
     * own default applies: its declared default, else its position order.
     *
     * @param list<string>         $sort   the requested sort fields, a leading `-` marking descending
     * @param array<string, mixed> $filter the requested filter values, keyed by filter key
     *
     * @throws \haddowg\JsonApi\Exception\SortingUnsupported    when a sort is requested and the relation declares no pivot field to sort by
     * @throws \haddowg\JsonApi\Exception\SortParamUnrecognized when a requested sort key is not one of its pivot sorts
     * @throws \haddowg\JsonApi\Exception\FilterParamUnrecognized when a requested filter key is not one of its pivot filters
     * @throws \LogicException                                  when the relation is declared with none of identifiedBy(), identifiedByRows() and queriedBy()
     */
    public static function resolve(
        MorphToMany $relation,
        array $sort = [],
        array $filter = [],
        ?JsonApiRequestInterface $request = null,
        ?WindowInterface $window = null,
        bool $countable = false,
    ): self {
        if (!$relation->storesIdentifiers()) {
            throw new \LogicException(\sprintf('MorphToMany relation "%s" was not declared with identifiedBy(), identifiedByRows() or queriedBy(), so it has no link rows to query.', $relation->name()));
        }

        $sorts = SortMatcher::directives($sort, self::sorts($relation), $request);

        return new self(
            $sorts === [] ? RelationSorts::ownDefault($relation) : $sorts,
            FilterMatcher::directives($filter, self::filters($relation), $request),
            $window,
            $countable,
            $relation->linkRowFields(),
        );
    }

    /**
     * Why `$relation`'s link rows are served in memory, for a host to report at warm-up,
     * or `null` when they aren't or nothing would be. A relation declared with
     * `identifiedBy()` gives no data layer its rows' fields, so every request reads all
     * of a parent's rows through the closure and filters, sorts and pages them in memory;
     * that is worth saying once it declares pivot fields, filters, sorts, a default
     * order or a count, or a paginator applies: its own, else `$fallback`, the server's.
     */
    public static function inMemoryNotice(MorphToMany $relation, ?PaginatorInterface $fallback = null): ?string
    {
        if (!$relation->storesIdentifiers() || $relation->linkRowFields() !== null || $relation->isQueried()) {
            return null;
        }

        $queried = $relation->pivotFields() !== []
            || $relation->allFilters() !== []
            || $relation->sorts() !== []
            || RelationSorts::ownDefault($relation) !== []
            || $relation->pagination($fallback) !== null
            || $relation->isCountable();
        if (!$queried) {
            return null;
        }

        return \sprintf(
            'MorphToMany relation "%s" reads its link rows through an identifiedBy() closure, so its linkage and its relationship and related endpoints load every row of a parent and filter, sort and page them in memory. Declare identifiedByRows() with the rows\' owner, type and id fields to let the data layer query them.',
            $relation->name(),
        );
    }

    /**
     * Refuses a relation declared with `queriedBy()` whose effective paginator, its own or
     * else `$fallback`, the server's, can page by cursor: its closure is only ever handed an
     * `OffsetWindow` or no window. A host runs it at warm-up for every queried relation,
     * beside {@see inMemoryNotice()}, so the deploy fails instead of the first request. A
     * relation that isn't queried, or isn't paginated, passes.
     *
     * @throws \LogicException when the effective paginator is a {@see CursorPaginator}, or a {@see MultiPaginator} offering one
     */
    public static function assertOffsetPaginated(MorphToMany $relation, ?PaginatorInterface $fallback = null): void
    {
        if (!$relation->isQueried() || !self::pagesByCursor($relation->pagination($fallback))) {
            return;
        }

        throw new \LogicException(self::cursorRefusal($relation->name()));
    }

    /**
     * Why a relation declared with `queriedBy()` can't page by cursor.
     *
     * @internal shared by {@see assertOffsetPaginated()} and the relation builder
     */
    public static function cursorRefusal(string $relation): string
    {
        return \sprintf(
            'MorphToMany relation "%s" declares queriedBy() and is paged by a cursor paginator, but its closure only ever receives an offset window. Give the relation an offset paginator with paginate(), such as PagePaginator or OffsetPaginator.',
            $relation,
        );
    }

    /**
     * Whether `$paginator` can page by cursor: it is a cursor paginator, or a menu offering one.
     *
     * @internal
     */
    public static function pagesByCursor(?PaginatorInterface $paginator): bool
    {
        if ($paginator instanceof MultiPaginator) {
            foreach ($paginator->children() as $child) {
                if (self::pagesByCursor($child)) {
                    return true;
                }
            }

            return false;
        }

        return $paginator instanceof CursorPaginator;
    }

    /**
     * The sorts an identified `$relation` accepts: one per stored pivot field. A
     * relation declared with `queriedBy()` also accepts the sorts it declares with
     * `withSorts()`, which replace a pivot sort of the same key.
     *
     * @return list<SortInterface>
     */
    public static function sorts(MorphToMany $relation): array
    {
        if ($relation->isQueried()) {
            return SortMatcher::merge(RelationSorts::pivotSorts($relation), $relation->sorts());
        }

        return $relation->storesIdentifiers() ? RelationSorts::pivotSorts($relation) : [];
    }

    /**
     * The filters an identified `$relation` accepts: those it declares with
     * `withFilters()` whose column is `pivot.`-prefixed. A filter comparing anything
     * else has no column on the link row to compare. A relation declared with
     * `queriedBy()` accepts every filter it declares, since its closure applies them.
     *
     * @return list<FilterInterface>
     */
    public static function filters(MorphToMany $relation): array
    {
        if ($relation->isQueried()) {
            return $relation->allFilters();
        }

        if (!$relation->storesIdentifiers()) {
            return [];
        }

        return \array_values(\array_filter(
            $relation->allFilters(),
            static fn(FilterInterface $filter): bool => $filter instanceof TargetsColumn && \str_starts_with($filter->targetColumn(), self::PIVOT_PREFIX),
        ));
    }

    private function declared(): LinkRowFields
    {
        return $this->fields ?? throw new \LogicException('This link-row query has no declared row fields: its relation was declared with identifiedBy(), whose rows only the closure can read.');
    }

    /**
     * `$column` with its `pivot.` prefix removed: the link row's own column.
     */
    public static function rowColumn(string $column): string
    {
        return \str_starts_with($column, self::PIVOT_PREFIX) ? \substr($column, \strlen(self::PIVOT_PREFIX)) : $column;
    }
}
