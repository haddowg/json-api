<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractRelationBuilder::class)]
#[CoversClass(AbstractRelationValue::class)]
final class GuaranteedRelationTest extends TestCase
{
    #[Test]
    public function aToOneCarriesItsGuarantee(): void
    {
        self::assertTrue(BelongsTo::make('author', 'people')->guaranteed()->build()->guaranteesLinkage());
        self::assertTrue(HasOne::make('profile', 'profiles')->guaranteed()->build()->guaranteesLinkage());
        self::assertTrue(MorphTo::make('subject', ['people'])->guaranteed()->build()->guaranteesLinkage());
        self::assertFalse(BelongsTo::make('author', 'people')->build()->guaranteesLinkage());
    }

    #[Test]
    public function aToManyRefusesTheGuarantee(): void
    {
        foreach ([
            static fn(): HasMany => HasMany::make('comments', 'comments')->guaranteed()->build(),
            static fn(): BelongsToMany => BelongsToMany::make('tags', 'tags')->guaranteed()->build(),
            static fn(): MorphToMany => MorphToMany::make('attachments', ['images'])->guaranteed()->build(),
        ] as $build) {
            try {
                $build();
                self::fail('A guaranteed to-many built.');
            } catch (\LogicException $e) {
                self::assertStringEndsWith('is a to-many, so it has no null linkage to rule out; guaranteed() is for to-one relations only.', $e->getMessage());
            }
        }
    }

    #[Test]
    public function aNullableGuaranteedToOneStillClearsOnEveryWrite(): void
    {
        $resource = new class extends AbstractResource {
            public static string $type = 'articles';

            public function fields(): array
            {
                return [Id::make(), BelongsTo::make('author', 'people')->nullable()->guaranteed()];
            }
        };

        $endpoint = $resource->hydrateRelationship('author', self::request('PATCH', ['data' => null]), ['author' => '1']);
        self::assertIsArray($endpoint);
        self::assertNull($endpoint['author']);

        $updated = $resource->hydrate(self::request('PATCH', ['data' => [
            'type' => 'articles',
            'id' => '1',
            'relationships' => ['author' => ['data' => null]],
        ]]), ['id' => '1', 'author' => '1']);
        self::assertIsArray($updated);
        self::assertNull($updated['author']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function request(string $method, array $body): JsonApiRequest
    {
        return new JsonApiRequest((new ServerRequest($method, '/articles/1'))
            ->withParsedBody($body)
            ->withHeader('Content-Type', 'application/vnd.api+json'));
    }
}
