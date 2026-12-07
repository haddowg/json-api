<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Serializer;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Filter\FilterFamily;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Serializer\PartitionKeyValidator;
use haddowg\JsonApi\Tests\Double\StubSerializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartitionKeyValidator::class)]
final class PartitionKeyValidatorTest extends TestCase
{
    #[Test]
    public function aKeyNamingACommaListFilterPasses(): void
    {
        $this->expectNotToPerformAssertions();

        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), PagePaginator::make()->partitionableBy('campaign'));
        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), MultiPaginator::make(PagePaginator::make(), CursorPaginator::make())->partitionableBy('campaign'));
    }

    #[Test]
    public function aKeyNamingNoFilterFailsAtBoot(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares no filter with that key');

        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), PagePaginator::make()->partitionableBy('owner'));
    }

    #[Test]
    public function aKeyReachedOnlyThroughAFamilyFailsAtBoot(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declares no filter with that key');

        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), PagePaginator::make()->partitionableBy('meta.region'));
    }

    #[Test]
    public function aKeyNamingAFilterThatTakesNoCommaListFailsAtBoot(): void
    {
        foreach (['name', 'region', 'tag'] as $key) {
            try {
                (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), PagePaginator::make()->partitionableBy($key));
                self::fail("Expected the key $key to be refused");
            } catch (\LogicException $e) {
                self::assertStringContainsString('does not take a comma-separated list', $e->getMessage());
            }
        }
    }

    #[Test]
    public function aBareSerializerOrAnUnpartitionedPaginatorIsSkipped(): void
    {
        $this->expectNotToPerformAssertions();

        (new PartitionKeyValidator())->validate('contacts', new StubSerializer('contacts'), PagePaginator::make()->partitionableBy('owner'));
        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), PagePaginator::make());
        (new PartitionKeyValidator())->validate('contacts', new PkContactResource(), null);
    }
}

final class PkContactResource extends AbstractResource
{
    public static string $type = 'contacts';

    public function fields(): array
    {
        return [Id::make()];
    }

    public function filters(): array
    {
        return [
            WhereIn::make('campaign', 'campaign_id')->acceptsList(),
            Where::make('name'),
            WhereIn::make('region')->delimiter('|')->acceptsList(),
            WhereIn::make('tag')->acceptsList(delimited: false),
            FilterFamily::make('meta', static fn(string $suffix): ?FilterInterface => null),
        ];
    }
}
