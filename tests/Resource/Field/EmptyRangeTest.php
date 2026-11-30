<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Constraint\After;
use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\Before;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMax;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMin;
use haddowg\JsonApi\Resource\Constraint\Max;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\Min;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Field\AbstractFieldBuilder;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\DateTimeBuilder;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Internal\NoValueGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lower bound above the upper bound of the same kind, on the same write, fails when the
 * field or filter is built, as two `In` constraints sharing no value do.
 */
#[CoversClass(NoValueGuard::class)]
#[CoversClass(AbstractFieldBuilder::class)]
final class EmptyRangeTest extends TestCase
{
    #[Test]
    public function aMinAboveAMaxFailsOnBothWrites(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "rank" allows no value on create and update: min(10) and max(5) leave none.');

        Integer::make('rank')->min(10)->max(5)->build();
    }

    #[Test]
    public function theStrictestBoundsAreCompared(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "rank" allows no value on create and update: min(8) and max(5) leave none.');

        Integer::make('rank')->min(1)->max(9)->min(8)->max(5)->build();
    }

    #[Test]
    public function aScopedBoundFailsOnlyItsWrite(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "rank" allows no value on update: min(3) and max(2) leave none.');

        Integer::make('rank')->min(3)->onUpdate(static fn(IntegerBuilder $field): IntegerBuilder => $field->max(2))->build();
    }

    #[Test]
    public function aCreateBoundAndAnUpdateBoundNeverMeet(): void
    {
        $field = Integer::make('rank')
            ->onCreate(static fn(IntegerBuilder $field): IntegerBuilder => $field->min(10))
            ->onUpdate(static fn(IntegerBuilder $field): IntegerBuilder => $field->max(5))
            ->build();

        self::assertCount(2, $field->constraints());
    }

    #[Test]
    public function equalInclusiveBoundsBuild(): void
    {
        self::assertCount(2, Integer::make('rank')->min(5)->max(5)->build()->constraints());
        self::assertCount(2, Str::make('code')->minLength(3)->maxLength(3)->build()->constraints());
    }

    #[Test]
    public function anExclusiveBoundAtTheOtherBoundFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "ratio" allows no value on create and update: exclusiveMin(1.5) and max(1.5) leave none.');

