<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Exception\AttributeWriteProhibited;
use haddowg\JsonApi\OpenApi\EnumComponentCollector;
use haddowg\JsonApi\OpenApi\RepresentationContext;
use haddowg\JsonApi\OpenApi\SchemaProjector;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AdditionalProperties;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Internal\FieldDefaults;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\MetaShape;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApi\Tests\Double\StubJsonApiRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A field's `default()`: the value a create stores for an attribute the request leaves
 * out, and the `default` its create schema documents.
 */
#[CoversClass(FieldDefaults::class)]
#[CoversClass(AbstractResource::class)]
#[CoversClass(SchemaProjector::class)]
final class FieldDefaultTest extends TestCase
{
    // ---- what a create stores ------------------------------------------------

    /**
     * @return iterable<string, array{FieldBuilderInterface, mixed, mixed}> the field, what is stored, what the document shows
     */
    public static function everyFieldType(): iterable
    {
        yield 'string' => [Str::make('value')->default('draft'), 'draft', 'draft'];
        yield 'enum case' => [Str::make('value')->enum(Shade::class)->default(Shade::Dark), Shade::Dark, 'dark'];
        yield 'enum value' => [Str::make('value')->enum(Shade::class)->default('light'), Shade::Light, 'light'];
        yield 'integer' => [Integer::make('value')->default(5), 5, 5];
        yield 'decimal' => [Decimal::make('value')->default(1.5), 1.5, 1.5];
        yield 'boolean' => [Boolean::make('value')->default(false), false, false];
        yield 'null' => [Str::make('value')->nullable()->default(null), null, null];
        yield 'list' => [ArrayList::make('value')->default(['rock']), ['rock'], ['rock']];
        yield 'empty list' => [ArrayList::make('value')->default([]), [], []];
        yield 'free-form object' => [ArrayHash::make('value')->default(['a' => 1]), ['a' => 1], ['a' => 1]];
        yield 'empty free-form object' => [ArrayHash::make('value')->default([]), [], new \stdClass()];
        yield 'object' => [
            Obj::make('value')->fields(Str::make('label'), Boolean::make('public')->default(true))->default(['label' => 'EMI']),
            ['label' => 'EMI', 'public' => true],
            ['label' => 'EMI', 'public' => true],
        ];
        yield 'empty object' => [Obj::make('value')->fields(Str::make('label'))->default([]), [], new \stdClass()];
        yield 'list of objects' => [
            ArrayList::make('value')->of(Obj::make('item')->fields(Str::make('label')))->default([['label' => 'EMI'], []]),
            [['label' => 'EMI'], []],
            [['label' => 'EMI'], new \stdClass()],
        ];
        yield 'one of' => [
            OneOf::make('value')->discriminator('kind')->variant('cd', Obj::make('cd')->fields(Integer::make('discs')))->default(['kind' => 'cd', 'discs' => 2]),
            ['kind' => 'cd', 'discs' => 2],
            ['kind' => 'cd', 'discs' => 2],
        ];
        yield 'union' => [Union::make('value')->of(Str::make(), Integer::make())->default(3), 3, 3];
    }

    #[Test]
    #[DataProvider('everyFieldType')]
    #[Group('spec:creating-resources')]
    public function aCreateStoresAndDocumentsTheDefault(FieldBuilderInterface $field, mixed $stored, mixed $documented): void
    {
        $model = $this->create([$field], []);

        self::assertArrayHasKey('value', $model);
        self::assertEquals($stored, $model['value']);

        $schema = $this->schema($field, RepresentationContext::Create);
        self::assertArrayHasKey('default', $schema);
        self::assertSame(\json_encode($documented), \json_encode(FieldDefaults::documented($this->defaulted($field))));
    }

    #[Test]
    public function aDateDefaultIsCastAsASentDateIs(): void
    {
        foreach ([
            [DateTime::make('value'), '2020-01-01T00:00:00+00:00'],
            [Date::make('value'), '2020-01-01'],
            [Time::make('value'), '14:30:00'],
        ] as [$field, $wire]) {
            $sent = $this->create([$field], ['value' => $wire])['value'];
            $defaulted = $this->create([$field->default($wire)], [])['value'];

            self::assertInstanceOf(\DateTimeInterface::class, $defaulted);
            self::assertEquals($sent, $defaulted);
        }
    }

