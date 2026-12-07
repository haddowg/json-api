<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * A document given to {@see DocumentMerger} can't be read: it isn't valid JSON, isn't a JSON
 * object, or has no `openapi` version.
 */
final class DocumentMergeInputInvalid extends DocumentMergeFailed
{
    public function __construct(
        string $message,
        public readonly string $source,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
