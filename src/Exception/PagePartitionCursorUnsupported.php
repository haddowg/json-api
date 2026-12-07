<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * A cursor-paginated partitioned page was sent with `page[after]` or `page[before]`. A
 * cursor marks a row's position in one partition, so a partitioned page by cursor is the
 * first page of each partition only. Surfaced as a `400` with `source.parameter` naming
 * the cursor parameter.
 */
final class PagePartitionCursorUnsupported extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param string $parameter the cursor parameter sent beside `page[partition]`, e.g. `page[after]`
     */
    public function __construct(public readonly string $parameter)
    {
        parent::__construct("Cursor parameter '$parameter' cannot be combined with page[partition]!", self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'PAGE_PARTITION_CURSOR_UNSUPPORTED',
            status: 400,
            title: 'Cursor cannot page a partitioned page',
            context: ['parameter' => ErrorContextType::Str],
            source: ErrorSourceShape::Parameter,
            exampleSource: 'page[after]',
            feature: ErrorFeature::PagePartitions,
            description: 'A partitioned page by cursor returns the first page of each partition only. To read further, page through one partition with the plain filtered read and its own cursor links.',
            exampleDetail: 'The cursor in \'page[after]\' cannot be combined with \'page[partition]\'; a partitioned page by cursor is the first page only.',
        );
    }

    public function getErrors(): array
    {
        return [
            self::describe()->toError(
                detail: "The cursor in '$this->parameter' cannot be combined with 'page[partition]'; a partitioned page by cursor is the first page only.",
                context: ['parameter' => $this->parameter],
                source: ErrorSource::fromParameter($this->parameter),
            ),
        ];
    }
}
