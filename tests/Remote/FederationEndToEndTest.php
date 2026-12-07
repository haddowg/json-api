<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Middleware\ErrorHandlerMiddleware;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Operation\FetchResourceOperation;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\IncludePushDown;
use haddowg\JsonApi\Remote\InProcessTransport;
use haddowg\JsonApi\Remote\RemoteRelationValidator;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Scope\GrantedScopesProviderInterface;
use haddowg\JsonApi\Scope\OperationScopeResolverInterface;
use haddowg\JsonApi\Scope\ScopeEnforcer;
use haddowg\JsonApi\Scope\ScopeTableBuilder;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use haddowg\JsonApi\Tests\Remote\Fixture\ReadsDocuments;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Two servers in one process: marketing owns `campaigns` and renders crm's `contacts` and
 * `organisations` as remote types, loaded over an {@see InProcessTransport} by a minimal
 * remote provider, with descriptors imported from crm's own document.
 */
#[CoversClass(Server::class)]
#[CoversClass(RemoteSerializer::class)]
#[CoversClass(InProcessTransport::class)]
#[CoversClass(IncludePushDown::class)]
#[CoversClass(ScopeEnforcer::class)]
final class FederationEndToEndTest extends TestCase
{
    use ReadsDocuments;

    private const ALL_SCOPES = 'campaigns:read contacts:list contacts:read organisations:read';

