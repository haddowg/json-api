<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Remote\Internal\RawLink;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\SerializerResolverAwareInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Link\RelationshipLinks;
use haddowg\JsonApi\Schema\Link\ResourceLinks;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Schema\Relationship\ToManyRelationship;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationship;
use haddowg\JsonApi\Serializer\DeclaresFieldNamesInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\RendersResourceMetaInterface;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Renders a {@see RemoteResourceObject} as its owner sent it, through the ordinary
 * transformer, so local sparse fieldsets, deduplication and the include depth cap apply.
 *
 * - Attributes and `meta` come from the raw object.
 * - The owner's `links` render as given, and no convention `self` is added.
 * - Each relation renders the owner's linkage, links and meta as given. Its targets
 *   resolve by type and id: from the owner response's included resources first, else
 *   through the server's {@see TargetLoaderInterface}, once per response, relation and
 *   related type. A target of a local type is always loaded, since the owner's copy can't
 *   be rendered by the local serializer. A target loaded for the response that came back
 *   as none is left out of the linkage: `null` for a to-one, no member for a to-many.
 *
 * A relation the owner doesn't let be included is refused when a request names it.
 */
final class RemoteSerializer implements SerializerInterface, SelfLinkAwareInterface, RendersResourceMetaInterface, SerializerResolverAwareInterface, IncludeControlsInterface, DeclaresFieldNamesInterface
{
    private ?SerializerResolverInterface $resolver = null;

    public function __construct(public readonly RemoteTypeDescriptor $descriptor) {}

