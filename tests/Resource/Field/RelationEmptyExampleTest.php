<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ExemplifiesEmptyLinkage;
use haddowg\JsonApi\Resource\Field\ExemplifiesNullLinkage;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\MorphMany;
use haddowg\JsonApi\Resource\Field\MorphOne;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractRelationBuilder::class)]
#[CoversClass(AbstractRelationValue::class)]
#[CoversTrait(ExemplifiesNullLinkage::class)]
#[CoversTrait(ExemplifiesEmptyLinkage::class)]
final class RelationEmptyExampleTest extends TestCase
{
    #[Test]
    public function everyToOneCanShowItsLinkageAsNull(): void
    {
        foreach ([
            BelongsTo::make('reviewer', 'people')->exampleNull()->build(),
            HasOne::make('profile', 'profiles')->exampleNull()->build(),
            MorphOne::make('cover', 'images', 'imageable')->exampleNull()->build(),
            MorphTo::make('subject', ['people', 'tags'])->exampleNull()->build(),
        ] as $relation) {
            self::assertTrue($relation->exemplifiesEmptyLinkage(), $relation->name());
        }
    }

    #[Test]
    public function everyToManyCanShowItsLinkageAsEmpty(): void
    {
        foreach ([
            HasMany::make('comments', 'comments')->exampleEmpty()->build(),
            BelongsToMany::make('tags', 'tags')->exampleEmpty()->build(),
            MorphMany::make('images', 'images', 'imageable')->exampleEmpty()->build(),
            MorphToMany::make('attachments', ['images', 'videos'])->exampleEmpty()->build(),
        ] as $relation) {
            self::assertTrue($relation->exemplifiesEmptyLinkage(), $relation->name());
        }
    }

    #[Test]
    public function aRelationShowsItsLinkageByDefault(): void
    {
        self::assertFalse(BelongsTo::make('reviewer', 'people')->build()->exemplifiesEmptyLinkage());
        self::assertFalse(HasMany::make('comments', 'comments')->build()->exemplifiesEmptyLinkage());
    }

    #[Test]
    public function aGuaranteedToOneRefusesANullExampleInEitherOrder(): void
    {
        foreach ([
            static fn(): BelongsTo => BelongsTo::make('author', 'people')->guaranteed()->exampleNull()->build(),
            static fn(): BelongsTo => BelongsTo::make('author', 'people')->exampleNull()->guaranteed()->build(),
            static fn(): MorphTo => MorphTo::make('subject', ['people'])->exampleNull()->guaranteed()->build(),
        ] as $build) {
            try {
                $build();
                self::fail('A guaranteed to-one declaring exampleNull() built.');
            } catch (\LogicException $e) {
                self::assertStringContainsString('declares both exampleNull() and guaranteed()', $e->getMessage());
            }
        }
    }
}
