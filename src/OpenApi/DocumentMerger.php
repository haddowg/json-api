<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * Combines the OpenAPI documents of several servers that federate into the one document of
 * the API they serve together, which clients generate from. `bin/json-api openapi:merge`
 * runs it.
 *
 * - `paths` are unioned. A path claimed by two documents, comparing templates with their
 *   parameter names ignored, or an `operationId` claimed twice, is a conflict.
 * - Each `components` section is unioned by name. Copies of one component must match once
 *   normalised (see {@see self::normalised()}). A copy stamped `x-remote` is dropped when a
 *   document holds the unstamped definition, and must match it; with only stamped copies,
 *   the first is kept and the rest must match it, stamp included. The merged document
 *   carries no `x-remote` stamp, since it would publish which server owns each type.
 * - The error catalogue is the one exception, since each server projects it from the codes
 *   it can raise. A shared `Error<status>…` shape, `ErrorDocument<status>` narrowing or
 *   error response keeps the codes every copy has, and a server's other codes stay on that
 *   server's operations, through shapes and per-operation documents of their own
 *   ({@see ErrorCatalogueMerge}). The generic `ErrorDocument` and the `JsonApi` enums are
 *   unioned. Everything else in them must match.
 * - `info` is the first document's, with `title` and `version` replaced when given, and
 *   its `x-generator` contract the highest of the inputs', an absent stamp counting as 1.
 * - `servers` is the one `$serverUrl` when given, else the documents' `servers`, which must
 *   then match.
 * - Top-level `security` stays when every document has the same; otherwise each document's
 *   is copied onto its operations that declare none, and the merged document has none.
 * - `tags` are unioned by name; two tags of one name must match.
 * - `externalDocs` is the first document's that has one. Any other top-level member must
 *   match wherever two documents have it.
 *
 * Every disagreement throws a {@see DocumentMergeConflict} naming both documents.
 *
 * The merge can't tell whether it was given every server's document, so {@see gaps()} lists
 * the types the documents use that none of them serves: a type known only from copies
 * stamped `x-remote`, and the target of a relation no document describes as a resource.
 * A `$strict` merger refuses such a merge with a {@see DocumentMergeIncomplete}.
 */
