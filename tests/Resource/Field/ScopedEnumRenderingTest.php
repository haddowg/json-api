<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\ArrayListBuilder;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Visibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A read renders every case of any enum a field declares, on any write, as its backing
 * value, so which enum the field declares first does not change what a read sends, even
 * where the read schema references another enum.
 */
#[CoversClass(AbstractFieldValue::class)]
#[CoversClass(ArrayList::class)]
final class ScopedEnumRenderingTest extends TestCase
{
    #[Test]
    public function anUpdateEnumBeforeAWholeWriteOneRendersEitherEnumsCaseAsItsValue(): void
    {
        $field = Str::make('state')
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->in([Visibility::Published]))
            ->enum(Status::class)
            ->build();

        self::assertSame('#/components/schemas/Status', $this->readReference($field));
        self::assertSame('published', $field->serializeWithoutRequest(['state' => Visibility::Published]));
        self::assertSame('published', $field->serializeWithoutRequest(['state' => Status::Published]));
    }

    #[Test]
    public function anUpdateEachBeforeAWholeWriteOneRendersEitherEnumsCasesAsTheirValues(): void
    {
        $field = ArrayList::make('states')
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['published'], enumClass: Visibility::class)))
            ->each(new In(['draft', 'published'], enumClass: Status::class))
            ->build();

        $items = $this->readSchema($field)['items'] ?? null;
        self::assertSame(['type' => 'string', 'enum' => ['draft', 'published'], 'allOf' => [['$ref' => '#/components/schemas/Status']]], $items);
        self::assertSame(
            ['published', 'draft'],
            $field->serializeWithoutRequest(['states' => [Visibility::Published, Status::Draft]]),
        );
    }

    #[Test]
    public function anEnumDeclaredOnlyForUpdatesStillRendersItsCasesAsValues(): void
    {
        $field = Str::make('state')
            ->onUpdate(static fn(StrBuilder $field): StrBuilder => $field->enum(Status::class))
            ->build();
        $list = ArrayList::make('states')
            ->onUpdate(static fn(ArrayListBuilder $field): ArrayListBuilder => $field->each(new In(['draft'], enumClass: Status::class)))
            ->build();

        self::assertSame(['type' => ['string', 'null']], $this->readSchema($field));
        self::assertSame('archived', $field->serializeWithoutRequest(['state' => Status::Archived]));
        self::assertSame(['draft'], $list->serializeWithoutRequest(['states' => [Status::Draft]]));
    }

    private function readReference(FieldInterface $field): mixed
    {
        $schema = $this->readSchema($field);
        $anyOf = $schema['anyOf'] ?? null;
        self::assertIsArray($anyOf);
        self::assertIsArray($anyOf[0]);

        return $anyOf[0]['$ref'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readSchema(FieldInterface $field): array
    {
        $attributes = (new SchemaProjector())->projectAttributes([$field], RepresentationContext::Read, new EnumComponentCollector())->toArray();
        $properties = $attributes['properties'] ?? null;
        self::assertIsArray($properties);
        $schema = \json_decode(\json_encode($properties[$field->name()] ?? null, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        /** @var array<string, mixed> */
        return $schema;
    }
}
