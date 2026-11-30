<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Field\AbstractFieldBuilder;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\ArrayListBuilder;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Internal\DisjointInGuard;
use haddowg\JsonApi\Resource\MetaShape;
use haddowg\JsonApi\Tests\Double\EnumCapableFilter;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Priority;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two `In` constraints that apply to the same write and share no value fail when the
 * field or filter is built, so a server fails at boot rather than refusing every write.
 */
#[CoversClass(DisjointInGuard::class)]
#[CoversClass(AbstractFieldBuilder::class)]
final class DisjointInTest extends TestCase
{
    #[Test]
    public function aWholeWriteInAndAnUpdateInSharingNoValueFailOnUpdate(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update: in([draft]) and in([archived]) share none.');

        Str::make('status')->in(['draft'])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['archived']))
            ->build();
    }

    #[Test]
    public function twoWholeWriteInsSharingNoValueFailOnBothWrites(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create and update: in([draft, published]) and in([archived]) share none.');

        Str::make('status')->in(['draft', 'published'])->in(['archived'])->build();
    }

    #[Test]
    public function aCreateInAndAnUpdateInNeverMeet(): void
    {
        $field = Str::make('status')
            ->onCreate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Draft]))
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived]))
            ->build();

        self::assertCount(2, $field->constraints());
    }

    #[Test]
    public function overlappingInsStillBuild(): void
    {
        $field = Str::make('status')->enum(Status::class)
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Status::Archived]))
            ->build();

        self::assertCount(2, $field->constraints());
    }

    #[Test]
    public function eachWriteNamesItsOwnConflict(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create: in([draft]) and in([published]) share none; no value on update: in([draft]) and in([archived]) share none.');

        Str::make('status')->in(['draft'])
            ->onCreate(static fn(StrBuilder $field): StrBuilder => $field->in(['published']))
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['archived']))
            ->build();
    }

    #[Test]
    public function insOverDifferentEnumsSharingNoValueFail(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "level" allows no value on create and update: in([draft, published, archived]) and in([1, 2]) share none.');

        Str::make('level')->enum(Status::class)->enum(Priority::class)->build();
    }

    #[Test]
    public function threeInsSharingNoValueAreAllNamedWhenEachPairOverlaps(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create and update: in([a, b]), in([b, c]) and in([a, c]) share none.');

        Str::make('status')->in(['a', 'b'])->in(['b', 'c'])->in(['a', 'c'])->build();
    }

    #[Test]
    public function theFirstDisjointPairIsNamedAlone(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create and update: in([a, b]) and in([c]) share none.');

        Str::make('status')->in(['a', 'b'])->in(['a', 'b', 'c'])->in(['c'])->build();
    }

    #[Test]
    public function anEmptyInFailsOnBothWrites(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create and update: in([]) allows none.');

        Str::make('status')->in([])->build();
    }

    #[Test]
    public function anEmptyInFailsBesideAnotherIn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create and update: in([]) allows none.');

        Str::make('status')->in([])->in(['a'])->build();
    }

    #[Test]
    public function anEmptyUpdateInFailsOnlyTheUpdate(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update: in([]) allows none.');

        Str::make('status')->in(['a'])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([]))
            ->build();
    }

    #[Test]
    public function anEmptyCreateInFailsOnlyTheCreate(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on create: in([]) allows none.');

        Str::make('status')
            ->onCreate(static fn(StrBuilder $field): StrBuilder => $field->in([]))
            ->build();
    }

    #[Test]
    public function anEmptyInInsideWhenIsLeftOut(): void
    {
        $field = Str::make('status')
            ->when(static fn(mixed $value): bool => true, static fn(StrBuilder $field): StrBuilder => $field->in([]))
            ->build();

        self::assertCount(1, $field->constraints());
    }

    #[Test]
    public function anEmptyEachInFailsItsItems(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "tags" allows no item on create and update: in([]) allows none.');

        ArrayList::make('tags')->each(new In([]))->build();
    }

    #[Test]
    public function anEmptyUpdateEachInFailsOnlyTheUpdate(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "tags" allows no item on update: in([]) allows none.');

        ArrayList::make('tags')
            ->each(new In(['a']))
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In([])))
            ->build();
    }

    #[Test]
    public function anEmptyAtLeastOneOfAlternativeFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value through an atLeastOneOf() alternative: in([]) allows none.');

        Str::make('status')->atLeastOneOf(new In([]), new In(['published']))->build();
    }

    #[Test]
    public function anEmptyInOnAFilterFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "status" allows no value: in([]) allows none.');

        Where::make('status')->constrain(new In([]));
    }

    #[Test]
    public function anEmptyInOnASelfContainedFilterFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "status" allows no value: in([]) allows none.');

        (new EnumCapableFilter('status'))->constrain(new In([]));
    }

    #[Test]
    public function anInInsideSequentiallyMeetsTheFieldsOwn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update: in([draft]) and in([archived]) share none.');

        Str::make('status')->in(['draft'])
            ->sequentially(new In(['archived'], Context::onlyUpdate()))
            ->build();
    }

    #[Test]
    public function anAtLeastOneOfAlternativeWhoseInsShareNoValueFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value through an atLeastOneOf() alternative: in([draft]) and in([archived]) share none.');

        Str::make('status')
            ->atLeastOneOf(new Sequentially([new In(['draft']), new In(['archived'])]), new In(['published']))
            ->build();
    }

    #[Test]
    public function eachItemsAreChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "tags" allows no item on update: in([a]) and in([b]) share none.');

        ArrayList::make('tags')
            ->each(new In(['a']))
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['b'])))
            ->build();
    }

    #[Test]
    public function aCreateEachAndAnUpdateEachNeverMeet(): void
    {
        $field = ArrayList::make('tags')
            ->onCreate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['a'])))
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['b'])))
            ->build();

        self::assertCount(2, $field->constraints());
    }

    #[Test]
    public function anObjChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update');

        Obj::make('settings')->fields($this->disjointChild())->build();
    }

    #[Test]
    public function aStructuredListElementChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update');

        ArrayList::make('entries')->of(Obj::make('entry')->fields($this->disjointChild()))->build();
    }

    #[Test]
    public function aOneOfVariantChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update');

        OneOf::make('block')->discriminator('kind')->variant('a', $this->disjointChild())->build();
    }

    #[Test]
    public function aUnionMemberIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A union member allows no value on create and update: in([a]) and in([b]) share none.');

        ArrayList::make('values')->of(Union::of(Str::make()->in(['a'])->in(['b']), Integer::make()))->build();
    }

    #[Test]
    public function aPivotFieldIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update');

        BelongsToMany::make('tags', 'tags')->fields($this->disjointChild());
    }

    #[Test]
    public function aMetaFieldIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update');

        MetaShape::of([$this->disjointChild()]);
    }

    #[Test]
    public function aResourceFailsWhenItsFieldsAreBuilt(): void
    {
        $resource = new class extends AbstractResource {
            public static string $type = 'posts';

            public function fields(): array
            {
                return [
                    Id::make(),
                    Str::make('status')->in(['draft'])
                        ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['archived'])),
                ];
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "status" allows no value on update: in([draft]) and in([archived]) share none.');

        $resource->allFields();
    }

    #[Test]
    public function aFilterBuilderWithTwoDisjointInsFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "status" allows no value: in([draft, published, archived]) and in([gone]) share none.');

        Where::make('status')->enum(Status::class)->constrain(new In(['gone']));
    }

    #[Test]
    public function aListFilterWithTwoDisjointInsFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "states" allows no value: in([gone]) and in([draft, published, archived]) share none.');

        WhereIn::make('states', 'status')->constrain(new In(['gone']))->enum(Status::class);
    }

    #[Test]
    public function aSelfContainedFilterWithTwoDisjointInsFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "status" allows no value: in([draft, published, archived]) and in([1, 2]) share none.');

        (new EnumCapableFilter('status'))->enum(Status::class)->enum(Priority::class);
    }

    #[Test]
    public function aFilterNarrowingItsEnumBuilds(): void
    {
        $filter = Where::make('status')->enum(Status::class)->constrain(new In(['draft']))->build();

        self::assertCount(2, $filter->constraints());
    }

    private function disjointChild(): StrBuilder
    {
        return Str::make('status')->in(['draft'])
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in(['archived']));
    }
}
