<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * One read a server sends a remote type's owner: a `GET` of a path under the owner's base
 * URI, with its query parameters and the caller's forwarded headers. The transport maps
 * the owner's name to its base URI.
 *
 * `$includePath` is the caller's include path the read loads, which a failure names.
 */
final readonly class RemoteRequest
{
    /**
     * @param array<string, string> $query   query parameter => value, such as `filter[id]` => `a,b`
     * @param array<string, string> $headers header name => value
     * @param string|null           $type    the type the read is of, which an in-process owner routes by
     * @param string|null           $id      the id of a read of one resource
     */
    public function __construct(
        public string $owner,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public ?string $includePath = null,
        public ?string $type = null,
        public ?string $id = null,
    ) {}

    /**
     * A read of `$type`'s collection, at the owner's collection path, narrowed by `$filters`, each a list filter key and
     * its values, with the include and fieldsets a {@see PushDown} sends along.
     *
     * @param array<string, list<string>> $filters filter key => values
     * @param array<string, string>       $page    `page[...]` member => value
     */
    public static function collection(
        RemoteTypeDescriptor $descriptor,
        array $filters,
        ?PushDown $pushDown = null,
        ?FederationContext $context = null,
        array $page = [],
        ?string $includePath = null,
    ): self {
        $query = [];
        foreach ($filters as $key => $values) {
            $query['filter[' . $key . ']'] = \implode(',', $values);
        }
        foreach ($page as $member => $value) {
            $query['page[' . $member . ']'] = $value;
        }

        return new self($descriptor->owner, $descriptor->collectionPath(), [...$query, ...($pushDown?->query() ?? [])], $context->headers ?? [], $includePath, $descriptor->type);
    }

    /**
     * A read of one resource of `$type`.
     */
    public static function one(RemoteTypeDescriptor $descriptor, string $id, ?PushDown $pushDown = null, ?FederationContext $context = null, ?string $includePath = null): self
    {
        return new self($descriptor->owner, $descriptor->resourcePath($id), $pushDown?->query() ?? [], $context->headers ?? [], $includePath, $descriptor->type, $id);
    }

    /**
     * The path and query string, as the URI relative to the owner's base URI.
     */
    public function uri(): string
    {
        return $this->query === [] ? $this->path : $this->path . '?' . \http_build_query($this->query, '', '&', \PHP_QUERY_RFC3986);
    }
}