        Decimal::make('ratio')->max(1.5)->exclusiveMin(1.5)->build();
    }

    #[Test]
    public function aLengthAboveItsMaximumFails(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "code" allows no value on create and update: minLength(4) and maxLength(3) leave none.');

        Str::make('code')->sequentially(new MinLength(4))->maxLength(3)->build();
    }

    #[Test]
    public function itemAndPropertyCountsAreChecked(): void
    {
        try {
            ArrayList::make('tags')->minItems(3)->maxItems(2)->build();
            self::fail('The list built.');
        } catch (\LogicException $exception) {
            self::assertSame('Field "tags" allows no value on create and update: minItems(3) and maxItems(2) leave none.', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "extra" allows no value on create and update: minProperties(2) and maxProperties(1) leave none.');

        ArrayHash::make('extra')->minProperties(2)->maxProperties(1)->build();
    }

    #[Test]
    public function anEachItemIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "words" allows no item on create and update: minLength(5) and maxLength(4) leave none.');

        ArrayList::make('words')->each(new MinLength(5))->each(new MaxLength(4))->build();
    }

    #[Test]
    public function anAtLeastOneOfAlternativeIsCheckedOnItsOwn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "rank" allows no value through an atLeastOneOf() alternative: min(5) and max(1) leave none.');

        Integer::make('rank')->atLeastOneOf(new Sequentially([new Min(5), new Max(1)]), new Min(0))->build();
    }

    #[Test]
    public function aNestedChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "score" allows no value on create and update: min(3) and max(1) leave none.');

        Obj::make('review')->fields(Integer::make('score')->min(3)->max(1))->build();
    }

    #[Test]
    public function aFilterIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "rank" allows no value: min(3) and max(1) leave none.');

        Where::make('rank')->constrain(new Min(3))->constrain(new Max(1));
    }

    #[Test]
    public function boundsInsideAnAtLeastOneOfStayOutOfTheFieldsOwn(): void
    {
        $field = Integer::make('rank')->max(1)->constrain(new AtLeastOneOf([new Min(5), new Max(0)]))->build();

        self::assertCount(2, $field->constraints());
    }

    #[Test]
    public function exclusiveIntegerBoundsLeavingNoIntegerFail(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "n" allows no value on create and update: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        Integer::make('n')->exclusiveMin(1)->exclusiveMax(2)->build();
    }

    #[Test]
    public function mixedIntegerBoundsLeavingNoIntegerFail(): void
    {
        try {
            Integer::make('n')->exclusiveMin(1)->max(1)->build();
            self::fail('The field built.');
        } catch (\LogicException $exception) {
            self::assertSame('Field "n" allows no value on create and update: exclusiveMin(1) and max(1) leave none.', $exception->getMessage());
        }

        try {
            Integer::make('n')->exclusiveMin(1)->constrain(new Max(1.5))->build();
            self::fail('The field built.');
        } catch (\LogicException $exception) {
            self::assertSame('Field "n" allows no value on create and update: exclusiveMin(1) and max(1.5) leave no integer.', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "n" allows no value on create and update: min(1.2) and exclusiveMax(2) leave no integer.');

        Integer::make('n')->constrain(new Min(1.2))->exclusiveMax(2)->build();
    }

    #[Test]
    public function integerBoundsLeavingAnIntegerBuild(): void
    {
        self::assertCount(2, Integer::make('n')->exclusiveMin(1)->exclusiveMax(3)->build()->constraints());
        self::assertCount(2, Integer::make('n')->constrain(new Min(1.5), new Max(2.5))->build()->constraints());
    }

    #[Test]
    public function aDecimalKeepsTheRealNumbersBetween(): void
    {
        self::assertCount(2, Decimal::make('ratio')->exclusiveMin(1)->exclusiveMax(2)->build()->constraints());
        self::assertCount(1, ArrayList::make('ratios')->of('number')->each(new ExclusiveMin(1), new ExclusiveMax(2))->build()->constraints());
    }

    #[Test]
    public function aScopedIntegerBoundFailsOnlyItsWrite(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "n" allows no value on update: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        Integer::make('n')->exclusiveMin(1)->onUpdate(static fn(IntegerBuilder $field): IntegerBuilder => $field->exclusiveMax(2))->build();
    }

    #[Test]
    public function anIntegerEachItemIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "ns" allows no item on create and update: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        ArrayList::make('ns')->of('integer')->each(new ExclusiveMin(1))->each(new ExclusiveMax(2))->build();
    }

    #[Test]
    public function anIntegerAtLeastOneOfAlternativeIsCheckedOnItsOwn(): void
    {
        try {
            Integer::make('n')->atLeastOneOf(new Sequentially([new ExclusiveMin(1), new ExclusiveMax(2)]), new Min(5))->build();
            self::fail('The field built.');
        } catch (\LogicException $exception) {
            self::assertSame('Field "n" allows no value through an atLeastOneOf() alternative: exclusiveMin(1) and exclusiveMax(2) leave no integer.', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "ns" allows no value through an atLeastOneOf() alternative: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        ArrayList::make('ns')->of('integer')->each(new AtLeastOneOf([new Sequentially([new ExclusiveMin(1), new ExclusiveMax(2)]), new Min(5)]))->build();
    }

    #[Test]
    public function aNestedIntegerChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "score" allows no value on create and update: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        Obj::make('review')->fields(Integer::make('score')->exclusiveMin(1)->exclusiveMax(2))->build();
    }

    #[Test]
    public function anIntegerFilterIsChecked(): void
    {
        self::assertCount(2, Where::make('n')->constrain(new ExclusiveMin(1), new ExclusiveMax(2))->build()->constraints());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "n" allows no value: exclusiveMin(1) and exclusiveMax(2) leave no integer.');

        Where::make('n')->constrain(new ExclusiveMin(1), new ExclusiveMax(2))->integer();
    }

    #[Test]
    public function reversedDateBoundsFail(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value on create and update: after(2026-01-01) and before(2025-01-01) leave none.');

        DateTime::make('at')->after(new \DateTimeImmutable('2026-01-01'))->before(new \DateTimeImmutable('2025-01-01'))->build();
    }

    #[Test]
    public function strictDateBoundsOnOneInstantFail(): void
    {
        try {
            Date::make('on')->after(new \DateTimeImmutable('2026-01-01'))->before(new \DateTimeImmutable('2026-01-01'))->build();
            self::fail('The field built.');
        } catch (\LogicException $exception) {
            self::assertSame('Field "on" allows no value on create and update: after(2026-01-01) and before(2026-01-01) leave none.', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "on" allows no value on create and update: after(2026-01-01) and between(2025-01-01, 2026-01-01) leave none.');

        Date::make('on')->between(new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2026-01-01'))->after(new \DateTimeImmutable('2026-01-01'))->build();
    }

    #[Test]
    public function aReversedBetweenFailsOnItsOwn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value on create and update: between(2026-01-01, 2025-01-01) leaves none.');

        DateTime::make('at')->between(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2025-01-01'))->build();
    }

    #[Test]
    public function dateBoundsLeavingAnInstantBuild(): void
    {
        $day = new \DateTimeImmutable('2026-01-01');
        self::assertCount(1, DateTime::make('at')->between($day, $day)->build()->constraints());
        self::assertCount(2, DateTime::make('at')->after($day)->before($day->modify('+1 second'))->build()->constraints());
    }

    #[Test]
    public function aBoundWithATimeShowsIt(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "opens" allows no value on create and update: after(2026-01-01T10:30:00+00:00) and before(2026-01-01T09:00:00+00:00) leave none.');

        Time::make('opens')
            ->after(new \DateTimeImmutable('2026-01-01T10:30:00+00:00'))
            ->before(new \DateTimeImmutable('2026-01-01T09:00:00+00:00'))
            ->build();
    }

    #[Test]
    public function aClosureDateBoundIsSkipped(): void
    {
        $field = DateTime::make('at')
            ->after(static fn(): \DateTimeImmutable => new \DateTimeImmutable())
            ->before(new \DateTimeImmutable('2000-01-01'))
            ->between(static fn(): \DateTimeImmutable => new \DateTimeImmutable(), new \DateTimeImmutable('2001-01-01'))
            ->build();

        self::assertCount(3, $field->constraints());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value on create and update: after(2026-01-01) and between(closure, 2025-01-01) leave none.');

        DateTime::make('at')
            ->after(new \DateTimeImmutable('2026-01-01'))
            ->between(static fn(): \DateTimeImmutable => new \DateTimeImmutable(), new \DateTimeImmutable('2025-01-01'))
            ->build();
    }

    #[Test]
    public function aScopedDateBoundFailsOnlyItsWrite(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value on create: after(2026-01-01) and before(2025-01-01) leave none.');

        DateTime::make('at')
            ->after(new \DateTimeImmutable('2026-01-01'))
            ->onCreate(static fn(DateTimeBuilder $field): DateTimeBuilder => $field->before(new \DateTimeImmutable('2025-01-01')))
            ->onUpdate(static fn(DateTimeBuilder $field): DateTimeBuilder => $field->before(new \DateTimeImmutable('2027-01-01')))
            ->build();
    }

    #[Test]
    public function aDateEachItemIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "days" allows no item on create and update: after(2026-01-01) and before(2025-01-01) leave none.');

        ArrayList::make('days')->each(new After(new \DateTimeImmutable('2026-01-01')), new Before(new \DateTimeImmutable('2025-01-01')))->build();
    }

    #[Test]
    public function aDateAtLeastOneOfAlternativeIsCheckedOnItsOwn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value through an atLeastOneOf() alternative: after(2026-01-01) and before(2025-01-01) leave none.');

        DateTime::make('at')->atLeastOneOf(
            new Sequentially([new After(new \DateTimeImmutable('2026-01-01')), new Before(new \DateTimeImmutable('2025-01-01'))]),
            new After(new \DateTimeImmutable('2030-01-01')),
        )->build();
    }

    #[Test]
    public function aNestedDateChildIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Field "at" allows no value on create and update: after(2026-01-01) and before(2025-01-01) leave none.');

        Obj::make('window')->fields(
            DateTime::make('at')->after(new \DateTimeImmutable('2026-01-01'))->before(new \DateTimeImmutable('2025-01-01')),
        )->build();
    }

    #[Test]
    public function aDateFilterIsChecked(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Filter "at" allows no value: after(2026-01-01) and before(2025-01-01) leave none.');

        Where::make('at')->constrain(new After(new \DateTimeImmutable('2026-01-01')))->constrain(new Before(new \DateTimeImmutable('2025-01-01')));
    }
}
