<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApi\Schema\ResourceIdentifier;

/**
 * A write through a relationship would give a member a new parent, and the member's own
 * relationship to its parent refuses replacement for this request. Each member has one
 * parent on such a relation, so naming it under another parent moves it. The member's
 * `cannotReplace()` holds on every path, this one included.
 *
 * Carries one error per offending member, each pointing at the member's identifier in
 * the request body. Core never raises it: a data layer that knows which members a write
 * would move does.
 */
final class MemberMoveProhibited extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param non-empty-array<int, ResourceIdentifier> $members the offending members, keyed by their position in the linkage
     * @param string                                   $linkage the pointer to the relationship's linkage in the body
     */
    private function __construct(
        public readonly string $relationshipName,
        public readonly array $members,
        private readonly string $linkage,
        private readonly bool $toMany,
    ) {
        parent::__construct("Moving a member into relationship '$relationshipName' is prohibited!", self::describe()->status);
    }

    /**
     * For linkage sent in a resource's `data.relationships`, on a create or an update.
     *
     * @param non-empty-array<int, ResourceIdentifier> $members the offending members, keyed by their position in the linkage
     * @param bool                                     $toMany  false for a to-one's linkage, whose single member has no position
     */
    public static function inResource(string $relationshipName, array $members, bool $toMany = true): self
    {
        return new self($relationshipName, $members, "/data/relationships/$relationshipName/data", $toMany);
    }

    /**
     * For linkage sent as the body of the relationship's own endpoint.
     *
     * @param non-empty-array<int, ResourceIdentifier> $members the offending members, keyed by their position in the linkage
     * @param bool                                     $toMany  false for a to-one's linkage, whose single member has no position
     */
    public static function atRelationship(string $relationshipName, array $members, bool $toMany = true): self
    {
        return new self($relationshipName, $members, '/data', $toMany);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'MEMBER_MOVE_PROHIBITED',
            status: 403,
            title: 'Moving a member is prohibited',
            exampleDetail: "Resource 'comments' with id '7' cannot be moved into relationship 'comments'!",
            context: ['relationship' => ErrorContextType::Str, 'type' => ErrorContextType::Str, 'id' => ErrorContextType::Str],
            source: ErrorSourceShape::Pointer,
            exampleSource: '/data/relationships/comments/data/0',
            feature: ErrorFeature::MemberMoveRefusal,
            description: 'The identified resource belongs to one parent at a time, and its own relationship to that parent cannot be replaced, so it cannot be moved through this relationship either. Leave it out of the linkage and send the request again.',
        );
    }

    public function getErrors(): array
    {
        $errors = [];
        foreach ($this->members as $position => $member) {
            $id = $member->id ?? $member->lid ?? '';
            $errors[] = self::describe()->toError(
                detail: "Resource '$member->type' with id '$id' cannot be moved into relationship '$this->relationshipName'!",
                context: ['relationship' => $this->relationshipName, 'type' => $member->type, 'id' => $id],
                source: ErrorSource::fromPointer($this->toMany ? "$this->linkage/$position" : $this->linkage),
            );
        }

        return $errors;
    }
}
