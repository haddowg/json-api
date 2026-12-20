<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Atomic\AtomicResult;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\AtomicResultsResponse;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Schema\Link\Link;
use haddowg\JsonApi\Schema\Link\ResourceLinks;
use haddowg\JsonApi\Serializer\AbstractSerializer;
use haddowg\JsonApi\Server\ResourceRegistry;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Testing\SpecCompliance;
use haddowg\JsonApi\Transformer\FetchOneType;
use haddowg\JsonApi\Transformer\ResourceTransformer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A type that serves no fetch-one route ({@see Server::withoutFetchOne()}), such as one
 * that can only be created or only listed, renders no convention `self` link on its
 * resource objects. Its relationship objects keep their links.
 */
#[CoversClass(Server::class)]
#[CoversClass(ResourceRegistry::class)]
#[CoversClass(ResourceTransformer::class)]
#[CoversClass(FetchOneType::class)]
final class FetchOneSelfLinkRenderingTest extends TestCase
{
    private const PARENT_LINKS = [
        'self' => ['href' => 'https://api.test/labels/l1/relationships/parent'],
        'related' => ['href' => 'https://api.test/labels/l1/parent'],
    ];

    #[Test]
    public function aTypeServingFetchOneKeepsItsSelfLink(): void
    {
        $document = $this->fetch(Server::make());

        self::assertSame(['self' => ['href' => 'https://api.test/albums/1']], self::at($document, 'data', 'links'));
        self::assertSame(['self' => ['href' => 'https://api.test/labels/l1']], self::at($document, 'included', '0', 'links'));
    }

    #[Test]
    public function anIncludedResourceOfATypeWithoutFetchOneRendersNoSelf(): void
    {
        $document = $this->fetch(Server::make()->withoutFetchOne('labels'));

        self::assertSame('labels', self::at($document, 'included', '0', 'type'));
        self::assertNull(self::at($document, 'included', '0', 'links'));
        self::assertSame(self::PARENT_LINKS, self::at($document, 'included', '0', 'relationships', 'parent', 'links'), 'its relationship links are not affected');
        self::assertSame(['self' => ['href' => 'https://api.test/albums/1']], self::at($document, 'data', 'links'), 'a type that serves fetch-one keeps its own');
    }

    #[Test]
    public function primaryDataOfATypeWithoutFetchOneRendersNoSelf(): void
    {
        // A create's response, a collection's members and a related document all render the
        // type as primary data.
        $document = $this->fetch(Server::make()->withoutFetchOne('albums'));

        self::assertNull(self::at($document, 'data', 'links'));
        self::assertSame('https://api.test/albums/1?include=label', self::at($document, 'links', 'self', 'href'), 'the document keeps the URL that produced it');
        self::assertNotNull(self::at($document, 'data', 'relationships', 'label', 'links'));
        self::assertSame(['self' => ['href' => 'https://api.test/labels/l1']], self::at($document, 'included', '0', 'links'));
    }

    #[Test]
    public function aSelfLinkTheResourceSuppliesStillRenders(): void
    {
        $document = $this->fetch(Server::make()->withoutFetchOne('labels'), LinkedLabelResource::class);

        self::assertSame(['self' => 'https://labels.example/l1'], self::at($document, 'included', '0', 'links'));
    }

    #[Test]
    public function aTypeThatOptsOutRendersNoSelfThoughItServesFetchOne(): void
    {
        $document = $this->fetch(Server::make(), OptedOutLabelResource::class);

        self::assertNull(self::at($document, 'included', '0', 'links'));
        self::assertSame(self::PARENT_LINKS, self::at($document, 'included', '0', 'relationships', 'parent', 'links'));
    }

    #[Test]
    public function aRelatedOnlyTypeStillRendersNoLinksAtAll(): void
    {
        $document = $this->fetch(Server::make()->withRelatedOnlyTypes('labels'));

        self::assertNull(self::at($document, 'included', '0', 'links'));
        self::assertNull(self::at($document, 'included', '0', 'relationships', 'parent', 'links'));
    }

