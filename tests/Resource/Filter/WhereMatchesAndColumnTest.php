<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Filter;

use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterDirective;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Filter\ThroughReadAccess;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAll;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereGroup;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApi\Resource\Filter\WhereMatchesBuilder;
use haddowg\JsonApi\Resource\Filter\WhereNotNull;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `WhereMatches` toggles a server-composed condition, false being its complement, and
 * `WhereColumn` compares two columns, the second optionally on a type a to-one path
 * reaches. Both run on the reference in-memory handler.
 *
 * Tracks keep a `revision` and a `publishedRevision`, belong to an album that keeps its
 * own `publishedRevision`, and may have an `artist` and a `label`.
 */
#[CoversClass(WhereMatches::class)]
#[CoversClass(WhereMatchesBuilder::class)]
#[CoversClass(WhereColumn::class)]
#[CoversClass(WhereGroup::class)]
#[CoversClass(ArrayFilterHandler::class)]
#[CoversClass(ThroughPathResolver::class)]
#[CoversClass(FilterDirective::class)]
#[CoversClass(ThroughReadAccess::class)]
final class WhereMatchesAndColumnTest extends TestCase
{
    #[Test]
    public function trueKeepsTheRowsEveryChildMatchesAndFalseEveryOther(): void
    {
        $filter = WhereMatches::make('unsigned', [WhereNull::make('artist'), WhereNull::make('label')])->build();

        self::assertSame([2, 3], $this->ids($filter, 'true'));
        self::assertSame([1, 4], $this->ids($filter, 'false'));
        self::assertSame([2, 3], $this->ids($filter, true));
        self::assertSame([1, 4], $this->ids($filter, '0'));
    }

    #[Test]
    public function falseHoldsTheRowsAColumnComparisonCannotDecide(): void
    {
        $filter = WhereMatches::make('unpublished', [WhereColumn::make('revision', '<>', 'publishedRevision')])->build();

        // Track 4 has never been published: its comparison is unknown, so it is not "true".
        self::assertSame([2], $this->ids($filter, 'true'));
        self::assertSame([1, 3, 4], $this->ids($filter, 'false'));
    }

    #[Test]
    public function childrenMayBeAnyFilterThatNeedsNoValue(): void
    {
        $filter = WhereMatches::make('curated', [
            WhereAny::make('either', WhereNotNull::make('artist'), WhereHas::make('album')),
            Where::make('revision', 'revision', '>')->fixed(1),
            WhereDoesntHave::make('label'),
        ])->build();

        self::assertSame([1, 2, 3], $this->ids($filter, 'true'));
        self::assertSame([4], $this->ids($filter, 'false'));
    }

    /**
     * @return iterable<string, array{FilterInterface, string}>
     */
    public static function valueChildren(): iterable
    {
        yield 'a value filter' => [Where::make('revision')->build(), 'revision'];
        yield 'a fanning group' => [WhereAll::make('search', Where::make('title')->build())->build(), 'search'];
        yield 'another toggle' => [WhereMatches::make('inner', [WhereNull::make('artist')])->build(), 'inner'];
    }

