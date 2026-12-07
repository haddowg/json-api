<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\OpenApi\ComponentNaming;

/**
 * What a server needs to know about a type another server owns: a committed snapshot read
 * from the owner's OpenAPI document by `bin/json-api remote:import`, and registered with
 * {@see \haddowg\JsonApi\Server\Server::withRemoteType()}.
 *
 * It holds the type and its owner's name (a label a transport maps to a base URI), the
 * component schemas the type's resource object and identifier reference, copied verbatim,
 * its relations, the list filters its collection takes with the partition keys the owner
 * accepts, the owner's paginator stamp, the owner's `fields[<type>]` parameter schema, and
 * the scopes its `fetchOne` and `fetchCollection` reads require.
 *
 * The file format is JSON with a `descriptorVersion`, {@see VERSION}. Components keep
 * their JSON object form, so an empty schema stays `{}`.
 */
final readonly class RemoteTypeDescriptor
{
    public const VERSION = 1;

    /**
     * @param list<RemoteRelation>       $relations
     * @param array<string, \stdClass>   $components            component name => schema, as the owner emits it
     * @param list<string>               $listFilters           the list filters the type's collection takes
     * @param list<string>               $partitions            the list filters the owner partitions a page by
     * @param array<string, mixed>|null  $paginator             the owner's `x-paginator` stamp for the collection
     * @param list<string>               $fetchOneScopes
     * @param list<string>               $fetchCollectionScopes
     * @param \stdClass|null             $fieldset              the owner's `fields[<type>]` parameter schema
     */
    public function __construct(
        public string $type,
        public string $owner,
        public array $relations = [],
        public array $components = [],
        public ?string $idFilter = null,
        public array $listFilters = [],
        public array $partitions = [],
        public ?array $paginator = null,
        public array $fetchOneScopes = [],
        public array $fetchCollectionScopes = [],
        public ?\stdClass $fieldset = null,
    ) {
        if ($type === '' || $owner === '') {
            throw new RemoteDescriptorInvalid('A remote type descriptor needs a type and an owner.');
        }
    }

    /**
     * Reads the descriptor `remote:import` wrote to `$path`.
     *
     * @throws RemoteDescriptorInvalid
     */
    public static function fromFile(string $path): self
    {
        $json = @\file_get_contents($path);
        if ($json === false) {
            throw new RemoteDescriptorInvalid(\sprintf('Cannot read the remote type descriptor "%s".', $path));
        }

        try {
            return self::fromJson($json);
        } catch (RemoteDescriptorInvalid $exception) {
            throw new RemoteDescriptorInvalid(\sprintf('The remote type descriptor "%s" is invalid: %s', $path, $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * @throws RemoteDescriptorInvalid
     */
    public static function fromJson(string $json): self
    {
        try {
            $decoded = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $objects = \json_decode($json, false, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RemoteDescriptorInvalid('It is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!\is_array($decoded) || !$objects instanceof \stdClass) {
            throw new RemoteDescriptorInvalid('It must be a JSON object.');
        }

        $components = [];
        $rawComponents = $objects->components ?? new \stdClass();
        if (!$rawComponents instanceof \stdClass) {
            throw new RemoteDescriptorInvalid('Its "components" must be an object.');
        }
        foreach (\get_object_vars($rawComponents) as $name => $schema) {
            if (!$schema instanceof \stdClass) {
                throw new RemoteDescriptorInvalid(\sprintf('Its component "%s" must be an object.', $name));
            }
            $components[$name] = $schema;
        }

        $fieldset = $objects->fieldset ?? null;
        if ($fieldset !== null && !$fieldset instanceof \stdClass) {
            throw new RemoteDescriptorInvalid('Its "fieldset" must be an object or null.');
        }

        return self::fromArray($decoded, $components, $fieldset);
    }

    /**
     * @param array<mixed>             $descriptor the decoded descriptor, components aside
     * @param array<string, \stdClass> $components
     *
     * @throws RemoteDescriptorInvalid
     */
    private static function fromArray(array $descriptor, array $components, ?\stdClass $fieldset): self
    {
        $version = $descriptor['descriptorVersion'] ?? null;
        if ($version !== self::VERSION) {
            throw new RemoteDescriptorInvalid(\sprintf(
                'It has descriptorVersion %s, and this release reads version %d. Import it again with this release.',
                \is_scalar($version) ? (string) $version : 'none',
                self::VERSION,
            ));
        }

        $type = $descriptor['type'] ?? null;
        $owner = $descriptor['owner'] ?? null;
        $idFilter = $descriptor['idFilter'] ?? null;
        if (!\is_string($type) || !\is_string($owner) || ($idFilter !== null && !\is_string($idFilter))) {
            throw new RemoteDescriptorInvalid('It needs "type" and "owner" strings, and "idFilter" is a string or null.');
        }

        $relations = [];
        $rawRelations = $descriptor['relations'] ?? [];
        if (!\is_array($rawRelations) || !\array_is_list($rawRelations)) {
            throw new RemoteDescriptorInvalid('Its "relations" must be a list.');
        }
        foreach ($rawRelations as $relation) {
            if (!\is_array($relation)) {
                throw new RemoteDescriptorInvalid('Each relation must be an object.');
            }
            $relations[] = RemoteRelation::fromArray($relation);
        }

        $paginator = $descriptor['paginator'] ?? null;
        if ($paginator !== null && (!\is_array($paginator) || ($paginator !== [] && \array_is_list($paginator)))) {
            throw new RemoteDescriptorInvalid('Its "paginator" must be an object or null.');
        }
        /** @var array<string, mixed>|null $paginator */
        $scopes = $descriptor['scopes'] ?? [];
        if (!\is_array($scopes)) {
            throw new RemoteDescriptorInvalid('Its "scopes" must be an object.');
        }

        return new self(
            type: $type,
            owner: $owner,
            relations: $relations,
            components: $components,
            idFilter: $idFilter,
            listFilters: RemoteDescriptorInvalid::stringList($descriptor['listFilters'] ?? [], 'The descriptor', 'listFilters'),
            partitions: RemoteDescriptorInvalid::stringList($descriptor['partitions'] ?? [], 'The descriptor', 'partitions'),
            paginator: $paginator,
            fetchOneScopes: RemoteDescriptorInvalid::stringList($scopes['fetchOne'] ?? [], 'The descriptor', 'scopes.fetchOne'),
            fetchCollectionScopes: RemoteDescriptorInvalid::stringList($scopes['fetchCollection'] ?? [], 'The descriptor', 'scopes.fetchCollection'),
            fieldset: $fieldset,
        );
    }

    /**
     * The descriptor as the pretty-printed JSON `remote:import` writes, ending in a newline.
     */
    public function toJson(): string
    {
        $components = new \stdClass();
        $names = \array_keys($this->components);
        \sort($names, \SORT_STRING);
        foreach ($names as $name) {
            $components->{$name} = $this->components[$name];
        }

        $document = [
            'descriptorVersion' => self::VERSION,
            'type' => $this->type,
            'owner' => $this->owner,
            'relations' => \array_map(static fn(RemoteRelation $relation): array => $relation->toArray(), $this->relations),
            'idFilter' => $this->idFilter,
            'listFilters' => $this->listFilters,
            'partitions' => $this->partitions,
            'paginator' => $this->paginator,
            'scopes' => ['fetchOne' => $this->fetchOneScopes, 'fetchCollection' => $this->fetchCollectionScopes],
            'fieldset' => $this->fieldset,
            'components' => $components,
        ];

        return \json_encode($document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The relation named `$name`, or `null` when the type has none.
     */
    public function relation(string $name): ?RemoteRelation
    {
        foreach ($this->relations as $relation) {
            if ($relation->name === $name) {
                return $relation;
            }
        }

        return null;
    }

    /**
     * The name of the component holding the type's resource object.
     */
    public function resourceComponent(): string
    {
        return ComponentNaming::base($this->type) . 'Resource';
    }

    /**
     * The attribute names the owner's read attributes component declares, in order.
     *
     * @return list<string>
     */
    public function attributeNames(): array
    {
        $attributes = $this->components[ComponentNaming::base($this->type) . 'Attributes'] ?? null;
        $properties = $attributes->properties ?? null;
        if (!$properties instanceof \stdClass) {
            return [];
        }

        return \array_map(static fn(int|string $name): string => (string) $name, \array_keys(\get_object_vars($properties)));
    }
}
