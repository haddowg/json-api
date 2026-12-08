<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Exception\AttributeValueInvalid;
use haddowg\JsonApi\Resource\Constraint\After;
use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\Before;
use haddowg\JsonApi\Resource\Constraint\CompareField;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Constraint\EmailFormat;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\IpFormat;
use haddowg\JsonApi\Resource\Constraint\Max;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Constraint\SlugFormat;
use haddowg\JsonApi\Resource\Constraint\UlidFormat;
use haddowg\JsonApi\Resource\Constraint\UniqueItems;
use haddowg\JsonApi\Resource\Constraint\UrlFormat;
use haddowg\JsonApi\Resource\Constraint\UuidFormat;
use haddowg\JsonApi\Resource\Constraint\When;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\Email;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Ip;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Slug;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Field\Url;
use haddowg\JsonApi\Resource\Field\Uuid;
use haddowg\JsonApi\Tests\Double\ReversingIdEncoder;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Accessor::class)]
#[CoversClass(ArrayHash::class)]
#[CoversClass(ArrayList::class)]
#[CoversClass(Boolean::class)]
#[CoversClass(Date::class)]
#[CoversClass(DateTime::class)]
#[CoversClass(Decimal::class)]
#[CoversClass(Email::class)]
#[CoversClass(Id::class)]
#[CoversClass(Integer::class)]
#[CoversClass(Ip::class)]
#[CoversClass(Map::class)]
#[CoversClass(Slug::class)]
#[CoversClass(Str::class)]
#[CoversClass(Time::class)]
#[CoversClass(Url::class)]
#[CoversClass(Uuid::class)]
#[CoversClass(\haddowg\JsonApi\Resource\Field\AbstractFieldValue::class)]
final class FieldTest extends TestCase
{
    #[Test]
    public function makeSetsNameAndDefaultColumn(): void
    {
        $field = Str::make('title')->build();

        self::assertSame('title', $field->name());
        self::assertSame('title', $field->column());
    }

    #[Test]
    public function storedAsOverridesColumn(): void
    {
        $field = Str::make('title')->storedAs('post_title')->build();

        self::assertSame('title', $field->name());
        self::assertSame('post_title', $field->column());
    }

    #[Test]
    public function defaultFlags(): void
    {
        $field = Str::make('title')->build();

        self::assertFalse($field->isReadOnly(true));
        self::assertFalse($field->isReadOnly(false));
        self::assertFalse($field->isHidden());
        self::assertTrue($field->isSparseField());
        self::assertFalse($field->isSparseByDefault());
        self::assertFalse($field->isSortable());
        self::assertSame([], $field->constraints());
    }

    #[Test]
    public function readOnlyAppliesToBothContexts(): void
    {
        $field = Str::make('slug')->readOnly()->build();

        self::assertTrue($field->isReadOnly(true));
        self::assertTrue($field->isReadOnly(false));
    }

    #[Test]
    public function readOnlyOnCreateAndUpdateAreContextScoped(): void
    {
        self::assertTrue(Str::make('a')->readOnlyOnCreate()->build()->isReadOnly(true));
        self::assertFalse(Str::make('a')->readOnlyOnCreate()->build()->isReadOnly(false));
        self::assertFalse(Str::make('a')->readOnlyOnUpdate()->build()->isReadOnly(true));
        self::assertTrue(Str::make('a')->readOnlyOnUpdate()->build()->isReadOnly(false));
    }

    #[Test]
    public function writeOnlyDefaultsFalseAndIsTheInverseOfReadOnly(): void
    {
        self::assertFalse(Str::make('a')->build()->isWriteOnly());
        self::assertTrue(Str::make('password')->writeOnly()->build()->isWriteOnly());

        // Write-only is not read-only: it is still hydrated on both contexts.
        $field = Str::make('password')->writeOnly()->build();
        self::assertFalse($field->isReadOnly(true));
        self::assertFalse($field->isReadOnly(false));
    }

    #[Test]
    public function writeOnlyAfterReadOnlyThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be both write-only and read-only');

