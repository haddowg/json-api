<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Exception\FilterParamUnrecognized;
use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Exception\SortParamUnrecognized;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship as InputToMany;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\FieldState;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\RelationState;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\IdentifierResponse;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToManyRelationship;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A `MorphToMany` declared with `queriedBy()`: its closure runs each query over every
 * filter and sort the relation declares, its pages render with their `meta.pivot`, and
 * its linkage renders only on its own endpoints.
 */
#[CoversClass(MorphToMany::class)]
#[CoversClass(MorphToManyBuilder::class)]
#[CoversClass(LinkRowQuery::class)]
#[CoversClass(ToManyRelationship::class)]
#[CoversClass(RelationSorts::class)]
final class MorphToManyQueriedByTest extends TestCase
{
    private const string CURSOR_REFUSAL = 'MorphToMany relation "options" declares queriedBy() and is paged by a cursor paginator, but its closure only ever receives an offset window. Give the relation an offset paginator with paginate(), such as PagePaginator or OffsetPaginator.';

    protected function setUp(): void
    {
        QueriedTargetResource::$queries = [];
    }

    #[Test]
    public function aParentDocumentRendersTheLinksWithoutDataOrReadingTheClosure(): void
    {
        $body = $this->handle('/targets/1', static fn(object $target, Server $server): DataResponse => DataResponse::fromResource($target, $server->serializerFor('targets')));

        self::assertSame(['links' => [
            'self' => ['href' => '/targets/1/relationships/options'],
            'related' => ['href' => '/targets/1/options'],
        ]], self::at($body, 'data', 'relationships', 'options'));
        self::assertSame([], QueriedTargetResource::$queries);
    }

    #[Test]
    public function theLinkageSeamIsAskedOnlyWhenTheDocumentIsTheRelationshipsOwn(): void
    {
        $seam = new QueriedCountingLinkage();

        $this->handle('/targets/1', static fn(object $target, Server $server): DataResponse => DataResponse::fromResource($target, $server->serializerFor('targets')), seam: $seam);
        self::assertSame(0, $seam->calls);

        $body = $this->handle(
            '/targets/1/relationships/options',
            static fn(object $target, Server $server): IdentifierResponse => IdentifierResponse::forRelationship($target, $server->serializerFor('targets'), 'options'),
            seam: $seam,
        );
        self::assertSame(1, $seam->calls);
        self::assertSame([['type' => 'countries', 'id' => 'GB', 'meta' => ['pivot' => ['label' => 'North Wales']]]], $body['data']);
    }

    #[Test]
    public function withoutTheRelatedEndpointOnlyTheRelationshipLinkRenders(): void
    {
        $body = $this->handle('/targets/1', static fn(object $target, Server $server): DataResponse => DataResponse::fromResource($target, $server->serializerFor('targets')), owner: RelatedlessTargetResource::class);

        self::assertSame(['links' => ['self' => ['href' => '/targets/1/relationships/options']]], self::at($body, 'data', 'relationships', 'options'));
    }

    #[Test]
    public function theRelationCannotBeIncluded(): void
    {
        $this->expectException(InclusionNotAllowed::class);

        $this->handle('/targets/1', static fn(object $target, Server $server): DataResponse => DataResponse::fromResource($target, $server->serializerFor('targets')), ['include' => 'options']);
    }

    #[Test]
    public function aSuppliedPageRendersOnTheRelationshipDocumentWithItsPivot(): void
    {
        $relation = self::relation();
        $query = LinkRowQuery::resolve($relation, ['-label'], ['search' => 'north'], self::request(), new OffsetWindow(0, 2), countable: true);
        $page = $relation->queryMembers(self::target(), $query, self::request());

        $body = $this->handle(
            '/targets/1/relationships/options',
            static fn(object $target, Server $server): IdentifierResponse => IdentifierResponse::forRelationship($target, $server->serializerFor('targets'), 'options'),
            seam: new QueriedPageLinkage(\array_values(\is_array($page->items) ? $page->items : [])),
        );

        self::assertSame(3, $page->total);
        self::assertSame([
            ['type' => 'publishers', 'id' => '7', 'meta' => ['pivot' => ['label' => 'Northwind Media']]],
            ['type' => 'countries', 'id' => 'GB', 'meta' => ['pivot' => ['label' => 'North Wales']]],
        ], $body['data']);
    }

