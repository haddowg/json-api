<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Exception\InclusionDepthExceeded;
use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Exception\InclusionUnrecognized;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Transformer\IncludePathGuard;
use haddowg\JsonApi\Transformer\ResourceTransformer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A nested include below a polymorphic relation whose types only partly declare it.
 * The answer depends on the types the relation could hold, never on the types a page
 * happens to hold: an object of a type lacking the name renders without it.
 */
#[CoversClass(IncludePathGuard::class)]
#[CoversClass(ResourceTransformer::class)]
final class PolymorphicNestedIncludeTest extends TestCase
{
    #[Test]
    public function aMorphToRendersEachSubjectWithWhatItsTypeDeclares(): void
    {
        $body = $this->ok('/entries', 'subject.import', self::entries());

        self::assertSame(['imports:7', 'imports:8', 'versions:1', 'versions:2'], self::includedKeys($body));
        $version = self::includedOne($body, 'versions', '1');
        self::assertSame(['type' => 'imports', 'id' => '7'], self::linkage($version, 'import'));
        $import = self::includedOne($body, 'imports', '8');
        self::assertNotContains('import', self::relationshipNames($import));
    }

    #[Test]
    public function aPageHoldingOnlyTheLackingTypeAnswersTheSame(): void
    {
        $body = $this->ok('/entries', 'subject.import', [self::entry('1', self::import('8'))]);

        self::assertSame(['imports:8'], self::includedKeys($body));
    }

    #[Test]
    public function aNameNoTypeOfTheUnionDeclaresIsStillUnrecognized(): void
    {
        $this->assertUnrecognized('subject.nothing', fn() => $this->get('/entries', 'subject.nothing', self::entries()));
    }

    #[Test]
    public function aNameItsOwnTypeHidesByAPredicateIsStillUnrecognized(): void
    {
        // `imports` declares `archive` but hides it per object, which only the render can
        // judge, so the subject that hides it still fails the request.
        $this->assertUnrecognized('subject.archive', fn() => $this->get('/entries', 'subject.archive', self::entries()));
    }

    #[Test]
    public function aSparseByDefaultRelationIsUnrecognizedUntilTheFieldsetNamesIt(): void
    {
        $this->assertUnrecognized('subject.notes', fn() => $this->get('/entries', 'subject.notes', self::entries()));

        $body = $this->ok('/entries', 'subject.notes', self::entries(), ['versions' => 'notes']);

        self::assertSame(['imports:7', 'imports:8', 'versions:1', 'versions:2'], self::includedKeys($body));
        self::assertSame(['type' => 'imports', 'id' => '7'], self::linkage(self::includedOne($body, 'versions', '1'), 'notes'));
    }

    #[Test]
    public function anIdentifiedMorphToRendersEachTargetWithWhatItsTypeDeclares(): void
    {
        $body = $this->ok('/entries', 'pinned.import', self::entries());

        self::assertSame(['imports:7', 'imports:8', 'versions:1'], self::includedKeys($body));
        self::assertNotContains('import', self::relationshipNames(self::includedOne($body, 'imports', '8')));
    }

    #[Test]
    public function aMorphToManyRendersEachMemberWithWhatItsTypeDeclares(): void
    {
        $body = $this->ok('/entries', 'related.import', self::entries());

        self::assertSame(['imports:7', 'imports:8', 'versions:1', 'versions:2'], self::includedKeys($body));
        self::assertNotContains('import', self::relationshipNames(self::includedOne($body, 'imports', '8')));
    }

    #[Test]
    public function aMixedPrimaryRendersEachMemberWithWhatItsTypeDeclares(): void
    {
        $body = $this->ok('/entries/1/related', 'import', self::entries()[0]->related, related: true);

        self::assertSame(['imports:7'], self::includedKeys($body));
        $data = $body['data'];
        \assert(\is_array($data));
        self::assertSame(['type' => 'imports', 'id' => '7'], self::linkage($data[0], 'import'));
        self::assertNotContains('import', self::relationshipNames($data[1]));
    }

