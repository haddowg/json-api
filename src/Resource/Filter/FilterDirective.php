<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Filter;

use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\OpenApi\Schema;

/**
 * One requested `filter[<key>]`: the declared {@see FilterInterface} the key matched,
 * a filter family's already resolved to its concrete filter, and the value to apply. A
 * filter that {@see AcceptsList accepts a list} carries its value as the list of members
 * {@see ListValue::values()} read; every other filter carries the value as requested.
 */
final readonly class FilterDirective
{
    public function __construct(
        public FilterInterface $filter,
        public mixed $value,
    ) {}

    /**
     * The directive for `$value` requested under `$key`, once its shape is one `$filter`
     * reads: a list filter's value as the members {@see ListValue::values()} reads, a
     * range's once {@see Range::bounds()} accepts it, and any other value as requested,
     * unless it is an array, a list or keyed, sent to a filter that
     * {@see takesSingleValue() takes a single value}.
     *
     * @throws FilterValueInvalid when the value is not of a shape the filter reads
     */
    public static function for(FilterInterface $filter, string $key, mixed $value): self
    {
        if ($filter instanceof Range) {
            $filter->bounds($value);
        }

        $list = $filter instanceof AcceptsList ? $filter->listValue() : null;
        if ($list !== null) {
            return new self($filter, $list->values($key, $value));
        }

        if (\is_array($value) && $value !== [] && self::takesSingleValue($filter)) {
            throw new FilterValueInvalid($key, [\sprintf('filter[%s] takes a single value.', $key)]);
        }

        return new self($filter, $value);
    }

    /**
     * Whether `$filter` takes one value, so an array, `filter[<key>][]=…` or
     * `filter[<key>][name]=…`, is refused. A filter that declares a {@see AcceptsList list}
     * doesn't, nor do the set filters, which read either form without one. A filter that
     * {@see DescribesQueryParameter describes its own parameter} doesn't unless the shape
     * it describes is a single value, so a range, a morph filter and a custom filter
     * documenting an object, a list or a serialization style read their value themselves.
     * A group passes its value to its children, so it does when any child that reads the
     * value does, and so does an all-fixed group. Every other filter, a
     * presence-triggered one included, takes a single value.
     */
    public static function takesSingleValue(FilterInterface $filter): bool
    {
        if ($filter instanceof AcceptsList && $filter->listValue() !== null) {
            return false;
        }

        if ($filter instanceof WhereIn || $filter instanceof WhereNotIn || $filter instanceof WhereIdIn || $filter instanceof WhereIdNotIn) {
            return false;
        }

        if ($filter instanceof DescribesQueryParameter) {
            return self::describesSingleValue($filter);
        }

        if (!$filter instanceof WhereGroup || $filter instanceof WhereMatches || $filter->isPresenceTriggered()) {
            return true;
        }

        foreach ($filter->children as $child) {
            if ($child instanceof PresenceTriggeredFilter && $child->isPresenceTriggered()) {
                continue;
            }
            if (self::takesSingleValue($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the parameter `$filter` describes is one value: no serialization `style` and a
     * `type` that is neither `array` nor `object`. A shape with no `type` keyword is left to
     * the filter.
     */
    private static function describesSingleValue(DescribesQueryParameter $filter): bool
    {
        $shape = $filter->describeQueryParameter(Schema::create());
        if ($shape->style !== null) {
            return false;
        }

        $type = $shape->schema->toArray()['type'] ?? null;
        if ($type === null) {
            return false;
        }

        foreach (\is_array($type) ? $type : [$type] as $member) {
            if ($member === 'array' || $member === 'object') {
                return false;
            }
        }

        return true;
    }

    /**
     * The requested key, which is the matched filter's key.
     */
    public function key(): string
    {
        return $this->filter->key();
    }
}
