<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi;

use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\OpenApi\TypedDocumentMeta;
use haddowg\JsonApi\Resource\DocumentMeta;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\ObjBuilder;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Field\UnionBuilder;
use haddowg\JsonApi\Tests\OpenApi\Fixture\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A constraint scoped to one write says what that write accepts, so it never narrows a
 * read, even on a field only that write can set. Each case pins the read without the
 * keyword and both write bodies exactly as they project.
 */
#[CoversClass(SchemaProjector::class)]
#[Group('spec:document-structure')]
final class WriteScopedReadNarrowingTest extends TestCase
{
    /**
     * The one attribute's schema in each representation, keyed `read`, `create` and
     * `update`. A representation the field is absent from is `null`.
     *
     * @return array{read: mixed, create: mixed, update: mixed}
     */
    private function project(FieldBuilderInterface $builder, ?EnumComponentCollector $collector = null): array
    {
        $field = $builder->build();
        $schemas = [];
        foreach (['read' => RepresentationContext::Read, 'create' => RepresentationContext::Create, 'update' => RepresentationContext::Update] as $key => $context) {
            $properties = (new SchemaProjector())->projectAttributes([$field], $context, $collector)->toArray()['properties'] ?? [];
            self::assertIsArray($properties);
            $schemas[$key] = $properties[$field->name()] ?? null;
        }

        return $schemas;
    }

    #[Test]
    public function anUpdateOnlyInOnAFieldOnlyAnUpdateSetsReadsAsTheFullEnum(): void
    {
        $schemas = $this->project(
            Str::make('status')->readOnlyOnCreate()->enum(Status::class)->onUpdate(static function (StrBuilder $f): void {
                $f->in(['published']);
            }),
        );

        self::assertIsArray($schemas['read']);
        self::assertSame(['draft', 'published', 'archived', null], $schemas['read']['enum'] ?? null);
        self::assertNull($schemas['create']);
        self::assertSame(['published'], \is_array($schemas['update']) ? $schemas['update']['enum'] ?? null : null);
    }

    #[Test]
    public function aCreateOnlyMinimumLeavesTheReadAlone(): void
    {
        $schemas = $this->project(
            Integer::make('revision')->readOnlyOnUpdate()->onCreate(static function (IntegerBuilder $f): void {
                $f->min(1);
            }),
        );

        self::assertSame(['type' => ['integer', 'null']], $schemas['read']);
        self::assertSame(['type' => 'integer', 'minimum' => 1], $schemas['create']);
        self::assertNull($schemas['update']);
    }

