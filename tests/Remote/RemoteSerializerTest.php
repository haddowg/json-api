<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Remote\IncludedIndex;
use haddowg\JsonApi\Remote\Internal\RawLink;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Remote\Fixture\ReadsDocuments;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * A remote resource renders as its owner sent it, through the ordinary transformer.
 */
#[CoversClass(RemoteSerializer::class)]
#[CoversClass(RemoteResourceObject::class)]
#[CoversClass(IncludedIndex::class)]
#[CoversClass(RawLink::class)]
final class RemoteSerializerTest extends TestCase
{
    use ReadsDocuments;

    #[Test]
    public function attributesMetaAndLinksRenderAsTheOwnerSentThem(): void
    {
        $document = $this->render(self::articles()[0], '');

        self::assertSame([
            'type' => 'articles',
            'id' => 'a1',
            'meta' => ['revision' => 3],
            'links' => ['self' => 'https://blog.example.com/articles/a1', 'canonical' => ['href' => 'https://blog.example.com/a1', 'meta' => ['lang' => 'en']]],
            'attributes' => ['title' => 'Hello', 'body' => 'World'],
            'relationships' => [
                'author' => ['links' => ['related' => 'https://blog.example.com/articles/a1/author'], 'data' => ['type' => 'people', 'id' => 'p1', 'meta' => ['role' => 'lead']]],
                'tags' => ['data' => [['type' => 'tags', 'id' => 't1'], ['type' => 'tags', 'id' => 't2', 'meta' => ['weight' => 2]]]],
                'editor' => ['data' => null],
                'extra' => ['meta' => ['count' => 1]],
            ],
        ], $document['data'] ?? null);
    }

    #[Test]
    public function localSparseFieldsetsApply(): void
    {
        $document = $this->render(self::articles()[0], '', ['articles' => 'title,author']);

        self::assertSame(['title' => 'Hello'], self::at($document, 'data', 'attributes'));
        self::assertSame(['author'], \array_keys(self::arrayAt($document, 'data', 'relationships')));
    }

    #[Test]
    public function aTargetTheOwnerIncludedComesFromItsResponse(): void
    {
        $loader = new CountingLoader();
        $document = $this->render(self::articles()[0], 'author', loader: $loader);

        self::assertSame([['type' => 'people', 'id' => 'p1', 'attributes' => ['name' => 'Ada']]], $document['included'] ?? null);
        self::assertSame([], $loader->calls);
    }

    #[Test]
    public function aTargetMissingFromTheResponseIsLoadedOncePerResponseRelationAndType(): void
    {
        $loader = new CountingLoader();
        $articles = self::articles();
        $document = $this->renderCollection($articles, 'tags', $loader);

        self::assertSame([['tags', ['t1', 't2', 't3']]], $loader->calls);
        self::assertSame(['t1', 't2', 't3'], \array_column(self::arrayAt($document, 'included'), 'id'));
    }

    #[Test]
    public function aTargetOfALocalTypeIsAlwaysLoaded(): void
    {
        $loader = new CountingLoader();
        $index = new IncludedIndex([
            ['type' => 'articles', 'id' => 'a9', 'relationships' => ['reviewer' => ['data' => ['type' => 'editors', 'id' => 'e1']]]],
            ['type' => 'editors', 'id' => 'e1', 'attributes' => ['name' => 'The owner\'s copy']],
        ]);
        $article = new RemoteResourceObject($index->all()[0], $index);

        $document = $this->render($article, 'reviewer', loader: $loader);

        self::assertSame([['editors', ['e1']]], $loader->calls);
        self::assertSame(['name' => 'Local e1'], self::at($document, 'included', 0, 'attributes'));
    }

    #[Test]
    public function aTargetLoadedAsNoneIsLeftOutOfTheLinkage(): void
    {
        $index = new IncludedIndex([
            ['type' => 'articles', 'id' => 'a9', 'relationships' => [
                'reviewer' => ['data' => ['type' => 'editors', 'id' => 'e1']],
                'tags' => ['data' => [['type' => 'tags', 'id' => 't1'], ['type' => 'tags', 'id' => 't2']]],
            ]],
        ]);
        // A host loaded both targets ahead of rendering, and the caller may read neither e1 nor t2.
        $index->remember('editors', 'e1', null);
        $index->remember('tags', 't2', null);

        $document = $this->render(new RemoteResourceObject($index->all()[0], $index), '');

        self::assertNull(self::at($document, 'data', 'relationships', 'reviewer', 'data'));
        self::assertSame([['type' => 'tags', 'id' => 't1']], self::at($document, 'data', 'relationships', 'tags', 'data'));
    }

