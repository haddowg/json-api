<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture;

/**
 * A string-backed enum sharing one value with {@see Status}, so two `In` constraints over
 * the two enums overlap.
 */
enum Visibility: string
{
    case Published = 'published';
    case Hidden = 'hidden';
}
