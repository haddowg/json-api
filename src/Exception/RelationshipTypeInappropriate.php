<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

final class RelationshipTypeInappropriate extends AbstractJsonApiException implements DescribedErrorInterface
{
    use LocatesRelationshipLinkage;

    /**
     * Points at the relationship in a resource body, as {@see inResource()} does.
     */
    public function __construct(
        public readonly string $relationshipName,
        public readonly string $currentRelationshipType,
        public readonly string $expectedRelationshipType,
    ) {
        parent::__construct(
            "The provided relationship '$relationshipName' is of type of $currentRelationshipType, but " .
            ($expectedRelationshipType !== '' ? "$expectedRelationshipType is" : 'it is not the one which is') . ' expected!',
            self::describe()->status,
        );
    }

    /**
     * For linkage sent in a resource's `data.relationships`, on a create or an update:
     * the error points at `/data/relationships/<name>`.
     */
    public static function inResource(string $relationshipName, string $currentRelationshipType, string $expectedRelationshipType): self
    {
        return new self($relationshipName, $currentRelationshipType, $expectedRelationshipType);
    }

    /**
     * For linkage sent as the body of the relationship's own endpoint, or of a
     * relationship operation in an Atomic Operations batch: the error points at `/data`.
     */
    public static function atRelationship(string $relationshipName, string $currentRelationshipType, string $expectedRelationshipType): self
    {
        $self = new self($relationshipName, $currentRelationshipType, $expectedRelationshipType);
        $self->atRelationship = true;

        return $self;
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'RELATIONSHIP_TYPE_INAPPROPRIATE',
            status: 400,
            title: 'Relationship type is inappropriate',
            source: ErrorSourceShape::Pointer,
            exampleSource: '/data/relationships/author',
            feature: ErrorFeature::Writes,
            description: 'The relationship data has the wrong cardinality: a list for a to-one relationship, a single identifier for a to-many one, or a `POST` or `DELETE` to a to-one relationship endpoint. Send linkage that matches the relationship.',
            exampleDetail: 'The provided relationship \'author\' is of type of to-many, but to-one is expected!',
        );
    }

    public function getErrors(): array
    {
        return [
            self::describe()->toError(
                detail: $this->getMessage(),
                source: ErrorSource::fromPointer($this->linkagePointer($this->relationshipName)),
            ),
        ];
    }
}