    #[Test]
    public function aTargetTheLoaderWithholdsWhileRenderingIsLeftOutOfEveryLinkage(): void
    {
        $index = new IncludedIndex([
            ['type' => 'articles', 'id' => 'a9', 'relationships' => [
                'reviewer' => ['data' => ['type' => 'editors', 'id' => 'e1']],
                'tags' => ['data' => [['type' => 'tags', 'id' => 't1'], ['type' => 'tags', 'id' => 't2']]],
            ]],
            ['type' => 'articles', 'id' => 'a10', 'relationships' => [
                'reviewer' => ['data' => ['type' => 'editors', 'id' => 'e1']],
                'tags' => ['data' => [['type' => 'tags', 'id' => 't1']]],
            ]],
        ]);
        $articles = \array_map(static fn(array $raw): RemoteResourceObject => new RemoteResourceObject($raw, $index), $index->all());

        // Nothing is loaded ahead of rendering; the loader withholds e1 and t1 when asked.
        $document = $this->renderCollection($articles, 'reviewer,tags', new WithholdingLoader(['e1', 't1']));

        foreach ([0, 1] as $position) {
            self::assertNull(self::at($document, 'data', $position, 'relationships', 'reviewer', 'data'));
        }
        self::assertSame([['type' => 'tags', 'id' => 't2']], self::at($document, 'data', 0, 'relationships', 'tags', 'data'));
        self::assertSame([], self::at($document, 'data', 1, 'relationships', 'tags', 'data'));
        self::assertSame([['type' => 'tags', 'id' => 't2']], self::arrayAt($document, 'included'));
    }

    #[Test]
    public function withoutALoaderAMissingTargetRendersAsLinkageOnly(): void
    {
        $document = $this->render(self::articles()[1], 'tags');

        self::assertSame([['type' => 'tags', 'id' => 't3'], ['type' => 'tags', 'id' => 't1']], self::at($document, 'data', 'relationships', 'tags', 'data'));
        self::assertSame([], $document['included'] ?? []);
    }

    #[Test]
    public function aRelationTheOwnerDoesNotLetBeIncludedIsRefused(): void
    {
        $this->expectException(InclusionNotAllowed::class);

        $this->render(self::articles()[0], 'editor');
    }

    #[Test]
    public function itDeclaresTheOwnersFieldNamesAndOptsOutOfAConventionSelf(): void
    {
        $serializer = new RemoteSerializer(self::descriptor());

        self::assertSame(['title', 'body', 'author', 'tags', 'editor', 'reviewer'], $serializer->declaredFieldNames());
        self::assertFalse($serializer->emitsSelfLink());
        self::assertSame(['editor'], $serializer->getNonIncludableRelationships(new JsonApiRequest(new ServerRequest('GET', '/')), null));
        self::assertNull($serializer->maxIncludeDepth());
        self::assertNull($serializer->getAllowedIncludePaths());
        self::assertSame([], $serializer->getExcludedIncludePaths());
        self::assertSame([], $serializer->getDefaultIncludedRelationships(null));
        self::assertSame('', $serializer->getType(new \stdClass()));
        self::assertSame('', $serializer->getId(new \stdClass()));
    }

    #[Test]
    public function anIdentifierRendersOnlyItsTypeAndId(): void
    {
        $document = $this->render(RemoteResourceObject::identifier('articles', 'a7'), '');

        self::assertSame(['type' => 'articles', 'id' => 'a7'], $document['data'] ?? null);
    }

    #[Test]
    public function aRemoteResourceObjectNeedsATypeAndAnId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RemoteResourceObject(['type' => 'articles']);
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function render(RemoteResourceObject $article, string $include, array $fields = [], ?TargetLoaderInterface $loader = null): array
    {
        $server = $this->server($loader);
        $request = new JsonApiRequest((new ServerRequest('GET', '/'))->withQueryParams(\array_filter(['include' => $include, 'fields' => $fields])));

        return self::decode(DataResponse::fromResource($article, $server->serializerFor('articles'))->toPsrResponse($server, $request));
    }

