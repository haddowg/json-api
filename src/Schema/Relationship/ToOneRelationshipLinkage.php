<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Relationship;

/**
 * The target a rendered to-one relation carries when the host supplies it
 * out-of-band, through {@see \haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface},
 * instead of core reading it off the parent model.
 *
 * `$target` is the related domain object to render, or `null` for none. None renders
 * exactly as an empty to-one does: `data: null` in the linkage, nothing in `included`,
 * and a null hop for an `on()` attribute flattened through the relation. That holds
 * even when the parent's own property points at a related object, so a host can
 * withhold a target it does not want rendered. "No override" is the seam returning
 * `null`, not this value object.
 *
 * `$member` is set by {@see identified()}: the related resource named by type and id,
 * which the linkage renders from without an object. `$target` is then always the
 * member's target, `null` when the host loaded none; constructing one with any other
 * target throws.
 */
final readonly class ToOneRelationshipLinkage
{
    public mixed $target;

    public ?IdentifiedMember $member;

    /**
     * @throws \LogicException when `$member` is given with a target other than `$target`
     */
    public function __construct(mixed $target, ?IdentifiedMember $member = null)
    {
        if ($member !== null && $target !== $member->target) {
            throw new \LogicException(\sprintf(
                'A to-one linkage for the "%s" member "%s" carries a target other than the member\'s own. Build it with %s::identified(), which takes the member\'s target.',
                $member->type,
                (string) $member->id,
                self::class,
            ));
        }

        $this->target = $target;
        $this->member = $member;
    }

    /**
     * Renders `$target` as the relation's related resource.
     */
    public static function to(mixed $target): self
    {
        return new self($target);
    }

    /**
     * Renders the relation as empty, whatever the parent model holds.
     */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * Renders the related resource `$member` names, by its type and id, without an
     * object. Where core needs the object, for `included`, an `identifierMeta()` resolver
     * or an `on()` hop, it uses the member's target, else the related object on the parent
     * with the same type and id. On a `MorphTo` declared with `identifiedBy()` the member
     * replaces the stored pair. See {@see IdentifiedMember}.
     */
    public static function identified(IdentifiedMember $member): self
    {
        return new self($member->target, $member);
    }
}
