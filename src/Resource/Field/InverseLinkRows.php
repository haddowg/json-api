<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * What an inverse {@see BelongsToMany}, declared with {@see BelongsToManyBuilder::inverseOf()},
 * reads of its forward relation's link rows: the rows that link one member type to its
 * owners. The names are fields of the row as its model sees it, as in {@see LinkRowFields}.
 *
 * A row links a member to an owner when its type field holds one of {@see storedTypes()} and
 * its id field one of {@see keyForms()} of the member's key. A row whose owner no longer
 * exists links nothing. Several rows linking one owner to one member list the owner once,
 * with the pivot values of the row with the lowest id, and pivot filters and sorts read only
 * that row.
 */
final readonly class InverseLinkRows
{
    /**
     * @param MorphToMany   $forward       the owner type's relation whose rows the inverse reads
     * @param LinkRowFields $fields        the forward relation's link-row fields
     * @param string        $ownerType     the type declaring the forward relation, which the inverse lists
     * @param string        $memberType    the type declaring the inverse
     * @param ?IdEncoderInterface $memberIdEncoder the encoder of the member type's `Id`, when it declares one
     */
    public function __construct(
        public MorphToMany $forward,
        public LinkRowFields $fields,
        public string $ownerType,
        public string $memberType,
        private ?IdEncoderInterface $memberIdEncoder = null,
    ) {}

    /**
     * The class backing the link rows.
     */
    public function through(): string
    {
        return $this->fields->through;
    }

    /**
     * The row field pointing at the owner, the resource the inverse lists.
     */
    public function ownerField(): string
    {
        return $this->fields->owner;
    }

    /**
     * The row field holding the member's stored type.
     */
    public function typeField(): string
    {
        return $this->fields->type;
    }

    /**
     * The row field holding the member's key.
     */
    public function idField(): string
    {
        return $this->fields->id;
    }

    /**
     * Every stored type value that names the member's type, legacy aliases included.
     *
     * @return list<string>
     */
    public function storedTypes(): array
    {
        return $this->fields->storedValues($this->memberType);
    }

    /**
     * Whether the id field holds the member's alternate key, the value its `Id` reads,
     * rather than its primary key.
     */
    public function storesAlternateKeys(): bool
    {
        return $this->forward->storesAlternateKeys();
    }

    /**
     * The values the id field may hold for a member whose key is `$key`: the key itself, its
     * wire id when the two differ, and a uuid-like one in either case. `$key` is the
     * member's alternate key when {@see storesAlternateKeys()}, else its primary key.
     *
     * @return list<mixed>
     */
    public function keyForms(string|int|\Stringable $key): array
    {
        return StoredIdForms::forms($this->memberIdEncoder, [$key instanceof \Stringable ? (string) $key : $key]);
    }
}
