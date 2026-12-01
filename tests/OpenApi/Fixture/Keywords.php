<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture;

use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\Constraint\Context;
use haddowg\JsonApi\Resource\Constraint\ProvidesJsonSchema;

/**
 * An application constraint contributing JSON Schema keywords of its own, such as a `not` or
 * a `const` no core constraint writes.
 */
final readonly class Keywords implements ProvidesJsonSchema
{
    /**
     * @param array<string, mixed> $keywords
     */
    public function __construct(
        public array $keywords,
        public Context $context = new Context(),
    ) {}

    public function context(): Context
    {
        return $this->context;
    }

    public function contribute(Schema $schema): Schema
    {
        return Schema::fromArray([...$schema->toArray(), ...$this->keywords]);
    }
}
