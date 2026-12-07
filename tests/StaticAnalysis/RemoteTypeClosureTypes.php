<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\StaticAnalysis;

use haddowg\JsonApi\Remote\IncludePushDown;
use haddowg\JsonApi\Remote\PushDown;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as a
 * consuming project would, so the descriptor lookup a remote provider hands the include
 * push-down keeps accepting the shapes a provider writes: a map read, and a closure that
 * may find nothing.
 */
final class RemoteTypeClosureTypes
{
    /**
     * @param array<string, RemoteTypeDescriptor> $descriptors
     * @param list<string>                        $paths
     */
    public static function split(array $descriptors, RemoteTypeDescriptor $root, array $paths): PushDown
    {
        return (new IncludePushDown(static fn(string $type): ?RemoteTypeDescriptor => $descriptors[$type] ?? null))->split($root, $paths);
    }

    public static function none(RemoteTypeDescriptor $root): PushDown
    {
        return (new IncludePushDown(static fn(string $type): ?RemoteTypeDescriptor => null))->split($root, ['author']);
    }
}
