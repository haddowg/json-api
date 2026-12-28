<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Tests\Server\Fixture\InverseLinkRows;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BelongsToManyBuilder::class)]
#[CoversClass(BelongsToMany::class)]
final class InverseOfTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(BelongsToManyBuilder): mixed, string}>
     */
    public static function repeated(): iterable
    {
        yield 'through()' => [static fn(BelongsToManyBuilder $r): mixed => $r->through(\ArrayObject::class), 'through()'];
        yield 'fields()' => [static fn(BelongsToManyBuilder $r): mixed => $r->fields(Integer::make('position')), 'fields()'];
        yield 'positionedBy()' => [static fn(BelongsToManyBuilder $r): mixed => $r->positionedBy('position'), 'positionedBy()'];
        yield 'storedAs()' => [static fn(BelongsToManyBuilder $r): mixed => $r->storedAs('lists'), 'storedAs()'];
        yield 'storedAs() with its own name' => [static fn(BelongsToManyBuilder $r): mixed => $r->storedAs('playlists'), 'storedAs()'];
        yield 'computed()' => [static fn(BelongsToManyBuilder $r): mixed => $r->computed(), 'computed()'];
        yield 'computedUsing()' => [static fn(BelongsToManyBuilder $r): mixed => $r->computedUsing(static fn(): array => []), 'computedUsing()'];
        yield 'extractUsing()' => [static fn(BelongsToManyBuilder $r): mixed => $r->extractUsing(static fn(): array => []), 'extractUsing()'];
    }

    /**
     * @return iterable<string, array{\Closure(BelongsToManyBuilder): mixed, string}>
     */
    public static function writes(): iterable
    {
        $when = static fn(): bool => true;

        yield 'fillUsing()' => [static fn(BelongsToManyBuilder $r): mixed => $r->fillUsing(static fn(mixed $track): mixed => $track), 'fillUsing()'];
        yield 'readOnly()' => [static fn(BelongsToManyBuilder $r): mixed => $r->readOnly(), 'readOnly()'];
        yield 'readOnly(when)' => [static fn(BelongsToManyBuilder $r): mixed => $r->readOnly($when), 'readOnly()'];
        yield 'readOnlyOnCreate()' => [static fn(BelongsToManyBuilder $r): mixed => $r->readOnlyOnCreate(), 'readOnlyOnCreate()'];
        yield 'readOnlyOnUpdate(when)' => [static fn(BelongsToManyBuilder $r): mixed => $r->readOnlyOnUpdate($when), 'readOnlyOnUpdate()'];
        yield 'writeOnly()' => [static fn(BelongsToManyBuilder $r): mixed => $r->writeOnly(), 'writeOnly()'];
        yield 'cannotReplace()' => [static fn(BelongsToManyBuilder $r): mixed => $r->cannotReplace(), 'cannotReplace()'];
        yield 'cannotAdd(when)' => [static fn(BelongsToManyBuilder $r): mixed => $r->cannotAdd($when), 'cannotAdd()'];
        yield 'cannotRemove()' => [static fn(BelongsToManyBuilder $r): mixed => $r->cannotRemove(), 'cannotRemove()'];
        yield 'cannotChangeMembership()' => [static fn(BelongsToManyBuilder $r): mixed => $r->cannotChangeMembership(), 'cannotChangeMembership()'];
        yield 'minItems()' => [static fn(BelongsToManyBuilder $r): mixed => $r->minItems(1), 'the MinItems constraint'];
        yield 'maxItems()' => [static fn(BelongsToManyBuilder $r): mixed => $r->maxItems(3), 'the MaxItems constraint'];
        yield 'required()' => [static fn(BelongsToManyBuilder $r): mixed => $r->required(), 'the Required constraint'];
        yield 'security(mutate:)' => [static fn(BelongsToManyBuilder $r): mixed => $r->security(mutate: 'edit'), 'security(mutate:)'];
        yield 'describedAsOnWrite()' => [static fn(BelongsToManyBuilder $r): mixed => $r->describedAsOnWrite('Text'), 'describedAsOnWrite()'];
    }

    /**
     * @param \Closure(BelongsToManyBuilder): mixed $declare
     */
    #[Test]
    #[DataProvider('repeated')]
    public function repeatingWhatTheForwardRelationSaysFailsTheBuild(\Closure $declare, string $named): void
    {
        $builder = InverseLinkRows::playlists();
        $declare($builder);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('Relation "playlists" declares inverseOf("items") and %s. An inverse reads its link rows', $named));
        $builder->build();
    }

    /**
     * @param \Closure(BelongsToManyBuilder): mixed $declare
     */
    #[Test]
    #[DataProvider('writes')]
    public function aWriteOptionFailsTheBuild(\Closure $declare, string $named): void
    {
        $builder = InverseLinkRows::playlists();
        $declare($builder);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('Relation "playlists" declares inverseOf("items") and %s. An inverse is always read-only', $named));
        $builder->build();
    }

    #[Test]
    public function theReadOptionsBuildAndTheRelationIsReadOnly(): void
    {
        $builder = InverseLinkRows::playlists()
            ->defaultSort(new SortDirective(SortByField::make('position'), true))
            ->withFilters(Where::make('name'))
            ->withSorts(SortByField::make('name'))
            ->withoutPagination()
            ->countable()
            ->cannotBeIncluded()
            ->hidden()
            ->withoutLinks()
            ->withoutRelatedEndpoint()
            ->security(read: 'view');
        // Building twice gives the same answer: the read-only flags stay off the builder.
        $builder->build();
        $relation = $builder->build();

        self::assertTrue($relation->isInverse());
        self::assertSame('items', $relation->inverseOf());
        self::assertTrue($relation->isReadOnly(true));
        self::assertTrue($relation->isReadOnly(false));
        self::assertFalse($relation->allowsReplace() || $relation->allowsAdd() || $relation->allowsRemove());
        self::assertSame('playlists', $relation->column());
    }

    #[Test]
    public function anEmptyNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Relation "playlists" must name the relation');
        BelongsToMany::make('playlists', 'playlists')->inverseOf('');
    }

    #[Test]
    public function anUnboundInverseReportsNoPivotAndRefusesToSayWhichRowsItReads(): void
    {
        $relation = InverseLinkRows::playlists()->build();

        self::assertFalse($relation->isBound());
        self::assertSame([], $relation->pivotFields());
        self::assertNull($relation->pivotThrough());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not bound to it');
        $relation->inverseLinkRows();
    }

    #[Test]
    public function anOrdinaryRelationIsBoundAndReadsNoOtherTypesRows(): void
    {
        $relation = BelongsToMany::make('playlists', 'playlists')->build();

        self::assertFalse($relation->isInverse());
        self::assertNull($relation->inverseOf());
        self::assertTrue($relation->isBound());
        self::assertNull($relation->inverseLinkRows());
    }
}