    #[Test]
    public function aMixedPrimaryStillRejectsANameNoTypeDeclares(): void
    {
        $this->assertUnrecognized('nothing', fn() => $this->get('/entries/1/related', 'nothing', self::entries()[0]->related, related: true));
    }

    #[Test]
    public function aMixedToOnePrimaryRendersWithWhatItsTypeDeclares(): void
    {
        $body = $this->ok('/entries/2/subject', 'import', self::import('7'), related: true);

        self::assertSame([], self::includedKeys($body));
        $data = $body['data'];
        \assert(\is_array($data));
        self::assertSame(['imports', '7'], [$data['type'] ?? null, $data['id'] ?? null]);
        self::assertNotContains('import', self::relationshipNames($data));
    }

    #[Test]
    public function aSegmentAnyTypeOfTheUnionForbidsIsRefusedOnAPageHoldingOnlyTheAllowingType(): void
    {
        // Versions let `owner` be included and imports forbid it, so a page of versions
        // alone is refused too.
        $versions = [self::entry('1', new NestedVersion('1', self::import('7')))];

        $this->assertRefused(InclusionNotAllowed::class, 'subject.owner', fn() => $this->get('/entries', 'subject.owner', $versions));
    }

    #[Test]
    public function aMixedPageAppliesEachTypesWhitelistOnlyToThePathsItServes(): void
    {
        // Only imports have `source`, so the versions' whitelist doesn't judge it.
        $body = $this->ok('/entries/1/related', 'source', self::entries()[0]->related, related: true);

        self::assertSame([], self::includedKeys($body));
    }

    #[Test]
    public function aMixedPageAppliesEachTypesExcludedPaths(): void
    {
        $this->assertRefused(InclusionNotAllowed::class, 'origin', fn() => $this->get('/entries/1/related', 'origin', self::entries()[0]->related, related: true));
    }

    #[Test]
    public function aMixedPageTakesTheSmallestDepthCapOfItsTypes(): void
    {
        // Imports cap the depth at one, so a path only versions could follow is refused too.
        $this->assertRefused(InclusionDepthExceeded::class, 'import.source', fn() => $this->get('/entries/1/related', 'import.source', self::entries()[0]->related, related: true));
        $this->assertRefused(InclusionDepthExceeded::class, 'import.source', fn() => $this->get('/entries/1/related', 'import.source', [], related: true));
    }

    #[Test]
    public function aToOneTargetIsHeldToItsOwnTypesSafeguards(): void
    {
        $this->assertRefused(InclusionNotAllowed::class, 'origin', fn() => $this->get('/entries/2/subject', 'origin', self::import('7'), related: true));
        $this->assertRefused(InclusionDepthExceeded::class, 'source.import', fn() => $this->get('/entries/2/subject', 'source.import', self::import('7'), related: true));

        // A version has no depth cap and lists `import.source`.
        $body = $this->ok('/entries/1/subject', 'import.source', new NestedVersion('1', self::import('7')), related: true);
        self::assertSame(['imports:7'], self::includedKeys($body));
    }

    #[Test]
    public function aToOneTargetsWhitelistJudgesOnlyThePathsItsTypeServes(): void
    {
        $version = new NestedVersion('1', self::import('7'));

        // Only imports have `source`, so the versions' whitelist leaves it alone.
        $this->ok('/entries/1/subject', 'source', $version, related: true);

        // Versions declare `archive` but their whitelist leaves it out.
        $this->assertRefused(InclusionNotAllowed::class, 'archive', fn() => $this->get('/entries/1/subject', 'archive', $version, related: true));
    }

