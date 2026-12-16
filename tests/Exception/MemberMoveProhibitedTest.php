<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Exception;

use haddowg\JsonApi\Exception\MemberMoveProhibited;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MemberMoveProhibited::class)]
final class MemberMoveProhibitedTest extends TestCase
{
    #[Test]
    public function eachMemberInAResourceBodyIsItsOwnErrorAtItsIdentifier(): void
    {
        $exception = MemberMoveProhibited::inResource('comments', [1 => new ResourceIdentifier('comments', '7'), 3 => new ResourceIdentifier('comments', '9')]);

        self::assertSame(403, $exception->getStatusCode());
        self::assertSame('comments', $exception->relationshipName);
        $errors = $exception->getErrors();
        self::assertCount(2, $errors);
        $first = $errors[0]->transform();
        self::assertSame('403', $first['status']);
        self::assertSame('MEMBER_MOVE_PROHIBITED', $first['code']);
        self::assertSame(['pointer' => '/data/relationships/comments/data/1'], $first['source']);
        self::assertSame(['relationship' => 'comments', 'type' => 'comments', 'id' => '7'], $errors[0]->context);
        self::assertSame(['pointer' => '/data/relationships/comments/data/3'], $errors[1]->transform()['source']);
    }

    #[Test]
    public function aMemberAtTheRelationshipEndpointPointsIntoItsLinkage(): void
    {
        $errors = MemberMoveProhibited::atRelationship('comments', [2 => new ResourceIdentifier('comments', '7')])->getErrors();

        self::assertSame(['pointer' => '/data/2'], $errors[0]->transform()['source']);
    }

    #[Test]
    public function aToOnesMemberHasNoPosition(): void
    {
        $member = [new ResourceIdentifier('profiles', '4')];

        self::assertSame(['pointer' => '/data/relationships/profile/data'], MemberMoveProhibited::inResource('profile', $member, toMany: false)->getErrors()[0]->transform()['source']);
        self::assertSame(['pointer' => '/data'], MemberMoveProhibited::atRelationship('profile', $member, toMany: false)->getErrors()[0]->transform()['source']);
    }

    #[Test]
    public function aMemberNamedByLocalIdIsNamedByIt(): void
    {
        $errors = MemberMoveProhibited::atRelationship('comments', [new ResourceIdentifier('comments', lid: 'new-1')])->getErrors();

        self::assertSame('new-1', $errors[0]->context['id'] ?? null);
    }
}
