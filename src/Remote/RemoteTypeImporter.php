<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\OpenApi\ComponentNaming;

/**
 * Reads remote type descriptors out of an owner's OpenAPI document, as
 * `bin/json-api remote:import` and `remote:verify` do.
 *
 * For each type it reads:
 *
 * - the components the type's `<Type>Resource` and `<Type>ResourceIdentifier` reference,
 *   followed through every `$ref`, copied verbatim
 * - each relation from the resource's `relationships` and the relationship components'
 *   linkage, includable when the collection's `include` enum names it
 * - the collection's `filter[<key>]` parameters, which of them take a list, and the
 *   partition keys its `x-paginator` stamp lists
 * - the `fetchOne` and `fetchCollection` scopes from each operation's `security`
 *
 * It refuses a document whose generator contract is below {@see MINIMUM_CONTRACT}, and a
 * type the document doesn't serve with a collection read.
 */
final class RemoteTypeImporter
{
    /**
     * The oldest generator contract the importer reads. A document's stamp is the highest
     * scoped structure it uses, so an owner on a release with remote types still stamps its
     * baseline when it holds none; the floor is the baseline every such release shares. A
     * document from before remote types existed holds none, so every resource component
     * in it is one the owner serves.
     */
    public const MINIMUM_CONTRACT = 48;

