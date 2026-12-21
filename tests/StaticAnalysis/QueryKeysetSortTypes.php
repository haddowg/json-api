<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\StaticAnalysis;

use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as a
 * consuming project would, so a sort an application writes against the query keyset
 * marker, and its own value-less filter as a toggle's child, keep type-checking.
 */
final class QueryKeysetSortTypes implements QueryKeysetSortInterface
{
    public function __construct(private readonly string $key = 'plays') {}

    public function key(): string
    {
        return $this->key;
    }

    public static function level(): KeysetColumn
    {
        return new KeysetColumn('plays', true, new self());
    }

    public static function toggle(): WhereMatches
    {
        return WhereMatches::make('quiet', [WhereNull::make('lastPlayedAt'), new RecentlyUnplayed()])->default(false)->build();
    }
}

final class RecentlyUnplayed implements PresenceTriggeredFilter
{
    public function key(): string
    {
        return 'recentlyUnplayed';
    }

    public function constraints(): array
    {
        return [];
    }

    public function isPresenceTriggered(): bool
    {
        return true;
    }
}
