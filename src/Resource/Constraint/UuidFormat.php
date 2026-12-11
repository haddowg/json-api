<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Constraint;

use haddowg\JsonApi\OpenApi\Schema;

/**
 * String must be a valid UUID (JSON Schema `format: uuid`). An optional
 * `$version` (1–8) narrows to a specific RFC 9562 version; `null` allows any.
 * A version also projects a `pattern` fixing the version digit and the RFC variant,
 * as `format: uuid` alone can't say which version the server takes.
 */
final readonly class UuidFormat implements ProvidesJsonSchema
{
    public function __construct(
        public ?int $version = null,
        public Context $context = new Context(),
    ) {}

    public function context(): Context
    {
        return $this->context;
    }

    public function contribute(Schema $schema): Schema
    {
        $schema = $schema->withFormat('uuid');
        if ($this->version === null || $this->version < 1 || $this->version > 8) {
            return $schema;
        }

        return $schema->withPattern(\sprintf(
            '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-%d[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$',
            $this->version,
        ));
    }
}
