<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server;

use haddowg\JsonApi\Exception\AttributeWriteProhibited;
use haddowg\JsonApi\Exception\RelationshipWriteProhibited;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Server\ResourceRegistry;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A server that opts in with {@see Server::withReadOnlyRelationshipsRejected()} refuses a
 * create or update body sending a relationship the client cannot write, instead of
 * ignoring it.
 */
#[CoversClass(Server::class)]
#[CoversClass(ResourceRegistry::class)]
#[CoversClass(AbstractResource::class)]
#[CoversClass(RelationshipWriteProhibited::class)]
final class ReadOnlyRelationshipRejectionTest extends TestCase
{
    private const PERSON = ['data' => ['type' => 'rel-people', 'id' => '9']];

    #[Test]
    public function byDefaultAReadOnlyRelationshipIsIgnored(): void
    {
        $article = RelStore::article();
        $server = $this->server(false);

        self::assertFalse($server->rejectsReadOnlyRelationships());
        $server->resourceFor('rel-articles')->hydrate($this->write('PATCH', ['owner' => self::PERSON, 'editor' => self::PERSON]), $article);

        self::assertSame('2', $article->owner->id);
        self::assertSame('9', $article->editor->id);
    }

    #[Test]
    public function anOptedInServerRejectsEveryProhibitedRelationshipAndWritesNothing(): void
    {
        $article = RelStore::article();

        try {
            $this->server()->resourceFor('rel-articles')->hydrate(
                $this->write('PATCH', ['editor' => self::PERSON, 'owner' => self::PERSON, 'reviewers' => ['data' => []]], ['title' => 'New']),
                $article,
            );
            self::fail('Expected RelationshipWriteProhibited');
        } catch (RelationshipWriteProhibited $e) {
            self::assertSame(['owner', 'reviewers'], $e->relationships);
            self::assertSame(403, $e->getStatusCode());
        }

        self::assertSame('Old', $article->title);
        self::assertSame('3', $article->editor->id);
    }

    #[Test]
    public function eachProhibitedRelationshipIsItsOwnErrorPointingAtTheMember(): void
    {
        $errors = (new RelationshipWriteProhibited(['owner', 'reviewers']))->getErrors();

        self::assertCount(2, $errors);
        $first = $errors[0]->transform();
        self::assertSame('403', $first['status']);
        self::assertSame('RELATIONSHIP_WRITE_PROHIBITED', $first['code']);
        self::assertSame(['pointer' => '/data/relationships/owner'], $first['source']);
        self::assertSame(['relationship' => 'owner'], $errors[0]->context);
        self::assertSame(['pointer' => '/data/relationships/reviewers'], $errors[1]->transform()['source']);
    }

    #[Test]
    public function writabilityIsJudgedForTheVerb(): void
    {
        $resource = $this->server()->resourceFor('rel-articles');

        $created = $resource->hydrate($this->write('POST', ['publisher' => self::PERSON]), RelStore::article());
        self::assertInstanceOf(\stdClass::class, $created);
        self::assertSame('9', $created->publisher->id);

        try {
            $resource->hydrate($this->write('POST', ['sponsor' => self::PERSON]), RelStore::article());
            self::fail('Expected RelationshipWriteProhibited');
        } catch (RelationshipWriteProhibited $e) {
            self::assertSame(['sponsor'], $e->relationships);
        }

        $this->expectException(RelationshipWriteProhibited::class);
        $resource->hydrate($this->write('PATCH', ['publisher' => self::PERSON]), RelStore::article());
    }

    #[Test]
    public function aReadOnlyPredicateIsJudgedForTheRequest(): void
    {
        $resource = $this->server()->resourceFor('rel-articles');

        $article = RelStore::article();
        $resource->hydrate($this->write('PATCH', ['approver' => self::PERSON], admin: true), $article);
        self::assertSame('9', $article->approver->id);

        $this->expectException(RelationshipWriteProhibited::class);
        $resource->hydrate($this->write('PATCH', ['approver' => self::PERSON]), RelStore::article());
    }

    #[Test]
    public function aHiddenOrUndeclaredRelationshipIsStillIgnored(): void
    {
        $article = RelStore::article();
        $this->server()->resourceFor('rel-articles')->hydrate(
            $this->write('PATCH', ['secret' => self::PERSON, 'unknown' => self::PERSON, 'editor' => self::PERSON]),
            $article,
        );

        self::assertSame('9', $article->editor->id);
        self::assertSame('4', $article->secret->id);
    }

