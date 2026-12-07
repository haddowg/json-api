<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\Middleware\ErrorHandlerMiddleware;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A partitioned collection read end to end, served by an in-memory reference data layer:
 * contacts belong to several campaigns, and one request returns the first page of each
 * requested campaign.
 */
#[CoversClass(Server::class)]
#[CoversClass(DataResponse::class)]
final class PartitionedPagesTest extends TestCase
{
    #[Test]
    public function eachRequestedValueGetsItsOwnPageAndAMemberOfSeveralRendersOnce(): void
    {
        $body = $this->get('/pp-contacts?page[partition]=campaign&filter[campaign]=1,3,2&page[size]=2&sort=name');

        // Ada is in campaigns 1 and 3, so she renders once.
        self::assertSame(['c1', 'c2', 'c4'], self::ids($body['data'] ?? null));
        self::assertSame([
            '1' => ['ids' => ['c1', 'c2'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 2, 'total' => 3, 'lastPage' => 2]],
            '3' => ['ids' => ['c1', 'c4'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 2, 'total' => 2, 'lastPage' => 1]],
            '2' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 0, 'total' => 0, 'lastPage' => 0]],
        ], self::dig($body, 'meta', 'partitions'));
        self::assertSame(['self'], \array_keys(self::arr(self::dig($body, 'links'))));
        self::assertArrayNotHasKey('page', self::arr(self::dig($body, 'meta')));
    }

    #[Test]
    public function theSortAppliesWithinEachPartition(): void
    {
        $body = $this->get('/pp-contacts?page[partition]=campaign&filter[campaign]=1&page[size]=3&sort=-name');

        self::assertSame(['c3', 'c2', 'c1'], self::dig($body, 'meta', 'partitions', '1', 'ids'));
    }

    #[Test]
    public function aPageAndOffsetStrategyServesALaterPageOfEveryPartition(): void
    {
        $body = $this->get('/pp-contacts?page[partition]=campaign&filter[campaign]=1,3&page[size]=2&page[number]=2&sort=name');

        self::assertSame(['c3'], self::dig($body, 'meta', 'partitions', '1', 'ids'));
        self::assertSame([], self::dig($body, 'meta', 'partitions', '3', 'ids'));
        self::assertSame(2, self::dig($body, 'meta', 'partitions', '1', 'page', 'currentPage'));
    }

    #[Test]
    public function theProfileIsAppliedWhenTheServerRegistersIt(): void
    {
        $response = $this->send('/pp-contacts?page[partition]=campaign&filter[campaign]=1', profile: true);
        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($body);
        self::assertSame([PartitionedPagesProfile::URI], self::dig($body, 'jsonapi', 'profile'));
        self::assertStringContainsString(PartitionedPagesProfile::URI, $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function aCursorStrategyServesTheFirstPageOfEachPartition(): void
    {
        $response = $this->send('/pp-cursor-contacts?page[partition]=campaign&filter[campaign]=3,1&page[size]=1&sort=name', profile: true, cursorProfile: true);
        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        self::assertSame(['c1'], self::ids($body['data'] ?? null));
        self::assertSame([3, 1], \array_keys(self::arr(self::dig($body, 'meta', 'partitions'))));
        self::assertSame(['ids' => ['c1'], 'page' => ['perPage' => 1, 'from' => 'c1', 'to' => 'c1', 'hasMore' => true]], self::dig($body, 'meta', 'partitions', '3'));
        self::assertSame([CursorPaginationProfile::URI, PartitionedPagesProfile::URI], self::dig($body, 'jsonapi', 'profile'));
    }

    #[Test]
    public function aCursorBesideAPartitionIsRefused(): void
    {
        $this->assertRefused('/pp-cursor-contacts?page[partition]=campaign&filter[campaign]=1&page[after]=abc', 'PAGE_PARTITION_CURSOR_UNSUPPORTED', 'page[after]');
    }

    #[Test]
    public function aKeyTheCollectionDoesNotOfferIsRefused(): void
    {
        $this->assertRefused('/pp-contacts?page[partition]=owner&filter[campaign]=1', 'PAGE_PARTITION_UNRECOGNIZED', 'page[partition]');
    }

    #[Test]
    public function aMissingFilterIsRefused(): void
    {
        $this->assertRefused('/pp-contacts?page[partition]=campaign', 'PAGE_PARTITION_FILTER_MISSING', 'filter[campaign]');
    }

    #[Test]
    public function morePartitionsThanTheServerAllowsAreRefused(): void
    {
        $this->assertRefused('/pp-contacts?page[partition]=campaign&filter[campaign]=1,2,3', 'PAGE_PARTITION_LIMIT_EXCEEDED', 'filter[campaign]', maxPartitions: 2);
        self::assertSame(200, $this->send('/pp-contacts?page[partition]=campaign&filter[campaign]=1,2,1', maxPartitions: 2)->getStatusCode());
    }

    #[Test]
    public function theServerCapsPartitionsAtFiftyByDefault(): void
    {
        self::assertSame(50, Server::make()->maxPagePartitions());
        $this->assertRefused('/pp-contacts?page[partition]=campaign&filter[campaign]=' . \implode(',', \range(1, 51)), 'PAGE_PARTITION_LIMIT_EXCEEDED', 'filter[campaign]');
    }

    #[Test]
    public function aCapBelowOneIsAWiringError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Server::make()->withMaxPagePartitions(0);
    }

    #[Test]
    public function aCollectionThatDoesNotPartitionIgnoresThePartitionAsBefore(): void
    {
        $body = $this->get('/pp-plain-contacts?page[partition]=campaign&page[after]=abc&page[size]=2&sort=name');

        self::assertSame(['c1', 'c2'], self::ids($body['data'] ?? null));
        self::assertArrayNotHasKey('partitions', self::arr(self::dig($body, 'meta')));
        self::assertSame(4, self::dig($body, 'meta', 'page', 'total'));
    }

    #[Test]
    public function aRelationNeverInheritsTheCollectionsPartitionKeys(): void
    {
        $server = Server::make()->register(PpContactResource::class)->register(PpCampaignResource::class);
        $contacts = null;
        foreach ($server->resourceFor('pp-campaigns')->allFields() as $field) {
            if ($field instanceof RelationInterface && $field->name() === 'contacts') {
                $contacts = $field;
            }
        }
        self::assertNotNull($contacts);

        $paginator = $server->relationPaginator($contacts);
        self::assertInstanceOf(PartitionablePaginatorInterface::class, $paginator);
        self::assertSame([], $paginator->partitionKeys());
        self::assertNull($paginator->partitionedWindow(StubJsonApiRequest::create(['page' => ['partition' => 'campaign'], 'filter' => ['campaign' => '1']])));
        self::assertEquals($server->relationPaginator($contacts), $server->linkagePaginator($contacts));
    }

    #[Test]
    public function aRelationsPageParameterNeverAdvertisesPartitions(): void
    {
        $page = PagePaginator::make()->partitionableBy('campaign')->describePageSchema();
        $document = (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(type: 'pp-contacts', fields: [Id::make()->build()], pageSchema: $page, filters: [WhereIn::make('campaign')->acceptsList()->build()]),
                FakeTypeMetadata::resource(
                    type: 'pp-campaigns',
                    fields: [Id::make()->build()],
                    relations: [new FakeRelationMetadata('contacts', ['pp-contacts'], true, pageSchema: $page)],
                ),
            ],
        ))->toArray();

        $paths = self::arr($document['paths'] ?? null);
        $relationReads = 0;
        foreach ($paths as $path => $item) {
            $page = null;
            foreach (self::arr(self::dig($item, 'get', 'parameters')) as $parameter) {
                if (\is_array($parameter) && ($parameter['name'] ?? null) === 'page') {
                    $page = \json_encode($parameter, \JSON_THROW_ON_ERROR);
                }
            }
            if ($page === null) {
                continue;
            }
            if ($path === '/pp-contacts') {
                self::assertStringContainsString('"partitions"', $page);
                continue;
            }
            if (!\str_contains((string) $path, '{')) {
                continue;
            }
            ++$relationReads;
            self::assertStringNotContainsString('partition', $page, (string) $path);
            self::assertStringNotContainsString('page-meta', $page, (string) $path);
        }
        self::assertSame(2, $relationReads);
    }

    #[Test]
    public function aPlainReadIsUnchanged(): void
    {
        $body = $this->get('/pp-contacts?filter[campaign]=1&page[size]=2&sort=name');

        self::assertSame(['c1', 'c2'], self::ids($body['data'] ?? null));
        self::assertArrayNotHasKey('partitions', self::arr(self::dig($body, 'meta')));
        self::assertSame(3, self::dig($body, 'meta', 'page', 'total'));
    }

    private function assertRefused(string $uri, string $code, string $parameter, ?int $maxPartitions = null): void
    {
        $response = $this->send($uri, maxPartitions: $maxPartitions);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());

        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame($code, self::dig($body, 'errors', 0, 'code'));
        self::assertSame($parameter, self::dig($body, 'errors', 0, 'source', 'parameter'));
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri): array
    {
        $response = $this->send($uri);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    private function send(string $uri, bool $profile = false, bool $cursorProfile = false, ?int $maxPartitions = null): \Psr\Http\Message\ResponseInterface
    {
        $psr17 = new Psr17Factory();
        $server = Server::make()
            ->withBaseUri('https://api.example')
            ->register(PpContactResource::class)
            ->register(PpCursorContactResource::class)
            ->register(PpPlainContactResource::class)
            ->withPsr17($psr17, $psr17)
            ->withHandler(new InMemoryContactsHandler());
        if ($profile) {
            $server = $server->withProfile(new PartitionedPagesProfile());
        }
        if ($cursorProfile) {
            $server = $server->withProfile(new CursorPaginationProfile());
        }
        if ($maxPartitions !== null) {
            $server = $server->withMaxPagePartitions($maxPartitions);
        }
        $server = $server->withMiddleware([new ErrorHandlerMiddleware($server)]);

        $path = (string) \parse_url($uri, \PHP_URL_PATH);
        \parse_str((string) \parse_url($uri, \PHP_URL_QUERY), $query);
        $request = (new ServerRequest('GET', 'https://api.example' . $uri))
            ->withQueryParams($query)
            ->withAttribute(Target::class, new Target(\ltrim($path, '/')));

        return $server->handle($request);
    }

    private static function dig(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function ids(mixed $data): array
    {
        self::assertIsArray($data);

        return \array_map(static fn(mixed $resource): mixed => \is_array($resource) ? ($resource['id'] ?? null) : null, \array_values($data));
    }
}

final class PpContactResource extends AbstractResource
{
    public static string $type = 'pp-contacts';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }

    public function filters(): array
    {
        return [WhereIn::make('campaign', 'campaigns')->acceptsList()];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return PagePaginator::make()->withCount()->partitionableBy('campaign');
    }
}