    #[Test]
    public function withoutASuppliedPageTheRelationshipDocumentReadsEveryMemberThroughTheClosure(): void
    {
        $body = $this->handle(
            '/targets/1/relationships/options',
            static fn(object $target, Server $server): IdentifierResponse => IdentifierResponse::forRelationship($target, $server->serializerFor('targets'), 'options'),
        );

        $keys = [];
        foreach (self::at($body, 'data') as $member) {
            self::assertIsArray($member);
            $keys[] = \sprintf('%s:%s', \is_string($member['type'] ?? null) ? $member['type'] : '', \is_string($member['id'] ?? null) ? $member['id'] : '');
        }
        self::assertSame(['publishers:9', 'countries:GB', 'publishers:7', 'publishers:3'], $keys);
        self::assertCount(1, QueriedTargetResource::$queries);
        $query = QueriedTargetResource::$queries[0];
        self::assertNull($query->window);
        self::assertSame([], $query->filters);
        self::assertSame(['label'], \array_map(static fn(SortDirective $sort): string => $sort->sort->key(), $query->sorts), 'the default order reaches the closure');
    }

    #[Test]
    public function everyDeclaredFilterAndSortReachesTheClosureAsDirectives(): void
    {
        $relation = self::relation();
        $query = LinkRowQuery::resolve($relation, ['-label'], ['search' => 'north', 'advertiser' => '42'], self::request());

        self::assertSame(['search', 'advertiser'], \array_map(static fn($directive): string => $directive->key(), $query->filters));
        self::assertSame(['north', '42'], \array_map(static fn($directive): mixed => $directive->value, $query->filters));
        self::assertTrue($query->sorts[0]->descending);
        self::assertNull($query->fields);
        self::assertSame([], $query->tiebreak());

        $page = $relation->queryMembers(self::target(), $query, self::request());

        self::assertSame(['publishers:7', 'publishers:9'], self::keys($page->items));
    }

    #[Test]
    public function theVocabularyIsEveryDeclaredFilterAndSortWithThePivotSorts(): void
    {
        $relation = self::relation();

        self::assertSame(['search', 'advertiser'], \array_map(static fn(FilterInterface $filter): string => $filter->key(), LinkRowQuery::filters($relation)));
        self::assertSame(['label', 'recent'], \array_map(static fn($sort): string => $sort->key(), LinkRowQuery::sorts($relation)));
        self::assertSame(['label', 'recent'], \array_map(static fn($sort): string => $sort->key(), RelationSorts::vocabulary($relation, self::server())));
    }

    #[Test]
    public function anUndeclaredFilterIsRejected(): void
    {
        $this->expectException(FilterParamUnrecognized::class);

        LinkRowQuery::resolve(self::relation(), filter: ['country' => 'GB']);
    }

    #[Test]
    public function anUndeclaredSortIsRejected(): void
    {
        $this->expectException(SortParamUnrecognized::class);

        LinkRowQuery::resolve(self::relation(), ['name']);
    }

    #[Test]
    public function aCountFreePageSaysWhetherMoreFollow(): void
    {
        $relation = self::relation();
        $page = $relation->queryMembers(self::target(), LinkRowQuery::resolve($relation, window: new OffsetWindow(0, 2)), self::request());

        self::assertNull($page->total);
        self::assertTrue($page->windowed);
        self::assertTrue($page->hasMore);
        self::assertSame(['publishers:9', 'countries:GB'], self::keys($page->items));
    }

    #[Test]
    public function countMembersAsksTheClosureForACountedEmptyPage(): void
    {
        self::assertSame(4, self::relation()->countMembers(self::target(), self::request()));

        $query = QueriedTargetResource::$queries[0];
        self::assertTrue($query->countable);
        self::assertInstanceOf(OffsetWindow::class, $query->window);
        self::assertSame(0, $query->window->limit);
    }

    #[Test]
    public function theCurrentMembersAreEveryMemberInTheDefaultOrder(): void
    {
        self::assertSame(
            [['publishers', 9], ['countries', 'GB'], ['publishers', 7], ['publishers', 3]],
            self::relation()->storedIdentifierList(self::target(), self::request()),
        );
    }

    #[Test]
    public function aWriteRunsFillUsing(): void
    {
        $relation = self::relation();
        $target = self::target();

        $relation->hydrateRelationship($target, new InputToMany([new ResourceIdentifier('publishers', '3')]));

        self::assertSame(['publishers:3'], $target->written);
    }

