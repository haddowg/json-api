<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Atomic;

use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * Locates errors at an operation of an Atomic Operations batch.
 *
 * {@see AtomicLoop} uses it for the operation that failed, and an adapter uses it to
 * point an error it raises after the operations ran at the operation that wrote the
 * resource it concerns.
 */
final class OperationPointer
{
    /**
     * The pointer to the operation at `$index`: `/atomic:operations/<index>`.
     */
    public static function to(int $index): string
    {
        return '/' . AtomicExtension::OPERATIONS_MEMBER . '/' . $index;
    }

    /**
     * The error located inside the operation at `$index`, every other member kept.
     *
     * A pointer such as `/data/attributes/title` becomes
     * `/atomic:operations/<index>/data/attributes/title`, and an error with no source
     * points at the operation itself. A `parameter` or `header` source stays as it is,
     * since a source carries only one of the three members.
     */
    public static function prefix(Error $error, int $index): Error
    {
        $source = $error->source;

        if ($source === null) {
            return $error->withSource(ErrorSource::fromPointer(self::to($index)));
        }

        if ($source->pointer !== '') {
            return $error->withSource(ErrorSource::fromPointer(self::to($index) . $source->pointer));
        }

        return $error;
    }
}
