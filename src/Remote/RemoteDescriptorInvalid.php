<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * A remote type descriptor could not be read or written: its file is missing or isn't
 * valid JSON, it names a format version this release doesn't read, a member has the
 * wrong shape, or the owner's document it would be imported from can't describe the
 * type.
 *
 * It is a configuration error, raised while booting or importing, never a JSON:API
 * error document.
 */
final class RemoteDescriptorInvalid extends \RuntimeException
{
    /**
     * `$value` as a list of strings, or a throw naming `$owner`'s `$member`.
     *
     * @return list<string>
     *
     * @internal
     */
    public static function stringList(mixed $value, string $owner, string $member): array
    {
        if (!\is_array($value) || !\array_is_list($value)) {
            throw new self(\sprintf('%s needs "%s" as a list of strings.', $owner, $member));
        }

        $list = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw new self(\sprintf('%s needs "%s" as a list of strings.', $owner, $member));
            }
            $list[] = $item;
        }

        return $list;
    }
}