    public function setSerializerResolver(SerializerResolverInterface $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function serializerResolver(): ?SerializerResolverInterface
    {
        return $this->resolver;
    }

    /**
     * The object's own type, or `''` for anything but a {@see RemoteResourceObject}, so a
     * target of another kind is never rendered as this type.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof RemoteResourceObject ? $object->type() : '';
    }

    public function getId(mixed $object): string
    {
        return $object instanceof RemoteResourceObject ? $object->id() : '';
    }

    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function renderResourceMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return $object instanceof RemoteResourceObject ? $object->meta() : [];
    }

    public function getLinks(mixed $object, JsonApiRequestInterface $request): ?ResourceLinks
    {
        if (!$object instanceof RemoteResourceObject || $object->links() === []) {
            return null;
        }

        return new ResourceLinks('', null, RawLink::map($object->links()));
    }

    public function emitsSelfLink(): bool
    {
        return false;
    }

    public function getAttributes(mixed $object, JsonApiRequestInterface $request): array
    {
        if (!$object instanceof RemoteResourceObject) {
            return [];
        }

        $attributes = [];
        foreach ($object->attributes() as $name => $value) {
            $attributes[$name] = static fn(): mixed => $value;
        }

        return $attributes;
    }

    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return [];
    }

    public function getRelationships(mixed $object, JsonApiRequestInterface $request): array
    {
        $names = \array_map(static fn(RemoteRelation $relation): string => $relation->name, $this->descriptor->relations);
        if ($object instanceof RemoteResourceObject) {
            $raw = $object->raw['relationships'] ?? null;
            foreach (\is_array($raw) ? \array_keys($raw) : [] as $name) {
                if (!\in_array((string) $name, $names, true)) {
                    $names[] = (string) $name;
                }
            }
        }

        $relationships = [];
        foreach ($names as $name) {
            $relationships[$name] = fn(mixed $object, JsonApiRequestInterface $request, string $name): AbstractRelationship => $this->relationship($object, $name, $request);
        }

        return $relationships;
    }

    public function getNonIncludableRelationships(JsonApiRequestInterface $request, mixed $object): array
    {
        $names = [];
        foreach ($this->descriptor->relations as $relation) {
            if (!$relation->includable) {
                $names[] = $relation->name;
            }
        }

        return $names;
    }

    public function maxIncludeDepth(): ?int
    {
        return null;
    }

    public function getAllowedIncludePaths(): ?array
    {
        return null;
    }

    public function getExcludedIncludePaths(): array
    {
        return [];
    }

    public function declaredFieldNames(): array
    {
        return [
            ...$this->descriptor->attributeNames(),
            ...\array_map(static fn(RemoteRelation $relation): string => $relation->name, $this->descriptor->relations),
        ];
    }

    private function relationship(mixed $object, string $name, JsonApiRequestInterface $request): AbstractRelationship
    {
        $raw = $object instanceof RemoteResourceObject ? $object->relationship($name) ?? [] : [];
        $data = $raw['data'] ?? null;
        $toMany = $this->descriptor->relation($name)->toMany ?? (\is_array($data) && \array_is_list($data));

        $relationship = $toMany ? ToManyRelationship::create() : ToOneRelationship::create();

        $links = $raw['links'] ?? null;
        if (\is_array($links) && $links !== []) {
            $relationship->setLinks(new RelationshipLinks('', null, null, RawLink::map(self::map($links))));
        }
        $meta = self::map($raw['meta'] ?? null);
        if ($meta !== []) {
            $relationship->setMeta($meta);
        }

        if (!$object instanceof RemoteResourceObject || !\array_key_exists('data', $raw)) {
            return $relationship;
        }

        if ($relationship instanceof ToManyRelationship) {
            $members = [];
            foreach (\is_array($data) ? $data : [] as $member) {
                $identifier = self::identifier($member);
                if ($identifier === null) {
                    continue;
                }
                [$type, $id, $identifierMeta] = $identifier;
                $member = [
                    'type' => $type,
                    'id' => $id,
                    'resource' => $this->serializerOf($type),
                    'target' => fn(): mixed => $this->target($object, $name, $type, $id, $request),
                    'withheld' => static fn(): bool => self::isWithheld($object, $type, $id),
                ];
                if ($identifierMeta !== []) {
                    $member['meta'] = $identifierMeta;
                }
                $members[] = $member;
            }

            return $relationship->setStoredMembers($members, $this);
        }

        $identifier = self::identifier($data);
        if ($identifier === null) {
            return $relationship->setData(null, $this);
        }

        [$type, $id, $identifierMeta] = $identifier;
        $relationship->setStoredIdentifier($type, $id, fn(): mixed => $this->target($object, $name, $type, $id, $request), $this->serializerOf($type));
        $relationship->withheldWhen(static fn(): bool => self::isWithheld($object, $type, $id));
        if ($identifierMeta !== []) {
            $relationship->withIdentifierMeta(static fn(mixed $related): array => $identifierMeta);
        }

        return $relationship;
    }

    /**
     * The serializer `included` renders a target of `$type` with, or this one, which
     * renders nothing for it, when the server doesn't render the type.
     */
    private function serializerOf(string $type): SerializerInterface
    {
        return $this->resolver !== null && $this->resolver->hasSerializerFor($type) ? $this->resolver->serializerFor($type) : $this;
    }

    private function isRemote(string $type): bool
    {
        return $this->resolver !== null && $this->resolver->hasSerializerFor($type) && $this->resolver->serializerFor($type) instanceof self;
    }

    private function target(RemoteResourceObject $parent, string $relation, string $type, string $id, JsonApiRequestInterface $request): mixed
    {
        $remote = $this->isRemote($type);
        if ($remote) {
            $raw = $parent->index->find($type, $id);
            if ($raw !== null) {
                return new RemoteResourceObject($raw, $parent->index);
            }
        }

        if (!$parent->index->hasLoaded($type, $id)) {
            $this->load($parent, $relation, $type, $id, $remote, $request);
        }

        return $parent->index->loaded($type, $id);
    }

    /**
     * Loads every target of `$type` that the response's resources of this type link to
     * through `$relation` and the response doesn't carry, in one call.
     */
    private function load(RemoteResourceObject $parent, string $relation, string $type, string $id, bool $remote, JsonApiRequestInterface $request): void
    {
        $ids = [$id];
        foreach ($parent->index->all() as $resource) {
            if (($resource['type'] ?? null) !== $this->descriptor->type) {
                continue;
            }
            $relationships = self::map($resource['relationships'] ?? null);
            $data = self::map($relationships[$relation] ?? null)['data'] ?? null;
            $linkage = \is_array($data) && \array_is_list($data) ? $data : [$data];
            foreach ($linkage as $member) {
                $identifier = self::identifier($member);
                if ($identifier === null || $identifier[0] !== $type || \in_array($identifier[1], $ids, true)) {
                    continue;
                }
                if ($parent->index->hasLoaded($type, $identifier[1]) || ($remote && $parent->index->find($type, $identifier[1]) !== null)) {
                    continue;
                }
                $ids[] = $identifier[1];
            }
        }

        $loader = $this->resolver instanceof ProvidesTargetLoaderInterface ? $this->resolver->targetLoader() : null;
        if ($loader === null) {
            return;
        }
        $found = $loader->loadTargets($type, $ids, $request);
        foreach ($ids as $loaded) {
            $parent->index->remember($type, $loaded, $found[$loaded] ?? null);
        }
    }

    /**
     * Whether the target of `$type` and `$id` was loaded for the response and none came
     * back: its type's provider doesn't show it to the caller. Its linkage is then left
     * out, as a local relation leaves out a row the caller can't read. It is asked after
     * the target was read for `included`, so a target loaded while rendering is withheld
     * from the first resource that links to it as well.
     */
    private static function isWithheld(RemoteResourceObject $parent, string $type, string $id): bool
    {
        return $parent->index->hasLoaded($type, $id) && $parent->index->loaded($type, $id) === null;
    }

    /**
     * The `type`, `id` and `meta` of a raw resource identifier, or `null` when it isn't one.
     *
     * @return array{string, string, array<string, mixed>}|null
     */
    private static function identifier(mixed $identifier): ?array
    {
        if (!\is_array($identifier)) {
            return null;
        }
        $type = $identifier['type'] ?? null;
        $id = $identifier['id'] ?? null;
        if (!\is_string($type) || (!\is_string($id) && !\is_int($id))) {
            return null;
        }

        return [$type, (string) $id, self::map($identifier['meta'] ?? null)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
