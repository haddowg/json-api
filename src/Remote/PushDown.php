<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * How {@see IncludePushDown} split the include paths that continue past a boundary hop:
 * the part the owner includes itself, and the paths the caller finishes from the linkage
 * the owner returns.
 */
final readonly class PushDown
{
    /**
     * @param list<string>          $include the paths sent to the owner as its `include`
     * @param list<string>          $kept    the paths the owner can't finish, which the caller loads from their first segment the owner doesn't serve
     * @param list<string>          $types   the types the pushed part reaches, the remote type first
     * @param array<string, string> $fields  type => the `fields[<type>]` value sent along
     */
    public function __construct(
        public array $include = [],
        public array $kept = [],
        public array $types = [],
        public array $fields = [],
    ) {}

    /**
     * The `include` and `fields[...]` query parameters a read sends the owner.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $query = [];
        if ($this->include !== []) {
            $query['include'] = \implode(',', $this->include);
        }
        foreach ($this->fields as $type => $fields) {
            $query['fields[' . $type . ']'] = $fields;
        }

        return $query;
    }
}
