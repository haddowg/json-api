<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Remote\Fixture;

use PHPUnit\Framework\Assert;

/**
 * Reads into a decoded document, asserting each step is there.
 */
trait ReadsDocuments
{
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            Assert::assertIsArray($value);
            Assert::assertArrayHasKey($key, $value, (string) $key);
            $value = $value[$key];
        }

        return $value;
    }

    private static function scalar(mixed $value, string|int ...$keys): string
    {
        $value = self::at($value, ...$keys);
        Assert::assertIsScalar($value);

        return (string) $value;
    }

    /**
     * @return array<mixed>
     */
    private static function arrayAt(mixed $value, string|int ...$keys): array
    {
        $value = self::at($value, ...$keys);
        Assert::assertIsArray($value);

        return $value;
    }
}
