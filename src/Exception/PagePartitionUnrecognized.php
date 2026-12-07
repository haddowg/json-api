<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * `page[partition]` named a key the collection does not partition by, or the collection
 * offers no partitioned pages at all. Surfaced as a `400` with `source.parameter` naming
 * `page[partition]` and a `detail` listing the keys the collection accepts.
 */
final class PagePartitionUnrecognized extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param string       $partition the requested `page[partition]` key
     * @param list<string> $keys      the keys the collection partitions by, empty when it offers none
     */
    public function __construct(
        public readonly string $partition,
        public readonly array $keys,
    ) {
        parent::__construct("Page partition '$partition' is not supported!", self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'PAGE_PARTITION_UNRECOGNIZED',
            status: 400,
            title: 'Page partition is not supported',
            context: ['partition' => ErrorContextType::Str, 'partitions' => ErrorContextType::Str],
            source: ErrorSourceShape::Parameter,
            exampleSource: 'page[partition]',
            feature: ErrorFeature::PagePartitions,
            description: '`page[partition]` names a key this collection does not partition its pages by. Use one of the keys the `detail` lists, or leave `page[partition]` out.',
            exampleDetail: 'The collection cannot be partitioned by \'author\'; use one of: campaign.',
        );
    }

    public function getErrors(): array
    {
        $keys = \implode(', ', $this->keys);

        return [
            self::describe()->toError(
                detail: $keys === ''
                    ? "The collection cannot be partitioned by '$this->partition'; it offers no partitioned pages."
                    : "The collection cannot be partitioned by '$this->partition'; use one of: $keys.",
                context: ['partition' => $this->partition, 'partitions' => $keys],
                source: ErrorSource::fromParameter('page[partition]'),
            ),
        ];
    }
}
