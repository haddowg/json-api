<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * Two documents given to {@see DocumentMerger} disagree. `$first` and `$second` name the two
 * documents, and `$subject` what they disagree about, such as `paths./contacts` or
 * `components.schemas.ContactsResource`.
 */
final class DocumentMergeConflict extends DocumentMergeFailed
{
    private function __construct(
        string $message,
        public readonly string $subject,
        public readonly string $first,
        public readonly string $second,
    ) {
        parent::__construct($message);
    }

    public static function pathClaimedTwice(string $path, string $first, string $second): self
    {
        return new self(
            \sprintf('The path "%s" is in both "%s" and "%s". Each path must belong to one server.', $path, $first, $second),
            'paths.' . $path,
            $first,
            $second,
        );
    }

    public static function operationIdClaimedTwice(string $operationId, string $first, string $second): self
    {
        return new self(
            \sprintf('The operationId "%s" is in both "%s" and "%s". Each operation must belong to one server.', $operationId, $first, $second),
            'operationId ' . $operationId,
            $first,
            $second,
        );
    }

    public static function componentsDiffer(string $section, string $name, string $first, string $second): self
    {
        return new self(
            \sprintf('The %s component "%s" in "%s" differs from the one in "%s". A component of the same name must be the same in every document.', $section, $name, $first, $second),
            'components.' . $section . '.' . $name,
            $first,
            $second,
        );
    }

    /**
     * `$copy` holds a copy of a component stamped `x-remote` that differs from the
     * definition in `$owner`.
     */
    public static function remoteCopyStale(string $section, string $name, string $owner, string $copy): self
    {
        return new self(
            \sprintf('The %s component "%s" in "%s" is a copy stamped x-remote that differs from the owner\'s in "%s". The descriptor it was copied from is stale: run remote:import again and review the change.', $section, $name, $copy, $owner),
            'components.' . $section . '.' . $name,
            $owner,
            $copy,
        );
    }

    /**
     * Codes only `$first` raises and codes only `$second` raises would go in two different
     * shapes of one name.
     */
    public static function ownCodesClash(string $shape, string $first, string $second): self
    {
        return new self(
            \sprintf('The codes only "%s" raises and the codes only "%s" raises would each go in an error shape named "%s", and the two differ. Rename one server\'s first code in it so their names differ.', $first, $second, $shape),
            'components.schemas.' . $shape,
            $first,
            $second,
        );
    }

    /**
     * The error document an operation of `$second` needs for its own codes is already a
     * component of `$first`, or the document of another operation.
     */
    public static function operationDocumentClaimed(string $document, string $operationId, ?string $otherOperationId, string $first, string $second): self
    {
        return new self(
            \sprintf(
                'The operation "%s" in "%s" needs an error document of its own named "%s", but %s in "%s" already has that name. Rename a type, relation or action so their names differ.',
                $operationId,
                $second,
                $document,
                $otherOperationId === null ? 'a component' : 'the operation "' . $otherOperationId . '"',
                $first,
            ),
            'components.schemas.' . $document,
            $first,
            $second,
        );
    }

    /**
     * Two documents disagree on a top-level member, or a member of `info`, that the merged
     * document can hold only one of.
     */
    public static function membersDiffer(string $member, string $first, string $second, string $remedy = ''): self
    {
        return new self(
            \rtrim(\sprintf('"%s" in "%s" differs from "%s" in "%s". %s', $member, $first, $member, $second, $remedy)),
            $member,
            $first,
            $second,
        );
    }
}
