<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote;

use haddowg\JsonApi\Remote\IncludePushDown;
use haddowg\JsonApi\Remote\PushDown;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Server\Server;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IncludePushDown::class)]
#[CoversClass(PushDown::class)]
final class IncludePushDownTest extends TestCase
{
    #[Test]
    public function thePushDownStopsAtTheFirstTypeTheOwnerDoesNotServe(): void
    {
        $split = $this->pushDown()->split(self::descriptors()['contacts'], ['organisation.owner', 'organisation.country', 'campaign.lead', 'organisation']);

        self::assertSame(['organisation.owner', 'organisation'], $split->include);
        self::assertSame(['organisation.country', 'campaign.lead'], $split->kept);
        self::assertSame(['contacts', 'organisations', 'people'], $split->types);
        self::assertSame(['include' => 'organisation.owner,organisation'], $split->query());
    }

    #[Test]
    public function aTypeAnotherOwnerServesOrTheCallerHasNoDescriptorOfStopsIt(): void
    {
        $split = $this->pushDown()->split(self::descriptors()['contacts'], ['partner.owner', 'organisation.owner.manager']);

        // partners belong to erp and managers aren't described here, so the caller loads
        // both itself.
        self::assertSame(['organisation.owner'], $split->include);
        self::assertSame(['partner.owner', 'organisation.owner.manager'], $split->kept);
    }

    #[Test]
    public function aPolymorphicSegmentIsPushedOnlyWhenTheOwnerServesEveryType(): void
    {
        $split = $this->pushDown()->split(self::descriptors()['contacts'], ['subject', 'reference']);

        self::assertSame(['subject'], $split->include);
        self::assertSame(['reference'], $split->kept);
    }

    #[Test]
    public function theFieldsetsGoAlongWidenedByTheRelationsThePathsWalk(): void
    {
        $request = new JsonApiRequest((new ServerRequest('GET', '/'))->withQueryParams(['fields' => ['contacts' => 'name', 'organisations' => '', 'campaigns' => 'title']]));

        $split = $this->pushDown()->split(self::descriptors()['contacts'], ['organisation', 'campaign.lead'], $request);

        self::assertSame(['contacts' => 'name,organisation,campaign', 'organisations' => ''], $split->fields);
    }

    #[Test]
    public function aServersPushDownReadsItsRemoteTypes(): void
    {
        $server = Server::make();
        foreach (self::descriptors() as $descriptor) {
            $server = $server->withRemoteType($descriptor);
        }

        self::assertSame(['organisation.owner'], IncludePushDown::forServer($server)->split(self::descriptors()['contacts'], ['organisation.owner'])->include);
    }

    private function pushDown(): IncludePushDown
    {
        $descriptors = self::descriptors();

        return new IncludePushDown(static fn(string $type): ?RemoteTypeDescriptor => $descriptors[$type] ?? null);
    }

    /**
     * @return array<string, RemoteTypeDescriptor>
     */
    private static function descriptors(): array
    {
        return [
            'contacts' => new RemoteTypeDescriptor('contacts', 'crm', [
                new RemoteRelation('organisation', false, ['organisations'], true, ['organisations']),
                new RemoteRelation('campaign', false, ['campaigns'], true, []),
                new RemoteRelation('partner', false, ['partners'], true, ['partners']),
                new RemoteRelation('subject', false, ['organisations', 'people'], true, ['organisations', 'people']),
                new RemoteRelation('reference', false, ['organisations', 'campaigns'], true, ['organisations']),
            ]),
            'organisations' => new RemoteTypeDescriptor('organisations', 'crm', [
                new RemoteRelation('owner', false, ['people'], true, ['people']),
                new RemoteRelation('country', false, ['countries'], true, []),
            ]),
            'people' => new RemoteTypeDescriptor('people', 'crm', [
                new RemoteRelation('manager', false, ['managers'], true, ['managers']),
            ]),
            'partners' => new RemoteTypeDescriptor('partners', 'erp', [
                new RemoteRelation('owner', false, ['people'], true, ['people']),
            ]),
        ];
    }
}