final class PpPlainContactResource extends AbstractResource
{
    public static string $type = 'pp-plain-contacts';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return PagePaginator::make()->withCount();
    }
}

final class PpCampaignResource extends AbstractResource
{
    public static string $type = 'pp-campaigns';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('contacts', 'pp-contacts')];
    }
}

final class PpCursorContactResource extends AbstractResource
{
    public static string $type = 'pp-cursor-contacts';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }

    public function filters(): array
    {
        return [WhereIn::make('campaign', 'campaigns')->acceptsList()];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make()->partitionableBy('campaign');
    }
}

/**
 * The in-memory reference for a partitioned read: per value, the rows whose campaigns hold
 * it, sorted by the request's sort, cut to the strategy's own window.
 */
final class InMemoryContactsHandler implements OperationHandlerInterface
{
    /**
     * @var list<array{id: string, name: string, campaigns: list<string>}>
     */
    private const ROWS = [
        ['id' => 'c1', 'name' => 'Ada', 'campaigns' => ['1', '3']],
        ['id' => 'c2', 'name' => 'Brian', 'campaigns' => ['1']],
        ['id' => 'c3', 'name' => 'Cleo', 'campaigns' => ['1']],
        ['id' => 'c4', 'name' => 'Dev', 'campaigns' => ['3']],
    ];