    /**
     * @param list<RemoteResourceObject> $articles
     *
     * @return array<string, mixed>
     */
    private function renderCollection(array $articles, string $include, TargetLoaderInterface $loader): array
    {
        $server = $this->server($loader);
        $request = new JsonApiRequest((new ServerRequest('GET', '/'))->withQueryParams(['include' => $include]));

        return self::decode(DataResponse::fromCollection($articles, $server->serializerFor('articles'))->toPsrResponse($server, $request));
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

    private function server(?TargetLoaderInterface $loader): Server
    {
        $psr17 = new Psr17Factory();

        return Server::make()
            ->withPsr17($psr17, $psr17)
            ->withRemoteType(self::descriptor())
            ->withRemoteType(new RemoteTypeDescriptor('people', 'blog', components: []))
            ->withRemoteType(new RemoteTypeDescriptor('tags', 'blog', components: []))
            ->register(LocalEditor::class)
            ->withRemoteTargetLoader($loader);
    }

    private static function descriptor(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor(
            type: 'articles',
            owner: 'blog',
            relations: [
                new RemoteRelation('author', false, ['people'], true, ['people']),
                new RemoteRelation('tags', true, ['tags'], true, ['tags']),
                new RemoteRelation('editor', false, ['editors'], false, []),
                new RemoteRelation('reviewer', false, ['editors'], true, []),
            ],
            components: ['ArticlesAttributes' => (object) ['properties' => (object) ['title' => (object) ['type' => 'string'], 'body' => (object) ['type' => 'string']]]],
        );
    }

    /**
     * Two articles from one owner response, which included the first one's author.
     *
     * @return list<RemoteResourceObject>
     */
    private static function articles(): array
    {
        $raw = [
            [
                'type' => 'articles',
                'id' => 'a1',
                'attributes' => ['title' => 'Hello', 'body' => 'World'],
                'meta' => ['revision' => 3],
                'links' => ['self' => 'https://blog.example.com/articles/a1', 'canonical' => ['href' => 'https://blog.example.com/a1', 'meta' => ['lang' => 'en']]],
                'relationships' => [
                    'author' => ['links' => ['related' => 'https://blog.example.com/articles/a1/author'], 'data' => ['type' => 'people', 'id' => 'p1', 'meta' => ['role' => 'lead']]],
                    'tags' => ['data' => [['type' => 'tags', 'id' => 't1'], ['type' => 'tags', 'id' => 't2', 'meta' => ['weight' => 2]]]],
                    'editor' => ['data' => null],
                    'extra' => ['meta' => ['count' => 1]],
                ],
            ],
            [
                'type' => 'articles',
                'id' => 'a2',
                'attributes' => ['title' => 'Again'],
                'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => 't3'], ['type' => 'tags', 'id' => 't1']]]],
            ],
        ];
        $index = new IncludedIndex([...$raw, ['type' => 'people', 'id' => 'p1', 'attributes' => ['name' => 'Ada']]]);

        return [new RemoteResourceObject($raw[0], $index), new RemoteResourceObject($raw[1], $index)];
    }
}

final class WithholdingLoader implements TargetLoaderInterface
{
    /**
     * @param list<string> $withheld the ids the caller may not read
     */
    public function __construct(private readonly array $withheld) {}

    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $found = [];
        foreach (\array_diff($ids, $this->withheld) as $id) {
            $found[$id] = $type === 'editors' ? (object) ['id' => $id, 'name' => 'Local ' . $id] : RemoteResourceObject::identifier($type, $id);
        }

        return $found;
    }
}

final class CountingLoader implements TargetLoaderInterface
{
    /** @var list<array{string, list<string>}> */
    public array $calls = [];

    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $this->calls[] = [$type, $ids];
        $found = [];
        foreach ($ids as $id) {
            $found[$id] = $type === 'editors'
                ? (object) ['id' => $id, 'name' => 'Local ' . $id]
                : RemoteResourceObject::identifier($type, $id);
        }

        return $found;
    }
}

final class LocalEditor extends AbstractResource
{
    public static string $type = 'editors';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }

    public function emitsSelfLink(): bool
    {
        return false;
    }
}
