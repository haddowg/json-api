<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Exception;

use haddowg\JsonApi\Atomic\OperationPointer;
use haddowg\JsonApi\Exception\AdditionProhibited;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Exception\MembershipChangeProhibited;
use haddowg\JsonApi\Exception\RelationshipTypeInappropriate;
use haddowg\JsonApi\Exception\RemovalProhibited;
use haddowg\JsonApi\Hydrator\AbstractHydrator;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An error about a relationship's linkage points at the relationship in a resource body,
 * and at `/data` where the linkage is the body of the relationship's own endpoint.
 */
#[CoversClass(FullReplacementProhibited::class)]
#[CoversClass(RemovalProhibited::class)]
#[CoversClass(AdditionProhibited::class)]
#[CoversClass(MembershipChangeProhibited::class)]
#[CoversClass(RelationshipTypeInappropriate::class)]
#[CoversClass(AbstractResource::class)]
#[CoversClass(JsonApiRequest::class)]
final class RelationshipLinkagePointerTest extends TestCase
{
    /**
     * @param \Closure(): JsonApiExceptionInterface $resource
     * @param \Closure(): JsonApiExceptionInterface $relationship
     * @param \Closure(): JsonApiExceptionInterface $constructed
     */
    #[Test]
    #[DataProvider('family')]
    public function eachFormPointsWhereItsLinkageIs(\Closure $resource, \Closure $relationship, \Closure $constructed): void
    {
        self::assertSame('/data/relationships/tags', $resource()->getErrors()[0]->source?->pointer);
        self::assertSame('/data', $relationship()->getErrors()[0]->source?->pointer);
        self::assertSame('/data/relationships/tags', $constructed()->getErrors()[0]->source?->pointer, 'the constructor keeps the resource form');

        // Only the pointer differs between the forms.
        self::assertSame($resource()->getErrors()[0]->detail, $relationship()->getErrors()[0]->detail);
        self::assertSame($resource()->getErrors()[0]->context, $relationship()->getErrors()[0]->context);
        self::assertSame($resource()->getStatusCode(), $relationship()->getStatusCode());
    }

    /**
     * @return iterable<string, array{\Closure(): JsonApiExceptionInterface, \Closure(): JsonApiExceptionInterface, \Closure(): JsonApiExceptionInterface}>
     */
    public static function family(): iterable
    {
        yield 'FullReplacementProhibited' => [static fn() => FullReplacementProhibited::inResource('tags'), static fn() => FullReplacementProhibited::atRelationship('tags'), static fn() => new FullReplacementProhibited('tags')];
        yield 'RemovalProhibited' => [static fn() => RemovalProhibited::inResource('tags'), static fn() => RemovalProhibited::atRelationship('tags'), static fn() => new RemovalProhibited('tags')];
        yield 'AdditionProhibited' => [static fn() => AdditionProhibited::inResource('tags'), static fn() => AdditionProhibited::atRelationship('tags'), static fn() => new AdditionProhibited('tags')];
        yield 'MembershipChangeProhibited' => [static fn() => MembershipChangeProhibited::inResource('tags'), static fn() => MembershipChangeProhibited::atRelationship('tags'), static fn() => new MembershipChangeProhibited('tags')];
        yield 'RelationshipTypeInappropriate' => [
            static fn() => RelationshipTypeInappropriate::inResource('tags', 'to-one', 'to-many'),
            static fn() => RelationshipTypeInappropriate::atRelationship('tags', 'to-one', 'to-many'),
            static fn() => new RelationshipTypeInappropriate('tags', 'to-one', 'to-many'),
        ];
    }

    /**
     * @param class-string<JsonApiExceptionInterface> $expected
     * @param array<string, mixed>                    $body
     */
    #[Test]
    #[DataProvider('refusals')]
    public function aResourceRefusesAtItsRelationshipEndpointAtTheLinkage(string $expected, string $relationship, string $method, array $body): void
    {
        try {
            (new PointerGuardedResource())->hydrateRelationship($relationship, $this->request($method, $body), ['owner' => '1', 'tags' => ['1']]);
            self::fail("Expected {$expected}.");
        } catch (JsonApiExceptionInterface $exception) {
            self::assertInstanceOf($expected, $exception);
            $error = $exception->getErrors()[0];
            self::assertSame('/data', $error->source?->pointer);
            self::assertSame('/atomic:operations/2/data', OperationPointer::prefix($error, 2)->source?->pointer, 'a relationship operation in a batch');
        }
    }

