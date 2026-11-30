<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\Max;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\Min;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Field\AbstractFieldBuilder;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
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
}
