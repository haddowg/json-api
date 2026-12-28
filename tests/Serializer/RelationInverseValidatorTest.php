<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Serializer;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Serializer\RelationInverseValidator;
use haddowg\JsonApi\Serializer\RelationOrderValidator;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows as Fixture;
use haddowg\JsonApi\Tests\Server\Fixture\InverseTrackResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RelationInverseValidator::class)]
#[CoversClass(RelationOrderValidator::class)]
final class RelationInverseValidatorTest extends TestCase
{
    #[Test]
    #[DoesNotPerformAssertions]
    public function anInverseOfADeclaredRowsRelationPasses(): void
    {
        self::validate(Fixture::items(), Fixture::playlists());
    }

    #[Test]
    public function anUnregisteredOwnerTypeOffersBothFixes(): void
    {
        $server = Server::make()
            ->withContainer(static fn(): object => new InverseTrackResource([Id::make(), Fixture::playlists()]))
            ->register(InverseTrackResource::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('but "playlists" is not registered on this server, so nothing says which of its resources a caller may see. Register "playlists" on the server, or give the server a resource for "tracks" that doesn\'t declare "playlists".');
        (new RelationInverseValidator($server))->validate('tracks', $server->serializerFor('tracks'));
    }

    /**
     * @return iterable<string, array{FieldBuilderInterface|null, string}>
     */
    public static function unusable(): iterable
    {
        yield 'no such relation' => [null, 'declares no relation of that name'];
        yield 'another kind of relation' => [BelongsToMany::make('items', 'tracks'), 'is not a MorphToMany declared with identifiedByRows()'];
        yield 'a plain morph' => [MorphToMany::make('items', ['tracks']), 'is not a MorphToMany declared with identifiedByRows()'];
        yield 'a closure' => [MorphToMany::make('items', ['tracks'])->identifiedBy(static fn(): array => []), 'is not a MorphToMany declared with identifiedByRows()'];
        yield 'a type it does not declare' => [
            MorphToMany::make('items', ['episodes'])->through(\ArrayObject::class)->identifiedByRows(owner: 'playlist', type: 'itemType', id: 'itemId'),
            'doesn\'t declare "tracks" as a member type. It declares: episodes',
        ];
    }

    #[Test]
    #[DataProvider('unusable')]
    public function aForwardRelationThatCannotBackItFails(?FieldBuilderInterface $forward, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "playlists" on resource type "tracks" is the inverse of "items" on type "playlists"');
        $this->expectExceptionMessage($message);
        self::validate($forward, Fixture::playlists());
    }

    #[Test]
    public function anEnforcedForwardPermissionNeedsOneOfItsOwn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is the inverse of "items" on type "playlists", which has a read permission the inverse does not inherit');
        $this->expectExceptionMessage('replaces the check on listing "playlists"');
        $this->expectExceptionMessage('use the type\'s scope');
        self::validate(Fixture::items()->security(read: 'view-items'), Fixture::playlists()->hidden());
    }

    /**
     * @return iterable<string, array{string|bool}>
     */
    public static function permissions(): iterable
    {
        yield 'an ability' => ['view-playlists'];
        yield 'true' => [true];
        yield 'false' => [false];
    }

    #[Test]
    #[DataProvider('permissions')]
    #[DoesNotPerformAssertions]
    public function anyDeclaredPermissionClearsIt(string|bool $read): void
    {
        self::validate(Fixture::items()->security(read: 'view-items')->hidden(), Fixture::playlists()->security(read: $read));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aDocumentedForwardPermissionIsNotEnforced(): void
    {
        self::validate(Fixture::items()->security(read: true), Fixture::playlists());
        self::validate(Fixture::items()->security(mutate: 'edit-items'), Fixture::playlists());
    }

    #[Test]
    public function aHostCanSayTheForwardRelationIsEnforced(): void
    {
        $asked = [];
        $enforced = static function (string $type, RelationInterface $forward) use (&$asked): bool {
            $asked[] = [$type, $forward->name()];

            return true;
        };
        self::validate(Fixture::items(), Fixture::playlists()->security(read: false), $enforced);
        self::assertSame([], $asked);

        try {
            self::validate(Fixture::items(), Fixture::playlists(), $enforced);
            self::fail('The enforced forward permission was accepted.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('has a read permission', $e->getMessage());
        }
        self::assertSame([['playlists', 'items']], $asked);
    }

    /**
     * @return iterable<string, array{\haddowg\JsonApi\Resource\Field\MorphToManyBuilder, string}>
     */
    public static function withheld(): iterable
    {
        $when = static fn(): bool => true;

        yield 'hidden()' => [Fixture::items()->hidden(), 'which is hidden, so'];
        yield 'hidden(when:)' => [Fixture::items()->hidden($when), 'which is hidden, so'];
        yield 'writeOnly()' => [Fixture::items()->writeOnly(), 'which is write-only, so'];
        yield 'writeOnly(when:)' => [Fixture::items()->writeOnly($when), 'which is write-only, so'];
    }

    #[Test]
    #[DataProvider('withheld')]
    public function aWithheldForwardRelationNeedsAnAnswerHere(FieldBuilderInterface $forward, string $message): void
    {
        foreach ([Fixture::playlists()->hidden(), Fixture::playlists()->hidden(static fn(): bool => false), Fixture::playlists()->security(read: 'view')] as $answered) {
            self::validate($forward, $answered);
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        self::validate($forward, Fixture::playlists());
    }

    #[Test]
    public function relationsDeclaredOutsideAResourceAreChecked(): void
    {
        $server = Fixture::server(playlist: [Id::make()]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares no relation of that name');
        (new RelationInverseValidator($server))->validateRelations('tracks', [Fixture::playlists()->build()]);
    }

    #[Test]
    public function aDefaultSortMayNameAnInheritedPivotFieldAndNothingElse(): void
    {
        $sorted = static fn(string $key): BelongsToManyBuilder => Fixture::playlists()->defaultSort(new SortDirective(SortByField::make($key), false));
        $order = static function (?FieldBuilderInterface $forward, string $key) use ($sorted): void {
            $server = Fixture::server(playlist: \array_values(\array_filter([Id::make(), $forward])), track: [Id::make(), $sorted($key)]);
            (new RelationOrderValidator($server))->validate('tracks', $server->serializerFor('tracks'));
        };
        $order(Fixture::items()->fields(Integer::make('position')), 'position');
        // An inverse nothing backs is the inverse validator's to report.
        $order(null, 'position');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares a defaultSort() on "missing"');
        $order(Fixture::items(), 'missing');
    }

    /**
     * @param (\Closure(string, RelationInterface): bool)|null $enforced
     */
    private static function validate(?FieldBuilderInterface $forward, BelongsToManyBuilder $inverse, ?\Closure $enforced = null): void
    {
        $server = Fixture::server(playlist: \array_values(\array_filter([Id::make(), $forward])), track: [Id::make(), $inverse]);
        (new RelationInverseValidator($server, $enforced))->validate('tracks', $server->serializerFor('tracks'));
    }
}
