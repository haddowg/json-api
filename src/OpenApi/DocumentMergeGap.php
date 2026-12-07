<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * A type the documents given to {@see DocumentMerger} use but no input serves, which means
 * the merge is likely missing a server's document. `$type` is the JSON:API type and
 * `$sources` the documents it came from. `$owner` is the server a copy stamped `x-remote`
 * names, when the type is known only from such copies, and `null` when it is the target of
 * a relation no document describes at all.
 */
final readonly class DocumentMergeGap
{
    /**
     * @param non-empty-list<string> $sources
     */
    private function __construct(
        public string $type,
        public array $sources,
        public ?string $owner,
        public string $message,
    ) {}

    /**
     * Every copy of the type's resource schema is stamped `x-remote`: its owner's document
     * isn't in the merge.
     *
     * @param non-empty-list<string> $sources
     */
    public static function ownerMissing(string $type, string $owner, array $sources): self
    {
        return new self(
            $type,
            $sources,
            $owner,
            \sprintf('Type "%s" is described only by copies stamped x-remote in %s. Its owner "%s" is missing from the merge.', $type, self::quoted($sources), $owner),
        );
    }

    /**
     * A relation in `$sources` targets a type no document describes with a resource schema.
     *
     * @param non-empty-list<string> $sources
     */
    public static function targetUndescribed(string $type, array $sources): self
    {
        return new self(
            $type,
            $sources,
            null,
            \sprintf('Type "%s" is the target of a relation in %s, but no document describes it as a resource.', $type, self::quoted($sources)),
        );
    }

    /**
     * @param non-empty-list<string> $sources
     */
    private static function quoted(array $sources): string
    {
        return \implode(', ', \array_map(static fn(string $source): string => '"' . $source . '"', $sources));
    }
}