    #[Test]
    public function aSerializerWithoutAResolverStillLearnsTheTypeServesNoFetchOne(): void
    {
        $psr17 = new Psr17Factory();
        $respond = static fn(Server $server): mixed => \json_decode((string) $server
            ->withBaseUri('https://api.test')
            ->withPsr17($psr17, $psr17)
            ->withHandler(new class implements OperationHandlerInterface {
                public function handle(JsonApiOperationInterface $operation): DataResponse
                {
                    return DataResponse::fromResource((object) ['id' => 'l1', 'name' => 'Island'], new BareLabelSerializer());
                }
            })
            ->handle((new ServerRequest('GET', '/albums/1/label'))->withAttribute(Target::class, new Target('albums', '1', 'label')))
            ->getBody(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['self' => ['href' => 'https://api.test/labels/l1']], self::at($respond(Server::make()), 'data', 'links'));
        self::assertSame('l1', self::at($respond(Server::make()->withoutFetchOne('labels')), 'data', 'id'));
        self::assertNull(self::at($respond(Server::make()->withoutFetchOne('labels')), 'data', 'links'));
    }

    /**
     * Core renders `atomic:results` verbatim from the fragments an executor hands it. An
     * executor renders each operation's response through the server and keeps its `data`
     * and `meta`, so the rule reaches a result the way it reaches any document.
     */
    #[Test]
    public function anAtomicResultOfATypeWithoutFetchOneRendersNoSelf(): void
    {
        $results = $this->atomicResults(Server::make()->withoutFetchOne('labels'));

        self::assertSame('albums', self::at($results, '0', 'data', 'type'));
        self::assertSame(['self' => ['href' => 'https://api.test/albums/1']], self::at($results, '0', 'data', 'links'), 'a type that serves fetch-one keeps its own');
        self::assertSame('labels', self::at($results, '1', 'data', 'type'));
        self::assertNull(self::at($results, '1', 'data', 'links'));
        self::assertSame(self::PARENT_LINKS, self::at($results, '1', 'data', 'relationships', 'parent', 'links'));

        self::assertSame(
            ['self' => ['href' => 'https://api.test/labels/l1']],
            self::at($this->atomicResults(Server::make()), '1', 'data', 'links'),
        );
    }

    #[Test]
    public function theServerSaysWhichTypesServeFetchOne(): void
    {
        $server = Server::make()->withoutFetchOne('labels', 'labels');

        self::assertFalse($server->servesFetchOne('labels'));
        self::assertTrue($server->servesFetchOne('albums'));
        self::assertTrue(Server::make()->servesFetchOne('labels'));
        self::assertTrue($server->withoutFetchOne()->servesFetchOne('labels'));
        self::assertFalse($server->servesFetchOne('labels'), 'the server it was derived from is unchanged');
    }

    /**
     * @param class-string<AbstractResource> $labels
     *
     * @return array<string, mixed>
     */
    private function fetch(Server $server, string $labels = LabelResource::class): array
    {
        $psr17 = new Psr17Factory();
        $handler = new class implements OperationHandlerInterface {
            public function handle(JsonApiOperationInterface $operation): DataResponse
            {
                $parent = (object) ['id' => 'l0', 'name' => 'Parent', 'parent' => null];
                $label = (object) ['id' => 'l1', 'name' => 'Island', 'parent' => $parent];
                $album = (object) ['id' => '1', 'title' => 'Debut', 'label' => $label];

                return DataResponse::fromResource($album, $operation->context()->server->serializerFor('albums'));
            }
        };

        $response = $server
            ->withBaseUri('https://api.test')
            ->register(AlbumResource::class)
            ->register($labels)
            ->withPsr17($psr17, $psr17)
            ->withHandler($handler)
            ->handle((new ServerRequest('GET', '/albums/1?include=label', [], null, '1.1', []))
                ->withQueryParams(['include' => 'label'])
                ->withAttribute(Target::class, new Target('albums', '1')));

        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        SpecCompliance::assert($body);

        $document = \json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * The `atomic:results` of a batch that created an album and a label, each result
     * rendered the way an executor renders it.
     */
    private function atomicResults(Server $server): mixed
    {
        $psr17 = new Psr17Factory();
        $server = $server
            ->withBaseUri('https://api.test')
            ->register(AlbumResource::class)
            ->register(LabelResource::class)
            ->withPsr17($psr17, $psr17);
        $request = new ServerRequest('POST', '/operations');

        $label = (object) ['id' => 'l1', 'name' => 'Island', 'parent' => null];
        $album = (object) ['id' => '1', 'title' => 'Debut', 'label' => $label];
        $results = [];
        foreach (['albums' => $album, 'labels' => $label] as $type => $object) {
            $rendered = \json_decode(
                (string) DataResponse::fromResource($object, $server->serializerFor($type))->toPsrResponse($server, $request)->getBody(),
                true,
                512,
                \JSON_THROW_ON_ERROR,
            );
            self::assertIsArray($rendered);
            $results[] = AtomicResult::fromDocument(['data' => $rendered['data'] ?? null]);
        }

        $body = \json_decode((string) AtomicResultsResponse::fromResults($results)->toPsrResponse($server, $request)->getBody(), true, 512, \JSON_THROW_ON_ERROR);

        return self::at($body, 'atomic:results');
    }

    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}

final class AlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [Id::make(), Str::make('title'), BelongsTo::make('label', 'labels')];
    }
}

class LabelResource extends AbstractResource
{
    public static string $type = 'labels';

    public function fields(): array
    {
        return [Id::make(), Str::make('name'), BelongsTo::make('parent', 'labels')->nullable()];
    }
}

final class LinkedLabelResource extends LabelResource
{
    public function getLinks(mixed $object, JsonApiRequestInterface $request): ResourceLinks
    {
        \assert(\is_object($object) && \property_exists($object, 'id') && \is_string($object->id));

        return new ResourceLinks('', new Link('https://labels.example/' . $object->id));
    }
}

final class OptedOutLabelResource extends LabelResource
{
    public function emitsSelfLink(): bool
    {
        return false;
    }
}

/**
 * Renders labels with no resolver injected, as an adapter's standalone serializer can.
 */
final class BareLabelSerializer extends AbstractSerializer
{
    public function getType(mixed $object): string
    {
        return 'labels';
    }

    public function getId(mixed $object): string
    {
        return \is_object($object) && isset($object->id) && \is_string($object->id) ? $object->id : '';
    }

    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getLinks(mixed $object, JsonApiRequestInterface $request): ?ResourceLinks
    {
        return null;
    }

    public function getAttributes(mixed $object, JsonApiRequestInterface $request): array
    {
        return ['name' => static fn(mixed $label): mixed => \is_object($label) ? ($label->name ?? null) : null];
    }

    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return [];
    }

    public function getRelationships(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }
}
