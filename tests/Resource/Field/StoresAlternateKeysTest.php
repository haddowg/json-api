<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Resource\Field\DeclaresStoredAlternateKeys;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToBuilder;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `storesAlternateKeys()` says a polymorphic relation's stored pairs hold the alternate
 * key: it is readable on the built relation, defaults to the primary key, and needs a
 * relation that reads stored pairs.
 */
#[CoversClass(MorphTo::class)]
#[CoversClass(MorphToBuilder::class)]
#[CoversClass(MorphToMany::class)]
#[CoversClass(MorphToManyBuilder::class)]
#[CoversTrait(DeclaresStoredAlternateKeys::class)]
final class StoresAlternateKeysTest extends TestCase
{
    #[Test]
    public function pairsHoldThePrimaryKeyUnlessDeclared(): void
    {
        $pair = static fn(mixed $parent): ?array => null;
        $pairs = static fn(mixed $parent): array => [];

        self::assertFalse(MorphTo::make('subject', ['artists'])->identifiedBy($pair)->build()->storesAlternateKeys());
        self::assertFalse(MorphToMany::make('items', ['artists'])->identifiedBy($pairs)->build()->storesAlternateKeys());

        self::assertTrue(MorphTo::make('subject', ['artists'])->identifiedBy($pair)->storesAlternateKeys()->build()->storesAlternateKeys());
        self::assertTrue(MorphTo::make('subject', ['artists'])->storesAlternateKeys()->identifiedByColumns(type: 'subjectType', id: 'subjectId')->build()->storesAlternateKeys());
        self::assertTrue(MorphToMany::make('items', ['artists'])->identifiedBy($pairs)->storesAlternateKeys()->build()->storesAlternateKeys());
        self::assertTrue(MorphToMany::make('items', ['artists'])->through(\stdClass::class)->identifiedByRows(owner: 'owner', type: 'itemType', id: 'itemId')->storesAlternateKeys()->build()->storesAlternateKeys());
        self::assertTrue(MorphToMany::make('items', ['artists'])->queriedBy(static fn(mixed $parent): CollectionResult => new CollectionResult([]))->storesAlternateKeys()->build()->storesAlternateKeys());
    }

    #[Test]
    public function aMorphToStoringNoPairsRefusesIt(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MorphTo relation "subject" declares storesAlternateKeys(), but it reads no stored pairs.');

        MorphTo::make('subject', ['artists'])->storesAlternateKeys()->build();
    }

    #[Test]
    public function aMorphToManyStoringNoPairsRefusesIt(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MorphToMany relation "items" declares storesAlternateKeys(), but it reads no stored pairs.');

        MorphToMany::make('items', ['artists'])->storesAlternateKeys()->build();
    }
}
