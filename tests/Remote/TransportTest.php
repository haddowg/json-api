<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;
use haddowg\JsonApi\Exception\ResourceNotFound;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\InProcessTransport;
use haddowg\JsonApi\Remote\PushDown;
use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(RemoteRequest::class)]
#[CoversClass(RemoteDocument::class)]
#[CoversClass(FederationContext::class)]
#[CoversClass(InProcessTransport::class)]
#[CoversClass(PushDown::class)]
#[CoversClass(RemoteUnavailable::class)]
#[CoversClass(RemoteContractMismatch::class)]
final class TransportTest extends TestCase
{
    #[Test]
    public function aContextKeepsOnlyTheForwardableHeaders(): void
    {
        $request = new ServerRequest('GET', '/', [
            'Authorization' => 'Bearer t',
            'traceparent' => '00-a-b-01',
            'tracestate' => 'x=1',
            'Accept-Language' => 'fr',
            'Cookie' => 'session=1',
            'X-Api-Key' => 'k',
        ]);

        self::assertSame(['Authorization' => 'Bearer t', 'traceparent' => '00-a-b-01', 'tracestate' => 'x=1', 'Accept-Language' => 'fr'], FederationContext::fromRequest($request)->headers);
        self::assertSame(['Authorization' => 'Bearer t'], FederationContext::of(['authorization' => 'Bearer t', 'Cookie' => 'x'])->headers);
        self::assertSame([], FederationContext::none()->headers);
    }

    #[Test]
    public function aCollectionReadCarriesItsFiltersPushDownAndHeaders(): void
    {
        $request = RemoteRequest::collection(
            self::contacts(),
            ['id' => ['c1', 'c2']],
            new PushDown(['organisation'], [], ['contacts', 'organisations'], ['contacts' => 'name,organisation']),
            FederationContext::of(['Authorization' => 'Bearer t']),
            ['size' => '10'],
            'contacts',
        );

        self::assertSame('crm', $request->owner);
        self::assertSame('/contacts?filter%5Bid%5D=c1%2Cc2&page%5Bsize%5D=10&include=organisation&fields%5Bcontacts%5D=name%2Corganisation', $request->uri());
        self::assertSame(['Authorization' => 'Bearer t'], $request->headers);
        self::assertSame('contacts', $request->includePath);
        self::assertSame('/contacts/a%2Fb', RemoteRequest::one(self::contacts(), 'a/b')->uri());
    }

    #[Test]
    public function aDocumentIndexesItsPrimaryDataAndIncludedResources(): void
    {
        $document = RemoteDocument::fromJson(self::request(), 200, (string) \json_encode([
            'data' => [['type' => 'contacts', 'id' => 'c1'], ['type' => 'contacts', 'id' => 2], 'junk'],
            'included' => [['type' => 'organisations', 'id' => 'o1', 'attributes' => ['name' => 'Acme']]],
        ]));

        self::assertSame(['c1', '2'], \array_map(static fn($resource): string => $resource->id(), $document->resources()));
        self::assertSame($document->index(), $document->resources()[0]->index);
        self::assertSame(['name' => 'Acme'], $document->index()->find('organisations', 'o1')['attributes'] ?? null);
        self::assertSame([], RemoteDocument::fromJson(self::request(), 200, '{"data":null}')->resources());
        self::assertSame(['c1'], \array_map(static fn($resource): string => $resource->id(), RemoteDocument::fromJson(self::request(), 200, '{"data":{"type":"contacts","id":"c1"}}')->resources()));
        self::assertNull(RemoteDocument::fromJson(self::request(), 200, 'not json')->body);
        self::assertNull(RemoteDocument::fromJson(self::request(), 204, '')->body);
    }

    /**
     * @return iterable<string, array{int, class-string<JsonApiExceptionInterface>, int}>
     */
    public static function failures(): iterable
    {
        yield 'no answer' => [0, RemoteUnavailable::class, 502];
        yield 'a server error' => [503, RemoteUnavailable::class, 502];
        yield 'an expired token' => [401, AuthenticationRequired::class, 401];
        yield 'a refused read' => [400, RemoteContractMismatch::class, 502];
        yield 'a missing resource' => [404, RemoteContractMismatch::class, 502];
    }

    /**
     * @param class-string<JsonApiExceptionInterface> $class
     */
    #[Test]
    #[DataProvider('failures')]
    public function aFailedReadFailsClosed(int $status, string $class, int $answered): void
    {
        $document = new RemoteDocument(self::request(), $status, ['errors' => [['code' => 'FILTER_PARAM_UNRECOGNIZED']]]);

        try {
            $document->orFail();
            self::fail('The read should fail.');
        } catch (JsonApiExceptionInterface $exception) {
            self::assertInstanceOf($class, $exception);
            self::assertSame($answered, $exception->getStatusCode());
        }
    }