    #[Test]
    public function itIsNeverIncludableNorLoadAwareAndServedWithoutAnInMemoryNotice(): void
    {
        $relation = self::relation();

        self::assertTrue($relation->isQueried());
        self::assertTrue($relation->storesIdentifiers());
        self::assertFalse($relation->isIncludable());
        self::assertTrue($relation->emitsDataOnlyWhenLoaded());
        self::assertNull(LinkRowQuery::inMemoryNotice($relation));
    }

    /**
     * @param \Closure(): mixed $returns
     */
    #[Test]
    #[DataProvider('malformedPages')]
    public function aMalformedPageIsALogicException(\Closure $returns, string $message): void
    {
        $relation = new MorphToMany(
            new FieldState('options', null),
            new RelationState(['publishers']),
            pivotFields: ['label' => Str::make('label')->build()],
            queriedBy: static fn(): mixed => $returns(),
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $relation->queryMembers(new \stdClass(), new LinkRowQuery(window: new OffsetWindow(0, 1), countable: true), self::request());
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function malformedPages(): iterable
    {
        yield 'not a result' => [static fn(): array => [], 'returned array; it must return a ' . CollectionResult::class];
        yield 'not a member' => [static fn(): CollectionResult => new CollectionResult([new \stdClass()], 1, true), 'returned a page holding stdClass'];
        yield 'undeclared type' => [static fn(): CollectionResult => new CollectionResult([IdentifiedMember::of(['countries', 'GB'], row: [])], 1, true), 'identified a member of type "countries"'];
        yield 'no row' => [static fn(): CollectionResult => new CollectionResult([IdentifiedMember::of(['publishers', 1])], 1, true), 'must carry the link row'];
        yield 'no total' => [static fn(): CollectionResult => new CollectionResult([], null, true), 'returned no total for a counted page'];
    }

    #[Test]
    public function aRelationNotQueriedHasNoClosureToQuery(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('was not declared with queriedBy()');

        MorphToMany::make('options', ['publishers'])->identifiedBy(static fn(): array => [])->build()
            ->queryMembers(new \stdClass(), new LinkRowQuery(), self::request());
    }

    #[Test]
    public function aDefaultSortMayNameADeclaredSort(): void
    {
        $relation = self::builder()->build();

        self::assertSame('label', $relation->defaultSort()[0]->sort->key());
    }

    #[Test]
    public function aDefaultSortOffTheDeclaredSortsFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares a defaultSort() on "name"');

        self::builder()->defaultSort(new SortDirective(SortByField::make('name'), false))->build();
    }

    /**
     * @param \Closure(MorphToManyBuilder): MorphToManyBuilder $declare
     */
    #[Test]
    #[DataProvider('conflicts')]
    public function aConflictingDeclarationFailsTheBuild(\Closure $declare, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MorphToMany relation "options" declares queriedBy() and ' . $message);

        $declare(self::builder())->build();
    }

    /**
     * @return iterable<string, array{\Closure(MorphToManyBuilder): MorphToManyBuilder, string}>
     */
    public static function conflicts(): iterable
    {
        yield 'identifiedBy' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->identifiedBy(static fn(): array => []), 'identifiedBy()'];
        yield 'identifiedByRows' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->through(\stdClass::class)->identifiedByRows('owner', 'type', 'id'), 'identifiedByRows()'];
        yield 'withData' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->withData(), 'withData()'];
        yield 'conditional inclusion' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->cannotBeIncluded(static fn(): bool => false), 'cannotBeIncluded() with a predicate'];
        yield 'withoutLinks' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->withoutLinks(), 'withoutLinks()'];
        yield 'no endpoint' => [static fn(MorphToManyBuilder $builder): MorphToManyBuilder => $builder->withoutRelatedEndpoint()->withoutRelationshipEndpoint(), 'neither a relationship nor a related endpoint'];
    }

    #[Test]
    public function itsOwnCursorPaginatorFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::CURSOR_REFUSAL);

        self::builder()->paginate(CursorPaginator::make())->build();
    }

    #[Test]
    public function aMenuOfferingACursorFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::CURSOR_REFUSAL);

        self::builder()->paginate(MultiPaginator::make(PagePaginator::make(), CursorPaginator::make()))->build();
    }

    #[Test]
    public function theServersCursorPaginatorFailsWarmUp(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::CURSOR_REFUSAL);

        LinkRowQuery::assertOffsetPaginated(self::relation(), CursorPaginator::make());
    }

    #[Test]
    public function anOffsetPaginatorPassesWarmUpWhateverTheServerFallsBackTo(): void
    {
        LinkRowQuery::assertOffsetPaginated(self::relation(), PagePaginator::make());
        LinkRowQuery::assertOffsetPaginated(self::relation());
        LinkRowQuery::assertOffsetPaginated(self::builder()->paginate(PagePaginator::make())->build(), CursorPaginator::make());
        LinkRowQuery::assertOffsetPaginated(self::builder()->withoutPagination()->build(), CursorPaginator::make());
        LinkRowQuery::assertOffsetPaginated(MorphToMany::make('options', ['publishers'])->identifiedBy(static fn(): array => [])->build(), CursorPaginator::make());
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aCursorWindowNeverReachesTheClosure(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::CURSOR_REFUSAL);

        self::relation()->queryMembers(self::target(), new LinkRowQuery(window: new CursorWindow(10)), self::request());
    }

    #[Test]
    public function anUnconditionalCannotBeIncludedIsAllowed(): void
    {
        self::assertFalse(self::builder()->cannotBeIncluded()->build()->isIncludable());
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function at(array $data, string ...$keys): array
    {
        $value = $data;
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param iterable<mixed> $members
     *
     * @return list<string>
     */
    private static function keys(iterable $members): array
    {
        $keys = [];
        foreach ($members as $member) {
            self::assertInstanceOf(IdentifiedMember::class, $member);
            $keys[] = $member->type . ':' . $member->id;
        }

        return $keys;
    }

    private static function builder(): MorphToManyBuilder
    {
        return QueriedTargetResource::options();
    }

    private static function relation(): MorphToMany
    {
        $relation = (new QueriedTargetResource())->relationNamedIncludingHidden('options');
        self::assertInstanceOf(MorphToMany::class, $relation);

        return $relation;
    }

    private static function request(): JsonApiRequestInterface
    {
        return new JsonApiRequest(new ServerRequest('GET', '/targets/1'));
    }

    private static function target(): QueriedTarget
    {
        return new QueriedTarget('1');
    }

    /**
     * @param class-string<AbstractResource> $owner
     */
    private static function server(string $owner = QueriedTargetResource::class): Server
    {
        return Server::make()
            ->register($owner)
            ->register(QueriedPublisherResource::class)
            ->register(QueriedCountryResource::class);
    }

    /**
     * @param \Closure(object, Server): (DataResponse|IdentifierResponse) $respond
     * @param array<string, string>                                       $query
     * @param class-string<AbstractResource>                              $owner
     *
     * @return array<string, mixed>
     */
    private function handle(string $uri, \Closure $respond, array $query = [], ?RelationshipLinkageInterface $seam = null, string $owner = QueriedTargetResource::class): array
    {
        $psr17 = new Psr17Factory();
        $target = self::target();
        $handler = new class ($target, $respond) implements OperationHandlerInterface {
            /**
             * @param \Closure(object, Server): (DataResponse|IdentifierResponse) $respond
             */
            public function __construct(private object $target, private \Closure $respond) {}

            public function handle(JsonApiOperationInterface $operation): DataResponse|IdentifierResponse
            {
                $server = $operation->context()->server;
                \assert($server instanceof Server);

                return ($this->respond)($this->target, $server);
            }
        };

        $operationTarget = \str_contains($uri, '/relationships/')
            ? new Target('targets', '1', \explode('/relationships/', $uri)[1], true)
            : new Target('targets', '1');
        $request = (new ServerRequest('GET', $query === [] ? $uri : $uri . '?' . \http_build_query($query)))
            ->withAttribute(Target::class, $operationTarget)
            ->withQueryParams($query);

        $response = self::server($owner)->withRelationshipLinkage($seam)->withPsr17($psr17, $psr17)->withHandler($handler)->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        /** @var array<string, mixed> $body */
        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }
}

final readonly class QueriedPageLinkage implements RelationshipLinkageInterface
{
    /**
     * @param list<mixed> $members
     */
    public function __construct(private array $members) {}

    public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): RelationshipLinkage
    {
        return new RelationshipLinkage($this->members);
    }
}