        Str::make('secret')->readOnly()->writeOnly();
    }

    #[Test]
    public function readOnlyAfterWriteOnlyThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be both read-only and write-only');

        Str::make('secret')->writeOnly()->readOnly();
    }

    #[Test]
    public function writeOnlyCombinesWithReadOnlyOnOneWriteContext(): void
    {
        foreach ([
            Str::make('a')->writeOnly()->readOnlyOnUpdate(),
            Str::make('a')->readOnlyOnUpdate()->writeOnly(),
        ] as $builder) {
            $field = $builder->build();
            self::assertTrue($field->isWriteOnly());
            self::assertFalse($field->isReadOnly(true));
            self::assertTrue($field->isReadOnly(false));
        }

        foreach ([
            Str::make('a')->writeOnly()->readOnlyOnCreate(),
            Str::make('a')->readOnlyOnCreate()->writeOnly(),
        ] as $builder) {
            $field = $builder->build();
            self::assertTrue($field->isWriteOnly());
            self::assertTrue($field->isReadOnly(true));
            self::assertFalse($field->isReadOnly(false));
        }
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function readOnlyOnEveryWrite(): iterable
    {
        yield 'create then update then write-only' => [static fn() => Str::make('a')->readOnlyOnCreate()->readOnlyOnUpdate()->writeOnly(), 'cannot be both write-only and read-only'];
        yield 'write-only then create then update' => [static fn() => Str::make('a')->writeOnly()->readOnlyOnCreate()->readOnlyOnUpdate(), 'readOnlyOnUpdate() was called on a write-only field'];
        yield 'write-only then update then create' => [static fn() => Str::make('a')->writeOnly()->readOnlyOnUpdate()->readOnlyOnCreate(), 'readOnlyOnCreate() was called on a write-only field'];
        yield 'update then write-only then create' => [static fn() => Str::make('a')->readOnlyOnUpdate()->writeOnly()->readOnlyOnCreate(), 'readOnlyOnCreate() was called on a write-only field'];
        yield 'create then write-only then read-only' => [static fn() => Str::make('a')->readOnlyOnCreate()->writeOnly()->readOnly(), 'readOnly() was called on a write-only field'];
    }

    #[Test]
    #[DataProvider('readOnlyOnEveryWrite')]
    public function writeOnlyThrowsOnceNoWriteAcceptsTheField(\Closure $declare, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $declare();
    }

    #[Test]
    public function flagBuilders(): void
    {
        self::assertTrue(Str::make('a')->hidden()->build()->isHidden());
        self::assertFalse(Str::make('a')->notSparseField()->build()->isSparseField());
        self::assertTrue(Str::make('a')->sparseByDefault()->build()->isSparseByDefault());
        self::assertTrue(Str::make('a')->sortable()->build()->isSortable());
    }

    #[Test]
    public function requiredAppendsConstraintWithAlwaysContext(): void
    {
        $constraints = Str::make('title')->required()->build()->constraints();

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Required::class, $constraints[0]);
        self::assertTrue($constraints[0]->context()->onCreate);
        self::assertTrue($constraints[0]->context()->onUpdate);
    }

    #[Test]
    public function requiredOnCreateAndUpdateScopeContext(): void
    {
        $create = Str::make('a')->requiredOnCreate()->build()->constraints()[0];
        self::assertTrue($create->context()->appliesTo(true));
        self::assertFalse($create->context()->appliesTo(false));

        $update = Str::make('a')->requiredOnUpdate()->build()->constraints()[0];
        self::assertFalse($update->context()->appliesTo(true));
        self::assertTrue($update->context()->appliesTo(false));
    }

    #[Test]
    public function onCreateBuilderScopesNestedConstraints(): void
    {
        $field = Str::make('title')->onCreate(static function (StrBuilder $f): void {
            $f->minLength(1)->maxLength(10);
        })->build();

        $constraints = $field->constraints();
        self::assertCount(2, $constraints);
        foreach ($constraints as $constraint) {
            self::assertTrue($constraint->context()->appliesTo(true));
            self::assertFalse($constraint->context()->appliesTo(false));
        }
    }

    #[Test]
    public function onUpdateBuilderScopesNestedConstraints(): void
    {
        $field = Str::make('title')->onUpdate(static function (StrBuilder $f): void {
            $f->maxLength(5);
        })->build();

        $constraint = $field->constraints()[0];
        self::assertFalse($constraint->context()->appliesTo(true));
        self::assertTrue($constraint->context()->appliesTo(false));
    }

    #[Test]
    public function whenFoldsBuilderConstraintsIntoASingleConditional(): void
    {
        $condition = static fn(mixed $value): bool => $value !== null;
        $field = Str::make('title')->when($condition, static function (StrBuilder $f): void {
            $f->minLength(3)->maxLength(10);
        })->build();

        $constraints = $field->constraints();
        self::assertCount(1, $constraints);

        $when = $constraints[0];
        self::assertInstanceOf(When::class, $when);
        self::assertSame($condition, $when->condition);

        $wrapped = \array_map(
            static fn(\haddowg\JsonApi\Resource\Constraint\ConstraintInterface $c): string => $c::class,
            $when->constraints,
        );
        self::assertSame([MinLength::class, MaxLength::class], $wrapped);
    }

    #[Test]
    public function whenScopesTheConditionalToTheActiveContext(): void
    {
        $field = Str::make('title')->onCreate(static function (StrBuilder $f): void {
            $f->when(static fn(mixed $v): bool => true, static function (StrBuilder $g): void {
                $g->minLength(3);
            });
        })->build();

        $constraint = $field->constraints()[0];
        self::assertInstanceOf(When::class, $constraint);
        self::assertTrue($constraint->context()->appliesTo(true));
        self::assertFalse($constraint->context()->appliesTo(false));
    }

    #[Test]
    public function nestedWhenBuildersCompose(): void
    {
        $field = Str::make('title')->when(static fn(mixed $v): bool => true, static function (StrBuilder $f): void {
            $f->minLength(1)->when(static fn(mixed $v): bool => true, static function (StrBuilder $g): void {
                $g->maxLength(5);
            });
        })->build();

        $constraints = $field->constraints();
        self::assertCount(1, $constraints);

        $outer = $constraints[0];
        self::assertInstanceOf(When::class, $outer);

        self::assertCount(2, $outer->constraints);
        self::assertInstanceOf(MinLength::class, $outer->constraints[0]);
        self::assertInstanceOf(When::class, $outer->constraints[1]);
    }

    #[Test]
    public function stringFluentConstraints(): void
    {
        $field = Str::make('a')->minLength(1)->maxLength(10)->pattern('^x')->build();
        $types = \array_map(static fn(\haddowg\JsonApi\Resource\Constraint\ConstraintInterface $c): string => $c::class, $field->constraints());

        self::assertSame([MinLength::class, MaxLength::class, \haddowg\JsonApi\Resource\Constraint\Pattern::class], $types);
    }

    #[Test]
    public function stringFormatShortcutsMatchDedicatedFields(): void
    {
        self::assertEquals(
            Str::make('c')->email()->build()->constraints(),
            Email::make('c')->build()->constraints(),
        );
        self::assertInstanceOf(EmailFormat::class, Str::make('c')->email()->build()->constraints()[0]);
        self::assertInstanceOf(UrlFormat::class, Url::make('c')->build()->constraints()[0]);
        self::assertInstanceOf(UuidFormat::class, Uuid::make('c')->build()->constraints()[0]);
        self::assertInstanceOf(SlugFormat::class, Slug::make('c')->build()->constraints()[0]);
        self::assertInstanceOf(IpFormat::class, Ip::make('c')->build()->constraints()[0]);
    }

    #[Test]
    public function emailStrictnessIsTypedOnTheConstraint(): void
    {
        $loose = Str::make('c')->email()->build()->constraints()[0];
        self::assertInstanceOf(EmailFormat::class, $loose);
        self::assertFalse($loose->strict);

        $strict = Str::make('c')->email(true)->build()->constraints()[0];
        self::assertInstanceOf(EmailFormat::class, $strict);
        self::assertTrue($strict->strict);

        // Email::strict() reconciles to a SINGLE strict EmailFormat, not a second rule.
        $email = Email::make('c')->strict()->build()->constraints();
        self::assertCount(1, $email);
        self::assertInstanceOf(EmailFormat::class, $email[0]);
        self::assertTrue($email[0]->strict);
    }

    #[Test]
    public function constrainAttachesArbitraryConstraints(): void
    {
        $custom = new class implements \haddowg\JsonApi\Resource\Constraint\ConstraintInterface {
            public function context(): \haddowg\JsonApi\Resource\Constraint\Context
            {
                return new \haddowg\JsonApi\Resource\Constraint\Context();
            }
        };

        $field = Str::make('x')->minLength(2)->constrain($custom)->build();

        $types = \array_map(
            static fn(\haddowg\JsonApi\Resource\Constraint\ConstraintInterface $c): string => $c::class,
            $field->constraints(),
        );
        self::assertSame([MinLength::class, $custom::class], $types);
        self::assertSame($custom, $field->constraints()[1]);
    }

    #[Test]
    public function compositionCombinatorsWrapTheirConstraints(): void
    {
        $sequential = Str::make('x')->sequentially(new MinLength(3), new MaxLength(10))->build()->constraints();
        self::assertCount(1, $sequential);
        self::assertInstanceOf(Sequentially::class, $sequential[0]);
        self::assertCount(2, $sequential[0]->constraints);

        $either = Str::make('x')->atLeastOneOf(new MinLength(3), new In(['n/a']))->build()->constraints();
        self::assertCount(1, $either);
        self::assertInstanceOf(AtLeastOneOf::class, $either[0]);
        self::assertCount(2, $either[0]->constraints);
    }

    #[Test]
    public function compareWithAttachesACrossFieldConstraint(): void
    {
        $compare = DateTime::make('endDate')->compareWith('startDate', Comparison::GreaterThan)->build()->constraints()[0];

        self::assertInstanceOf(CompareField::class, $compare);
        self::assertSame('startDate', $compare->field);
        self::assertSame(Comparison::GreaterThan, $compare->operator);
    }

    #[Test]
    public function urlAllowedSchemesNarrowsConstraint(): void
    {
        $constraint = Url::make('c')->allowedSchemes('https')->build()->constraints()[1];

        self::assertInstanceOf(UrlFormat::class, $constraint);
        self::assertSame(['https'], $constraint->allowedSchemes);
    }

    #[Test]
    public function ipVersionShortcuts(): void
    {
        self::assertSame(4, Ip::make('c')->v4()->build()->constraints()[1]->version ?? null);
        self::assertSame(6, Ip::make('c')->v6()->build()->constraints()[1]->version ?? null);
    }

    #[Test]
    public function serializeReadsFromArrayModel(): void
    {
        $field = Str::make('title')->build();

        self::assertSame('Hello', $field->serialize(['title' => 'Hello'], $this->request(), 'title'));
    }

    #[Test]
    public function serializeReadsFromObjectGetter(): void
    {
        $model = new class {
            public function getTitle(): string
            {
                return 'From getter';
            }
        };

        self::assertSame('From getter', Str::make('title')->build()->serialize($model, $this->request(), 'title'));
    }

    #[Test]
    public function serializeUsingOverridesAccessor(): void
    {
        $field = Str::make('title')->serializeUsing(static fn(): string => 'override')->build();

        self::assertSame('override', $field->serialize(['title' => 'ignored'], $this->request(), 'title'));
    }

    #[Test]
    public function computedFieldUsesExtractUsing(): void
    {
        $field = Str::make('preview')->computed()->extractUsing(
            static function (mixed $model): string {
                self::assertIsArray($model);
                $body = $model['body'];
                self::assertIsString($body);

                return \substr($body, 0, 3);
            },
        )->build();

        self::assertNull($field->column());
        self::assertSame('Hel', $field->serialize(['body' => 'Hello world'], $this->request(), 'preview'));
    }

    #[Test]
    public function computedUsingIsComputedReadOnlyAndDerivesItsValue(): void
    {
        $field = Str::make('displayName')->computedUsing(
            static function (mixed $model, mixed $request, string $name): string {
                self::assertIsArray($model);
                self::assertSame('displayName', $name);
                $first = $model['first'];
                $last = $model['last'];
                self::assertIsString($first);
                self::assertIsString($last);

                return $first . ' ' . $last;
            },
        )->build();

        // Sugar = computed() (no backing column) + the value closure + read-only on
        // BOTH create and update.
        self::assertNull($field->column());
        self::assertTrue($field->isReadOnly(true));
        self::assertTrue($field->isReadOnly(false));
        self::assertSame(
            'Ada Lovelace',
            $field->serialize(['first' => 'Ada', 'last' => 'Lovelace'], $this->request(), 'displayName'),
        );
    }

    #[Test]
    public function computedUsingFieldDoesNotHydrate(): void
    {
        $field = Str::make('displayName')->computedUsing(static fn(): string => 'x')->build();
        $model = ['displayName' => 'original'];

        // computed() => no backing column => hydrate is a no-op (and the field is
        // read-only anyway, so the resource never even reaches its hydrate()).
        self::assertSame($model, $field->hydrate($model, 'new', [], $this->request(), true));
    }

    #[Test]
    public function onRecordsTheBackingRelationAndKeepsTheBackingColumn(): void
    {
        $field = Str::make('authorName')->on('author')->build();

        self::assertSame('author', $field->relatedVia());
        // A flattened attribute still has its own backing member on the related model.
        self::assertSame('authorName', $field->column());
    }

    #[Test]
    public function onHonoursStoredAsForTheBackingColumn(): void
    {
        $field = Str::make('authorName')->on('author')->storedAs('name')->build();

        self::assertSame('author', $field->relatedVia());
        self::assertSame('name', $field->column());
    }

    #[Test]
    public function onAcceptsAMultiHopDotPath(): void
    {
        // A multi-hop chain is recorded verbatim; the backing member is still the
        // field's own column() on the FINAL related model.
        $field = Str::make('countryName')->on('publisher.country')->storedAs('name')->build();

        self::assertSame('publisher.country', $field->relatedVia());
        self::assertSame('name', $field->column());
    }

    #[Test]
    public function plainAttributeReportsNoRelatedVia(): void
    {
        self::assertNull(Str::make('title')->build()->relatedVia());
    }

    #[Test]
    public function onThenComputedUsingThrows(): void
    {
        $this->expectException(\LogicException::class);

        Str::make('authorName')->on('author')->computedUsing(static fn(): string => 'x');
    }

    #[Test]
    public function computedUsingThenOnThrows(): void
    {
        $this->expectException(\LogicException::class);

        Str::make('authorName')->computedUsing(static fn(): string => 'x')->on('author');
    }

    #[Test]
    public function onThenExtractUsingThrows(): void
    {
        $this->expectException(\LogicException::class);

        Str::make('authorName')->on('author')->extractUsing(static fn(): string => 'x');
    }

    #[Test]
    public function extractUsingThenOnThrows(): void
    {
        $this->expectException(\LogicException::class);

        Str::make('authorName')->extractUsing(static fn(): string => 'x')->on('author');
    }

    #[Test]
    public function integerCastsOnSerializeAndHydrate(): void
    {
        $field = Integer::make('count')->build();

        self::assertSame(5, $field->serialize(['count' => '5'], $this->request(), 'count'));

        $model = $field->hydrate(['count' => 0], '9', [], $this->request(), true);
        self::assertIsArray($model);
        self::assertSame(9, $model['count']);
    }

    #[Test]
    public function decimalCasts(): void
    {
        $field = Decimal::make('price')->build();

        self::assertSame(1.5, $field->serialize(['price' => '1.5'], $this->request(), 'price'));

        $model = $field->hydrate(['price' => 0], '2', [], $this->request(), true);
        self::assertIsArray($model);
        self::assertSame(2.0, $model['price']);
    }

    #[Test]
    public function booleanCasts(): void
    {
        $field = Boolean::make('active')->build();

        self::assertTrue($field->serialize(['active' => 1], $this->request(), 'active'));

        $model = $field->hydrate(['active' => true], 0, [], $this->request(), true);
        self::assertIsArray($model);
        self::assertFalse($model['active']);
    }

    #[Test]
    public function dateTimeSerializesAndHydrates(): void
    {
        $field = DateTime::make('publishedAt')->build();
        $date = new \DateTimeImmutable('2020-01-02T03:04:05+00:00');

        self::assertSame('2020-01-02T03:04:05+00:00', $field->serialize(['publishedAt' => $date], $this->request(), 'publishedAt'));

        $model = $field->hydrate(['publishedAt' => null], '2021-06-07T08:09:10+00:00', [], $this->request(), true);
        self::assertIsArray($model);
        $hydrated = $model['publishedAt'];
        self::assertInstanceOf(\DateTimeImmutable::class, $hydrated);
        self::assertSame('2021-06-07T08:09:10+00:00', $hydrated->format(\DateTimeInterface::ATOM));
    }

    #[Test]
    public function dateTimeRejectsAGarbageStringWithATyped422(): void
    {
        $field = DateTime::make('publishedAt')->build();

        try {
            $field->hydrate(['publishedAt' => null], 'banana', [], $this->request(), true);
            self::fail('Expected an AttributeValueInvalid to be thrown.');
        } catch (AttributeValueInvalid $e) {
            self::assertSame(422, $e->getStatusCode());
            $error = $e->getErrors()[0];
            self::assertSame('422', $error->status);
            self::assertSame('ATTRIBUTE_VALUE_INVALID', $error->code);
            self::assertNotNull($error->source);
            self::assertSame('/data/attributes/publishedAt', $error->source->pointer);
        }
    }

    #[Test]
    public function dateRejectsACalendarInvalidStringWithATyped422(): void
    {
        // Calendar-garbage (month 13, day 99) — a shape a regex cannot reject; the
        // inherited cast turns the raw parse failure into a typed 422 for Date too.
        $this->expectException(AttributeValueInvalid::class);

        Date::make('birthday')->build()->hydrate(['birthday' => null], '1997-13-99', [], $this->request(), true);
    }

    #[Test]
    public function dateTimeRejectsAnImpossibleDayWithATyped422RatherThanRollingItOver(): void
    {
        $field = DateTime::make('publishedAt')->build();

        foreach (['2026-02-30T00:00:00Z', '2026-02-29T12:00:00+01:00', '2026-04-31T10:00:00Z', '2026-02-28T24:00:00Z'] as $value) {
            try {
                $field->hydrate(['publishedAt' => null], $value, [], $this->request(), true);
                self::fail(\sprintf('Expected "%s" to be rejected.', $value));
            } catch (AttributeValueInvalid $e) {
                self::assertSame(422, $e->getStatusCode());
                $error = $e->getErrors()[0];
                self::assertSame('ATTRIBUTE_VALUE_INVALID', $error->code);
                self::assertNotNull($error->source);
                self::assertSame('/data/attributes/publishedAt', $error->source->pointer);
            }
        }
    }

    #[Test]
    public function dateRejectsAnImpossibleDayWithATyped422(): void
    {
        $this->expectException(AttributeValueInvalid::class);

        Date::make('birthday')->build()->hydrate(['birthday' => null], '2026-02-30', [], $this->request(), true);
    }

    #[Test]
    public function timeRejectsAGarbageStringWithATyped422(): void
    {
        // Date and Time extend DateTime and inherit deserializeValue — one fix covers all three.
        $this->expectException(AttributeValueInvalid::class);

        Time::make('opensAt')->build()->hydrate(['opensAt' => null], 'not-a-time', [], $this->request(), true);
    }

    #[Test]
    public function dateTimePassesNonStringAndEmptyValuesThroughUnchanged(): void
    {
        // Leniency preserved: an empty string and a non-string (wrong type) are not
        // the cast's concern — they pass through untouched, never a 422.
        $field = DateTime::make('publishedAt')->build();

        $empty = $field->hydrate(['publishedAt' => null], '', [], $this->request(), true);
        self::assertIsArray($empty);
        self::assertSame('', $empty['publishedAt']);

        $nonString = $field->hydrate(['publishedAt' => null], 123, [], $this->request(), true);
        self::assertIsArray($nonString);
        self::assertSame(123, $nonString['publishedAt']);
    }

    #[Test]
    public function dateUsesDateOnlyFormat(): void
    {
        $field = Date::make('birthday')->build();
        $date = new \DateTimeImmutable('2020-01-02T03:04:05+00:00');

        self::assertSame('2020-01-02', $field->serialize(['birthday' => $date], $this->request(), 'birthday'));
    }

    #[Test]
    public function timeUsesTimeOnlyFormat(): void
    {
        $field = Time::make('opensAt')->build();
        $date = new \DateTimeImmutable('2020-01-02T03:04:05+00:00');

        self::assertSame('03:04:05', $field->serialize(['opensAt' => $date], $this->request(), 'opensAt'));
    }

    #[Test]
    public function dateTimeBoundConstraints(): void
    {
        $field = DateTime::make('a')
            ->before(new \DateTimeImmutable('2030-01-01'))
            ->after(static fn(): \DateTimeImmutable => new \DateTimeImmutable('2000-01-01'))->build();

        self::assertInstanceOf(Before::class, $field->constraints()[0]);
        self::assertInstanceOf(After::class, $field->constraints()[1]);
    }

    #[Test]
    public function arrayListSerializesAndConstrains(): void
    {
        $field = ArrayList::make('tags')->minItems(1)->maxItems(5)->uniqueItems()->sorted()->build();

        self::assertSame(['a', 'b', 'c'], $field->serialize(['tags' => ['c', 'a', 'b']], $this->request(), 'tags'));

        $types = \array_map(static fn(\haddowg\JsonApi\Resource\Constraint\ConstraintInterface $c): string => $c::class, $field->constraints());
        self::assertContains(MaxItems::class, $types);
        self::assertContains(UniqueItems::class, $types);
    }

    #[Test]
    public function arrayHashSortsKeys(): void
    {
        $field = ArrayHash::make('meta')->sortKeys()->build();

        self::assertSame(['a' => 1, 'b' => 2], $field->serialize(['meta' => ['b' => 2, 'a' => 1]], $this->request(), 'meta'));
    }

    #[Test]
    public function mapSpreadsChildrenAcrossColumns(): void
    {
        $field = Map::make('address')->fields(
            Str::make('street'),
            Str::make('city'),
        )->build();

        $serialized = $field->serialize(
            ['street' => '1 High St', 'city' => 'London'],
            $this->request(),
            'address',
        );
        self::assertSame(['street' => '1 High St', 'city' => 'London'], $serialized);

        $model = $field->hydrate(
            ['street' => '', 'city' => ''],
            ['street' => '2 Low St', 'city' => 'Leeds'],
            [],
            $this->request(),
            true,
        );
        self::assertIsArray($model);
        self::assertSame('2 Low St', $model['street']);
        self::assertSame('Leeds', $model['city']);
    }

    #[Test]
    public function objReadsAndWritesChildrenWithinOneColumn(): void
    {
        // Unlike Map (children spread across the model's columns), Obj keeps the whole
        // object under ONE key, and its children address keys inside that value.
        $field = Obj::make('address')->fields(
            Str::make('street'),
            Str::make('city'),
        )->build();

        $serialized = $field->serialize(
            ['address' => ['street' => '1 High St', 'city' => 'London']],
            $this->request(),
            'address',
        );
        self::assertSame(['street' => '1 High St', 'city' => 'London'], $serialized);

        $model = $field->hydrate(
            [],
            ['street' => '2 Low St', 'city' => 'Leeds'],
            [],
            $this->request(),
            true,
        );
        self::assertIsArray($model);
        self::assertSame(['street' => '2 Low St', 'city' => 'Leeds'], $model['address']);
    }

    #[Test]
    public function objPartialPatchMergesPerChild(): void
    {
        // A PATCH supplying only `city` keeps the stored `street` — per-child merge,
        // the single-value twin of Map's per-column merge.
        $field = Obj::make('address')->fields(
            Str::make('street'),
            Str::make('city'),
        )->build();

        $model = $field->hydrate(
            ['address' => ['street' => '1 High St', 'city' => 'London']],
            ['city' => 'Leeds'],
            [],
            $this->request(),
            false,
        );

        self::assertIsArray($model);
        self::assertSame(['street' => '1 High St', 'city' => 'Leeds'], $model['address']);
    }

    #[Test]
    public function objExplicitNullClearsTheObjectAndSerializesAsNull(): void
    {
        $field = Obj::make('address')->fields(Str::make('street')->build())->build();

        self::assertNull($field->serialize(['address' => null], $this->request(), 'address'));

        $model = $field->hydrate(
            ['address' => ['street' => '1 High St']],
            null,
            [],
            $this->request(),
            false,
        );
        self::assertIsArray($model);
        self::assertNull($model['address']);
    }

    #[Test]
    public function objGatesReadOnlyAndSkipsWriteOnlyChildren(): void
    {
        $field = Obj::make('account')->fields(
            Str::make('name'),
            Str::make('role')->readOnly(),
            Str::make('secret')->writeOnly(),
        )->build();

        // Write-only child never rendered.
        $nested = $field->serialize(
            ['account' => ['name' => 'ada', 'role' => 'user', 'secret' => 's3cr3t']],
            $this->request(),
            'account',
        );
        self::assertSame(['name' => 'ada', 'role' => 'user'], $nested);

        // Read-only child not written; write-only child still hydrated.
        $model = $field->hydrate(
            ['account' => ['name' => 'ada', 'role' => 'user', 'secret' => 'old']],
            ['name' => 'grace', 'role' => 'admin', 'secret' => 'new'],
            [],
            $this->request(),
            false,
        );
        self::assertIsArray($model);
        $account = $model['account'];
        self::assertIsArray($account);
        self::assertSame('grace', $account['name']);
        self::assertSame('user', $account['role'], 'a read-only Obj child must not be overwritten');
        self::assertSame('new', $account['secret'], 'a write-only Obj child is still hydrated');
    }

    #[Test]
    public function oneOfSerializesTheActiveVariantSelectedByTheDiscriminator(): void
    {
        $field = $this->block();

        $rendered = $field->serialize(
            ['block' => ['kind' => 'image', 'src' => 'https://x/a.png', 'alt' => 'A photo']],
            $this->request(),
            'block',
        );

        self::assertSame(['kind' => 'image', 'src' => 'https://x/a.png', 'alt' => 'A photo'], $rendered);
    }

    #[Test]
    public function oneOfHydratesOnlyTheSelectedVariantsChildren(): void
    {
        $field = $this->block();

        $model = $field->hydrate(
            [],
            ['kind' => 'heading', 'text' => 'Hello', 'level' => 2, 'src' => 'ignored'],
            [],
            $this->request(),
            true,
        );

        self::assertIsArray($model);
        // Only the heading variant's children (text, level) hydrate; `src` (an image
        // child) is not part of this variant and is dropped.
        self::assertSame(['kind' => 'heading', 'text' => 'Hello', 'level' => 2], $model['block']);
    }

    #[Test]
    public function oneOfSwitchingVariantStartsFreshRatherThanMerging(): void
    {
        $field = $this->block();

        $model = $field->hydrate(
            ['block' => ['kind' => 'heading', 'text' => 'Old', 'level' => 1]],
            ['kind' => 'image', 'src' => 'https://x/b.png'],
            [],
            $this->request(),
            false,
        );

        self::assertIsArray($model);
        // The prior heading keys (text, level) do not linger after switching to image;
        // only the supplied image children are written.
        self::assertSame(['kind' => 'image', 'src' => 'https://x/b.png'], $model['block']);
    }

    #[Test]
    public function oneOfPartialPatchWithoutRestatingTheDiscriminatorMergesTheStoredVariant(): void
    {
        $field = $this->block();

        $model = $field->hydrate(
            ['block' => ['kind' => 'image', 'src' => 'https://x/a.png', 'alt' => 'Old alt']],
            ['alt' => 'New alt'],
            [],
            $this->request(),
            false,
        );

        self::assertIsArray($model);
        self::assertSame(['kind' => 'image', 'src' => 'https://x/a.png', 'alt' => 'New alt'], $model['block']);
    }

    #[Test]
    public function oneOfRendersAnUnknownDiscriminatorValueAsIs(): void
    {
        $field = $this->block();
        $stored = ['kind' => 'video', 'url' => 'https://x/v.mp4'];

        self::assertSame($stored, $field->serialize(['block' => $stored], $this->request(), 'block'));
    }

    private function block(): OneOf
    {
        return OneOf::make('block')->discriminator('kind')
            ->variant('heading', Str::make('text')->build(), Integer::make('level')->build())
            ->variant('image', Url::make('src')->build(), Str::make('alt')->build())->build();
    }

    #[Test]
    public function mapGatesReadOnlyChildrenOnHydrate(): void
    {
        // A read-only child must not be writable through the nested object — the
        // Map gates it the same way the resource gates a top-level field.
        $field = Map::make('settings')->fields(
            Str::make('name'),
            Str::make('role')->readOnly(),
        )->build();

        $model = $field->hydrate(
            ['name' => 'old', 'role' => 'user'],
            ['name' => 'new', 'role' => 'admin'],
            [],
            $this->request(),
            true,
        );

        self::assertIsArray($model);
        self::assertSame('new', $model['name']);
        self::assertSame('user', $model['role'], 'a read-only Map child must not be overwritten');
    }

    #[Test]
    public function mapSkipsWriteOnlyChildrenOnSerialize(): void
    {
        // A write-only child is accepted on write but never rendered — the Map
        // skips it the same way the resource skips a top-level write-only field.
        $field = Map::make('credentials')->fields(
            Str::make('username'),
            Str::make('secret')->writeOnly(),
        )->build();

        $nested = $field->serialize(
            ['username' => 'ada', 'secret' => 's3cr3t'],
            $this->request(),
            'credentials',
        );

        self::assertSame(['username' => 'ada'], $nested);

        // But it is still hydrated through the nested object.
        $model = $field->hydrate(
            ['username' => 'old', 'secret' => 'old'],
            ['username' => 'new', 'secret' => 'new'],
            [],
            $this->request(),
            true,
        );
        self::assertIsArray($model);
        self::assertSame('new', $model['secret'], 'a write-only Map child is still hydrated');
    }

    #[Test]
    public function idDefaultsToIdName(): void
    {
        $field = Id::make()->build();

        self::assertSame('id', $field->name());
        self::assertSame('42', $field->serialize(['id' => 42], $this->request(), 'id'));
    }

    #[Test]
    public function idFormatShortcuts(): void
    {
        self::assertInstanceOf(UuidFormat::class, Id::make()->uuid()->build()->constraints()[0]);
        self::assertInstanceOf(UlidFormat::class, Id::make()->ulid()->build()->constraints()[0]);
        self::assertInstanceOf(\haddowg\JsonApi\Resource\Constraint\Pattern::class, Id::make()->numeric()->build()->constraints()[0]);
    }

    #[Test]
    public function idFormatShortcutsAlsoSetTheRoutePattern(): void
    {
        self::assertNull(Id::make()->build()->routePattern());
        self::assertSame(Id::UUID_FORMAT_PATTERN, Id::make()->uuid()->build()->routePattern());
        self::assertSame(Id::ULID_FORMAT_PATTERN, Id::make()->ulid()->build()->routePattern());
        self::assertSame(Id::NUMERIC_FORMAT_PATTERN, Id::make()->numeric()->build()->routePattern());
    }

    #[Test]
    public function idPatternStripsAnchorsForTheRoutePatternButKeepsTheAnchoredConstraint(): void
    {
        $field = Id::make()->pattern('^[a-z0-9]+$')->build();

        self::assertSame('[a-z0-9]+', $field->routePattern());
        self::assertInstanceOf(\haddowg\JsonApi\Resource\Constraint\Pattern::class, $field->constraints()[0]);
        self::assertSame('^[a-z0-9]+$', $field->constraints()[0]->regex);
    }

    #[Test]
    public function idMatchAsSetsTheRoutePatternWithoutAConstraint(): void
    {
        $field = Id::make()->matchAs('\d+')->build();

        self::assertSame('\d+', $field->routePattern());
        self::assertSame([], $field->constraints());
    }

    #[Test]
    public function idUlidPatternMatchesAValidUlidCaseInsensitively(): void
    {
        $pattern = '/^' . Id::ULID_FORMAT_PATTERN . '$/';

        self::assertSame(1, \preg_match($pattern, '01ARZ3NDEKTSV4RRFFQ69G5FAV'));
        self::assertSame(1, \preg_match($pattern, \strtolower('01ARZ3NDEKTSV4RRFFQ69G5FAV')));
        self::assertSame(0, \preg_match($pattern, 'not-a-ulid'));
    }

    #[Test]
    public function idEncoderRoundTripsOnSerialize(): void
    {
        $field = Id::make()->encodeUsing(new ReversingIdEncoder())->build();

        self::assertSame($field->encoder(), $field->encoder());
        self::assertNotNull($field->encoder());
        // The domain object holds the storage key; serialize emits the wire id.
        self::assertSame('54321', $field->serializeWithoutRequest(['id' => '12345']));
    }

    #[Test]
    public function idWithoutAnEncoderSerializesTheRawId(): void
    {
        self::assertNull(Id::make()->build()->encoder());
        self::assertSame('42', Id::make()->build()->serializeWithoutRequest(['id' => 42]));
    }

    #[Test]
    public function integerInConstraint(): void
    {
        $field = Integer::make('rank')->in([1, 2, 3])->build();

        self::assertInstanceOf(In::class, $field->constraints()[0]);
        self::assertSame([1, 2, 3], $field->constraints()[0]->values);
    }

    #[Test]
    public function decimalMaxConstraint(): void
    {
        $field = Decimal::make('price')->max(99.99)->build();

        self::assertInstanceOf(Max::class, $field->constraints()[0]);
        self::assertSame(99.99, $field->constraints()[0]->value);
    }

    #[Test]
    public function hydrateRespectsFillUsing(): void
    {
        $field = Str::make('name')->fillUsing(
            static function (mixed $model, mixed $value): array {
                self::assertIsArray($model);
                self::assertIsString($value);
                $model['name'] = \strtoupper($value);

                return $model;
            },
        )->build();

        $model = $field->hydrate(['name' => ''], 'bob', [], $this->request(), true);
        self::assertIsArray($model);
        self::assertSame('BOB', $model['name']);
    }

    #[Test]
    public function hydrateUsesDeserializeUsing(): void
    {
        $field = Str::make('name')->deserializeUsing(static function (mixed $v): string {
            self::assertIsString($v);

            return \trim($v);
        })->build();

        $model = $field->hydrate(['name' => ''], '  bob  ', [], $this->request(), true);
        self::assertIsArray($model);
        self::assertSame('bob', $model['name']);
    }

    #[Test]
    public function computedFieldWithoutFillHookDoesNotHydrate(): void
    {
        $field = Str::make('preview')->computed()->build();
        $model = ['preview' => 'original'];

        self::assertSame($model, $field->hydrate($model, 'new', [], $this->request(), true));
    }

    private function request(): StubJsonApiRequest
    {
        return new StubJsonApiRequest();
    }
}
