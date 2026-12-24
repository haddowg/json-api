<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Collection\Keyset;

use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;

/**
 * Mints the boundary cursor tokens for a sliced keyset page and assembles the
 * {@see CursorCollectionResult}, shared by every data layer so the encoded
 * shape is identical. The data layer supplies the row →
 * keyset-value reader (an ORM via its column metadata, in-memory via core's
 * `Accessor`); this class owns the JSON-safe coercion, the forward/backward
 * has-flag rules, and the {@see CursorCodec} encoding.
 *
 * `next` (the last row's cursor) is emitted only when a further forward page
 * follows; `prev` (the first row's cursor) only when not the first page.
 */
final class CursorTokenMinter
{
    /**
     * The fixed-width text an interval orders by, the one Doctrine's `dateinterval` type stores.
     */
    private const string INTERVAL_FORMAT = '%RP%YY%MM%DDT%HH%IM%SS';

    public function __construct(private readonly CursorCodec $codec) {}

    /**
     * Assembles the {@see CursorCollectionResult} for the sliced `$rows` (already
     * in natural forward order) and the over-fetch `$hasSurplus` flag.
     *
     * The has-flag rules (the forward/backward edges):
     *  - **forward** (`page[before]` absent): `hasMore` = the surplus row existed
     *    (a further forward page), `hasPrevious` = an `page[after]` was supplied
     *    (you are not on the first page);
     *  - **backward** (`page[before]` present, wins over `page[after]`):
     *    `hasPrevious` = the surplus existed (a further previous page), `hasMore`
     *    is always true (you navigated here from a later page).
     *
     * @param list<KeysetColumn>                    $columns   the keyset columns the values are read for
     * @param list<object>                          $rows      the page rows in natural forward order
     * @param callable(object,string):(scalar|null) $readValue reads a row's keyset value for a store column, already JSON-safe-coercible; a custom-sort level reads {@see \haddowg\JsonApi\Resource\Sort\KeysetSortInterface::keysetValue()} instead
     * @param ?int                                  $total     the filtered collection's size when the request counts it, carried onto the result unchanged
     *
     * @return CursorCollectionResult<object>
     */
    public function mint(CursorWindow $window, array $columns, array $rows, bool $hasSurplus, callable $readValue, ?int $total = null): CursorCollectionResult
    {
        $backward = $window->before !== null;

        $hasMore = $backward ? true : $hasSurplus;
        $hasPrevious = $backward ? $hasSurplus : ($window->after !== null);

        $first = $rows[0] ?? null;
        $last = $rows !== [] ? $rows[\array_key_last($rows)] : null;

        $cursorBefore = $first !== null ? $this->encode($columns, $first, false, $readValue) : null;
        $cursorAfter = $last !== null ? $this->encode($columns, $last, true, $readValue) : null;

        return new CursorCollectionResult(
            $rows,
            cursorBefore: $cursorBefore,
            cursorAfter: $cursorAfter,
            hasPrevious: $hasPrevious,
            hasMore: $hasMore,
            total: $total,
        );
    }

    /**
     * Encodes one boundary: read each keyset column's value off `$row`, coerce to
     * a JSON-safe scalar, and encode through the codec with the direction flag and
     * the per-column directions the token is minted under.
     *
     * The directions (keyed identically to the values — every keyset column incl.
     * the appended PK) pin the order the cursor was paged under, so the stale check
     * can reject a request that flips a column's direction (`?sort=name` →
     * `?sort=-name`) even when the column SET is unchanged.
     *
     * @param list<KeysetColumn>                    $columns
     * @param callable(object,string):(scalar|null) $readValue
     */
    private function encode(array $columns, object $row, bool $pointsToNextItems, callable $readValue): string
    {
        $values = [];
        $descending = [];
        foreach ($columns as $column) {
            $values[$column->column] = $this->jsonSafe($column->valueOf($row, $readValue));
            $descending[$column->column] = $column->descending;
        }

        return $this->codec->encode(new CursorBoundary($values, $pointsToNextItems, $descending));
    }

    private function jsonSafe(mixed $value): string|int|float|bool|null
    {
        return self::coerce($value);
    }

    /**
     * Coerces a keyset value to a JSON-safe scalar the codec accepts (and that
     * round-trips exactly back to the comparison): a {@see \DateTimeInterface} →
     * an RFC3339 string with microseconds, a {@see \DateInterval} → its fixed-width
     * text (`+P00Y00M00DT00H03M30S`), a {@see \Stringable} id (Uuid/Ulid) → its string
     * form, a backed enum → its value, a scalar passes through, null stays null.
     *
     * Intervals order by that text, as a database orders the column holding it: `+`
     * comes before `-`, a negative interval orders by its size, and fractions of a
     * second don't count.
     *
     * Shared with {@see InMemoryKeyset}, which coerces a ROW's value the same way
     * before comparing it to a boundary (which is already this wire form), so the
     * witness compares like-for-like with what it mints, and with
     * {@see \haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler}, so a plain
     * in-memory sort orders intervals as a cursor page does.
     */
    public static function coerce(mixed $value): string|int|float|bool|null
    {
        if ($value === null || \is_scalar($value)) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof \DateInterval) {
            return $value->format(self::INTERVAL_FORMAT);
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        return null;
    }
}
