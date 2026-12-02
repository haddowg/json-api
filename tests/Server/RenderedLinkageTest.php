<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\RelationFacts;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\RelationAuthorizerInterface;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeRelationMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The relationship objects the projection requires `data` on render it at runtime, even
 * when the load state reports the relation not loaded, and a refused caller gets the
 * relationship left out rather than links without `data`.
 */
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(RelationFacts::class)]
#[CoversClass(Server::class)]
final class RenderedLinkageTest extends TestCase
{
    #[Test]
    public function everyRelationshipTheDocumentRequiresDataOnRendersIt(): void
    {
        $required = $this->required(withheld: false);
        $relationships = $this->render(null);

        self::assertSame(['eager', 'unlinked', 'mentions'], $required);
        foreach (['eager', 'lazy', 'unlinked', 'mentions'] as $name) {
            self::assertArrayHasKey($name, $relationships);
            self::assertSame(\in_array($name, $required, true), \array_key_exists('data', $relationships[$name]), $name);
        }
    }

    #[Test]
    public function aRefusedCallerGetsNoRelationshipTheDocumentStillRequiresDataOn(): void
    {
        $required = $this->required(withheld: true);
        $relationships = $this->render(new RefuseEveryRelation());

        self::assertSame(['unlinked'], $required);
        self::assertArrayNotHasKey('unlinked', $relationships);
        foreach (['eager', 'lazy', 'mentions'] as $name) {
            self::assertArrayHasKey($name, $relationships);
            self::assertArrayNotHasKey('data', $relationships[$name], $name);
        }
    }

    /**
     * @return list<string> the relations whose relationship object requires `data`
     */
    private function required(bool $withheld): array
    {
        $document = (new OpenApiProjector())->project(new FakeServerMetadata(
            title: 'API',
            version: '1.0.0',
            types: [
                FakeTypeMetadata::resource(
                    type: 'rl-articles',
                    fields: (new RlArticleResource())->allFields(),
                    relations: [
                        new FakeRelationMetadata('eager', ['rl-people'], true),
                        new FakeRelationMetadata('lazy', ['rl-people'], true),
                        new FakeRelationMetadata('unlinked', ['rl-people'], true),
                        FakeRelationMetadata::identifiedMorphToMany('mentions', ['rl-people']),
                    ],
                ),
                FakeTypeMetadata::resource(type: 'rl-people', fields: [Id::make()->build(), Str::make('name')->build()]),
            ],
            canWithholdRelationData: static fn(): bool => $withheld,
        ))->toArray();

        $components = $document['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);

        $required = [];
        foreach (['eager', 'lazy', 'unlinked', 'mentions'] as $name) {
            $object = $schemas['RlArticles' . \ucfirst($name) . 'Relationship'] ?? null;
            self::assertIsArray($object);
            if (($object['required'] ?? null) === ['data']) {
                $required[] = $name;
            }
        }

        return $required;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function render(?RelationAuthorizerInterface $authorizer): array
    {
        $psr17 = new Psr17Factory();
        $notLoaded = new class implements RelationshipLoadStateInterface {
            public function isRelationshipLoaded(mixed $model, RelationInterface $relation): bool
            {
                return false;
            }
        };
        $server = Server::make()
            ->register(RlArticleResource::class)
            ->register(RlPersonResource::class)
            ->withRelationshipLoadState($notLoaded)
            ->withRelationAuthorizer($authorizer);

        $handler = new class implements OperationHandlerInterface {
            public function handle(JsonApiOperationInterface $operation): DataResponse
            {
                $server = $operation->context()->server;
                \assert($server instanceof Server);
                $person = (object) ['id' => '2', 'name' => 'Ada'];
                $article = (object) ['id' => '1', 'eager' => [$person], 'lazy' => [$person], 'unlinked' => [$person]];

                return DataResponse::fromResource($article, $server->serializerFor('rl-articles'));
            }
        };

        $request = (new ServerRequest('GET', '/rl-articles/1'))->withAttribute(Target::class, new Target('rl-articles', '1'));
        $response = $server->withPsr17($psr17, $psr17)->withHandler($handler)->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $body = \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        $relationships = $data['relationships'] ?? null;
        self::assertIsArray($relationships);

        /** @var array<string, array<string, mixed>> $relationships */
        return $relationships;
    }
}

final class RlArticleResource extends AbstractResource
{
    public static string $type = 'rl-articles';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('eager', 'rl-people')->withData(),
            HasMany::make('lazy', 'rl-people'),
            HasMany::make('unlinked', 'rl-people')->withoutLinks(),
            MorphToMany::make('mentions', ['rl-people'])->identifiedBy(static fn(): array => [['rl-people', '2']]),
        ];
    }
}

final class RlPersonResource extends AbstractResource
{
    public static string $type = 'rl-people';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }
}

final class RefuseEveryRelation implements RelationAuthorizerInterface
{
    public function canReadRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): bool
    {
        return false;
    }

    public function canWriteRelatedAttribute(mixed $owner, RelationInterface $relation, FieldInterface $field, mixed $model, JsonApiRequestInterface $request): bool
    {
        return false;
    }
}
