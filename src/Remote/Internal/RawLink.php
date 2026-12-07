<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote\Internal;

use haddowg\JsonApi\Schema\Link\Link;

/**
 * A link an owner rendered, kept as it arrived: a URL string or a link object. The base
 * URI of the server re-rendering it is never prepended.
 *
 * @internal
 */
final readonly class RawLink extends Link
{
    /**
     * @param string|array<string, mixed> $raw
     */
    public function __construct(public string|array $raw)
    {
        $href = \is_string($raw) ? $raw : ($raw['href'] ?? '');
        parent::__construct(\is_string($href) ? $href : '');
    }

    /**
     * A link for each member of a raw `links` object whose value is a string or an object.
     *
     * @param array<string, mixed> $links
     *
     * @return array<string, self>
     */
    public static function map(array $links): array
    {
        $mapped = [];
        foreach ($links as $name => $link) {
            if (\is_string($link)) {
                $mapped[$name] = new self($link);
            } elseif (\is_array($link)) {
                $object = [];
                foreach ($link as $key => $value) {
                    $object[(string) $key] = $value;
                }
                $mapped[$name] = new self($object);
            }
        }

        return $mapped;
    }

    /**
     * @return string|array<string, mixed>
     */
    public function transform(string $baseUri): string|array
    {
        return $this->raw;
    }
}
