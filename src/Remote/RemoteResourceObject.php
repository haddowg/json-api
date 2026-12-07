<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * A resource of a remote type as its owner sent it: the raw resource object, and the
 * index of every resource object the same response carried. {@see RemoteSerializer}
 * renders it as if it were a domain object.
 *
 * A local relation to a remote type whose target the caller holds only as a stored key
 * renders an {@see identifier()}: a resource object with nothing but its `type` and `id`.
 */
final readonly class RemoteResourceObject
{
    /**
     * @param array<string, mixed> $raw the resource object the owner sent
     */
    public function __construct(
        public array $raw,
        public IncludedIndex $index = new IncludedIndex(),
    ) {
        if (!\is_string($raw['type'] ?? null) || (!\is_string($raw['id'] ?? null) && !\is_int($raw['id'] ?? null))) {
            throw new \InvalidArgumentException('A remote resource object needs a string "type" and an "id".');
        }
    }

    /**
     * A resource object carrying only `$type` and `$id`.
     */
    public static function identifier(string $type, string $id): self
    {
        return new self(['type' => $type, 'id' => $id]);
    }

    public function type(): string
    {
        $type = $this->raw['type'];

        return \is_string($type) ? $type : '';
    }

    public function id(): string
    {
        $id = $this->raw['id'];

        return \is_string($id) || \is_int($id) ? (string) $id : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return self::map($this->raw['attributes'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return self::map($this->raw['meta'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function links(): array
    {
        return self::map($this->raw['links'] ?? null);
    }

    /**
     * The raw relationship object named `$name`, or `null` when the owner sent none.
     *
     * @return array<string, mixed>|null
     */
    public function relationship(string $name): ?array
    {
        $relationships = self::map($this->raw['relationships'] ?? null);

        return \array_key_exists($name, $relationships) ? self::map($relationships[$name]) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
