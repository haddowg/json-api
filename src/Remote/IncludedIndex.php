<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * Every resource object one owner response carried, its primary data and its `included`,
 * keyed by `type` and `id`. Each {@see RemoteResourceObject} read from the response
 * shares it, so a relation's target is found here before it is loaded.
 *
 * It also remembers the targets {@see RemoteSerializer} loaded for the response's
 * resources, so each is loaded once however many resources link to it.
 */
final class IncludedIndex
{
    /** @var array<string, array<string, mixed>> */
    private array $resources = [];

    /** @var array<string, mixed> */
    private array $loaded = [];

    /**
     * @param iterable<array<string, mixed>> $resources raw resource objects
     */
    public function __construct(iterable $resources = [])
    {
        foreach ($resources as $resource) {
            $type = $resource['type'] ?? null;
            $id = $resource['id'] ?? null;
            if (\is_string($type) && (\is_string($id) || \is_int($id))) {
                $this->resources[self::key($type, (string) $id)] ??= $resource;
            }
        }
    }

    /**
     * The raw resource object of `$type` and `$id`, or `null` when the response didn't
     * carry it.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $type, string $id): ?array
    {
        return $this->resources[self::key($type, $id)] ?? null;
    }

    /**
     * Every raw resource object the response carried.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return \array_values($this->resources);
    }

    /**
     * Whether a target of `$type` and `$id` was loaded for this response, found or not.
     */
    public function hasLoaded(string $type, string $id): bool
    {
        return \array_key_exists(self::key($type, $id), $this->loaded);
    }

    /**
     * The target loaded for `$type` and `$id`, `null` when the load found none.
     */
    public function loaded(string $type, string $id): mixed
    {
        return $this->loaded[self::key($type, $id)] ?? null;
    }

    /**
     * Records the target loaded for `$type` and `$id`, `null` for none.
     */
    public function remember(string $type, string $id, mixed $target): void
    {
        $this->loaded[self::key($type, $id)] = $target;
    }

    private static function key(string $type, string $id): string
    {
        return $type . "\0" . $id;
    }
}