final readonly class DocumentMerger
{
    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private const JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        public ?string $title = null,
        public ?string $version = null,
        public ?string $serverUrl = null,
        public bool $strict = false,
    ) {}

    /**
     * The merged document as JSON.
     *
     * @param array<string, string> $documents each document's JSON, keyed by the name errors
     *                                         give it, such as its file
     *
     * @throws DocumentMergeFailed     a {@see DocumentMergeIncomplete} when `$strict` and
     *                                  {@see gaps()} lists any
     */
    public function merge(array $documents, bool $pretty = false): string
    {
        $decoded = self::decodeAll($documents);
        $gaps = $this->strict ? self::findGaps($decoded) : [];

        $merged = new \stdClass();
        $merged->openapi = self::agreed('openapi', $decoded);
        $merged->info = $this->info($decoded);
        foreach (self::otherMembers($decoded) as $member => $value) {
            $merged->{$member} = $value;
        }

        $servers = $this->servers($decoded);
        if ($servers !== null) {
            $merged->servers = $servers;
        }

        ErrorCatalogueMerge::apply($decoded);
        $security = self::hoistSecurity($decoded);
        $paths = self::paths($decoded);
        if (\get_object_vars($paths) !== []) {
            $merged->paths = $paths;
        }
        $merged->components = self::components($decoded);
        if ($security !== null) {
            $merged->security = $security;
        }

        $tags = self::tags($decoded);
        if ($tags !== []) {
            $merged->tags = $tags;
        }

        foreach ($decoded as $document) {
            if (isset($document->externalDocs)) {
                $merged->externalDocs = $document->externalDocs;

                break;
            }
        }

        if ($gaps !== []) {
            throw new DocumentMergeIncomplete($gaps);
        }

        return \json_encode($merged, $pretty ? self::JSON_FLAGS | \JSON_PRETTY_PRINT : self::JSON_FLAGS);
    }

    /**
     * The types `$documents` use that none of them serves, which suggests the merge is
     * missing a server's document: each type whose resource schema is present only as
     * copies stamped `x-remote`, then each relation target no document describes with a
     * resource schema.
     *
     * @param array<string, string> $documents as {@see merge()} takes them
     *
     * @return list<DocumentMergeGap>
     *
     * @throws DocumentMergeInputInvalid
     */
    public function gaps(array $documents): array
    {
        return self::findGaps(self::decodeAll($documents));
    }

    /**
     * The form two copies are compared in: JSON with every object's members sorted by name,
     * list order kept. A schema component's own top-level `example` and `examples` are left
     * out, since a server illustrates a shared component from its own types (core's
     * `LinkObject` shows a link to the server's first type); the kept copy keeps its own.
     * Descriptions, titles and every nested example are compared.
     */
    public static function normalised(string $section, mixed $component): string
    {
        if ($section === 'schemas' && $component instanceof \stdClass) {
            $component = clone $component;
            unset($component->example, $component->examples);
        }

        return self::canonical($component);
    }

    /**
     * @param array<string, string> $documents
     *
     * @return non-empty-array<string, \stdClass>
     *
     * @throws DocumentMergeInputInvalid
     */
    private static function decodeAll(array $documents): array
    {
        $decoded = [];
        foreach ($documents as $source => $json) {
            $decoded[(string) $source] = self::decode((string) $source, $json);
        }
        if ($decoded === []) {
            throw new DocumentMergeInputInvalid('Give at least one document to merge.', '');
        }

        return $decoded;
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @return list<DocumentMergeGap>
     */
    private static function findGaps(array $documents): array
    {
        $stamped = [];
        $described = [];
        $targets = [];
        foreach ($documents as $source => $document) {
            $schemas = $document->components->schemas ?? null;
            if (!$schemas instanceof \stdClass) {
                continue;
            }
            foreach (\get_object_vars($schemas) as $name => $schema) {
                $type = $schema instanceof \stdClass ? ($schema->properties->type->const ?? null) : null;
                if (!\is_string($type) || $name !== ComponentNaming::base($type) . 'Resource') {
                    continue;
                }

                $owner = $schema->{'x-remote'} ?? null;
                if (\is_string($owner) && !isset($described[$type])) {
                    $stamped[$type] ??= [$owner, []];
                    $stamped[$type][1][] = $source;
                } else {
                    unset($stamped[$type]);
                    $described[$type] = true;
                }

                $relationships = $schema->properties->relationships->properties ?? null;
                foreach ($relationships instanceof \stdClass ? \get_object_vars($relationships) : [] as $relationship) {
                    $object = self::resolve($relationship, $schemas);
                    $data = $object instanceof \stdClass ? ($object->properties->data ?? null) : null;
                    foreach (self::identifierTypes($data, $schemas) as $target) {
                        if (!\in_array($source, $targets[$target] ?? [], true)) {
                            $targets[$target][] = $source;
                        }
                    }
                }
            }
        }

        $gaps = [];
        foreach ($stamped as $type => [$owner, $sources]) {
            $gaps[] = DocumentMergeGap::ownerMissing($type, $owner, $sources);
        }
        foreach ($targets as $type => $sources) {
            if (!isset($described[$type]) && !isset($stamped[$type])) {
                $gaps[] = DocumentMergeGap::targetUndescribed($type, $sources);
            }
        }

        return $gaps;
    }

    /**
     * The `type` constants of the resource identifiers a linkage schema reaches.
     *
     * @return list<string>
     */
    private static function identifierTypes(mixed $schema, \stdClass $schemas, int $depth = 0): array
    {
        $schema = self::resolve($schema, $schemas);
        if (!$schema instanceof \stdClass || $depth > 8) {
            return [];
        }

        $type = $schema->properties->type->const ?? null;
        $types = \is_string($type) ? [$type] : [];
        $children = isset($schema->items) ? [$schema->items] : [];
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            $children = [...$children, ...(\is_array($schema->{$keyword} ?? null) ? $schema->{$keyword} : [])];
        }
        foreach ($children as $child) {
            $types = [...$types, ...self::identifierTypes($child, $schemas, $depth + 1)];
        }

        return \array_values(\array_unique($types));
    }

    /**
     * The schema component `$schema` references, or `$schema` itself when it is no
     * reference.
     */
    private static function resolve(mixed $schema, \stdClass $schemas): mixed
    {
        $ref = $schema instanceof \stdClass ? ($schema->{'$ref'} ?? null) : null;
        if (!\is_string($ref) || !\str_starts_with($ref, '#/components/schemas/')) {
            return $schema;
        }

        return $schemas->{\substr($ref, \strlen('#/components/schemas/'))} ?? null;
    }

    /**
     * @throws DocumentMergeInputInvalid
     */
    private static function decode(string $source, string $json): \stdClass
    {
        try {
            $document = \json_decode($json, false, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DocumentMergeInputInvalid(\sprintf('"%s" is not valid JSON: %s', $source, $exception->getMessage()), $source, $exception);
        }
        if (!$document instanceof \stdClass || !\is_string($document->openapi ?? null)) {
            throw new DocumentMergeInputInvalid(\sprintf('"%s" is not an OpenAPI document: it has no "openapi" version.', $source), $source);
        }

        return $document;
    }

    /**
     * The value every document holds for `$member`, which must be the same in each.
     *
     * @param non-empty-array<string, \stdClass> $documents
     */
    private static function agreed(string $member, array $documents, string $remedy = ''): mixed
    {
        $firstSource = \array_key_first($documents);
        $value = $documents[$firstSource]->{$member} ?? null;
        foreach ($documents as $source => $document) {
            if (self::canonical($document->{$member} ?? null) !== self::canonical($value)) {
                throw DocumentMergeConflict::membersDiffer($member, $firstSource, $source, $remedy);
            }
        }

        return $value;
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     */
    private function info(array $documents): \stdClass
    {
        $first = $documents[\array_key_first($documents)]->info ?? null;
        $info = $first instanceof \stdClass ? clone $first : new \stdClass();
        if ($this->title !== null) {
            $info->title = $this->title;
        }
        if ($this->version !== null) {
            $info->version = $this->version;
        }

        $stamped = false;
        $contract = 1;
        foreach ($documents as $document) {
            $own = $document->info ?? null;
            $generator = $own instanceof \stdClass ? ($own->{'x-generator'} ?? null) : null;
            if ($generator instanceof \stdClass && \is_int($generator->contract ?? null)) {
                $stamped = true;
                $contract = \max($contract, $generator->contract);
            }
        }
        if ($stamped) {
            $generator = $info->{'x-generator'} ?? null;
            $generator = $generator instanceof \stdClass ? clone $generator : new \stdClass();
            $generator->contract = $contract;
            $info->{'x-generator'} = $generator;
        }

        return $info;
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     */
    private function servers(array $documents): mixed
    {
        if ($this->serverUrl !== null) {
            return [(object) ['url' => $this->serverUrl]];
        }

        return self::agreed('servers', $documents, 'Give the merged document its one base URL instead (--server).');
    }

    /**
     * The top-level `security` when every document has the same; otherwise `null`, after
     * copying each document's onto its operations that declare none.
     *
     * @param non-empty-array<string, \stdClass> $documents
     */
    private static function hoistSecurity(array $documents): mixed
    {
        $first = $documents[\array_key_first($documents)]->security ?? null;
        $same = true;
        foreach ($documents as $document) {
            $same = $same && self::canonical($document->security ?? null) === self::canonical($first);
        }
        if ($same) {
            return $first;
        }

        foreach ($documents as $document) {
            $security = $document->security ?? null;
            if ($security === null) {
                continue;
            }
            foreach (self::operations($document) as $operation) {
                if (!\property_exists($operation, 'security')) {
                    $operation->security = $security;
                }
            }
        }

        return null;
    }

    /**
     * @return \Generator<int, \stdClass>
     */
    private static function operations(\stdClass $document): \Generator
    {
        $paths = $document->paths ?? null;
        if (!$paths instanceof \stdClass) {
            return;
        }
        foreach (\get_object_vars($paths) as $item) {
            if (!$item instanceof \stdClass) {
                continue;
            }
            foreach (self::METHODS as $method) {
                $operation = $item->{$method} ?? null;
                if ($operation instanceof \stdClass) {
                    yield $operation;
                }
            }
        }
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @throws DocumentMergeConflict
     */
    private static function paths(array $documents): \stdClass
    {
        $paths = new \stdClass();
        $claimed = [];
        $operationIds = [];
        foreach ($documents as $source => $document) {
            $own = $document->paths ?? null;
            if (!$own instanceof \stdClass) {
                continue;
            }
            foreach (\get_object_vars($own) as $path => $item) {
                $path = (string) $path;
                $template = \preg_replace('/\{[^}]*\}/', '{}', $path) ?? $path;
                if (isset($claimed[$template])) {
                    throw DocumentMergeConflict::pathClaimedTwice($path, $claimed[$template], $source);
                }
                $claimed[$template] = $source;
                $paths->{$path} = $item;
            }

            foreach (self::operations($document) as $operation) {
                $id = $operation->operationId ?? null;
                if (!\is_string($id)) {
                    continue;
                }
                if (isset($operationIds[$id])) {
                    throw DocumentMergeConflict::operationIdClaimedTwice($id, $operationIds[$id], $source);
                }
                $operationIds[$id] = $source;
            }
        }

        return $paths;
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @throws DocumentMergeConflict
     */
    private static function components(array $documents): \stdClass
    {
        /** @var array<string, array<string, non-empty-list<array{string, mixed}>>> $copies */
        $copies = [];
        foreach ($documents as $source => $document) {
            $components = $document->components ?? null;
            if (!$components instanceof \stdClass) {
                continue;
            }
            foreach (\get_object_vars($components) as $section => $members) {
                if (!$members instanceof \stdClass) {
                    continue;
                }
                foreach (\get_object_vars($members) as $name => $component) {
                    $copies[(string) $section][(string) $name][] = [$source, $component];
                }
            }
        }

        $merged = new \stdClass();
        foreach ($copies as $section => $names) {
            $members = new \stdClass();
            foreach ($names as $name => $copiesOfOne) {
                $members->{$name} = self::component($section, $name, $copiesOfOne);
            }
            $merged->{$section} = $members;
        }

        return $merged;
    }

    /**
     * The one copy of a component the merged document keeps.
     *
     * @param non-empty-list<array{string, mixed}> $copies source and component, in document order
     *
     * @throws DocumentMergeConflict
     */
    private static function component(string $section, string $name, array $copies): mixed
    {
        $owned = [];
        $remote = [];
        foreach ($copies as [$source, $component]) {
            if ($component instanceof \stdClass && \is_string($component->{'x-remote'} ?? null)) {
                $remote[] = [$source, $component];
            } else {
                $owned[] = [$source, $component];
            }
        }

        if ($owned === []) {
            [$firstSource, $kept] = $remote[0];
            foreach ($remote as [$source, $component]) {
                if (self::normalised($section, $component) !== self::normalised($section, $kept)) {
                    throw DocumentMergeConflict::componentsDiffer($section, $name, $firstSource, $source);
                }
            }

            $unstamped = clone $kept;
            unset($unstamped->{'x-remote'});

            return $unstamped;
        }

        [$ownerSource, $kept] = $owned[0];
        foreach (\array_slice($owned, 1) as [$source, $component]) {
            if (self::normalised($section, $component) === self::normalised($section, $kept)) {
                continue;
            }
            $kept = ErrorCatalogueMerge::union($section, $name, $kept, $component)
                ?? throw DocumentMergeConflict::componentsDiffer($section, $name, $ownerSource, $source);
        }

        foreach ($remote as [$source, $component]) {
            $unstamped = clone $component;
            unset($unstamped->{'x-remote'});
            if (self::normalised($section, $unstamped) !== self::normalised($section, $kept)) {
                throw DocumentMergeConflict::remoteCopyStale($section, $name, $ownerSource, $source);
            }
        }

        return $kept;
    }

    /**
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @return list<mixed>
     *
     * @throws DocumentMergeConflict
     */
    private static function tags(array $documents): array
    {
        $tags = [];
        $sources = [];
        foreach ($documents as $source => $document) {
            $own = $document->tags ?? null;
            foreach (\is_array($own) ? $own : [] as $tag) {
                $name = $tag instanceof \stdClass ? ($tag->name ?? null) : null;
                if (!\is_string($name)) {
                    continue;
                }
                if (!isset($tags[$name])) {
                    $tags[$name] = $tag;
                    $sources[$name] = $source;
                } elseif (self::canonical($tags[$name]) !== self::canonical($tag)) {
                    throw DocumentMergeConflict::membersDiffer('tags.' . $name, $sources[$name], $source);
                }
            }
        }

        return \array_values($tags);
    }

    /**
     * Every top-level member the merge has no rule of its own for, such as
     * `jsonSchemaDialect` or an extension, which must match wherever two documents have it.
     *
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @return array<string, mixed>
     *
     * @throws DocumentMergeConflict
     */
    private static function otherMembers(array $documents): array
    {
        $ruled = ['openapi', 'info', 'servers', 'paths', 'components', 'security', 'tags', 'externalDocs'];
        $members = [];
        $sources = [];
        foreach ($documents as $source => $document) {
            foreach (\get_object_vars($document) as $member => $value) {
                $member = (string) $member;
                if (\in_array($member, $ruled, true)) {
                    continue;
                }
                if (!\array_key_exists($member, $members)) {
                    $members[$member] = $value;
                    $sources[$member] = $source;
                } elseif (self::canonical($members[$member]) !== self::canonical($value)) {
                    throw DocumentMergeConflict::membersDiffer($member, $sources[$member], $source);
                }
            }
        }

        return $members;
    }

    private static function canonical(mixed $value): string
    {
        return \json_encode(self::sorted($value), self::JSON_FLAGS);
    }

    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $members = \get_object_vars($value);
            \ksort($members, \SORT_STRING);
            $sorted = new \stdClass();
            foreach ($members as $name => $member) {
                $sorted->{(string) $name} = self::sorted($member);
            }

            return $sorted;
        }
        if (\is_array($value)) {
            return \array_map(self::sorted(...), $value);
        }

        return $value;
    }
}
