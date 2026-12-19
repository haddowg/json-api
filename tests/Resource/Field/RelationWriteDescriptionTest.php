<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Field;

use haddowg\JsonApi\Resource\Field\AbstractFieldBuilder;
use haddowg\JsonApi\Resource\Field\AbstractRelationBuilder;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractRelationBuilder::class)]
#[CoversClass(AbstractRelationValue::class)]
final class RelationWriteDescriptionTest extends TestCase
{
    #[Test]
    public function aRelationCarriesTheWriteDescriptionItDeclares(): void
    {
        $relation = BelongsTo::make('company', 'companies')
            ->describedAs('The company it belongs to.')
            ->describedAsOnWrite('Send the company to move it to.')
            ->build();

        self::assertInstanceOf(WriteDescribedRelationInterface::class, $relation);
        self::assertSame('Send the company to move it to.', $relation->getWriteDescription());
        self::assertSame('The company it belongs to.', $relation->getDescription());
    }

    #[Test]
    public function everyCoreRelationTakesOne(): void
    {
        $relations = [
            HasOne::make('profile', 'profiles'),
            HasMany::make('tags', 'tags'),
            BelongsToMany::make('tracks', 'tracks'),
            MorphTo::make('subject', ['people', 'images']),
            MorphToMany::make('media', ['images', 'videos']),
        ];

        foreach ($relations as $relation) {
            self::assertSame('On write.', $relation->describedAsOnWrite('On write.')->build()->getWriteDescription());
        }
    }

    #[Test]
    public function aRelationDeclaresNoWriteDescriptionByDefault(): void
    {
        $relation = BelongsTo::make('company', 'companies')->describedAs('The company it belongs to.')->build();

        self::assertNull($relation->getWriteDescription());
    }

    #[Test]
    public function onlyRelationsDeclareOne(): void
    {
        self::assertFalse(\method_exists(AbstractFieldBuilder::class, 'describedAsOnWrite'));
    }
}
