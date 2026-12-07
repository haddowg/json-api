<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Profile;

/**
 * The "Partitioned Pages" profile: a collection read sent with `page[partition]=<key>`
 * returns the first page of each value of the list filter `<key>` in one document, with
 * each partition's members and page meta in `meta.partitions`.
 *
 * A client never has to ask for it. A server that recognizes it applies it to every
 * response whose request partitions its page, and advertises the URI on the response
 * `Content-Type` `profile` parameter and in `jsonapi.profile`. The profile reserves no
 * query parameter, since `page[…]` members are the server's to define.
 *
 * @see https://jsonapi.org/format/1.1/#profiles
 * @see https://jsonapi.org/format/1.1/#fetching-pagination
 */
final class PartitionedPagesProfile extends AbstractProfile
{
    public const string URI = 'https://haddowg.github.io/json-api/profiles/partitioned-pages/';

    public function uri(): string
    {
        return self::URI;
    }
}