final class QueriedCountingLinkage implements RelationshipLinkageInterface
{
    public int $calls = 0;

    public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): RelationshipLinkage
    {
        ++$this->calls;

        return new RelationshipLinkage([IdentifiedMember::of(['countries', 'GB'], row: ['label' => 'North Wales'])]);
    }
}

final class QueriedTarget
{
    /**
     * @var list<string>
     */
    public array $written = [];

    public function __construct(public string $id) {}
}

/**
 * The relation's context filter: it compares no column of an option, so only the
 * closure knows what it means.
 */
final readonly class QueriedAdvertiserFilter implements FilterInterface
{
    public function key(): string
    {
        return 'advertiser';
    }

    public function constraints(): array
    {
        return [];
    }
}

final class QueriedTargetResource extends AbstractResource
{
    public static string $type = 'targets';

    /**
     * @var list<LinkRowQuery>
     */
    public static array $queries = [];

    /**
     * The options a target may hold, as an application's own query would read them.
     *
     * @var list<array{type: string, id: string|int, label: string, advertisers: list<string>}>
     */
    private const array OPTIONS = [
        ['type' => 'publishers', 'id' => 7, 'label' => 'Northwind Media', 'advertisers' => ['42']],
        ['type' => 'publishers', 'id' => 3, 'label' => 'Southern Press', 'advertisers' => []],
        ['type' => 'countries', 'id' => 'GB', 'label' => 'North Wales', 'advertisers' => []],
        ['type' => 'publishers', 'id' => 9, 'label' => 'North', 'advertisers' => ['42']],
    ];

