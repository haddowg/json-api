<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

/**
 * A JSON:API exception whose errors already point into an Atomic Operations batch, at
 * `/atomic:operations/<i>` or below it.
 *
 * {@see \haddowg\JsonApi\Atomic\AtomicLoop} otherwise prefixes every error with the
 * index of the operation that was running when the exception was thrown. That is the
 * last operation for an exception from `commit()`, so a check run across the whole
 * batch implements this to keep the pointers it chose.
 */
interface PointsIntoBatchInterface extends JsonApiExceptionInterface {}
