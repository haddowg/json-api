<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Pagination;

use haddowg\JsonApi\Schema\Link\Link;
use haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile;
use haddowg\JsonApi\Schema\Profile\ProfileInterface;
use haddowg\JsonApi\Transformer\Utils;

/**
 * A partitioned page: one page of the strategy's own {@see PageInterface} per value of
 * the list filter {@see $key}, in request order, every requested value included.
 *
 * A member can sit in several partitions, and a document holds one resource object per
 * `type` and `id`, so the document's `data` is {@see union()}, each member once, and
 * membership lives in `meta.partitions` ({@see partitionsMeta()}): per value, the ids of
 * its members in order and the strategy's own page meta. The document's links carry
 * `self` only. A partition's further pages are the plain filtered read, so no partition
 * needs links of its own.
 *
 * Iterating the page yields each partition's members in turn, so a member in several
 * partitions appears once per partition. {@see \haddowg\JsonApi\Response\DataResponse::fromPage()}
 * renders the union instead.
 *
 * @template T
 *
 * @implements PageInterface<T>
 */
final readonly class PartitionedPage implements PageInterface
{
    /**
     * @param string                              $key        the filter key the page is partitioned by
     * @param array<array-key, PageInterface<T>> $partitions each value's page, keyed by the value, in request order
     */
    public function __construct(
        public string $key,
        private array $partitions,
    ) {}

    /**
     * The requested values, in request order.
     *
     * @return list<string>
     */
    public function values(): array
    {
        return \array_map(static fn(int|string $value): string => (string) $value, \array_keys($this->partitions));
    }

    /**
     * The page of the partition `$value`.
     *
     * @return PageInterface<T>
     *
     * @throws \OutOfBoundsException when `$value` was not requested
     */
    public function partition(string $value): PageInterface
    {
        foreach ($this->partitions as $key => $page) {
            if ((string) $key === $value) {
                return $page;
            }
        }

        throw new \OutOfBoundsException(\sprintf('The page partitioned by "%s" has no partition "%s".', $this->key, $value));
    }

    /**
     * Every partition's members, each once, in the order they first appear. `$identity`
     * names a member, so two members with the same name are one resource.
     *
     * @param \Closure(T): string $identity
     *
     * @return list<T>
     */
    public function union(\Closure $identity): array
    {
        $seen = [];
        $members = [];
        foreach ($this->partitions as $page) {
            foreach ($page as $member) {
                $name = $identity($member);
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $members[] = $member;
            }
        }

        return $members;
    }

    /**
     * The document's `meta.partitions`: per value, `ids`, the ids of its members in order,
     * and `page`, the strategy's own page meta. An object keyed by value, so a list-like set
     * of values such as `0`, `1` still encodes as an object.
     *
     * @param \Closure(T): string $id the member's resource id
     */
    public function partitionsMeta(\Closure $id): \stdClass
    {
        $partitions = new \stdClass();
        foreach ($this->partitions as $value => $page) {
            $ids = [];
            foreach ($page as $member) {
                $ids[] = $id($member);
            }
            $meta = $page->pageMeta();
            $partitions->{(string) $value} = ['ids' => $ids, 'page' => $meta === [] ? new \stdClass() : $meta];
        }

        return $partitions;
    }

    /**
     * @return \Traversable<int, T>
     */
    public function getIterator(): \Traversable
    {
        $index = 0;
        foreach ($this->partitions as $page) {
            foreach ($page as $member) {
                yield $index++ => $member;
            }
        }
    }

    public function linkSet(string $uri, string $queryString): array
    {
        return ['self' => new Link(Utils::getUri($uri, $queryString, []))];
    }

    /**
     * Empty: a partitioned page renders its page meta per partition, under `meta.partitions`.
     */
    public function pageMeta(): array
    {
        return [];
    }

    public function profile(): PartitionedPagesProfile
    {
        return new PartitionedPagesProfile();
    }

    /**
     * The profile the strategy's own pages activate, such as the cursor pagination profile,
     * or `null`.
     */
    public function strategyProfile(): ?ProfileInterface
    {
        foreach ($this->partitions as $page) {
            return $page->profile();
        }

        return null;
    }
}
