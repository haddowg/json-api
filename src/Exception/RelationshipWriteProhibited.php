<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * A create or update body sent a relationship the client may not write in this request:
 * one that is read-only, or read-only on this verb or by its request predicate. Raised
 * only on a server that opted in with
 * {@see \haddowg\JsonApi\Server\Server::withReadOnlyRelationshipsRejected()}; otherwise
 * such a relationship is ignored, which the spec equally allows.
 *
 * Carries one error per offending relationship, each pointing at its member.
 */
final class RelationshipWriteProhibited extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param non-empty-list<string> $relationships
     */
    public function __construct(public readonly array $relationships)
    {
        parent::__construct(
            \sprintf("Relationship '%s' cannot be written in this request!", \implode("', '", $relationships)),
            self::describe()->status,
        );
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'RELATIONSHIP_WRITE_PROHIBITED',
            status: 403,
            title: 'Relationship write is prohibited',
            context: ['relationship' => ErrorContextType::Str],
            source: ErrorSourceShape::Pointer,
            exampleSource: '/data/relationships/author',
            feature: ErrorFeature::ReadOnlyRelationshipRejection,
            description: 'The request body sent a relationship the client cannot write in this request, such as a read-only one. Remove the member from `data.relationships` and send the request again.',
            exampleDetail: "Relationship 'author' cannot be written in this request!",
        );
    }

    public function getErrors(): array
    {
        $errors = [];
        foreach ($this->relationships as $relationship) {
            $errors[] = self::describe()->toError(
                detail: "Relationship '$relationship' cannot be written in this request!",
                context: ['relationship' => $relationship],
                source: ErrorSource::fromPointer("/data/relationships/$relationship"),
            );
        }

        return $errors;
    }
}
