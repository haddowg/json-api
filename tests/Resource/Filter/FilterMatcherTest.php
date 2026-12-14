<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Filter;

use haddowg\JsonApi\Exception\FilterParamUnrecognized;
use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\OpenApi\ParameterStyle;
use haddowg\JsonApi\OpenApi\QueryParameterShape;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Filter\AcceptsList;
use haddowg\JsonApi\Resource\Filter\Contains;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\DescribesQueryParameter;
use haddowg\JsonApi\Resource\Filter\FilterDirective;
use haddowg\JsonApi\Resource\Filter\FilterFamily;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\ListValue;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAll;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApi\Resource\Filter\WhereNotIn;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Resource\Filter\WhereSet;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(FilterMatcher::class)]
#[CoversClass(FilterDirective::class)]
#[CoversClass(FilterFamily::class)]
#[CoversClass(ListValue::class)]
#[CoversClass(Range::class)]
final class FilterMatcherTest extends TestCase
{
    #[Test]
    public function anExactKeyMatchesItsFilter(): void
    {
        $title = Where::make('title')->build();

        self::assertSame($title, FilterMatcher::match([Where::make('rating')->build(), $title], 'title'));
        self::assertNull(FilterMatcher::match([$title], 'rating'));
    }

    #[Test]
    public function aFamilyResolvesTheSuffixWithTheRequest(): void
    {
        $request = $this->request();
        $seen = [];
        $family = FilterFamily::make('value', static function (string $suffix, JsonApiRequestInterface $r) use (&$seen): FilterInterface {
            $seen[] = [$suffix, $r];

            return Where::make('value.' . $suffix, $suffix)->build();
        });

        $filter = FilterMatcher::match([$family], 'value.a.b', $request);

        self::assertInstanceOf(Where::class, $filter);
        self::assertSame('value.a.b', $filter->key());
        self::assertSame('a.b', $filter->column);
        self::assertSame([['a.b', $request]], $seen);
    }

    #[Test]
    public function anExactKeyWinsOverAFamilyPrefix(): void
    {
        $exact = Where::make('value.cap', 'cap_column')->build();
        $family = FilterFamily::make('value', static fn(string $suffix): never => self::fail('The family must not resolve a key an exact filter answers.'));

        self::assertSame($exact, FilterMatcher::match([$family, $exact], 'value.cap', $this->request()));
    }

    #[Test]
    public function aFamilyNeverMatchesItsBarePrefix(): void
    {
        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => Where::make('value.' . $suffix)->build());

