<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture\Metadata;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresAtomicTypes;
use haddowg\JsonApi\OpenApi\SecurityRequirement;

/**
 * Atomic Operations metadata that names the types a batch may write.
 */
final class ListedAtomicOperationsMetadata implements DeclaresAtomicTypes
{
    /**
     * @param list<string>|null         $types
     * @param list<SecurityRequirement> $security
     */
    public function __construct(
        private readonly ?array $types,
        private readonly array $security = [],
    ) {}

    public function types(): ?array
    {
        return $this->types;
    }

    public function path(): string
    {
        return '/operations';
    }

    public function tag(): string
    {
        return 'Atomic Operations';
    }

    public function security(): array
    {
        return $this->security;
    }
}
