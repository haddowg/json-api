<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * An empty list inside an operation example. {@see Serialization} writes an empty PHP array
 * there as a JSON object, so an example that means `[]` carries this instead.
 *
 * @internal
 */
final readonly class EmptyListExample implements \JsonSerializable
{
    /**
     * @return list<never>
     */
    public function jsonSerialize(): array
    {
        return [];
    }
}