    public function handle(JsonApiOperationInterface $operation): DataResponse
    {
        $server = $operation->context()->server;
        \assert($server instanceof Server);
        $httpRequest = $operation->context()->httpRequest();
        \assert($httpRequest !== null);
        $request = $httpRequest instanceof JsonApiRequestInterface ? $httpRequest : new JsonApiRequest($httpRequest);

        $type = $operation->target()->type;
        $paginator = $server->resourceFor($type)->pagination($server->defaultPaginator());
        \assert($paginator instanceof PartitionablePaginatorInterface);
        $serializer = $server->serializerFor($type);

        $window = $paginator->partitionedWindow($request);
        if ($window !== null) {
            $partitions = [];
            foreach ($window->values as $value) {
                $partitions[$value] = $this->fetch($this->sorted($request, \array_filter(self::ROWS, static fn(array $row): bool => \in_array($value, $row['campaigns'], true))), $window->window);
            }

            return DataResponse::fromPage($paginator->paginatePartitions($request, new PartitionedCollectionResult($partitions), $serializer->getId(...)), $serializer);
        }

        $campaigns = $request->getFiltering()['campaign'] ?? null;
        $rows = \is_string($campaigns)
            ? \array_filter(self::ROWS, static fn(array $row): bool => \array_intersect(\explode(',', $campaigns), $row['campaigns']) !== [])
            : self::ROWS;
        $result = $this->fetch($this->sorted($request, $rows), $paginator->window($request));

        return DataResponse::fromPage($paginator->paginate($request, $result->items, $result->total ?? 0), $serializer);
    }

    /**
     * @param list<object> $rows
     *
     * @return CollectionResult<object>
     */
    private function fetch(array $rows, \haddowg\JsonApi\Pagination\WindowInterface $window): CollectionResult
    {
        if ($window instanceof CursorWindow) {
            $page = \array_slice($rows, 0, $window->limit);
            $last = \end($page);

            return new CursorCollectionResult($page, cursorAfter: $last === false ? null : 'after-' . ($last->id ?? ''), hasMore: \count($rows) > $window->limit);
        }

        \assert($window instanceof OffsetWindow);

        return new CollectionResult(\array_slice($rows, $window->offset, $window->limit), total: \count($rows), windowed: true, hasMore: $window->offset + $window->limit < \count($rows));
    }

    /**
     * @param array<array-key, array{id: string, name: string, campaigns: list<string>}> $rows
     *
     * @return list<object>
     */
    private function sorted(JsonApiRequestInterface $request, array $rows): array
    {
        $descending = \in_array('-name', $request->getSorting(), true);
        \usort($rows, static fn(array $a, array $b): int => $descending ? $b['name'] <=> $a['name'] : $a['name'] <=> $b['name']);

        return \array_map(static fn(array $row): object => (object) $row, $rows);
    }
}