    /**
     * @param list<object>|object   $data
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function ok(string $uri, string $include, array|object $data, array $fields = [], bool $related = false): array
    {
        $response = $this->get($uri, $include, $data, $fields, $related);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);

        /** @var array<string, mixed> */
        return \json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<object>|object   $data
     * @param array<string, string> $fields
     */
    private function get(string $uri, string $include, array|object $data, array $fields = [], bool $related = false): \Psr\Http\Message\ResponseInterface
    {
        $psr17 = new Psr17Factory();
        $server = Server::make()
            ->register(NestedEntryResource::class)
            ->register(NestedVersionResource::class)
            ->register(NestedImportResource::class);

        $handler = new class ($data, $related) implements OperationHandlerInterface {
            /**
             * @param list<object>|object $data
             */
            public function __construct(private array|object $data, private bool $related) {}

            public function handle(JsonApiOperationInterface $operation): DataResponse
            {
                $server = $operation->context()->server;
                \assert($server instanceof Server);

                if (!$this->related) {
                    return DataResponse::fromCollection(\is_array($this->data) ? $this->data : [$this->data], $server->serializerFor('entries'));
                }

                $entries = $server->serializerFor('entries');
                \assert($entries instanceof AbstractResource);
                $relation = $entries->relationNamed(\is_array($this->data) ? 'related' : 'subject');
                \assert($relation !== null);
                $serializer = PolymorphicSerializer::forRelation($relation, $server);

                return \is_array($this->data)
                    ? DataResponse::fromCollection($this->data, $serializer)
                    : DataResponse::fromResource($this->data, $serializer);
            }
        };

        $target = $related ? new Target('entries', '1', \is_array($data) ? 'related' : 'subject') : new Target('entries');
        $query = ['include' => $include];
        if ($fields !== []) {
            $query['fields'] = $fields;
        }

        $request = (new ServerRequest('GET', $uri . '?' . \http_build_query($query)))
            ->withQueryParams($query)
            ->withAttribute(Target::class, $target);

        return $server->withPsr17($psr17, $psr17)->withHandler($handler)->handle($request);
    }

    /**
     * @param \Closure(): mixed $request
     */
    private function assertUnrecognized(string $path, \Closure $request): void
    {
        try {
            $request();
            self::fail('Expected INCLUSION_UNRECOGNIZED.');
        } catch (InclusionUnrecognized $e) {
            self::assertSame(\sprintf("Included paths '%s' can't be recognized!", $path), $e->getMessage());
        }
    }