    #[Test]
    public function aBodyOfWritableRelationshipsPasses(): void
    {
        $article = RelStore::article();
        $this->server()->resourceFor('rel-articles')->hydrate($this->write('PATCH', ['editor' => self::PERSON]), $article);

        self::assertSame('9', $article->editor->id);
    }

    #[Test]
    public function theTwoSwitchesAreIndependent(): void
    {
        $attributesOnly = Server::make()->withReadOnlyAttributesRejected()->register(RelArticle::class)->register(RelPerson::class);
        $article = RelStore::article();
        $attributesOnly->resourceFor('rel-articles')->hydrate($this->write('PATCH', ['owner' => self::PERSON]), $article);
        self::assertSame('2', $article->owner->id);

        $relationshipsOnly = $this->server();
        self::assertFalse($relationshipsOnly->rejectsReadOnlyAttributes());
        $article = RelStore::article();
        $relationshipsOnly->resourceFor('rel-articles')->hydrate($this->write('PATCH', [], ['slug' => 'changed']), $article);
        self::assertSame('old', $article->slug);
    }

    #[Test]
    public function aBodyOffendingBothWaysAnswersForItsAttributesFirst(): void
    {
        $both = $this->server()->withReadOnlyAttributesRejected();

        $this->expectException(AttributeWriteProhibited::class);
        $both->resourceFor('rel-articles')->hydrate($this->write('PATCH', ['owner' => self::PERSON], ['slug' => 'changed']), RelStore::article());
    }

    #[Test]
    public function optingInLeavesTheOriginalServerAlone(): void
    {
        $base = $this->server(false);
        $base->withReadOnlyRelationshipsRejected();

        $article = RelStore::article();
        $base->resourceFor('rel-articles')->hydrate($this->write('PATCH', ['owner' => self::PERSON]), $article);

        self::assertSame('2', $article->owner->id);
    }

    private function server(bool $reject = true): Server
    {
        return Server::make()
            ->withReadOnlyRelationshipsRejected($reject)
            ->register(RelArticle::class)
            ->register(RelPerson::class);
    }

    /**
     * @param array<string, mixed> $relationships
     * @param array<string, mixed> $attributes
     */
    private function write(string $method, array $relationships, array $attributes = [], bool $admin = false): JsonApiRequest
    {
        $data = ['type' => 'rel-articles', 'attributes' => $attributes, 'relationships' => $relationships];
        if ($method === 'PATCH') {
            $data['id'] = '1';
        }

        return new JsonApiRequest(
            (new ServerRequest($method, '/rel-articles', [
                'Content-Type' => 'application/vnd.api+json',
                'X-Role' => $admin ? 'admin' : 'guest',
            ]))->withParsedBody(['data' => $data]),
        );
    }
}

final class RelStore
{
    public static function article(): \stdClass
    {
        return (object) [
            'id' => '1',
            'title' => 'Old',
            'slug' => 'old',
            'owner' => (object) ['id' => '2'],
            'editor' => (object) ['id' => '3'],
            'secret' => (object) ['id' => '4'],
            'publisher' => null,
            'sponsor' => null,
            'approver' => null,
            'reviewers' => [],
        ];
    }
}

final class RelArticle extends AbstractResource
{
    public static string $type = 'rel-articles';

    public function fields(): array
    {
        $assign = static function (mixed $model, mixed $relationship, array $context, string $name): mixed {
            \assert($model instanceof \stdClass && $relationship instanceof \haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship);
            $model->{$name} = (object) ['id' => $relationship->resourceIdentifier?->id];

            return $model;
        };

        return [
            Id::make(),
            Str::make('title'),
            Str::make('slug')->readOnly(),
            BelongsTo::make('owner', 'rel-people')->readOnly()->fillUsing($assign),
            BelongsTo::make('editor', 'rel-people')->fillUsing($assign),
            BelongsTo::make('secret', 'rel-people')->readOnly()->hidden()->fillUsing($assign),
            BelongsTo::make('publisher', 'rel-people')->readOnlyOnUpdate()->fillUsing($assign),
            BelongsTo::make('sponsor', 'rel-people')->readOnlyOnCreate()->fillUsing($assign),
            BelongsTo::make('approver', 'rel-people')->readOnly(
                static fn(JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Role') !== 'admin',
            )->fillUsing($assign),
            HasMany::make('reviewers', 'rel-people')->readOnly(),
        ];
    }
}

final class RelPerson extends AbstractResource
{
    public static string $type = 'rel-people';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
        ];
    }
}
