<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Remote\RemoteDescriptorInvalid;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Tests\Remote\Fixture\Federation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RemoteTypeDescriptor::class)]
#[CoversClass(RemoteRelation::class)]
#[CoversClass(RemoteDescriptorInvalid::class)]
final class RemoteTypeDescriptorTest extends TestCase
{
    #[Test]
    public function itRoundTripsThroughItsJson(): void
    {
        foreach ([Federation::campaigns(), ...Federation::marketingDescriptors()] as $descriptor) {
            $json = $descriptor->toJson();

            self::assertSame($json, RemoteTypeDescriptor::fromJson($json)->toJson());
            self::assertStringEndsWith("}\n", $json);
        }
    }

    #[Test]
    public function itReadsTheFileImportWrote(): void
    {
        $path = \sys_get_temp_dir() . '/descriptor-' . \bin2hex(\random_bytes(4)) . '.json';
        \file_put_contents($path, Federation::campaigns()->toJson());

        try {
            $descriptor = RemoteTypeDescriptor::fromFile($path);
        } finally {
            \unlink($path);
        }

        self::assertSame('campaigns', $descriptor->type);
        self::assertSame('marketing', $descriptor->owner);
        self::assertSame(['campaigns:read'], $descriptor->fetchOneScopes);
        self::assertSame(['campaigns:list'], $descriptor->fetchCollectionScopes);
        self::assertSame('id', $descriptor->idFilter);
        self::assertTrue($descriptor->relation('contacts')?->toMany);
        self::assertNull($descriptor->relation('nothing'));
    }

    #[Test]
    public function aDescriptorWithoutPathsOrArmsReadsTheConventionalOnes(): void
    {
        $json = \json_encode(['descriptorVersion' => 1, 'type' => 'campaigns', 'owner' => 'marketing'], \JSON_THROW_ON_ERROR);
        $descriptor = RemoteTypeDescriptor::fromJson($json);

        self::assertSame('/campaigns', $descriptor->collectionPath());
        self::assertSame('/campaigns/7', $descriptor->resourcePath('7'));
        self::assertNull($descriptor->paginatorFor('page'));
        self::assertSame('/campaigns/{id}', RemoteTypeDescriptor::fromJson($descriptor->toJson())->resourcePath ?? null);
    }

    #[Test]
    public function anEmptySchemaStaysAnObject(): void
    {
        $descriptor = new RemoteTypeDescriptor('things', 'owner', components: ['ThingsResource' => (object) ['properties' => (object) ['meta' => new \stdClass()]]]);

        self::assertStringContainsString('"meta": {}', $descriptor->toJson());
        self::assertStringContainsString('"meta": {}', RemoteTypeDescriptor::fromJson($descriptor->toJson())->toJson());
    }

    #[Test]
    public function itNamesItsResourceComponentAndAttributes(): void
    {
        $descriptor = Federation::campaigns();

        self::assertSame('CampaignsResource', $descriptor->resourceComponent());
        self::assertSame(['name'], $descriptor->attributeNames());
        self::assertSame([], (new RemoteTypeDescriptor('things', 'owner'))->attributeNames());
    }

    #[Test]
    public function aRelationKnowsWhichRelatedTypesTheOwnerServes(): void
    {
        $relation = new RemoteRelation('subject', false, ['people', 'robots'], true, ['people']);

        self::assertTrue($relation->ownerServes('people'));
        self::assertFalse($relation->ownerServes('robots'));
        self::assertEquals($relation, RemoteRelation::fromArray($relation->toArray()));
    }

    #[Test]
    public function aFileThatCannotBeReadIsRefused(): void
    {
        $this->expectException(RemoteDescriptorInvalid::class);
        $this->expectExceptionMessage('Cannot read the remote type descriptor');

        RemoteTypeDescriptor::fromFile('/nonexistent/descriptor.json');
    }

    #[Test]
    public function aDescriptorMissingItsTypeOrOwnerIsRefused(): void
    {
        $this->expectException(RemoteDescriptorInvalid::class);

        new RemoteTypeDescriptor('', 'owner');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDescriptors(): iterable
    {
        $valid = ['descriptorVersion' => 1, 'type' => 'things', 'owner' => 'crm'];

        yield 'not JSON' => ['{', 'not valid JSON'];
        yield 'a list' => ['[]', 'must be a JSON object'];
        yield 'another version' => [(string) \json_encode(['descriptorVersion' => 2] + $valid), 'descriptorVersion 2'];
        yield 'no version' => [(string) \json_encode(['type' => 'things', 'owner' => 'crm']), 'descriptorVersion none'];
        yield 'no owner' => [(string) \json_encode(['descriptorVersion' => 1, 'type' => 'things']), '"type" and "owner" strings'];
        yield 'relations not a list' => [(string) \json_encode($valid + ['relations' => ['a' => 1]]), '"relations" must be a list'];
        yield 'a relation without a name' => [(string) \json_encode($valid + ['relations' => [['toMany' => true]]]), 'Each relation needs'];
        yield 'related types not strings' => [(string) \json_encode($valid + ['relations' => [['name' => 'a', 'toMany' => true, 'relatedTypes' => [1]]]]), '"relatedTypes" as a list of strings'];
        yield 'a scalar component' => [(string) \json_encode($valid + ['components' => ['A' => 1]]), 'component "A" must be an object'];
        yield 'a list paginator' => [(string) \json_encode($valid + ['paginator' => [1]]), '"paginator" must be an object'];
        yield 'a scalar fieldset' => [(string) \json_encode($valid + ['fieldset' => 'x']), '"fieldset" must be an object'];
        yield 'scopes not strings' => [(string) \json_encode($valid + ['scopes' => ['fetchOne' => [1]]]), 'scopes.fetchOne'];
    }

    #[Test]
    #[DataProvider('invalidDescriptors')]
    public function anInvalidDescriptorIsRefused(string $json, string $message): void
    {
        $this->expectException(RemoteDescriptorInvalid::class);
        $this->expectExceptionMessage($message);

        RemoteTypeDescriptor::fromJson($json);
    }
}