    /**
     * @param class-string<\Throwable> $exception
     * @param \Closure(): mixed        $request
     */
    private function assertRefused(string $exception, string $path, \Closure $request): void
    {
        try {
            $request();
            self::fail(\sprintf('Expected %s for %s.', $exception, $path));
        } catch (InclusionNotAllowed|InclusionDepthExceeded $e) {
            self::assertInstanceOf($exception, $e);
            self::assertStringContainsString("'" . $path . "'", $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private static function includedKeys(array $body): array
    {
        /** @var list<array{type: string, id: string}> $included */
        $included = $body['included'] ?? [];

        $keys = \array_map(static fn(array $resource): string => $resource['type'] . ':' . $resource['id'], $included);
        \sort($keys);

        return $keys;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function includedOne(array $body, string $type, string $id): array
    {
        /** @var list<array{type: string, id: string}&array<string, mixed>> $included */
        $included = $body['included'] ?? [];
        foreach ($included as $resource) {
            if ($resource['type'] === $type && $resource['id'] === $id) {
                return $resource;
            }
        }

        self::fail(\sprintf('%s:%s is not included.', $type, $id));
    }

    private static function linkage(mixed $resource, string $name): mixed
    {
        $relationships = \is_array($resource) ? $resource['relationships'] ?? [] : [];
        $relationship = \is_array($relationships) ? $relationships[$name] ?? null : null;

        return \is_array($relationship) ? $relationship['data'] ?? null : null;
    }

    /**
     * @return list<int|string>
     */
    private static function relationshipNames(mixed $resource): array
    {
        $relationships = \is_array($resource) ? $resource['relationships'] ?? [] : [];

        return \is_array($relationships) ? \array_keys($relationships) : [];
    }

    /**
     * Two entries about versions and two about imports. A version's import is one of
     * the imports.
     *
     * @return list<NestedEntry>
     */
    private static function entries(): array
    {
        $first = self::import('7');
        $second = self::import('8');
        $versionOne = new NestedVersion('1', $first);
        $versionTwo = new NestedVersion('2', $first);

        return [
            self::entry('1', $versionOne, [$versionOne, $second]),
            self::entry('2', $first),
            self::entry('3', $versionTwo, [$second, $versionTwo]),
            self::entry('4', $second),
        ];
    }

    /**
     * @param list<NestedVersion|NestedImport> $related
     */
    private static function entry(string $id, NestedVersion|NestedImport $subject, array $related = []): NestedEntry
    {
        return new NestedEntry($id, $subject, $related);
    }

    private static function import(string $id): NestedImport
    {
        return new NestedImport($id);
    }
}

final class NestedEntry
{
    /**
     * @param list<NestedVersion|NestedImport> $related
     */
    public function __construct(
        public string $id,
        public NestedVersion|NestedImport $subject,
        public array $related,
    ) {}
}

final class NestedVersion
{
    public function __construct(
        public string $id,
        public NestedImport $import,
        public string $name = 'version',
    ) {}
}

final class NestedImport
{
    public function __construct(
        public string $id,
        public string $name = 'import',
    ) {}
}

final class NestedEntryResource extends AbstractResource
{
    public static string $type = 'entries';

    public function fields(): array
    {
        return [
            Id::make(),
            MorphTo::make('subject', ['versions', 'imports']),
            MorphTo::make('pinned', ['versions', 'imports'])
                ->identifiedBy(static fn(mixed $entry): ?array => $entry instanceof NestedEntry && $entry->id !== '3'
                    ? [$entry->subject instanceof NestedVersion ? 'versions' : 'imports', $entry->subject->id]
                    : null)
                ->extractUsing(static fn(mixed $entry): mixed => $entry instanceof NestedEntry ? $entry->subject : null),
            MorphToMany::make('related', ['versions', 'imports']),
        ];
    }
}

final class NestedVersionResource extends AbstractResource
{
    public static string $type = 'versions';

    public function getType(mixed $object): string
    {
        return $object instanceof NestedVersion ? 'versions' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('import', 'imports'),
            BelongsTo::make('archive', 'imports')->extractUsing(static fn(mixed $version): mixed => $version instanceof NestedVersion ? $version->import : null),
            BelongsTo::make('notes', 'imports')->sparseByDefault()->extractUsing(static fn(mixed $version): mixed => $version instanceof NestedVersion ? $version->import : null),
            BelongsTo::make('owner', 'imports')->extractUsing(static fn(mixed $version): mixed => null),
        ];
    }

    public function getAllowedIncludePaths(): array
    {
        return ['import.source', 'owner'];
    }
}

final class NestedImportResource extends AbstractResource
{
    public static string $type = 'imports';

    public function getType(mixed $object): string
    {
        return $object instanceof NestedImport ? 'imports' : 'unknown';
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('archive', 'imports')
                ->hidden(static fn(mixed $import, JsonApiRequestInterface $request): bool => true)
                ->extractUsing(static fn(mixed $import): mixed => null),
            BelongsTo::make('source', 'versions')->extractUsing(static fn(mixed $import): mixed => null),
            BelongsTo::make('origin', 'versions')->extractUsing(static fn(mixed $import): mixed => null),
            BelongsTo::make('owner', 'versions')->cannotBeIncluded()->extractUsing(static fn(mixed $import): mixed => null),
        ];
    }

    public function maxIncludeDepth(): int
    {
        return 1;
    }

    public function getExcludedIncludePaths(): array
    {
        return ['origin'];
    }
}