    public function fields(): array
    {
        return [Id::make(), self::options()];
    }

    public static function options(): MorphToManyBuilder
    {
        return MorphToMany::make('options', ['publishers', 'countries'])
            ->queriedBy(self::page(...))
            ->fields(Str::make('label'))
            ->withFilters(Where::make('search'), new QueriedAdvertiserFilter())
            ->withSorts(SortByField::make('recent'))
            ->defaultSort(new SortDirective(SortByField::make('label'), false))
            ->fillUsing(static function (mixed $target, mixed $linkage): mixed {
                if ($target instanceof QueriedTarget && $linkage instanceof InputToMany) {
                    $target->written = \array_map(static fn(ResourceIdentifier $identifier): string => $identifier->type . ':' . $identifier->id, \array_values($linkage->resourceIdentifiers));
                }

                return $target;
            });
    }

    /**
     * @return CollectionResult<IdentifiedMember>
     */
    public static function page(QueriedTarget $target, LinkRowQuery $query): CollectionResult
    {
        self::$queries[] = $query;

        $rows = self::OPTIONS;
        foreach ($query->filters as $directive) {
            $value = \is_scalar($directive->value) ? (string) $directive->value : '';
            $rows = \array_filter($rows, static fn(array $row): bool => match ($directive->key()) {
                'search' => \str_contains(\strtolower($row['label']), \strtolower($value)),
                'advertiser' => \in_array($value, $row['advertisers'], true),
                default => true,
            });
        }

        \usort($rows, static function (array $a, array $b) use ($query): int {
            foreach ($query->sorts as $directive) {
                $order = $directive->sort->key() === 'label' ? \strcmp($a['label'], $b['label']) : 0;
                if ($order !== 0) {
                    return $directive->descending ? -$order : $order;
                }
            }

            return [$a['type'], (string) $a['id']] <=> [$b['type'], (string) $b['id']];
        });

        $members = \array_map(static fn(array $row): IdentifiedMember => IdentifiedMember::of([$row['type'], $row['id']], row: ['label' => $row['label']]), $rows);
        $slice = static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit);

        return (new WindowExecutor())->run($query->window, $query->countable, all: static fn(): array => $members, count: static fn(): int => \count($members), page: $slice, probe: $slice);
    }
}

final class RelatedlessTargetResource extends AbstractResource
{
    public static string $type = 'targets';

    public function fields(): array
    {
        return [Id::make(), QueriedTargetResource::options()->withoutRelatedEndpoint()];
    }
}

final class QueriedPublisherResource extends AbstractResource
{
    public static string $type = 'publishers';

    public function fields(): array
    {
        return [Id::make()];
    }
}

final class QueriedCountryResource extends AbstractResource
{
    public static string $type = 'countries';

    public function fields(): array
    {
        return [Id::make()];
    }
}
