<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * `page[partition]` named a key, but the request sent no values for the filter of that key.
 * A partitioned page has one partition per value of `filter[<key>]`, so the filter is
 * required. Surfaced as a `400` with `source.parameter` naming the missing filter.
 */
final class PagePartitionFilterMissing extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct(public readonly string $partition)
    {
        parent::__construct("Page partition '$partition' needs filter[$partition]!", self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'PAGE_PARTITION_FILTER_MISSING',
            status: 400,
            title: 'Page partition filter is missing',
            context: ['partition' => ErrorContextType::Str],
            source: ErrorSourceShape::Parameter,
            exampleSource: 'filter[campaign]',
            feature: ErrorFeature::PagePartitions,
            description: 'A partitioned page returns one partition per value of the filter its `page[partition]` names, so that filter is required. Send `filter[<key>]` with at least one value.',
            exampleDetail: 'A page partitioned by \'campaign\' needs at least one value in \'filter[campaign]\'.',
        );
    }

    public function getErrors(): array
    {
        return [
            self::describe()->toError(
                detail: "A page partitioned by '$this->partition' needs at least one value in 'filter[$this->partition]'.",
                context: ['partition' => $this->partition],
                source: ErrorSource::fromParameter("filter[$this->partition]"),
            ),
        ];
    }
}