    #[Test]
    public function aCreateOnlyLengthLeavesTheReadAlone(): void
    {
        $schemas = $this->project(
            Str::make('code')->readOnlyOnUpdate()->onCreate(static function (StrBuilder $f): void {
                $f->minLength(2)->maxLength(8);
            }),
        );

        self::assertSame(['type' => ['string', 'null']], $schemas['read']);
        self::assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 8], $schemas['create']);
    }

    #[Test]
    public function aCreateOnlyRequiredAddsNoNonEmptyKeywordToTheRead(): void
    {
        $string = $this->project(Str::make('name')->readOnlyOnUpdate()->requiredOnCreate()->guaranteed());
        $list = $this->project(ArrayList::make('tags')->readOnlyOnUpdate()->requiredOnCreate()->guaranteed());
        $object = $this->project(Obj::make('box')->readOnlyOnUpdate()->requiredOnCreate()->guaranteed()->fields(Str::make('a')));

        self::assertSame(['type' => 'string'], $string['read']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $string['create']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $list['read']);
        self::assertSame(['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']], $list['create']);
        self::assertIsArray($object['read']);
        self::assertArrayNotHasKey('minProperties', $object['read']);
        self::assertIsArray($object['create']);
        self::assertSame(1, $object['create']['minProperties'] ?? null);
    }

    #[Test]
    public function aCreateOnlyRequiredAddsNoNonEmptyKeywordToANamedShapesRead(): void
    {
        $schemas = $this->project(
            Obj::make('named')->readOnlyOnUpdate()->requiredOnCreate()->guaranteed()->component('Named')->fields(Str::make('a')),
            new EnumComponentCollector(),
        );

        self::assertSame(['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/Named']]], $schemas['read']);
        self::assertSame(['type' => 'object', 'minProperties' => 1, 'allOf' => [['$ref' => '#/components/schemas/NamedCreate']]], $schemas['create']);
    }

    #[Test]
    public function aUnionMembersCreateOnlyBoundLeavesTheReadAlone(): void
    {
        $schemas = $this->project(
            Union::make('value')->readOnlyOnUpdate()->of(
                Str::make()->onCreate(static function (StrBuilder $f): void {
                    $f->maxLength(5);
                }),
                Integer::make(),
            ),
        );

        self::assertSame(['type' => ['string', 'integer', 'null']], $schemas['read']);
        self::assertSame(['type' => ['string', 'integer'], 'maxLength' => 5], $schemas['create']);
    }

    #[Test]
    public function aListElementsCreateOnlyConstraintsLeaveTheReadAlone(): void
    {
        $union = $this->project(
            ArrayList::make('values')->readOnlyOnUpdate()->of(
                Union::make('value')->of(Str::make(), Integer::make())->onCreate(static function (UnionBuilder $f): void {
                    $f->in(['a', 1]);
                }),
            ),
        );
        $object = $this->project(
            ArrayList::make('rows')->readOnlyOnUpdate()->of(
                Obj::make('row')->fields(Str::make('a'))->onCreate(static function (ObjBuilder $f): void {
                    $f->minProperties(1);
                }),
            ),
        );

        self::assertSame(['type' => ['array', 'null'], 'items' => ['type' => ['string', 'integer']]], $union['read']);
        self::assertSame(['type' => 'array', 'items' => ['type' => ['string', 'integer'], 'enum' => ['a', 1]]], $union['create']);
        self::assertIsArray($object['read']);
        self::assertIsArray($object['read']['items'] ?? null);
        self::assertArrayNotHasKey('minProperties', $object['read']['items']);
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'object', 'minProperties' => 1, 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false]],
            $object['create'],
        );
    }

    #[Test]
    public function anUnscopedConstraintStillNarrowsTheRead(): void
    {
        $bound = $this->project(Str::make('label')->readOnlyOnUpdate()->maxLength(9));
        $enum = $this->project(Str::make('status')->readOnlyOnCreate()->in(['open', 'closed']));
        $required = $this->project(Str::make('name')->required()->guaranteed());

        self::assertSame(['type' => ['string', 'null'], 'maxLength' => 9], $bound['read']);
        self::assertSame(['type' => 'string', 'maxLength' => 9], $bound['create']);
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['open', 'closed', null]], $enum['read']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $required['read']);
    }

    #[Test]
    public function aFieldEveryCreateRequiresStillReadsNullable(): void
    {
        $schemas = $this->project(Str::make('title')->required());

        // A create had to send a value, but nothing stops the server rendering `null`.
        self::assertSame(['type' => ['string', 'null'], 'minLength' => 1], $schemas['read']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['create']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['update']);
    }

    #[Test]
    public function aGuaranteedFieldEveryCreateRequiresReadsNonNull(): void
    {
        $schemas = $this->project(Str::make('title')->required()->guaranteed());

        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['read']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['create']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['update']);
    }

    #[Test]
    public function aRequiredMemberOfResponseMetaReadsNonNull(): void
    {
        $meta = new DocumentMeta([Integer::make('marked')->required()->min(0), Integer::make('skipped')->min(0), Str::make('note')->required()->nullable()]);
        $schema = TypedDocumentMeta::schema(Schema::ref('#/components/schemas/Document'), $meta, new SchemaProjector())->toArray();
        $properties = self::at($schema, 'allOf', 1, 'properties', 'meta', 'properties');
        self::assertIsArray($properties);

        // No client writes a response's meta, so required() promises the value.
        self::assertSame(['type' => 'integer', 'minimum' => 0], $properties['marked'] ?? null);
        self::assertSame(['type' => ['integer', 'null'], 'minimum' => 0], $properties['skipped'] ?? null);
        self::assertSame(['type' => ['string', 'null'], 'minLength' => 1], $properties['note'] ?? null);
        self::assertSame([], $meta->violations(['marked' => 1, 'skipped' => null, 'note' => null]));
        self::assertSame(['the member "marked" is null, not integer'], $meta->violations(['marked' => null, 'note' => null]));
    }

    #[Test]
    public function aRequiredReadOnlyFieldReadsNonNull(): void
    {
        $schemas = $this->project(Str::make('reference')->readOnly()->required());
        $member = $this->project(Obj::make('origin')->readOnly()->fields(Str::make('code')->required()));

        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['read']);
        self::assertNull($schemas['create']);
        self::assertSame(['type' => 'string', 'minLength' => 1], self::at($member['read'], 'properties', 'code'));
    }

    #[Test]
    public function aWritableFieldRequiredOnCreateStillReadsNullable(): void
    {
        $schemas = $this->project(Str::make('title')->requiredOnCreate());

        self::assertSame(['type' => ['string', 'null']], $schemas['read']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $schemas['create']);
        self::assertSame(['type' => 'string'], $schemas['update']);
    }

    /**
     * The value at `$path` inside a decoded schema, asserting each step is an array.
     */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
