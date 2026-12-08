<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractRelationValue::class)]
final class HookedRelationTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): AbstractRelationBuilder}>
     */
    public static function relations(): iterable
    {
        yield 'BelongsTo' => [static fn(): AbstractRelationBuilder => BelongsTo::make('author', 'users')];
        yield 'HasOne' => [static fn(): AbstractRelationBuilder => HasOne::make('profile', 'profiles')];
        yield 'HasMany' => [static fn(): AbstractRelationBuilder => HasMany::make('comments', 'comments')];
        yield 'BelongsToMany' => [static fn(): AbstractRelationBuilder => BelongsToMany::make('tags', 'tags')];
        yield 'MorphTo' => [static fn(): AbstractRelationBuilder => MorphTo::make('subject', ['users', 'teams'])];
        yield 'MorphToMany' => [static fn(): AbstractRelationBuilder => MorphToMany::make('subjects', ['users', 'teams'])];
    }

    /**
     * @param \Closure(): AbstractRelationBuilder $make
     */
    #[Test]
    #[DataProvider('relations')]
    public function aPlainRelationDeclaresNoHook(\Closure $make): void
    {
        $relation = $make()->build();

        self::assertInstanceOf(HookedRelationInterface::class, $relation);
        self::assertFalse($relation->extractsValue());
        self::assertFalse($relation->fillsValue());
        self::assertFalse($relation->resolvesIdentifierMeta());
    }

    /**
     * @param \Closure(): AbstractRelationBuilder $make
     */
    #[Test]
    #[DataProvider('relations')]
    public function aRelationReportsItsFillUsingClosure(\Closure $make): void
    {
        $relation = $make()->fillUsing(static fn(mixed $model): mixed => $model)->build();

        self::assertInstanceOf(HookedRelationInterface::class, $relation);
        self::assertTrue($relation->fillsValue());
        self::assertFalse($relation->extractsValue());
    }

    /**
     * @param \Closure(): AbstractRelationBuilder $make
     */
    #[Test]
    #[DataProvider('relations')]
    public function aRelationReportsItsExtractUsingClosure(\Closure $make): void
    {
        $relation = $make()->extractUsing(static fn(): mixed => null)->build();

        self::assertInstanceOf(HookedRelationInterface::class, $relation);
        self::assertTrue($relation->extractsValue());
        self::assertFalse($relation->fillsValue());
        self::assertFalse($relation->resolvesIdentifierMeta());
    }

    /**
     * @param \Closure(): AbstractRelationBuilder $make
     */
    #[Test]
    #[DataProvider('relations')]
    public function aRelationReportsAnIdentifierMetaResolverWithOrWithoutFields(\Closure $make): void
    {
        $bare = $make()->identifierMeta(static fn(): array => [])->build();
        $declared = $make()->identifierMeta(static fn(): array => [], fields: [Str::make('role')])->build();

        self::assertInstanceOf(HookedRelationInterface::class, $bare);
        self::assertInstanceOf(HookedRelationInterface::class, $declared);
        self::assertTrue($bare->resolvesIdentifierMeta());
        self::assertTrue($declared->resolvesIdentifierMeta());
        self::assertFalse($bare->extractsValue());
    }
}
