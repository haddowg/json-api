<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Sort;

/**
 * A custom sort that orders by an expression its data layer builds into the query, and
 * so can order a cursor page with no per-row value of its own: the value a cursor token
 * carries is read back from the query, never from the row. It declares nothing itself.
 * Each data layer extends it with the method that builds the expression from its query,
 * a name stem unique within that query for the parameters and identification variables
 * the expression declares, and whatever else that data layer needs to place it.
 *
 * {@see \haddowg\JsonApi\Collection\Keyset\KeysetResolver} accepts it as a keyset level
 * named by the sort's key. A data layer applying such a sort checks for it before its
 * arm registry, and orders offset and cursor pages by the same expression, so the two
 * can't drift apart.
 *
 * Nothing in memory can evaluate a query expression, so core's in-memory sort handler and
 * keyset refuse it with {@see UnsupportedSort}, a 500: serving such a sort from an
 * in-memory provider is a configuration error, which an adapter warns about at warm-up.
 */
interface QueryKeysetSortInterface extends SortInterface {}