    /**
     * The descriptors of `$types`, owned by `$owner`, read from the OpenAPI document
     * `$json`.
     *
     * @param list<string> $types
     *
     * @return list<RemoteTypeDescriptor>
     *
     * @throws RemoteDescriptorInvalid
     */
    public function import(string $json, array $types, string $owner): array
    {
        try {
            $document = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $objects = \json_decode($json, false, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RemoteDescriptorInvalid('The owner\'s OpenAPI document is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!\is_array($document) || !$objects instanceof \stdClass) {
            throw new RemoteDescriptorInvalid('The owner\'s OpenAPI document must be a JSON object.');
        }

        $contract = self::contract($document);
        if ($contract < self::MINIMUM_CONTRACT) {
            throw new RemoteDescriptorInvalid(\sprintf(
                'The owner\'s OpenAPI document carries generator contract %d. Importing a remote type needs contract %d or later, so upgrade the owner first.',
                $contract,
                self::MINIMUM_CONTRACT,
            ));
        }

        $schemas = self::map(self::map($document['components'] ?? null)['schemas'] ?? null);
        $components = $objects->components ?? null;
        $rawSchemas = $components instanceof \stdClass ? ($components->schemas ?? null) : null;
        $rawSchemas = $rawSchemas instanceof \stdClass ? $rawSchemas : new \stdClass();
        $operations = self::operations($document);

        $descriptors = [];
        foreach ($types as $type) {
            $descriptors[] = $this->descriptor($type, $owner, $schemas, $rawSchemas, $operations, $document, $objects);
        }

        return $descriptors;
    }

    /**
     * @param array<string, mixed>                $schemas
     * @param array<string, array<string, mixed>> $operations operationId => operation
     * @param array<mixed>                        $document
     *
     * @throws RemoteDescriptorInvalid
     */
    private function descriptor(string $type, string $owner, array $schemas, \stdClass $rawSchemas, array $operations, array $document, \stdClass $objects): RemoteTypeDescriptor
    {
        $base = ComponentNaming::base($type);
        $resource = self::map($schemas[$base . 'Resource'] ?? null);
        if ($resource === [] || isset($resource['x-remote'])) {
            throw new RemoteDescriptorInvalid(\sprintf('The owner\'s document does not describe type "%s" as a resource it serves: it has no "%sResource" component of its own.', $type, $base));
        }

        $collection = $operations['fetchCollection.' . $type] ?? null;
        if ($collection === null) {
            throw new RemoteDescriptorInvalid(\sprintf('The owner\'s document serves no collection of type "%s". A remote type is loaded through its collection, so the owner must expose it.', $type));
        }
        $one = $operations['fetchOne.' . $type] ?? null;

        $parameters = self::parameters($collection);
        $includable = [];
        foreach (self::enum($parameters['include'] ?? []) as $path) {
            $includable[\explode('.', $path)[0]] = true;
        }

        $relations = [];
        $relationships = self::map(self::map(self::map($resource['properties'] ?? null)['relationships'] ?? null)['properties'] ?? null);
        foreach ($relationships as $name => $relationship) {
            $object = self::resolve(self::map($relationship), $schemas);
            $data = self::map(self::map($object['properties'] ?? null)['data'] ?? null);
            $relatedTypes = self::identifierTypes($data, $schemas);
            $ownerServes = [];
            foreach ($relatedTypes as $relatedType) {
                $related = self::map($schemas[ComponentNaming::base($relatedType) . 'Resource'] ?? null);
                if ($related !== [] && !isset($related['x-remote'])) {
                    $ownerServes[] = $relatedType;
                }
            }
            $relations[] = new RemoteRelation((string) $name, self::isList($data, $schemas), $relatedTypes, isset($includable[(string) $name]), $ownerServes);
        }

        $listFilters = [];
        $filters = [];
        foreach ($parameters as $name => $parameter) {
            if (\preg_match('/^filter\[([^\]]+)\](\[\])?$/', $name, $match) !== 1) {
                continue;
            }
            $filters[$match[1]] = true;
            $schema = self::map($parameter['schema'] ?? null);
            if (($match[2] ?? '') === '[]' || isset($parameter['x-filter-list']) || ($schema['type'] ?? null) === 'array') {
                $listFilters[$match[1]] = true;
            }
        }

        $paginator = self::map(self::map($parameters['page']['schema'] ?? null)['x-paginator'] ?? null);

        return new RemoteTypeDescriptor(
            type: $type,
            owner: $owner,
            relations: $relations,
            components: self::closure([$base . 'Resource', $base . 'ResourceIdentifier'], $rawSchemas),
            idFilter: isset($filters['id']) ? 'id' : null,
            listFilters: \array_map(static fn(int|string $key): string => (string) $key, \array_keys($listFilters)),
            partitions: self::partitions(self::map($parameters['page']['schema'] ?? null)),
            paginator: $paginator === [] ? null : $paginator,
            fetchOneScopes: $one === null ? [] : self::scopes($one, $document),
            fetchCollectionScopes: self::scopes($collection, $document),
            fieldset: self::fieldset($collection, $type, $objects),
            collectionPath: \is_string($collection['x-path'] ?? null) ? $collection['x-path'] : null,
            resourcePath: $one !== null && \is_string($one['x-path'] ?? null) ? self::idTemplate($one['x-path'], $one) : null,
            paginatorArms: self::arms(self::map($parameters['page']['schema'] ?? null)),
            filters: \array_map(static fn(int|string $key): string => (string) $key, \array_keys($filters)),
            sorts: self::sorts($parameters['sort'] ?? []),
        );
    }

    /**
     * The generator contract the document carries; an absent stamp means contract 1.
     *
     * @param array<mixed> $document
     */
    public static function contract(array $document): int
    {
        $contract = self::map(self::map($document['info'] ?? null)['x-generator'] ?? null)['contract'] ?? 1;

        return \is_int($contract) ? $contract : 1;
    }

    /**
     * Every operation of the document keyed by its `operationId`, with its path item's
     * parameters ahead of its own.
     *
     * @param array<mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private static function operations(array $document): array
    {
        $operations = [];
        foreach (self::map($document['paths'] ?? null) as $path => $item) {
            $item = self::map($item);
            foreach (['get', 'post', 'patch', 'delete', 'put'] as $method) {
                $operation = self::map($item[$method] ?? null);
                $id = $operation['operationId'] ?? null;
                if (\is_string($id)) {
                    $operation['x-path'] = (string) $path;
                    $operation['x-path-parameters'] = $item['parameters'] ?? [];
                    $operations[$id] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * An operation's inline query parameters keyed by name. A referenced parameter is
     * left out: core references only its `relatedQuery` components, which a descriptor
     * doesn't read.
     *
     * @param array<string, mixed> $operation
     *
     * @return array<string, array<string, mixed>>
     */
    private static function parameters(array $operation): array
    {
        $parameters = [];
        foreach ([$operation['x-path-parameters'] ?? [], $operation['parameters'] ?? []] as $list) {
            foreach (\is_array($list) ? $list : [] as $parameter) {
                $parameter = self::map($parameter);
                $name = $parameter['name'] ?? null;
                if (\is_string($name)) {
                    $parameters[$name] = $parameter;
                }
            }
        }

        return $parameters;
    }

    /**
     * The `fields[<type>]` parameter's schema, kept in its JSON object form.
     *
     * @param array<string, mixed> $collection
     */
    private static function fieldset(array $collection, string $type, \stdClass $objects): ?\stdClass
    {
        $path = $collection['x-path'] ?? null;
        $paths = $objects->paths ?? null;
        if (!\is_string($path) || !$paths instanceof \stdClass) {
            return null;
        }

        $item = $paths->{$path} ?? null;
        $get = $item instanceof \stdClass ? ($item->get ?? null) : null;
        $parameters = $get instanceof \stdClass ? ($get->parameters ?? []) : [];
        foreach (\is_array($parameters) ? $parameters : [] as $parameter) {
            $schema = $parameter instanceof \stdClass ? ($parameter->schema ?? null) : null;
            if ($parameter instanceof \stdClass && ($parameter->name ?? null) === 'fields[' . $type . ']' && $schema instanceof \stdClass) {
                return $schema;
            }
        }

        return null;
    }

    /**
     * The scopes the operation's first security requirement lists, across its schemes,
     * falling back to the document's default requirement. A public operation needs none.
     *
     * @param array<string, mixed> $operation
     * @param array<mixed>         $document
     *
     * @return list<string>
     */
    private static function scopes(array $operation, array $document): array
    {
        $security = \array_key_exists('security', $operation) ? $operation['security'] : ($document['security'] ?? []);
        $first = \is_array($security) ? self::map($security[0] ?? null) : [];

        $scopes = [];
        foreach ($first as $schemeScopes) {
            foreach (\is_array($schemeScopes) ? $schemeScopes : [] as $scope) {
                if (\is_string($scope) && !\in_array($scope, $scopes, true)) {
                    $scopes[] = $scope;
                }
            }
        }

        return $scopes;
    }

    /**
     * The sort fields the `sort` parameter's enum offers, without their `-` prefix. A sort
     * family, which a pattern describes, is not recorded.
     *
     * @param array<string, mixed> $parameter
     *
     * @return list<string>
     */
    private static function sorts(array $parameter): array
    {
        $items = self::map(self::map($parameter['schema'] ?? null)['items'] ?? null);
        $values = [];
        foreach ([$items, ...(\is_array($items['anyOf'] ?? null) ? $items['anyOf'] : [])] as $branch) {
            $enum = self::map($branch)['enum'] ?? [];
            \array_push($values, ...\array_filter(\is_array($enum) ? $enum : [], \is_string(...)));
        }

        $sorts = [];
        foreach ($values as $value) {
            $field = \ltrim($value, '-');
            if ($field !== '' && !\in_array($field, $sorts, true)) {
                $sorts[] = $field;
            }
        }

        return $sorts;
    }

    /**
     * A `fetchOne` operation's path, `$path`, with its id parameter written as `{id}`.
     *
     * @param array<string, mixed> $operation
     */
    private static function idTemplate(string $path, array $operation): string
    {
        $names = [];
        foreach ([...(\is_array($operation['x-path-parameters'] ?? null) ? $operation['x-path-parameters'] : []), ...(\is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [])] as $parameter) {
            $parameter = self::map($parameter);
            if (($parameter['in'] ?? null) === 'path' && \is_string($parameter['name'] ?? null)) {
                $names[] = $parameter['name'];
            }
        }

        $name = \end($names);

        return $name === false || $name === 'id' ? $path : \str_replace('{' . $name . '}', '{id}', $path);
    }

    /**
     * Each strategy of a pagination menu by the `page[kind]` that selects it, with its own
     * `x-paginator` stamp. Empty for a single strategy.
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, array<string, mixed>>
     */
    private static function arms(array $page): array
    {
        $arms = [];
        foreach (\is_array($page['oneOf'] ?? null) ? $page['oneOf'] : [] as $branch) {
            $branch = self::map($branch);
            $kind = self::map(self::map($branch['properties'] ?? null)['kind'] ?? null)['const'] ?? null;
            $stamp = self::map($branch['x-paginator'] ?? null);
            if (\is_string($kind) && $stamp !== []) {
                $arms[$kind] = $stamp;
            }
        }

        return $arms;
    }

    /**
     * The partition keys the page parameter's `x-paginator` stamp lists under `partitions`,
     * on the stamp itself or, for a menu, on the stamp of each strategy in its `oneOf`.
     *
     * @param array<string, mixed> $page
     *
     * @return list<string>
     */
    private static function partitions(array $page): array
    {
        $stamps = [self::map($page['x-paginator'] ?? null)];
        foreach (\is_array($page['oneOf'] ?? null) ? $page['oneOf'] : [] as $branch) {
            $stamps[] = self::map(self::map($branch)['x-paginator'] ?? null);
        }

        $keys = [];
        foreach ($stamps as $stamp) {
            foreach (\is_array($stamp['partitions'] ?? null) ? $stamp['partitions'] : [] as $key) {
                if (\is_string($key) && !\in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }

    /**
     * Every component `$roots` reach through `$ref`, copied as the document holds them.
     *
     * @param list<string> $roots
     *
     * @return array<string, \stdClass>
     */
    private static function closure(array $roots, \stdClass $schemas): array
    {
        $copied = [];
        $pending = $roots;
        while ($pending !== []) {
            $name = \array_shift($pending);
            if (isset($copied[$name])) {
                continue;
            }
            $schema = $schemas->{$name} ?? null;
            if (!$schema instanceof \stdClass) {
                continue;
            }
            $copied[$name] = $schema;
            foreach (self::refs($schema) as $ref) {
                if (!isset($copied[$ref])) {
                    $pending[] = $ref;
                }
            }
        }
        \ksort($copied, \SORT_STRING);

        return $copied;
    }

    /**
     * The component names `$node` references.
     *
     * @return list<string>
     */
    private static function refs(mixed $node): array
    {
        $refs = [];
        if ($node instanceof \stdClass) {
            $node = \get_object_vars($node);
        }
        if (!\is_array($node)) {
            return [];
        }
        foreach ($node as $key => $value) {
            if ($key === '$ref' && \is_string($value) && \str_starts_with($value, '#/components/schemas/')) {
                $refs[] = \substr($value, \strlen('#/components/schemas/'));

                continue;
            }
            foreach (self::refs($value) as $ref) {
                $refs[] = $ref;
            }
        }

        return $refs;
    }

    /**
     * The `type` constants of every identifier a linkage schema reaches, in order.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schemas
     *
     * @return list<string>
     */
    private static function identifierTypes(array $data, array $schemas, int $depth = 0): array
    {
        if ($depth > 8) {
            return [];
        }

        $types = [];
        $const = self::map(self::map($data['properties'] ?? null)['type'] ?? null)['const'] ?? null;
        if (\is_string($const)) {
            $types[] = $const;
        }

        $children = [];
        $ref = $data['$ref'] ?? null;
        if (\is_string($ref) && \str_starts_with($ref, '#/components/schemas/')) {
            $children[] = self::map($schemas[\substr($ref, \strlen('#/components/schemas/'))] ?? null);
        }
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            foreach (\is_array($data[$keyword] ?? null) ? $data[$keyword] : [] as $branch) {
                $children[] = self::map($branch);
            }
        }
        if (isset($data['items'])) {
            $children[] = self::map($data['items']);
        }

        foreach ($children as $child) {
            foreach (self::identifierTypes($child, $schemas, $depth + 1) as $type) {
                if (!\in_array($type, $types, true)) {
                    $types[] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * Whether a linkage schema is a list, following one `$ref`.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schemas
     */
    private static function isList(array $data, array $schemas): bool
    {
        return self::isArrayType(self::resolve($data, $schemas));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function isArrayType(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return $type === 'array' || (\is_array($type) && \in_array('array', $type, true)) || isset($schema['items']);
    }

    /**
     * `$schema`, or the component it references.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $schemas
     *
     * @return array<string, mixed>
     */
    private static function resolve(array $schema, array $schemas): array
    {
        $ref = $schema['$ref'] ?? null;
        if (\is_string($ref) && \str_starts_with($ref, '#/components/schemas/')) {
            return self::map($schemas[\substr($ref, \strlen('#/components/schemas/'))] ?? null);
        }

        return $schema;
    }

    /**
     * The `enum` of an array parameter's items.
     *
     * @param array<string, mixed> $parameter
     *
     * @return list<string>
     */
    private static function enum(array $parameter): array
    {
        $enum = self::map(self::map(self::map($parameter['schema'] ?? null)['items'] ?? null))['enum'] ?? [];

        return \array_values(\array_filter(\is_array($enum) ? $enum : [], \is_string(...)));
    }

    /**
     * `$value` when it is a string-keyed map, `[]` otherwise.
     *
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value) || ($value !== [] && \array_is_list($value))) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
