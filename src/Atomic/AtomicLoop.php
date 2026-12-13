<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Atomic;

use haddowg\JsonApi\Exception\CarriesResponseHeadersInterface;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Exception\PointsIntoBatchInterface;
use haddowg\JsonApi\Response\AbstractResponse;
use haddowg\JsonApi\Response\AtomicResultsResponse;
use haddowg\JsonApi\Response\ErrorResponse;
use haddowg\JsonApi\Schema\Error\Error;

/**
 * The framework-agnostic all-or-nothing driver for an Atomic Operations batch.
 *
 * Given the parsed {@see OperationDescriptor}s and a storage-specific
 * {@see AtomicLoopBackendInterface}, it opens the transaction, runs the operations
 * **in order** (threading one shared {@see LocalIdRegistry} so a later operation can
 * reference a resource an earlier one created), and either commits and returns an
 * {@see AtomicResultsResponse} of every result fragment, or — on the first operation
 * (or the commit) that throws a {@see JsonApiExceptionInterface} — rolls back and
 * returns a single {@see ErrorResponse} whose errors are prefixed with the failing
 * operation's index.
 *
 * The error response advertises the Atomic Operations extension on its
 * `Content-Type` `ext` parameter ({@see AbstractResponse::withExtensions()}): the
 * failure document is produced under the applied extension, so it must declare it,
 * just as the success path does.
 *
 * The prefixing rule: a failing operation at index `i` whose inner error already
 * carries a `source.pointer` such as `/data/attributes/title` is reported at
 * `/atomic:operations/<i>/data/attributes/title`; an inner error with no pointer is
 * reported at `/atomic:operations/<i>`. An exception implementing
 * {@see PointsIntoBatchInterface} has already located its errors in the batch, as a
 * check run in `commit()` across every operation does, so its errors are rendered as
 * they are. A non-JSON:API {@see \Throwable} is left to propagate after a rollback
 * (the kernel maps it).
 */
final class AtomicLoop
{
    /**
     * @param list<OperationDescriptor> $ops
     */
    public function run(array $ops, AtomicLoopBackendInterface $backend): AtomicResultsResponse|ErrorResponse
    {
        $lids = new LocalIdRegistry();

        $backend->begin();

        $results = [];
        $index = 0;

        try {
            foreach ($ops as $op) {
                $index = $op->index;
                $results[] = $backend->executeOne($op, $lids);
            }
        } catch (JsonApiExceptionInterface $exception) {
            $backend->rollback();

            return $this->errorResponse($exception, $index);
        } catch (\Throwable $throwable) {
            $backend->rollback();

            throw $throwable;
        }

        try {
            $backend->commit();
        } catch (JsonApiExceptionInterface $exception) {
            $backend->rollback();

            return $this->errorResponse($exception, $index);
        } catch (\Throwable $throwable) {
            $backend->rollback();

            throw $throwable;
        }

        return AtomicResultsResponse::fromResults($results);
    }

    /**
     * Builds the rolled-back error response: the exception's errors prefixed with the
     * failing operation's index, on an {@see ErrorResponse} advertising the Atomic
     * Operations extension on its `Content-Type` (a document produced under an applied
     * extension must declare it). An exception whose errors already point into the
     * batch ({@see PointsIntoBatchInterface}) keeps them as they are.
     */
    private function errorResponse(JsonApiExceptionInterface $exception, int $index): ErrorResponse
    {
        $errors = $exception->getErrors();
        if (!$exception instanceof PointsIntoBatchInterface) {
            $errors = \array_map(static fn(Error $error): Error => OperationPointer::prefix($error, $index), $errors);
        }

        $response = ErrorResponse::fromErrors(...$errors)
            ->withExtensions([AtomicExtension::URI]);
        if ($exception instanceof CarriesResponseHeadersInterface) {
            foreach ($exception->responseHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