    #[Test]
    #[Group('spec:creating-resources')]
    public function aSentValueIsKeptNullIncluded(): void
    {
        $field = Str::make('value')->nullable()->default('draft');

        self::assertSame('sent', $this->create([$field], ['value' => 'sent'])['value']);
        self::assertNull($this->create([$field], ['value' => null])['value']);
    }

    #[Test]
    public function aCreateWithNoAttributesTakesTheDefaults(): void
    {
        self::assertSame(['value' => 'draft'], $this->create([Str::make('value')->default('draft')], null));
    }

    #[Test]
    #[Group('spec:updating-resources')]
    public function anUpdateNeverTakesTheDefault(): void
    {
        $fields = [
            Str::make('value')->default('draft'),
            Obj::make('info')->fields(Str::make('label'), Boolean::make('public')->default(true)),
        ];
        $request = $this->request(['type' => 'things', 'id' => '1', 'attributes' => ['info' => ['label' => 'EMI']]], 'PATCH');

        self::assertSame(['info' => ['label' => 'EMI']], $this->resource($fields)->hydrate($request, []));
    }

    #[Test]
    public function theHooksReceiveTheDefault(): void
    {
        $field = Str::make('value')->deserializeUsing(static fn(string $value): string => \strtoupper($value))->default('draft');
        self::assertSame('DRAFT', $this->create([$field], [])['value']);

        $field = Str::make('value')->fillUsing(static fn(array $model, mixed $value): array => [...$model, 'other' => $value])->default('draft');
        self::assertSame(['other' => 'draft'], $this->create([$field], []));
    }

    #[Test]
    public function aNestedDefaultAppliesWhenTheParentIsSent(): void
    {
        $children = [Str::make('label'), Boolean::make('public')->default(true)];
        $obj = Obj::make('info')->fields(...$children);
        $map = Map::make('info')->fields(...$children);

        self::assertSame(['info' => ['label' => 'EMI', 'public' => true]], $this->create([$obj], ['info' => ['label' => 'EMI']]));
        self::assertSame(['label' => 'EMI', 'public' => true], $this->create([$map], ['info' => ['label' => 'EMI']]));
        self::assertSame([], $this->create([$obj], []));
        self::assertSame(['info' => null], $this->create([Obj::make('info')->fields(...$children)->nullable()], ['info' => null]));
    }

