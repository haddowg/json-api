<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Response;

use haddowg\JsonApi\Pagination\Page;
use haddowg\JsonApi\Pagination\PartitionedPage;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Response\Internal\RenderedDocument;
use haddowg\JsonApi\Schema\Document\CollectionDocument;
use haddowg\JsonApi\Schema\Document\SingleResourceDocument;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\ServerInterface;
use haddowg\JsonApi\Transformer\DocumentTransformer;
use haddowg\JsonApi\Transformer\ResourceDocumentTransformation;

/**
 * The common-case response: a document whose primary `data` is a resource or a
 * collection of resources, rendered through a {@see SerializerInterface}.
 *
 * Single vs collection is fixed at construction by the named constructor used
 * ({@see fromResource()} / {@see fromCollection()}) rather than inferred from the
 * runtime shape of the data — an iterable single resource is therefore never
 * mistaken for a collection. The domain data is not withable; the serializer is,
 * through {@see withSerializer()}, and so are the document-level members
 * ({@see withMeta()} etc.).
 */
final class DataResponse extends AbstractResponse
{
    use AppliesPaginationTrait;

    private ?string $primaryType = null;

    /**
     * @param \haddowg\JsonApi\Pagination\PageInterface<mixed>|null $page
     */
    private function __construct(
        private readonly mixed $data,
        private SerializerInterface $resource,
        private readonly bool $isCollection,
        private readonly ?\haddowg\JsonApi\Pagination\PageInterface $page = null,
    ) {}

    /**
     * A single-resource response whose `data` is the resource object.
     */
    public static function fromResource(mixed $object, SerializerInterface $resource): self
    {
        return new self($object, $resource, false);
    }

    /**
     * A collection response whose `data` is a list of resource objects. An iterator,
     * such as a generator, is read into a list here, so the response can be read by
     * {@see primaryResources()} and still render every row.
     *
     * @param iterable<mixed> $objects
     */
    public static function fromCollection(iterable $objects, SerializerInterface $resource): self
    {
        return new self($objects instanceof \Iterator ? \iterator_to_array($objects, false) : $objects, $resource, true);
    }

    /**
     * A paginated collection response: the `data` is the page's items, and the
     * document gains the pagination `links.{first,prev,next,last}` and
     * `meta.page` the {@see Page} emits. A page that activates a profile (e.g.
     * cursor pagination) causes the response to advertise it.
     *
     * A {@see PartitionedPage} renders each member once in `data`, however many partitions
     * hold it, and each partition's member ids and page meta in `meta.partitions`.
     *
     * @template T
     *
     * @param \haddowg\JsonApi\Pagination\PageInterface<T> $page
     */
    public static function fromPage(\haddowg\JsonApi\Pagination\PageInterface $page, SerializerInterface $resource): self
    {
        return new self($page, $resource, true, $page);
    }

    /**
     * The resources the document renders as primary `data`: the one resource, every
     * member of the collection or page, or none for a `null` resource. A data layer
     * that loads relations before rendering reads them here, so a response built
     * outside its own read path, by a custom handler or a hook, is loaded the same way.
     *
     * @return list<mixed>
     */
    public function primaryResources(): array
    {
        if (!$this->isCollection) {
            return $this->data === null ? [] : [$this->data];
        }

        if ($this->page instanceof PartitionedPage) {
            return $this->page->union($this->identity(...));
        }

        \assert(\is_iterable($this->data));

        return \is_array($this->data) ? \array_values($this->data) : \iterator_to_array($this->data, false);
    }

    /**
     * A member's `type` and `id`, which name one resource object in a document.
     */
    private function identity(mixed $object): string
    {
        return $this->resource->getType($object) . "\0" . $this->resource->getId($object);
    }

    /**
     * Whether the primary `data` is a collection rather than one resource.
     */
    public function isCollection(): bool
    {
        return $this->isCollection;
    }

    /**
     * The serializer the primary resources render through.
     */
    public function serializer(): SerializerInterface
    {
        return $this->resource;
    }

    /**
     * A copy that renders the same resources through `$serializer`, keeping the
     * document members, status, headers, profiles and page. Included resources come from
     * the relationships the primary serializer builds, so a decorator that rebuilds a
     * relation renders its included members too.
     */
    public function withSerializer(SerializerInterface $serializer): static
    {
        $self = clone $this;
        $self->resource = $serializer;

        return $self;
    }

    /**
     * Records the type of the operation's primary data, so a decorated serializer finds its
     * Resource with no member to read the type off.
     *
     * @internal called on dispatch
     */
    public function withPrimaryType(?string $type): static
    {
        $self = clone $this;
        $self->primaryType = $type;

        return $self;
    }

    protected function render(ServerInterface $server, JsonApiRequestInterface $request): RenderedDocument
    {
        $document = $this->isCollection
            ? new CollectionDocument($this->resource, $this->resolveJsonApi($server), $this->meta, $this->links)
            : new SingleResourceDocument($this->resource, $this->resolveJsonApi($server), $this->meta, $this->links);

        $transformation = new ResourceDocumentTransformation(
            $document,
            $this->page instanceof PartitionedPage ? $this->page->union($this->identity(...)) : $this->data,
            $request,
            '',
            '',
            [],
            \haddowg\JsonApi\Server\RequestBaseUri::resolve($server->baseUri(), $request->getUri()),
            $server->maxIncludeDepth(),
            linkRendering: \haddowg\JsonApi\Schema\Link\Internal\LinkRendering::forServer($server),
            scopes: \haddowg\JsonApi\Scope\ScopeEnforcer::forServer($server),
            resolver: $server instanceof \haddowg\JsonApi\Resource\SerializerResolverInterface ? $server : null,
            primaryType: $this->primaryType,
        );

        $result = (new DocumentTransformer())->transformResourceDocument($transformation)->result;

        if ($this->page !== null) {
            $result = $this->applyPagination($result, $server, $request, $this->page);
        }

        if ($this->page instanceof PartitionedPage) {
            /** @var array<string, mixed> $meta */
            $meta = $result['meta'] ?? [];
            $meta['partitions'] = $this->page->partitionsMeta($this->resource->getId(...));
            $result['meta'] = $meta;
        }

        $result = $this->applyTopLevelSelf($result, $server, $request);

        return new RenderedDocument($result, 200);
    }

    /**
     * Adds the page's profile (if any) to the request-requested applied set, via
     * the shared {@see AppliesPaginationTrait::appliedPageProfiles()} helper.
     */
    protected function appliedProfiles(ServerInterface $server, JsonApiRequestInterface $request): array
    {
        $profiles = $this->appliedPageProfiles(parent::appliedProfiles($server, $request), $server, $this->page);
        if ($this->page instanceof PartitionedPage) {
            $profiles = $this->mergeAppliedProfile($profiles, $server, $this->page->strategyProfile());
        }

        return $this->withNestedFieldsetsProfile($profiles, $server, $request);
    }
}