    private CrmHandler $crm;

    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->crm = new CrmHandler();
    }

    #[Test]
    public function aCompoundDocumentCrossesTheBoundaryAndComesBack(): void
    {
        $response = $this->get('/campaigns/1?include=contacts.organisation,contacts.campaign,lead', self::ALL_SCOPES);
        $body = self::decode($response);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([['type' => 'contacts', 'id' => 'c1'], ['type' => 'contacts', 'id' => 'c2']], self::at($body, 'data', 'relationships', 'contacts', 'data'));
        self::assertSame(['type' => 'contacts', 'id' => 'c3'], self::at($body, 'data', 'relationships', 'lead', 'data'));

        $included = [];
        foreach (self::arrayAt($body, 'included') as $resource) {
            $included[\sprintf('%s:%s', self::scalar($resource, 'type'), self::scalar($resource, 'id'))] = $resource;
        }
        \ksort($included);
        // c1's campaign 2 is loaded locally; c2's campaign 1 is the primary resource.
        self::assertSame(['campaigns:2', 'contacts:c1', 'contacts:c2', 'contacts:c3', 'organisations:o1', 'organisations:o2'], \array_keys($included));

        self::assertSame(['name' => 'Ada', 'email' => 'ada@example.com'], self::at($included, 'contacts:c1', 'attributes'));
        self::assertSame(['self' => ['href' => '/contacts/c1']], self::at($included, 'contacts:c1', 'links'), 'the owner\'s links render as given');
        self::assertSame(['type' => 'organisations', 'id' => 'o1'], self::at($included, 'contacts:c1', 'relationships', 'organisation', 'data'));
        self::assertSame(['type' => 'campaigns', 'id' => '2'], self::at($included, 'contacts:c1', 'relationships', 'campaign', 'data'));
        self::assertSame(['name' => 'Spring'], self::at($included, 'campaigns:2', 'attributes'));
        self::assertSame(['href' => '/campaigns/2'], self::at($included, 'campaigns:2', 'links', 'self'), 'a local resource reached back keeps its own self');

        // One read for the to-many by the campaigns targeting the contacts, with the
        // organisation pushed down and the campaign left to the caller, and one by id for
        // the lead.
        self::assertSame([
            ['filter' => ['targetedBy' => '1'], 'include' => 'organisation'],
            ['filter' => ['id' => 'c3']],
        ], \array_map(static fn(array $request): array => $request['query'], $this->crm->requests));
        self::assertSame(['2', '1'], $this->loadedLocally());
    }

    #[Test]
    public function theCallersCredentialsAndTraceContextAreForwarded(): void
    {
        $this->get('/campaigns/1?include=contacts', self::ALL_SCOPES, ['traceparent' => '00-trace-span-01', 'Cookie' => 'session=1']);

        self::assertSame('Bearer caller-token', $this->crm->requests[0]['authorization'] ?? null);
        self::assertSame('00-trace-span-01', $this->crm->requests[0]['traceparent'] ?? null);
        self::assertSame('', $this->crm->requests[0]['cookie'] ?? null, 'only the forwardable headers go along');
    }

    #[Test]
    public function aBoundaryHopTheTokenCannotReadIsRefusedBeforeAnyRemoteRead(): void
    {
        $response = $this->get('/campaigns/1?include=contacts.organisation', 'campaigns:read contacts:read');
        $error = self::arrayAt(self::decode($response), 'errors', 0);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('INSUFFICIENT_SCOPE', self::at($error, 'code'));
        self::assertSame(['requiredScopes' => ['contacts:list'], 'missingScopes' => ['contacts:list'], 'include' => 'contacts'], self::at($error, 'meta'));
        self::assertSame([], $this->transport->sent);
    }

    #[Test]
    public function aHopPastTheBoundaryIsCheckedAgainstTheDescriptorsScopes(): void
    {
        $response = $this->get('/campaigns/1?include=contacts.organisation', 'campaigns:read contacts:list');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('contacts.organisation', self::at(self::decode($response), 'errors', 0, 'meta', 'include'));
        self::assertSame([], $this->transport->sent);
    }

    #[Test]
    public function anIncludePathTheDescriptorDoesNotDeclareIsRefusedBeforeAnyRemoteRead(): void
    {
        $unknown = $this->get('/campaigns/1?include=contacts.bogus', self::ALL_SCOPES);
        $notIncludable = $this->get('/campaigns/1?include=contacts.notes', self::ALL_SCOPES);

        self::assertSame('INCLUSION_UNRECOGNIZED', self::at(self::decode($unknown), 'errors', 0, 'code'));
        self::assertSame('INCLUSION_NOT_ALLOWED', self::at(self::decode($notIncludable), 'errors', 0, 'code'));
        self::assertSame([], $this->transport->sent);
    }

    #[Test]
    public function aSparseFieldsetGoesAlongWithTheRelationsThePathsWalk(): void
    {
        $response = $this->get('/campaigns/1?include=contacts.organisation&fields[contacts]=name', self::ALL_SCOPES);
        $body = self::decode($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('name,organisation', self::at($this->crm->requests, 0, 'query', 'fields', 'contacts'));
        foreach (self::arrayAt($body, 'included') as $resource) {
            if (self::at($resource, 'type') === 'contacts') {
                self::assertSame(['name'], \array_keys(self::arrayAt($resource, 'attributes')));
                self::assertArrayNotHasKey('relationships', self::arrayAt($resource));
            }
        }
    }

    #[Test]
    public function anUnknownRemoteFieldsetMemberIsRefused(): void
    {
        $response = $this->get('/campaigns/1?include=contacts&fields[contacts]=nickname', self::ALL_SCOPES);

        self::assertSame('FIELDSET_MEMBER_UNRECOGNIZED', self::at(self::decode($response), 'errors', 0, 'code'));
    }

    #[Test]
    public function anOwnerThatFailsFailsTheWholeResponse(): void
    {
        $this->crm->fails = true;
        $response = $this->get('/campaigns/1?include=contacts', self::ALL_SCOPES);
        $error = self::arrayAt(self::decode($response), 'errors', 0);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('REMOTE_UNAVAILABLE', self::at($error, 'code'));
        self::assertSame(['parameter' => 'include'], self::at($error, 'source'));
        self::assertSame(['include' => 'contacts'], self::at($error, 'meta'));
    }

    #[Test]
    public function anOwnerRefusingTheCallersCredentialsAnswers401(): void
    {
        $response = $this->get('/campaigns/1?include=contacts', self::ALL_SCOPES, ['Authorization' => '']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('AUTHENTICATION_REQUIRED', self::at(self::decode($response), 'errors', 0, 'code'));
    }

    #[Test]
    public function eachServerValidatesItsRemoteRelations(): void
    {
        RemoteRelationValidator::validateServer($this->marketing());
        RemoteRelationValidator::validateServer($this->crmServer());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "contacts" on type "drafts" relates to the remote type "contacts"');
        RemoteRelationValidator::validateServer($this->marketing()->register(WritableCampaign::class));
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(string $uri, string $scopes, array $headers = []): ResponseInterface
    {
        $parts = \parse_url($uri);
        \parse_str($parts['query'] ?? '', $query);
        $segments = \explode('/', \trim($parts['path'] ?? '', '/'));
        $request = (new ServerRequest('GET', $uri, ['Authorization' => 'Bearer caller-token', 'X-Scopes' => $scopes, ...$headers]))
            ->withQueryParams($query)
            ->withAttribute(Target::class, new Target($segments[0], $segments[1] ?? null));
        if (($headers['Authorization'] ?? null) === '') {
            $request = $request->withoutHeader('Authorization');
        }

        $server = $this->marketing();

        return $server->withMiddleware([new ErrorHandlerMiddleware($server)])->handle($request);
    }

    /**
     * @return list<string>
     */
    private function loadedLocally(): array
    {
        return MarketingProvider::$loadedLocally;
    }

    private function crmServer(): Server
    {
        $psr17 = new Psr17Factory();
        $server = Server::make()
            ->withPsr17($psr17, $psr17)
            ->register(CrmContact::class)
            ->register(CrmOrganisation::class)
            ->withRemoteType(Federation::campaigns())
            ->withHandler($this->crm);

        return $server->withMiddleware([new ErrorHandlerMiddleware($server)]);
    }

    private function marketing(): Server
    {
        $psr17 = new Psr17Factory();
        $this->transport = new RecordingTransport(new InProcessTransport(['crm' => $this->crmServer()], $psr17));
        $descriptors = [];
        foreach (Federation::marketingDescriptors() as $descriptor) {
            $descriptors[$descriptor->type] = $descriptor;
        }
        $provider = new MarketingProvider($this->transport, $descriptors);
        MarketingProvider::$loadedLocally = [];

        $server = Server::make()
            ->withPsr17($psr17, $psr17)
            ->register(MktCampaign::class)
            ->withHandler(new MarketingHandler($provider))
            ->withRemoteTargetLoader($provider)
            ->withScopeEnforcement(new ScopeEnforcer(new HeaderScopes(), new ScopeTableBuilder(Federation::marketing(), new TypeScopes())));
        foreach ($descriptors as $descriptor) {
            $server = $server->withRemoteType($descriptor);
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(ResponseInterface $response): array
    {
        $decoded = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> */
        return $decoded;
    }
}

/**
 * Grants the space-separated scopes of the `X-Scopes` header.
 */
final class HeaderScopes implements GrantedScopesProviderInterface
{
    public function granted(ServerRequestInterface $request): ?array
    {
        return $request->hasHeader('X-Scopes') ? \explode(' ', $request->getHeaderLine('X-Scopes')) : null;
    }
}

/**
 * `<type>:read` for a single read and `<type>:list` for a collection.
 */
final class TypeScopes implements OperationScopeResolverInterface
{
    public function requiredScopes(?TypeMetadataInterface $type, OperationKey $operation): array
    {
        return match ($operation->kind) {
            OperationKind::FetchOne, OperationKind::FetchRelated => [$operation->type . ':read'],
            OperationKind::FetchCollection => [$operation->type . ':list'],
            default => [],
        };
    }
}

final class RecordingTransport implements RemoteTransportInterface
{
    /** @var list<RemoteRequest> */
    public array $sent = [];

    public function __construct(private readonly RemoteTransportInterface $inner) {}

    public function send(array $requests): array
    {
        $this->sent = [...$this->sent, ...$requests];

        return $this->inner->send($requests);
    }
}

/**
 * The marketing server's data provider, as far as the test needs one: remote types read
 * from their owner with the include pushed down, local campaigns from memory.
 */
final class MarketingProvider implements TargetLoaderInterface
{
    /** @var list<string> */
    public static array $loadedLocally = [];

    /**
     * @param array<string, RemoteTypeDescriptor> $descriptors
     */
    public function __construct(
        private readonly RemoteTransportInterface $transport,
        private readonly array $descriptors,
    ) {}

    /**
     * @param array<string, list<string>> $filters
     * @param list<string>                $paths   the include paths below the hop
     *
     * @return list<RemoteResourceObject>
     */
    public function fetch(string $type, array $filters, array $paths, JsonApiRequestInterface $request, ?string $includePath = null): array
    {
        $descriptor = $this->descriptors[$type];
        $pushDown = (new IncludePushDown(fn(string $type): ?RemoteTypeDescriptor => $this->descriptors[$type] ?? null))->split($descriptor, $paths, $request);
        [$document] = $this->transport->send([RemoteRequest::collection($descriptor, $filters, $pushDown, FederationContext::fromRequest($request), includePath: $includePath)]);

        return $document->orFail()->resources();
    }

    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        if (isset($this->descriptors[$type])) {
            $found = [];
            foreach ($this->fetch($type, ['id' => $ids], [], $request) as $resource) {
                $found[$resource->id()] = $resource;
            }

            return $found;
        }

        self::$loadedLocally = [...self::$loadedLocally, ...$ids];
        $found = [];
        foreach ($ids as $id) {
            $campaign = MarketingHandler::find($id);
            if ($campaign !== null) {
                $found[$id] = $campaign;
            }
        }

        return $found;
    }
}

final class MarketingHandler implements OperationHandlerInterface
{
    public const CAMPAIGNS = ['1' => ['Launch', 'c3'], '2' => ['Spring', 'c1']];

    public function __construct(private readonly MarketingProvider $provider) {}

    public static function find(string $id): ?\stdClass
    {
        $campaign = self::CAMPAIGNS[$id] ?? null;
        if ($campaign === null) {
            return null;
        }

        $object = new \stdClass();
        $object->id = $id;
        $object->name = $campaign[0];
        $object->contacts = [];
        $object->lead = RemoteResourceObject::identifier('contacts', $campaign[1]);

        return $object;
    }

    public function handle(JsonApiOperationInterface $operation): DataResponse
    {
        $request = $operation->context()->httpRequest();
        $request = $request === null || $request instanceof JsonApiRequestInterface ? $request : new JsonApiRequest($request);
        if (!$operation instanceof FetchResourceOperation || $request === null) {
            throw new \LogicException('The test serves campaign reads only.');
        }

        $id = (string) $operation->target()->id;
        $campaign = self::find($id) ?? throw new \LogicException('No such campaign.');
        $paths = $request->getIncludePaths();

        $below = self::below($paths, 'contacts');
        if ($below !== null) {
            $campaign->contacts = $this->provider->fetch('contacts', ['targetedBy' => [$id]], $below, $request, 'contacts');
        }
        $below = self::below($paths, 'lead');
        if ($below !== null) {
            $campaign->lead = $this->provider->fetch('contacts', ['id' => [$campaign->lead->id()]], $below, $request, 'lead')[0] ?? null;
        }

        return DataResponse::fromResource($campaign, $operation->context()->server->serializerFor('campaigns'));
    }

    /**
     * The paths below `$relation`, or `null` when no path includes it.
     *
     * @param list<string> $paths
     *
     * @return list<string>|null
     */
    private static function below(array $paths, string $relation): ?array
    {
        $below = null;
        foreach ($paths as $path) {
            if ($path === $relation) {
                $below ??= [];
            } elseif (\str_starts_with($path, $relation . '.')) {
                $below = [...($below ?? []), \substr($path, \strlen($relation) + 1)];
            }
        }

        return $below;
    }
}

final class MktCampaign extends AbstractResource
{
    public static string $type = 'campaigns';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('contacts', 'contacts')->readOnly(),
            BelongsTo::make('lead', 'contacts')->readOnly(),
        ];
    }
}

final class WritableCampaign extends AbstractResource
{
    public static string $type = 'drafts';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('contacts', 'contacts')];
    }
}

