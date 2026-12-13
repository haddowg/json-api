<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Atomic\OperationPointer;
use haddowg\JsonApi\Schema\Document\ErrorDocument;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApi\Schema\ResourceIdentifier;

/**
 * A resource refused to commit once every write of the request had been applied, so
 * the whole request rolls back.
 *
 * An adapter runs such a check after the last write and before the transaction
 * commits, across every resource the request touched. The check throws its own
 * {@see JsonApiExceptionInterface} with pointers relative to the resource it checked,
 * such as `/data/attributes/title`, and the adapter turns it into this exception with
 * {@see inBatch()} or {@see inSingleWrite()}. Both relocate each error's pointer to
 * where the client can find the resource in the request, and add
 * `meta.resource` naming it as `{type, id}` or, for one the batch created, `{type, lid}`.
 *
 * The status is the errors' own: their shared status, or the nearest status class when
 * they differ. Headers the check's exception carries are kept.
 */
final class BeforeCommitValidationFailed extends AbstractJsonApiException implements PointsIntoBatchInterface, CarriesResponseHeadersInterface
{
    /**
     * @param non-empty-list<Error>  $errors          errors already located in the request
     * @param array<string, string> $responseHeaders header name → value
     */
    public function __construct(
        private readonly array $errors,
        private readonly array $responseHeaders = [],
        string $message = 'The request failed validation before it was committed.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, ErrorDocument::create($errors)->getStatusCode(), $previous);
    }

    /**
     * The check's errors located in an Atomic Operations batch.
     *
     * With `$writtenBy`, the index of the operation that created or last updated the
     * resource, each pointer moves below that operation
     * (`/atomic:operations/<writtenBy>/data/attributes/title`), and an error with no
     * pointer points at the operation itself. Without it, `$namedBy`, the index of the
     * first operation that named the resource, takes the error at
     * `/atomic:operations/<namedBy>` alone, since the rest of the pointer describes a
     * document that operation did not send. With neither, the pointer is dropped.
     * A `parameter` or `header` source is never changed.
     */
    public static function inBatch(
        JsonApiExceptionInterface $exception,
        ResourceIdentifier $resource,
        ?int $writtenBy = null,
        ?int $namedBy = null,
    ): self {
        return self::locate($exception, $resource, static fn(Error $error): Error => match (true) {
            $writtenBy !== null => OperationPointer::prefix($error, $writtenBy),
            $namedBy !== null => self::repoint($error, ErrorSource::fromPointer(OperationPointer::to($namedBy))),
            default => self::repoint($error, null),
        });
    }

    /**
     * The check's errors located in a single write, outside any batch.
     *
     * A pointer is kept when the resource is the request's primary resource, whose
     * document it describes, and dropped otherwise. A `parameter` or `header` source is
     * never changed.
     */
    public static function inSingleWrite(
        JsonApiExceptionInterface $exception,
        ResourceIdentifier $resource,
        bool $primary,
    ): self {
        return self::locate($exception, $resource, static fn(Error $error): Error => $primary ? $error : self::repoint($error, null));
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function responseHeaders(): array
    {
        return $this->responseHeaders;
    }

    /**
     * @param \Closure(Error): Error $relocate
     */
    private static function locate(JsonApiExceptionInterface $exception, ResourceIdentifier $resource, \Closure $relocate): self
    {
        $named = ['type' => $resource->type];
        if ($resource->id !== null) {
            $named['id'] = $resource->id;
        }
        if ($resource->lid !== null) {
            $named['lid'] = $resource->lid;
        }

        $errors = [];
        foreach ($exception->getErrors() as $error) {
            $located = $relocate($error);
            $errors[] = $located->withMeta($located->meta + ['resource' => $named]);
        }

        if ($errors === []) {
            throw new \LogicException(\sprintf('%s carries no errors, so it cannot fail the commit with one.', $exception::class));
        }

        return new self(
            $errors,
            $exception instanceof CarriesResponseHeadersInterface ? $exception->responseHeaders() : [],
            $exception->getMessage(),
            $exception,
        );
    }

    /**
     * The error at `$source` in place of a pointer it carries or its missing source.
     */
    private static function repoint(Error $error, ?ErrorSource $source): Error
    {
        if ($error->source !== null && $error->source->pointer === '') {
            return $error;
        }

        return $error->withSource($source);
    }
}