    #[Test]
    #[DataProvider('valueChildren')]
    public function aChildThatNeedsAValueFailsTheBuildNamingIt(FilterInterface $child, string $key): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('WhereMatches filter "toggle" has the child "%s" (%s), which needs a value.', $key, $child::class));

        WhereMatches::make('toggle', [$child])->build();
    }

    #[Test]
    public function aToggleWithNoChildrenFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('WhereMatches filter "toggle" has no children');

        WhereMatches::make('toggle', [])->build();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'both' => ['true,false'];
        yield 'a word' => ['maybe'];
        yield 'a list' => [['true']];
        yield 'nothing' => [null];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function aValueThatIsNotOneBooleanIsRefused(mixed $value): void
    {
        $this->expectException(FilterValueInvalid::class);

        WhereMatches::make('unsigned', [WhereNull::make('artist')])->build()->matches($value);
    }

    #[Test]
    public function itTakesOneValueAndIsNeverPresenceTriggered(): void
    {
        $filter = WhereMatches::make('unsigned', [WhereNull::make('artist')])->build();

        self::assertFalse($filter->isPresenceTriggered());
        self::assertTrue(FilterDirective::takesSingleValue($filter));
    }

    #[Test]
    public function aDefaultSurvivesResolutionAndCanBeDropped(): void
    {
        $filter = WhereMatches::make('behind', [WhereColumn::make('revision', '<', 'publishedRevision')->through('album')])
            ->default(false)
            ->describedAs('Tracks behind their album.')
            ->build();
        self::assertTrue($filter->hasDefault());
        self::assertFalse($filter->defaultValue());

        $resolved = $this->resolve($filter);
        self::assertInstanceOf(WhereMatches::class, $resolved);
        self::assertFalse($resolved->defaultValue());
        self::assertSame('Tracks behind their album.', $resolved->description);
        $child = $resolved->children[0];
        self::assertInstanceOf(WhereColumn::class, $child);
        self::assertSame('published_revision', $child->resolvedThrough()?->leafColumn());

        $dropped = $filter->withoutDefault();
        self::assertFalse($dropped->hasDefault());
        self::assertSame($filter->children, $dropped->children);
    }

    #[Test]
    public function aColumnComparisonTakesEachOperator(): void
    {
        self::assertSame([2], $this->ids(WhereColumn::make('revision', '<>', 'publishedRevision'), ''));
        self::assertSame([2], $this->ids(WhereColumn::make('revision', '!=', 'publishedRevision'), ''));
        self::assertSame([1, 3], $this->ids(WhereColumn::make('revision', '=', 'publishedRevision'), ''));
        self::assertSame([2], $this->ids(WhereColumn::make('revision', '>', 'publishedRevision'), ''));
        self::assertSame([1, 2, 3], $this->ids(WhereColumn::make('revision', '>=', 'publishedRevision'), ''));
        self::assertSame([], $this->ids(WhereColumn::make('revision', '<', 'publishedRevision'), ''));
        self::assertSame([1, 3], $this->ids(WhereColumn::make('revision', '<=', 'publishedRevision'), ''));
    }

    #[Test]
    public function aColumnComparisonIsPresenceTriggeredAndKeyedByItsColumn(): void
    {
        $filter = WhereColumn::make('revision', '!=', 'publishedRevision');

        self::assertSame('revision', $filter->key());
        self::assertSame('<>', $filter->operator);
        self::assertTrue($filter->isPresenceTriggered());
        self::assertSame([], $filter->constraints());
        self::assertSame('changed', WhereColumn::make('revision', '<>', 'publishedRevision', 'changed')->key());
    }

    #[Test]
    public function anUnknownOperatorIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('WhereColumn filter "revision" compares with the operator "like"');

        WhereColumn::make('revision', 'like', 'publishedRevision');
    }

    #[Test]
    public function throughAToOneTheSecondColumnIsTheReachedRows(): void
    {
        $filter = $this->resolve(WhereColumn::make('revision', '<', 'publishedRevision')->through('album'));

        // Track 3's album is ahead of it; track 4 has no album, so it never matches.
        self::assertSame([3], $this->ids($filter, ''));

        $hidden = (new ArrayFilterHandler())->withRowAdmission(static fn(string $path, array $rows): array => []);
        self::assertSame([], $hidden->apply($filter, self::tracks(), ''));
    }

    #[Test]
    public function throughAToManyIsRefusedWhenResolved(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('crosses a to-many relation or a pivot');

        $this->resolve(WhereColumn::make('revision', '<', 'publishedRevision')->through('remixes'));
    }

    #[Test]
    public function anUnresolvedPathIsRefusedInMemory(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has not been resolved');

        (new ArrayFilterHandler())->apply(WhereColumn::make('revision', '<', 'publishedRevision')->through('album'), self::tracks(), '');
    }

    #[Test]
    public function aColumnComparisonThroughAToOneReachesThatHopForTheGate(): void
    {
        $types = self::types();
        $access = new ThroughReadAccess(new ThroughPathResolver(static fn(string $type): ?array => $types[$type] ?? null));
        $column = WhereColumn::make('revision', '<', 'publishedRevision')->through('album');

        foreach ([$column, WhereMatches::make('behind', [$column])->build()] as $filter) {
            $hops = $access->hopsOf($filter, $types['tracks'], 'tracks');
            self::assertCount(1, $hops);
            self::assertSame('album', $hops[0]->relation->name());
            self::assertSame('tracks', $hops[0]->parentType);
            self::assertCount(1, $access->hopsOfRequested($filter, 'true', $types['tracks'], 'tracks'));
        }

        self::assertSame([], $access->hopsOf(WhereColumn::make('revision', '<', 'publishedRevision'), $types['tracks'], 'tracks'));
    }

    #[Test]
    public function aColumnComparisonComparesWithoutTypeJuggling(): void
    {
        $equal = WhereColumn::make('a', '=', 'b');
        $less = WhereColumn::make('a', '<', 'b');
        $differs = WhereColumn::make('a', '<>', 'b');

        self::assertFalse($equal->compares('01', '1'));
        self::assertTrue($differs->compares('01', '1'));
        self::assertTrue($less->compares('10', '9'));
        self::assertTrue($less->compares(9, 10));
        self::assertTrue($equal->compares(2, 2.0));
        self::assertTrue($equal->compares('1', 1));
        self::assertFalse($differs->compares('1', 1));
        self::assertTrue($less->compares('1', 2));
        self::assertTrue($less->compares(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-02')));
        self::assertTrue($equal->compares(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'), new \DateTimeImmutable('2026-01-01T01:00:00+01:00')));
        self::assertFalse($equal->compares(null, null));
        self::assertFalse($differs->compares(null, 1));
    }

    #[Test]
    public function aNumberComparesNumericallyWithANumericString(): void
    {
        $equal = WhereColumn::make('a', '=', 'b');
        $differs = WhereColumn::make('a', '<>', 'b');
        $greater = WhereColumn::make('a', '>', 'b');

        foreach ([[1, '1'], ['1', 1], [1.5, '1.50'], [10, '10'], ['01', 1]] as [$left, $right]) {
            self::assertTrue($equal->compares($left, $right));
            self::assertFalse($differs->compares($left, $right));
        }
        self::assertTrue($greater->compares(10, '9'));
        self::assertTrue($differs->compares(1, 'one'));
        self::assertFalse($equal->compares(1, 'one'));
        // Two strings still compare byte by byte.
        self::assertFalse($equal->compares('01', '1'));
        self::assertFalse($equal->compares(null, '1'));
        self::assertFalse($differs->compares(1, null));
    }

    #[Test]
    public function twoRelatedObjectsCompareByTheirIdentity(): void
    {
        $types = [
            'tracks' => [
                Id::make()->numeric()->build(),
                BelongsTo::make('author', 'people')->build(),
                BelongsTo::make('editor', 'people')->build(),
            ],
            'people' => [Id::make('identifier')->build()],
        ];
        $resolver = new ThroughPathResolver(static fn(string $type): ?array => $types[$type] ?? null);
        $ann = (object) ['id' => 1, 'identifier' => 'p-1'];
        $annAgain = (object) ['id' => 1, 'identifier' => 'p-1'];
        $bob = (object) ['id' => 2, 'identifier' => 'p-2'];
        $tracks = [
            (object) ['id' => 1, 'author' => $ann, 'editor' => $ann],
            (object) ['id' => 2, 'author' => $ann, 'editor' => $annAgain],
            (object) ['id' => 3, 'author' => $ann, 'editor' => $bob],
            (object) ['id' => 4, 'author' => $ann, 'editor' => null],
        ];
        $ids = static fn(array $kept): array => \array_map(static fn(mixed $track): int => \is_object($track) && \is_int($track->id ?? null) ? $track->id : 0, $kept);

        $same = $resolver->resolve(WhereColumn::make('author', '=', 'editor'), $types['tracks']);
        self::assertInstanceOf(WhereColumn::class, $same);
        self::assertSame($types['people'][0], $same->columnRelated);
        self::assertSame([1, 2], $ids((new ArrayFilterHandler())->apply($same, $tracks, '')));

        $different = $resolver->resolve(WhereColumn::make('author', '<>', 'editor'), $types['tracks']);
        self::assertSame([3], $ids((new ArrayFilterHandler())->apply($different, $tracks, '')));

        // Unresolved, two objects are equal only when they are the same object.
        self::assertSame([1], $ids((new ArrayFilterHandler())->apply(WhereColumn::make('author', '=', 'editor'), $tracks, '')));
    }

    #[Test]
    public function aToggleInsideAGroupNamesTheKeyTheValueWasSentUnder(): void
    {
        $group = WhereAll::make('search', Where::make('title'), WhereMatches::make('unsigned', [WhereNull::make('artist')]))->build();

        try {
            (new ArrayFilterHandler())->apply($group, self::tracks(), 'Airbag');
            self::fail('Expected FilterValueInvalid.');
        } catch (FilterValueInvalid $e) {
            self::assertSame(['parameter' => 'filter[search]'], $e->getErrors()[0]->source?->transform());
        }
    }

    #[Test]
    public function theDocumentShowsAToggleAsOneBooleanWithItsDefault(): void
    {
        $parameters = $this->parameters(
            WhereMatches::make('unsigned', [WhereNull::make('artist')])->default(true)->build(),
            WhereColumn::make('revision', '<>', 'publishedRevision', 'changed'),
        );

        self::assertSame(['type' => 'boolean', 'default' => true], $parameters['filter[unsigned]']['schema']);
        self::assertArrayNotHasKey('example', $parameters['filter[unsigned]']);
        self::assertSame(['type' => 'string'], $parameters['filter[changed]']['schema']);
        self::assertSame('true', $parameters['filter[changed]']['example']);
    }

    /**
     * @return list<int>
     */
    private function ids(FilterInterface $filter, mixed $value): array
    {
        $kept = (new ArrayFilterHandler())->apply($this->resolve($filter), self::tracks(), $value);

        return \array_map(static fn(mixed $track): int => \is_object($track) && \is_int($track->id ?? null) ? $track->id : 0, $kept);
    }

    private function resolve(FilterInterface $filter): FilterInterface
    {
        $types = self::types();

        return (new ThroughPathResolver(static fn(string $type): ?array => $types[$type] ?? null))->resolve($filter, $types['tracks']);
    }

    /**
     * @return list<object{id: int}>
     */
    private static function tracks(): array
    {
        $current = (object) ['id' => 10, 'published_revision' => 2];
        $ahead = (object) ['id' => 11, 'published_revision' => 5];

        return [
            (object) ['id' => 1, 'revision' => 2, 'publishedRevision' => 2, 'artist' => 'a', 'label' => null, 'album' => $current, 'remixes' => []],
            (object) ['id' => 2, 'revision' => 3, 'publishedRevision' => 2, 'artist' => null, 'label' => null, 'album' => $current, 'remixes' => []],
            (object) ['id' => 3, 'revision' => 4, 'publishedRevision' => 4, 'artist' => null, 'label' => null, 'album' => $ahead, 'remixes' => []],
            (object) ['id' => 4, 'revision' => 1, 'publishedRevision' => null, 'artist' => null, 'label' => 'l', 'album' => null, 'remixes' => []],
        ];
    }

    /**
     * @return array<string, list<\haddowg\JsonApi\Resource\Field\FieldInterface>>
     */
    private static function types(): array
    {
        return [
            'tracks' => [
                Id::make()->numeric()->build(),
                Integer::make('revision')->build(),
                Integer::make('publishedRevision')->build(),
                Str::make('title')->build(),
                BelongsTo::make('album', 'albums')->build(),
                BelongsTo::make('label', 'labels')->build(),
                HasMany::make('remixes', 'tracks')->build(),
            ],
            'albums' => [
                Id::make()->numeric()->build(),
                Integer::make('publishedRevision')->storedAs('published_revision')->build(),
            ],
            'labels' => [Id::make()->build()],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function parameters(FilterInterface ...$filters): array
    {
        $types = self::types();
        $server = new FakeServerMetadata(
            title: 'Tracks',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'tracks', fields: $types['tracks'], filters: \array_values($filters)),
                FakeTypeMetadata::resource(type: 'albums', fields: $types['albums']),
                FakeTypeMetadata::resource(type: 'labels', fields: $types['labels']),
            ],
        );
        $document = (new OpenApiProjector())->project($server)->toArray();

        $paths = $document['paths'] ?? null;
        self::assertIsArray($paths);
        $item = $paths['/tracks'] ?? null;
        self::assertIsArray($item);
        $operation = $item['get'] ?? null;
        self::assertIsArray($operation);
        $parameters = $operation['parameters'] ?? null;
        self::assertIsArray($parameters);

        $found = [];
        foreach ($parameters as $parameter) {
            self::assertIsArray($parameter);
            $name = $parameter['name'] ?? null;
            if (\is_string($name) && \str_starts_with($name, 'filter[')) {
                $found[$name] = $parameter;
            }
        }

        return $found;
    }
}
