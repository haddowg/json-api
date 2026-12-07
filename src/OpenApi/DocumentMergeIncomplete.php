<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * A strict {@see DocumentMerger} found types the documents use but none of them serves, so
 * the merge is likely missing a server's document. `$gaps` lists each one.
 */
final class DocumentMergeIncomplete extends DocumentMergeFailed
{
    /**
     * @param non-empty-list<DocumentMergeGap> $gaps
     */
    public function __construct(public readonly array $gaps)
    {
        parent::__construct(\implode("\n", [
            'The merge is missing a server:',
            ...\array_map(static fn(DocumentMergeGap $gap): string => '- ' . $gap->message, $gaps),
        ]));
    }
}