    #[Test]
    public function aFailureNamesTheIncludePathButNotTheOwner(): void
    {
        $unavailable = new RemoteUnavailable('crm', 'contacts', 503);
        $error = $unavailable->getErrors()[0]->transform();

        self::assertSame('REMOTE_UNAVAILABLE', $error['code'] ?? null);
        self::assertSame(['parameter' => 'include'], $error['source'] ?? null);
        self::assertSame(['include' => 'contacts'], $error['meta'] ?? null);
        self::assertStringNotContainsString('crm', (string) \json_encode($error));
        self::assertSame('The owner "crm" answered 503.', $unavailable->getMessage());

        $mismatch = new RemoteContractMismatch('crm', 400, null, [['code' => 'X']]);
        $error = $mismatch->getErrors()[0]->transform();
        self::assertSame('REMOTE_CONTRACT_MISMATCH', $error['code'] ?? null);
        self::assertArrayNotHasKey('source', $error);
        self::assertSame([['code' => 'X']], $mismatch->ownerErrors);
        self::assertArrayNotHasKey('source', (new RemoteUnavailable('crm'))->getErrors()[0]->transform());
    }

    #[Test]
    public function aSuccessfulDocumentPassesThrough(): void
    {
        $document = new RemoteDocument(self::request(), 200, ['data' => []]);

        self::assertSame($document, $document->orFail());
        self::assertSame([], $document->errors());
    }

    #[Test]
    public function theInProcessTransportRoutesByType(): void
    {
        $owner = new RecordingOwner();
        $transport = new InProcessTransport(['crm' => $owner], new Psr17Factory());

        $documents = $transport->send([
            new RemoteRequest('crm', '/contacts', ['filter[id]' => 'c1', 'include' => 'organisation'], ['Authorization' => 'Bearer t']),
            new RemoteRequest('crm', '/contacts/c1'),
            new RemoteRequest('crm', '/contacts/c1/organisation'),
            new RemoteRequest('crm', '/contacts/c1/relationships/organisation'),
        ]);

        self::assertCount(4, $documents);
        self::assertSame(200, $documents[0]->status);
        self::assertEquals([
            new Target('contacts'),
            new Target('contacts', 'c1'),
            new Target('contacts', 'c1', 'organisation'),
            new Target('contacts', 'c1', 'organisation', true),
        ], \array_map(static fn(ServerRequestInterface $request): mixed => $request->getAttribute(Target::class), $owner->received));
        self::assertSame(['filter' => ['id' => 'c1'], 'include' => 'organisation'], $owner->received[0]->getQueryParams());
        self::assertSame('Bearer t', $owner->received[0]->getHeaderLine('Authorization'));
        self::assertSame('application/vnd.api+json', $owner->received[0]->getHeaderLine('Accept'));
    }

    #[Test]
    public function aDescriptorsReadRoutesByItsTypeWhateverItsPath(): void
    {
        $owner = new RecordingOwner();
        $people = new RemoteTypeDescriptor('contacts', 'crm', collectionPath: '/people', resourcePath: '/people/{id}');

        (new InProcessTransport(['crm' => $owner], new Psr17Factory()))->send([
            RemoteRequest::collection($people, ['id' => ['c1']]),
            RemoteRequest::one($people, 'c1'),
        ]);

        self::assertSame('/people', $owner->received[0]->getUri()->getPath());
        self::assertEquals([new Target('contacts'), new Target('contacts', 'c1')], \array_map(static fn(ServerRequestInterface $request): mixed => $request->getAttribute(Target::class), $owner->received));
    }

    #[Test]
    public function anOwnerThatThrowsAnswersWithAStatus(): void
    {
        $transport = new InProcessTransport(['crm' => new ThrowingOwner(new ResourceNotFound()), 'erp' => new ThrowingOwner(new \RuntimeException('down'))], new Psr17Factory());

        [$crm, $erp] = $transport->send([new RemoteRequest('crm', '/contacts'), new RemoteRequest('erp', '/invoices')]);

        self::assertSame(404, $crm->status);
        self::assertSame(500, $erp->status);
    }

    #[Test]
    public function anUnknownOwnerIsAWiringError(): void
    {
        $this->expectException(\LogicException::class);

        (new InProcessTransport([], new Psr17Factory()))->send([new RemoteRequest('crm', '/contacts')]);
    }

    private static function contacts(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor('contacts', 'crm');
    }

    private static function request(): RemoteRequest
    {
        return new RemoteRequest('crm', '/contacts', includePath: 'contacts');
    }
}

final class RecordingOwner implements RequestHandlerInterface
{
    /** @var list<ServerRequestInterface> */
    public array $received = [];

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->received[] = $request;

        return new Response(200, [], '{"data":[]}');
    }
}

final class ThrowingOwner implements RequestHandlerInterface
{
    public function __construct(private readonly \Throwable $throwable) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw $this->throwable;
    }
}
