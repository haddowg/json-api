<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\EmailFormat;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Pattern;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Constraint\UuidFormat;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Keywords;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeServerMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata\FakeTypeMetadata;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A document carries the combined constraints contract only when some value holds its
 * repeated constraints through more than one condition, or a nullable value moves a
 * condition `null` could fail beside a `null` branch.
 */
#[CoversClass(SchemaProjector::class)]
#[CoversClass(OpenApiProjector::class)]
#[CoversClass(EnumComponentCollector::class)]
#[CoversClass(GeneratorContract::class)]
#[CoversClass(Schema::class)]
final class CombinedConstraintsContractTest extends TestCase
{
    /**
     * @return iterable<string, array{FieldInterface}>
     */
    public static function combining(): iterable
    {
        yield 'two atLeastOneOf' => [Str::make('code')->atLeastOneOf(new MinLength(5), new In(['x']))->atLeastOneOf(new MaxLength(1), new In(['y']))->build()];
        yield 'two shapes of different combinators' => [Str::make('code')
            ->constrain(Shape::oneOf(Schema::create()->withMinLength(3), Schema::create()->withEnum(['x'])))
            ->constrain(Shape::anyOf(Schema::create()->withMaxLength(4)))
            ->build()];
        yield 'two patterns' => [Str::make('code')->pattern('^a')->pattern('z$')->build()];
        yield 'two fractional multiples' => [Decimal::make('ratio')->multipleOf(0.5)->multipleOf(0.3)->build()];
        yield 'two formats' => [Str::make('code')->constrain(new UuidFormat())->constrain(new EmailFormat())->build()];
        yield 'a pattern beside an enum reference' => [Str::make('status')->pattern('^a')->enum(Status::class)->pattern('d$')->build()];
        yield 'an atLeastOneOf beside an enum reference' => [Str::make('status')->enum(Status::class)->atLeastOneOf(new MinLength(6), new In(['draft']))->atLeastOneOf(new MaxLength(5), new In(['archived']))->build()];
        yield 'list items' => [ArrayList::make('words')->each(new Pattern('^a'))->each(new Pattern('z$'))->build()];
        yield 'a nested child' => [Obj::make('review')->fields(Str::make('code')->pattern('^a')->pattern('z$'))->build()];
        yield 'a nullable oneOf null could match' => [Str::make('code')->nullable()->constrain(Shape::oneOf(Schema::create()->withMaxLength(2), Schema::create()->withMinLength(5)))->build()];
        yield 'a nullable not' => [Str::make('code')->nullable()->constrain(new Keywords(['not' => ['minLength' => 3]]))->build()];
        yield 'a nullable const' => [Str::make('code')->nullable()->constrain(new Keywords(['const' => 'fixed']))->build()];
    }

    #[Test]
    #[DataProvider('combining')]
    public function aValueCombiningRepeatedConstraintsRaisesTheContract(FieldInterface $field): void
    {
        self::assertSame(\max(GeneratorContract::BASELINE, GeneratorContract::COMBINED_CONSTRAINTS), $this->contract([$field]));
    }

    /**
     * @return iterable<string, array{FieldInterface}>
     */
    public static function single(): iterable
    {
        yield 'one atLeastOneOf' => [Str::make('code')->atLeastOneOf(new MinLength(5), new In(['x']))->build()];
        yield 'one shape' => [Str::make('code')->constrain(Shape::allOf(Schema::create()->withMinLength(3), Schema::create()->withMaxLength(9)))->build()];
        yield 'one pattern repeated' => [Str::make('code')->pattern('^a')->pattern('^a')->build()];
        yield 'two integer multiples' => [Integer::make('step')->multipleOf(4)->multipleOf(6)->build()];
        yield 'two bounds' => [Str::make('code')->minLength(2)->minLength(5)->maxLength(9)->build()];
        yield 'two notIn' => [Str::make('code')->notIn(['a'])->notIn(['b'])->build()];
        yield 'a pattern beside an enum reference' => [Str::make('status')->pattern('^a')->enum(Status::class)->build()];
        yield 'a nullable oneOf over enums' => [Str::make('code')->nullable()->constrain(Shape::oneOf(Schema::create()->withEnum(['a']), Schema::create()->withEnum(['b'])))->build()];
        yield 'a nullable atLeastOneOf' => [Str::make('code')->nullable()->atLeastOneOf(new MinLength(5), new In(['x']))->build()];
        yield 'a nullable allOf' => [Str::make('code')->nullable()->constrain(Shape::allOf(Schema::create()->withEnum(['a', 'b']), Schema::create()->withEnum(['b', 'c'])))->build()];
        yield 'a nullable notIn' => [Str::make('code')->nullable()->notIn(['x'])->build()];
        yield 'a nullable null const' => [Str::make('code')->nullable()->constrain(new Keywords(['const' => null]))->build()];
    }

    #[Test]
    #[DataProvider('single')]
    public function aValueHoldingOneConditionPerKeywordKeepsTheBaseline(FieldInterface $field): void
    {
        self::assertSame(GeneratorContract::BASELINE, $this->contract([$field]));
    }

    #[Test]
    public function aFilterCombiningRepeatedConstraintsRaisesTheContract(): void
    {
        $filter = Where::make('code')->constrain(new Pattern('^a'))->constrain(new Pattern('z$'))->build();

        self::assertSame(\max(GeneratorContract::BASELINE, GeneratorContract::COMBINED_CONSTRAINTS), $this->contract([], [$filter]));
    }

    /**
     * @param list<FieldInterface>                                     $fields
     * @param list<\haddowg\JsonApi\Resource\Filter\FilterInterface> $filters
     */
    private function contract(array $fields, array $filters = []): mixed
    {
        $type = FakeTypeMetadata::resource(type: 'articles', fields: [Id::make()->build(), ...$fields], filters: $filters);
        $document = (new OpenApiProjector())->project(new FakeServerMetadata(title: 'Combined', version: '1.0.0', types: [$type]))->toArray();
        self::assertIsArray($document['info']);
        self::assertIsArray($document['info']['x-generator']);

        return $document['info']['x-generator']['contract'];
    }
}