        self::assertNull(FilterMatcher::match([$family], 'value', $this->request()));
        self::assertNull(FilterMatcher::match([$family], 'value.', $this->request()));
        self::assertNull(FilterMatcher::match([$family], 'values.cap', $this->request()));
    }

    #[Test]
    public function theLongestPrefixDecidesAndItsNullIsFinal(): void
    {
        $short = FilterFamily::make('value', static fn(string $suffix): FilterInterface => Where::make('value.' . $suffix, 'short')->build());
        $long = FilterFamily::make('value.meta', static fn(string $suffix): ?FilterInterface => $suffix === 'known' ? Where::make('value.meta.known', 'long')->build() : null);

        $known = FilterMatcher::match([$short, $long], 'value.meta.known', $this->request());
        self::assertInstanceOf(Where::class, $known);
        self::assertSame('long', $known->column);

        self::assertNull(FilterMatcher::match([$short, $long], 'value.meta.unknown', $this->request()));

        $other = FilterMatcher::match([$short, $long], 'value.cap', $this->request());
        self::assertInstanceOf(Where::class, $other);
        self::assertSame('short', $other->column);
    }

    #[Test]
    public function aSuffixPatternRejectsBeforeTheResolverRuns(): void
    {
        $family = FilterFamily::make('value', static fn(string $suffix): never => self::fail('The resolver must not run for a rejected suffix.'))
            ->withSuffixPattern('[a-z_]+');

        self::assertNull(FilterMatcher::match([$family], 'value.Cap', $this->request()));
    }

    #[Test]
    public function anInvalidSuffixPatternIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FilterFamily::make('value', static fn(string $suffix): ?FilterInterface => null)->withSuffixPattern('[');
    }

    #[Test]
    public function aPrefixWithABracketIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FilterFamily::make('value[', static fn(string $suffix): ?FilterInterface => null);
    }

    #[Test]
    public function aFamilyNeedsTheRequestToResolve(): void
    {
        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => Where::make('value.' . $suffix)->build());

        self::assertNotNull(FilterMatcher::match([$family, Where::make('title')->build()], 'title'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter family "value" needs the request');

        FilterMatcher::match([$family], 'value.cap');
    }

    #[Test]
    public function aResolvedFilterMustCarryTheFullKey(): void
    {
        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => Where::make($suffix)->build());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter family "value" resolved "value.cap" to a filter keyed "cap"');

        FilterMatcher::match([$family], 'value.cap', $this->request());
    }

    #[Test]
    public function aListFamilyMustResolveAFilterAcceptingTheSameList(): void
    {
        $matching = FilterFamily::make('value', static fn(string $suffix): FilterInterface => WhereIn::make('value.' . $suffix)->acceptsList(delimited: false)->build())
            ->acceptsList(delimited: false);
        self::assertInstanceOf(WhereIn::class, FilterMatcher::match([$matching], 'value.cap', $this->request()));

        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => WhereIn::make('value.' . $suffix)->acceptsList()->build())
            ->acceptsList(delimited: false);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter family "value" resolved "value.cap" to a filter that accepts a delimited list');

        FilterMatcher::match([$family], 'value.cap', $this->request());
    }

    #[Test]
    public function aScalarFamilyMustNotResolveAListFilter(): void
    {
        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => WhereIn::make('value.' . $suffix)->acceptsList()->build());

        $this->expectException(\LogicException::class);

        FilterMatcher::match([$family], 'value.cap', $this->request());
    }

    #[Test]
    public function directivesFollowTheRequestAndRejectAnUnknownKey(): void
    {
        $status = Where::make('status')->build();
        $family = FilterFamily::make('value', static fn(string $suffix): FilterInterface => Where::make('value.' . $suffix, $suffix)->build());

        $directives = FilterMatcher::directives(['value.cap' => 'x', 'status' => 'open'], [$status, $family], $this->request());

        self::assertCount(2, $directives);
        self::assertSame('value.cap', $directives[0]->key());
        self::assertSame('x', $directives[0]->value);
        self::assertEquals(new FilterDirective($status, 'open'), $directives[1]);

        try {
            FilterMatcher::directives(['value' => 'x'], [$status, $family], $this->request());
            self::fail('A bare family prefix must be unrecognized.');
        } catch (FilterParamUnrecognized $e) {
            self::assertSame('value', $e->filterParam);
        }

        $this->expectException(FilterParamUnrecognized::class);
        FilterMatcher::directives(['value.nope' => 'x'], [FilterFamily::make('value', static fn(string $suffix): ?FilterInterface => null)], $this->request());
    }

    /**
     * @return iterable<string, array{mixed, string, string}>
     */
    public static function malformedRanges(): iterable
    {
        yield 'a scalar' => ['2026-10-01T00:00:00Z', 'filter[window]', 'Send the bounds as filter[window][min]=<value>, filter[window][max]=<value> or both.'];
        yield 'an unknown member' => [['after' => '2026-10-01T00:00:00Z'], 'filter[window]', 'filter[window] takes only the members min and max.'];
        yield 'a known and an unknown member' => [['min' => '2026-10-01T00:00:00Z', 'before' => '2026-11-01T00:00:00Z'], 'filter[window]', 'filter[window] takes only the members min and max.'];
        yield 'a list' => [['2026-10-01T00:00:00Z'], 'filter[window]', 'filter[window] takes only the members min and max.'];
        yield 'a bound holding a list' => [['max' => ['2026-10-01T00:00:00Z']], 'filter[window]', 'filter[window][max] takes a single value.'];
    }

    #[Test]
    #[DataProvider('malformedRanges')]
    public function aRangeRefusesAValueThatIsNotAnObjectOfItsBounds(mixed $value, string $parameter, string $detail): void
    {
        $filters = [
            Range::make('window', 'score')->build(),
            DateRange::make('window', 'startsAt')->build(),
            DateRange::make('window', 'startsAt')->through('event')->build(),
        ];

        foreach ($filters as $filter) {
            try {
                FilterMatcher::directives(['window' => $value], [$filter]);
                self::fail('A malformed range value must be refused.');
            } catch (FilterValueInvalid $e) {
                $errors = $e->getErrors();
                self::assertCount(1, $errors);
                self::assertSame(400, $e->getCode());
                self::assertSame($parameter, $errors[0]->source?->parameter);
                self::assertSame($detail, $errors[0]->detail);
            }
        }
    }

    #[Test]
    public function aRangeTakesEitherBoundOrNone(): void
    {
        $filter = Range::make('score')->build();

        foreach ([['min' => '1'], ['max' => '5'], ['min' => '1', 'max' => '5'], ['min' => '', 'max' => '5'], [], '', null] as $value) {
            self::assertSame($value, FilterMatcher::directives(['score' => $value], [$filter])[0]->value);
        }

        self::assertSame(['min' => '1', 'max' => null], $filter->bounds(['min' => '1', 'max' => '']));
        self::assertSame(['min' => null, 'max' => null], $filter->bounds(''));
    }

    #[Test]
    public function aDelimitedListTakesTheArrayAndTheCommaForms(): void
    {
        $filter = WhereIn::make('columns')->acceptsList()->build();

        self::assertSame(['a', 'b'], FilterMatcher::directives(['columns' => ['a', 'b']], [$filter])[0]->value);
        self::assertSame(['a', 'b'], FilterMatcher::directives(['columns' => 'a, b'], [$filter])[0]->value);
        self::assertSame(['a,b', 'c'], FilterMatcher::directives(['columns' => ['a,b', 'c']], [$filter])[0]->value);
    }

    #[Test]
    public function anUndelimitedListKeepsCommasAndRefusesAString(): void
    {
        $filter = WhereIn::make('columns')->acceptsList(delimited: false)->build();

        self::assertSame(['a,b', 'c'], FilterMatcher::directives(['columns' => ['a,b', 'c']], [$filter])[0]->value);

        $this->expectException(FilterValueInvalid::class);
        FilterMatcher::directives(['columns' => 'a,b'], [$filter]);
    }

    #[Test]
    public function aListMemberMustBeASingleValue(): void
    {
        $filter = WhereIn::make('columns')->acceptsList()->build();

        $this->expectException(FilterValueInvalid::class);
        FilterMatcher::directives(['columns' => [['a']]], [$filter]);
    }

    #[Test]
    public function aListMayNotBeKeyedByName(): void
    {
        $filter = WhereIn::make('columns')->acceptsList()->build();

        $this->expectException(FilterValueInvalid::class);
        FilterMatcher::directives(['columns' => ['x' => 'a']], [$filter]);
    }

    #[Test]
    public function aFilterWithoutAListKeepsItsValueAsRequested(): void
    {
        $filter = WhereIn::make('ids')->build();

        self::assertNull($filter->listValue());
        self::assertSame('1,2', FilterMatcher::directives(['ids' => '1,2'], [$filter])[0]->value);
    }

    #[Test]
    public function aDelimitedListUsesTheFiltersDelimiter(): void
    {
        $filter = WhereIn::make('regions')->delimiter('|')->acceptsList()->build();

        self::assertEquals(ListValue::delimited('|'), $filter->listValue());
        self::assertSame(['a,b', 'c'], FilterMatcher::directives(['regions' => 'a,b|c'], [$filter])[0]->value);
    }

    /**
     * @return iterable<string, array{FilterInterface}>
     */
    public static function singleValueFilters(): iterable
    {
        yield 'a where' => [Where::make('channel')->build()];
        yield 'a contains' => [Contains::make('channel')->build()];
        yield 'a where through a relation' => [Where::make('channel', 'name')->through('owner')->build()];
        yield 'a traversal' => [WhereThrough::make('channel', 'owner.name')->build()];
        yield 'a presence filter' => [WhereNull::make('channel')];
        yield 'a fixed where' => [Where::make('channel')->fixed('email')->build()];
        yield 'a fanning group' => [WhereAny::make('channel', Contains::make('name'), Contains::make('email'))->build()];
        yield 'a group with one single-value child' => [WhereAll::make('channel', WhereIn::make('name'), Where::make('email'))->build()];
        yield 'an all-fixed group' => [WhereAll::make('channel', Where::make('active')->fixed(true))->build()];
        yield 'a custom filter describing a single value' => [new class implements DescribesQueryParameter {
            public function key(): string
            {
                return 'channel';
            }

            public function constraints(): array
            {
                return [];
            }

            public function describeQueryParameter(Schema $valueSchema): QueryParameterShape
            {
                return new QueryParameterShape($valueSchema->withType('string'));
            }
        }];
        yield 'a custom filter' => [new class implements FilterInterface {
            public function key(): string
            {
                return 'channel';
            }

            public function constraints(): array
            {
                return [];
            }
        }];
    }

    #[Test]
    #[DataProvider('singleValueFilters')]
    public function aFilterTakingASingleValueRefusesAnArray(FilterInterface $filter): void
    {
        self::assertTrue(FilterDirective::takesSingleValue($filter));
        self::assertSame('email', FilterMatcher::directives(['channel' => 'email'], [$filter])[0]->value);

        foreach ([['email'], ['email', 'sms'], ['x' => 'email'], ['min' => '1'], [1 => 'email']] as $value) {
            try {
                FilterMatcher::directives(['channel' => $value], [$filter]);
                self::fail('An array sent to a filter taking a single value must be refused.');
            } catch (FilterValueInvalid $e) {
                $errors = $e->getErrors();
                self::assertCount(1, $errors);
                self::assertSame(400, $e->getCode());
                self::assertSame('FILTER_VALUE_INVALID', $errors[0]->code);
                self::assertSame('filter[channel]', $errors[0]->source?->parameter);
                self::assertSame('filter[channel] takes a single value.', $errors[0]->detail);
            }
        }
    }

    /**
     * @return iterable<string, array{FilterInterface}>
     */
    public static function listTakingFilters(): iterable
    {
        yield 'a where in' => [WhereIn::make('channel')->build()];
        yield 'a where not in' => [WhereNotIn::make('channel')->build()];
        yield 'a where id in' => [WhereIdIn::make('channel')->build()];
        yield 'a declared list' => [WhereIn::make('channel')->acceptsList()->build()];
        yield 'a set' => [WhereSet::make('channel')->build()];
        yield 'a traversal set' => [WhereThroughIn::make('channel', 'owner.name')->acceptsList()->build()];
        yield 'a group of set filters' => [WhereAny::make('channel', WhereIn::make('name'), WhereIn::make('email'))->build()];
        yield 'a group of a set filter and a fixed one' => [WhereAll::make('channel', WhereIn::make('name'), Where::make('active')->fixed(true))->build()];
        yield 'a custom filter declaring a list' => [new class implements AcceptsList {
            public function key(): string
            {
                return 'channel';
            }

            public function constraints(): array
            {
                return [];
            }

            public function listValue(): ListValue
            {
                return ListValue::arrayOnly();
            }
        }];
        yield 'a custom filter describing its parameter' => [new class implements DescribesQueryParameter {
            public function key(): string
            {
                return 'channel';
            }

            public function constraints(): array
            {
                return [];
            }

            public function describeQueryParameter(Schema $valueSchema): QueryParameterShape
            {
                return QueryParameterShape::delimitedList(',', $valueSchema);
            }
        }];
    }

    #[Test]
    #[DataProvider('listTakingFilters')]
    public function aFilterTakingAListKeepsTheArrayForm(FilterInterface $filter): void
    {
        self::assertFalse(FilterDirective::takesSingleValue($filter));
        self::assertSame(['email', 'sms'], FilterMatcher::directives(['channel' => ['email', 'sms']], [$filter])[0]->value);
    }

    #[Test]
    public function aFilterDescribingAKeyedShapeReadsItsOwnValue(): void
    {
        $morph = WhereMorph::make('subject')->build();
        self::assertFalse(FilterDirective::takesSingleValue($morph));
        self::assertSame(['type' => 'posts', 'id' => '1'], FilterMatcher::directives(['subject' => ['type' => 'posts', 'id' => '1']], [$morph])[0]->value);
        self::assertFalse(FilterDirective::takesSingleValue(Range::make('score')->build()));
        self::assertFalse(FilterDirective::takesSingleValue(new class implements DescribesQueryParameter {
            public function key(): string
            {
                return 'near';
            }

            public function constraints(): array
            {
                return [];
            }

            public function describeQueryParameter(Schema $valueSchema): QueryParameterShape
            {
                return new QueryParameterShape(Schema::ofType('object'));
            }
        }));
        $near = new class implements DescribesQueryParameter {
            public function key(): string
            {
                return 'near';
            }

            public function constraints(): array
            {
                return [];
            }

            public function describeQueryParameter(Schema $valueSchema): QueryParameterShape
            {
                return new QueryParameterShape(Schema::create(), ParameterStyle::DeepObject, true);
            }
        };
        self::assertFalse(FilterDirective::takesSingleValue($near));
        self::assertSame(['lat' => '1', 'lng' => '2'], FilterMatcher::directives(['near' => ['lat' => '1', 'lng' => '2']], [$near])[0]->value);
    }

    #[Test]
    public function aSetFilterWithoutADeclaredListKeepsAKeyedArray(): void
    {
        $filter = WhereIn::make('ids')->build();

        self::assertSame(['a' => '1', 'b' => '2'], FilterMatcher::directives(['ids' => ['a' => '1', 'b' => '2']], [$filter])[0]->value);
    }

    #[Test]
    public function mergeKeepsAFamilyBesideAnExactFilterOfTheSameKey(): void
    {
        $exact = Where::make('value')->build();
        $family = FilterFamily::make('value', static fn(string $suffix): ?FilterInterface => null);
        $replacement = Where::make('value', 'other')->build();

        self::assertSame([$replacement, $family], FilterMatcher::merge([$exact], [$family, $replacement]));
    }

    private function request(): JsonApiRequest
    {
        return new JsonApiRequest(new ServerRequest('GET', '/campaigns'));
    }
}
