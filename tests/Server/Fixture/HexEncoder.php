<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server\Fixture;

use haddowg\JsonApi\Resource\Field\IdEncoderInterface;

/**
 * Writes an integer key as `x` and its hexadecimal digits.
 */
final class HexEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return 'x' . \dechex(\is_numeric($storageKey) ? (int) $storageKey : 0);
    }

    public function decode(string $resourceId): ?int
    {
        return \preg_match('/^x[0-9a-f]+$/', $resourceId) === 1 ? (int) \hexdec(\substr($resourceId, 1)) : null;
    }
}