/**
 * The crm server's handler: contacts and organisations in memory, read by id or by the
 * campaigns targeting them, for a caller that brings credentials.
 */
final class CrmHandler implements OperationHandlerInterface
{
    /** @var list<array{query: array<mixed>, authorization: string, traceparent: string, cookie: string}> */
    public array $requests = [];

    public bool $fails = false;

    public function handle(JsonApiOperationInterface $operation): DataResponse
    {
        $request = $operation->context()->httpRequest();
        $request = $request === null || $request instanceof JsonApiRequestInterface ? $request : new JsonApiRequest($request);
        if ($request === null || !$operation instanceof FetchResourceOperation) {
            throw new \LogicException('The test serves reads only.');
        }
        $this->requests[] = [
            'query' => $request->getQueryParams(),
            'authorization' => $request->getHeaderLine('Authorization'),
            'traceparent' => $request->getHeaderLine('traceparent'),
            'cookie' => $request->getHeaderLine('Cookie'),
        ];
        if ($this->fails) {
            throw new \RuntimeException('The database is down.');
        }
        if ($request->getHeaderLine('Authorization') === '') {
            throw new AuthenticationRequired();
        }

        $organisations = ['o1' => (object) ['id' => 'o1', 'name' => 'Acme'], 'o2' => (object) ['id' => 'o2', 'name' => 'Globex']];
        $contacts = [];
        foreach ([['c1', 'Ada', 'o1', '2', ['1']], ['c2', 'Bob', 'o2', '1', ['1']], ['c3', 'Cy', 'o2', '1', ['2']]] as [$id, $name, $organisation, $campaign, $targetedBy]) {
            $contacts[$id] = (object) [
                'id' => $id,
                'name' => $name,
                'email' => \strtolower($name) . '@example.com',
                'organisation' => $organisations[$organisation],
                'campaign' => RemoteResourceObject::identifier('campaigns', $campaign),
                'targetedBy' => $targetedBy,
            ];
        }

        $filter = $request->getQueryParams()['filter'] ?? [];
        $filter = \is_array($filter) ? $filter : [];
        $ids = isset($filter['id']) && \is_string($filter['id']) ? \explode(',', $filter['id']) : null;
        $targetedBy = isset($filter['targetedBy']) && \is_string($filter['targetedBy']) ? \explode(',', $filter['targetedBy']) : null;

        $type = $operation->target()->type;
        $rows = $type === 'organisations' ? $organisations : $contacts;
        $rows = \array_values(\array_filter(
            $rows,
            static fn(object $row): bool => ($ids === null || \in_array($row->id, $ids, true))
                && ($targetedBy === null || \array_intersect($targetedBy, $row->targetedBy ?? []) !== []),
        ));

        return DataResponse::fromCollection($rows, $operation->context()->server->serializerFor($type));
    }
}

final class CrmContact extends AbstractResource
{
    public static string $type = 'contacts';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            Str::make('email'),
            BelongsTo::make('organisation', 'organisations'),
            BelongsTo::make('campaign', 'campaigns')->readOnly(),
        ];
    }
}

final class CrmOrganisation extends AbstractResource
{
    public static string $type = 'organisations';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }
}
