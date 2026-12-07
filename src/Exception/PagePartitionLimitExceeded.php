<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * A partitioned page asked for more partitions than the server allows: its
 * `filter[<key>]` held more distinct values than the cap. Surfaced as a `400` with
 * `source.parameter` naming the filter.
 */
final class PagePartitionLimitExceeded extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct(
        public readonly string $partition,
        public readonly int $count,
        public readonly int $max,
    ) {
        parent::__construct("Page partition '$partition' asked for $count partitions; the limit is $max!", self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'PAGE_PARTITION_LIMIT_EXCEEDED',
            status: 400,
            title: 'Too many page partitions',
            context: ['partition' => ErrorContextType::Str, 'count' => ErrorContextType::Integer, 'max' => ErrorContextType::Integer],
            source: ErrorSourceShape::Parameter,
            exampleSource: 'filter[campaign]',
            feature: ErrorFeature::PagePartitions,
            description: 'A partitioned page asked for more partitions than the server allows. Split the values of the partition filter across several requests.',
            exampleDetail: 'A page partitioned by \'campaign\' asked for 60 partitions; at most 50 are allowed.',
        );
    }

    public function getErrors(): array
    {
        return [
            self::describe()->toError(
                detail: "A page partitioned by '$this->partition' asked for $this->count partitions; at most $this->max are allowed.",
                context: ['partition' => $this->partition, 'count' => $this->count, 'max' => $this->max],
                source: ErrorSource::fromParameter("filter[$this->partition]"),
            ),
        ];
    }
}