    #[Test]
    public function aFieldReadOnlyForTheCallerStoresItsDefault(): void
    {
        $guarded = static fn(): FieldBuilderInterface => Boolean::make('public')->default(false)->readOnly(
            static fn(JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Role') !== 'admin',
        );

        self::assertSame(['public' => false], $this->create([$guarded()], ['public' => true]));
        self::assertSame(['public' => true], $this->create([$guarded()], ['public' => true], ['X-Role' => 'admin']));

        $nested = Obj::make('info')->fields(Str::make('label'), $guarded());
        self::assertSame(['info' => ['public' => false]], $this->create([$nested], ['info' => ['public' => true]]));

        $map = Map::make('info')->fields(Str::make('label'), $guarded());
        self::assertSame(['public' => false], $this->create([$map], ['info' => ['public' => true]]));

        $request = $this->resource([$guarded()])->withCreateDefaults($this->request(['type' => 'things']));
        self::assertSame(['type' => 'things', 'attributes' => ['public' => false]], $request->getResource());
        self::assertSame($request, $this->resource([$guarded()])->withCreateDefaults($request));
    }

    #[Test]
    public function aServerRefusingReadOnlyAttributesStillStoresTheDefault(): void
    {
        $resource = $this->resource([Boolean::make('public')->default(false)->readOnly(static fn(): bool => true)]);
        $server = Server::make()->withReadOnlyAttributesRejected();
        $resource->setSerializerResolver($server);

        $request = $resource->withCreateDefaults($this->request(['type' => 'things']));
        self::assertSame(['public' => false], $resource->hydrate($request, []));

        $this->expectException(AttributeWriteProhibited::class);
        $resource->hydrate($this->request(['type' => 'things', 'attributes' => ['public' => true]]), []);
    }

    #[Test]
    public function applyingTheDefaultsTwiceChangesNothing(): void
    {
        $resource = $this->resource([Str::make('value')->default('draft')]);
        $once = $resource->withCreateDefaults($this->request(['type' => 'things']));

        self::assertSame(['type' => 'things', 'attributes' => ['value' => 'draft']], $once->getResource());
        self::assertSame($once, $resource->withCreateDefaults($once));
    }

    #[Test]
    public function aMalformedBodyIsLeftForHydrationToRefuse(): void
    {
        $resource = $this->resource([Str::make('value')->default('draft')]);
        foreach ([null, 'nope', ['type' => 'things', 'attributes' => 'nope']] as $data) {
            $request = $this->request($data);
            self::assertSame($request, $resource->withCreateDefaults($request));
        }
    }

    // ---- what the document shows ----------------------------------------------

    #[Test]
    public function onlyTheCreateSchemaCarriesTheDefault(): void
    {
        $fields = [
            Boolean::make('public')->default(false),
            Obj::make('info')->fields(Boolean::make('shared')->default(true)),
        ];
        $built = \array_map(static fn(FieldBuilderInterface $field): FieldInterface => $field->build(), $fields);

        $create = (new SchemaProjector())->projectAttributes($built, RepresentationContext::Create)->toArray();
        self::assertSame(['public' => false, 'shared' => true], $this->defaultsIn($create));

        foreach ([RepresentationContext::Read, RepresentationContext::Update] as $context) {
            self::assertSame([], $this->defaultsIn((new SchemaProjector())->projectAttributes($built, $context)->toArray()));
        }
    }

    #[Test]
    public function aNamedShapeCarriesItOnlyInItsCreateComponent(): void
    {
        $shape = Obj::make('info')->component('ReleaseInfo')->fields(Boolean::make('shared')->default(true));
        $built = [$shape->default([])->build()];
        $collector = new EnumComponentCollector();
        $properties = [];
        foreach ([RepresentationContext::Read, RepresentationContext::Create, RepresentationContext::Update] as $context) {
            $properties[$context->name] = $this->defaultsIn((new SchemaProjector())->projectAttributes($built, $context, $collector)->toArray());
        }

        self::assertEquals(['Read' => [], 'Create' => ['info' => ['shared' => true]], 'Update' => []], $properties);

        $carrying = \array_filter($collector->shapeComponents(), fn($schema): bool => $this->defaultsIn($schema->toArray()) !== []);
        self::assertCount(1, $carrying);
        self::assertGreaterThan(1, \count($collector->shapeComponents()));
    }

    // ---- what is refused ------------------------------------------------------

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function contradictions(): iterable
    {
        yield 'required' => [static fn() => Str::make('value')->default('a')->required()->build(), 'required on a create'];
        yield 'required on create' => [static fn() => Str::make('value')->requiredOnCreate()->default('a')->build(), 'required on a create'];
        yield 'read-only' => [static fn() => Str::make('value')->default('a')->readOnly()->build(), 'read-only on a create'];
        yield 'hidden' => [static fn() => Str::make('value')->default('a')->hidden()->build(), 'is hidden'];
        yield 'related' => [static fn() => Str::make('value')->default('a')->on('artist')->build(), 'on() a related record'];
        yield 'computed' => [static fn() => Str::make('value')->default('a')->computed()->build(), 'is computed'];
        yield 'list element' => [static fn() => ArrayList::make('list')->of(Obj::make('item')->fields(Str::make('value')->default('a')))->build(), 'the elements of ArrayList "list"'];
        yield 'nested in a list element' => [static fn() => ArrayList::make('list')->of(Obj::make('item')->fields(Obj::make('in')->fields(Str::make('value')->default('a'))))->build(), 'the elements of ArrayList "list"'];
        yield 'variant' => [static fn() => OneOf::make('one')->discriminator('kind')->variant('cd', Obj::make('cd')->fields(Integer::make('discs')->default(1)))->build(), 'variant "cd" of OneOf "one"'];
        yield 'union member' => [static fn() => Union::make('value')->of(Str::make()->default('a'), Integer::make())->build(), 'the members of Union "value"'];
        yield 'open object value' => [static fn() => Obj::make('open')->fields()->additionalProperties(Str::make('*')->default('a'))->build(), 'additionalProperties() of Obj "open"'];
        yield 'open entry value' => [static fn() => AdditionalProperties::make()->of(Str::make('*')->default('a'))->build(), 'an additionalProperties entry'];
        yield 'pivot' => [static fn() => BelongsToMany::make('tracks', 'tracks')->fields(Integer::make('position')->default(1)), 'the pivot of relation "tracks"'];
        yield 'meta' => [static fn() => MetaShape::of([Str::make('note')->default('a')]), 'declares the member "note" with a default()'];
    }

    #[Test]
    #[DataProvider('contradictions')]
    public function aDefaultThatCouldNeverHoldIsRefused(\Closure $declare, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $declare();
    }

    #[Test]
    public function aFieldRequiredOnlyOnUpdateMayHaveADefault(): void
    {
        self::assertTrue(Str::make('value')->requiredOnUpdate()->default('a')->build()->hasDefault());
    }

    /**
     * @return iterable<string, array{FieldBuilderInterface, string}>
     */
    public static function unfitValues(): iterable
    {
        yield 'wrong type' => [Integer::make('value')->default('5'), 'Field "value" declares a default() that is "5" where the field takes integer.'];
        yield 'list for an object' => [Obj::make('value')->fields(Str::make('label'))->default(['a']), 'where the field takes object'];
        yield 'object for a date' => [DateTime::make('value')->default(new \DateTimeImmutable('2020-01-01')), 'where the field takes string'];
        yield 'null' => [Str::make('value')->default(null), 'declare it nullable()'];
        yield 'unknown enum value' => [Str::make('value')->enum(Shade::class)->default('beige'), 'is "beige", which is not one of the values it takes'];
        yield 'unknown item' => [ArrayList::make('value')->each(new \haddowg\JsonApi\Resource\Constraint\In(['a']))->default(['b']), 'holds "b"'];
        yield 'nested type' => [Obj::make('value')->fields(Str::make('label'))->default(['label' => 1]), 'holds 1 at "/label" where the field takes string'];
        yield 'nested declaration' => [Obj::make('value')->fields(Integer::make('size')->default('big')), 'Field "value.size" declares a default()'];
        yield 'no variant' => [OneOf::make('value')->discriminator('kind')->variant('cd', Obj::make('cd')->fields(Integer::make('discs')))->default(['kind' => 'tape']), 'matches none of its variants'];
    }

    #[Test]
    #[DataProvider('unfitValues')]
    public function aDefaultTheFieldCouldNotTakeIsRefusedWhenTheResourceIsBuilt(FieldBuilderInterface $field, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $this->resource([$field])->allFields();
    }

    // ---- helpers ---------------------------------------------------------------

    /**
     * @param list<FieldBuilderInterface>  $fields
     * @param array<string, mixed>|null    $attributes
     * @param array<string, string>        $headers
     *
     * @return array<string, mixed>
     */
    private function create(array $fields, ?array $attributes, array $headers = []): array
    {
        $data = ['type' => 'things'] + ($attributes === null ? [] : ['attributes' => $attributes]);
        $model = $this->resource($fields)->hydrate($this->request($data, 'POST', $headers), []);
        self::assertIsArray($model);

        /** @var array<string, mixed> $model */
        return $model;
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(mixed $data, string $method = 'POST', array $headers = []): JsonApiRequestInterface
    {
        return StubJsonApiRequest::create(headers: $headers)->withMethod($method)->withParsedBody(['data' => $data]);
    }

    /**
     * @param list<FieldBuilderInterface> $fields
     */
    private function resource(array $fields): AbstractResource
    {
        return new class ($fields) extends AbstractResource {
            public static string $type = 'things';

            /**
             * @param list<FieldBuilderInterface> $declared
             */
            public function __construct(private readonly array $declared) {}

            public function fields(): array
            {
                return [Id::make(), ...$this->declared];
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(FieldBuilderInterface $field, RepresentationContext $context): array
    {
        $attributes = (new SchemaProjector())->projectAttributes([$field->build()], $context)->toArray();
        self::assertIsArray($attributes['properties'] ?? null);
        self::assertIsArray($attributes['properties']['value'] ?? null);

        /** @var array<string, mixed> */
        return $attributes['properties']['value'];
    }

    private function defaulted(FieldBuilderInterface $field): \haddowg\JsonApi\Resource\Field\DefaultedFieldInterface
    {
        $built = $field->build();
        self::assertInstanceOf(\haddowg\JsonApi\Resource\Field\DefaultedFieldInterface::class, $built);

        return $built;
    }

    /**
     * Every `default` a schema holds, by the name of the property carrying it.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function defaultsIn(array $schema): array
    {
        $found = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            if (\is_array($property)) {
                if (\array_key_exists('default', $property)) {
                    $found[(string) $name] = $property['default'];
                }
                $found += $this->defaultsIn($property);
            }
        }

        return $found;
    }
}

enum Shade: string
{
    case Light = 'light';
    case Dark = 'dark';
}