    /**
     * @return iterable<string, array{class-string<JsonApiExceptionInterface>, string, string, array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        $tag = ['type' => 'tags', 'id' => '2'];

        yield 'a to-many replacement' => [FullReplacementProhibited::class, 'tags', 'PATCH', ['data' => [$tag]]];
        yield 'a to-many addition' => [AdditionProhibited::class, 'tags', 'POST', ['data' => [$tag]]];
        yield 'a to-many removal' => [RemovalProhibited::class, 'tags', 'DELETE', ['data' => [$tag]]];
        yield 'a to-one replacement' => [FullReplacementProhibited::class, 'owner', 'PATCH', ['data' => ['type' => 'people', 'id' => '2']]];
        yield 'a to-one clear' => [RemovalProhibited::class, 'owner', 'PATCH', ['data' => null]];
        yield 'an addition to a to-one' => [RelationshipTypeInappropriate::class, 'owner', 'POST', ['data' => [$tag]]];
        yield 'a list sent to a to-one' => [RelationshipTypeInappropriate::class, 'editor', 'PATCH', ['data' => [$tag]]];
        yield 'an object sent to a to-many' => [RelationshipTypeInappropriate::class, 'labels', 'PATCH', ['data' => $tag]];
    }

    #[Test]
    public function aHandWrittenHydratorRefusesTheWrongCardinalityAtTheLinkage(): void
    {
        $hydrator = new PointerHydrator();

        try {
            $hydrator->hydrateForRelationshipUpdate('owner', $this->request('PATCH', ['data' => [['type' => 'people', 'id' => '2']]]), []);
            self::fail('Expected RelationshipTypeInappropriate.');
        } catch (RelationshipTypeInappropriate $exception) {
            self::assertSame('/data', $exception->getErrors()[0]->source?->pointer);
        }

        try {
            $hydrator->hydrate($this->request('PATCH', ['data' => ['type' => 'things', 'id' => '1', 'relationships' => ['owner' => ['data' => [['type' => 'people', 'id' => '2']]]]]]), []);
            self::fail('Expected RelationshipTypeInappropriate.');
        } catch (RelationshipTypeInappropriate $exception) {
            self::assertSame('/data/relationships/owner', $exception->getErrors()[0]->source?->pointer);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, array $body): JsonApiRequest
    {
        return new JsonApiRequest(
            (new ServerRequest($method, '/things/1', ['Content-Type' => 'application/vnd.api+json']))->withParsedBody($body),
        );
    }
}

final class PointerGuardedResource extends AbstractResource
{
    public static string $type = 'things';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('owner', 'people')->cannotReplace()->cannotRemove(),
            BelongsTo::make('editor', 'people'),
            HasMany::make('tags', 'tags')->cannotReplace()->cannotAdd()->cannotRemove(),
            HasMany::make('labels', 'tags'),
        ];
    }
}

/**
 */
final class PointerHydrator extends AbstractHydrator
{
    protected function getAcceptedTypes(): array
    {
        return ['things'];
    }

    protected function validateClientGeneratedId(string $clientGeneratedId, JsonApiRequestInterface $request): void {}

    protected function generateId(): string
    {
        return '1';
    }

    protected function setId(mixed $domainObject, string $id): mixed
    {
        return $domainObject;
    }

    protected function validateRequest(JsonApiRequestInterface $request): void {}

    protected function getAttributeHydrator(mixed $domainObject): array
    {
        return [];
    }

    protected function getRelationshipHydrator(mixed $domainObject): array
    {
        return [
            'owner' => static fn(mixed $domainObject, ToOneRelationship $owner, mixed $data, string $name): mixed => $domainObject,
        ];
    }
}
