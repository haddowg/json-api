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
 *   the first is kept and the rest must match it, stamp included.
 * - The error catalogue is the one exception: each server projects `ErrorDocument`, its
 *   `ErrorDocument<status>` narrowings, the `Error<status>…` shapes and `JsonApi` from what
 *   it can raise and advertise, so their branches and enums are unioned, and a shared error
 *   response referencing the generic `ErrorDocument` gives way to one referencing the
 *   status's narrowing. Everything else in them must match.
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
 */
final readonly class DocumentMerger
{
    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private const JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;

    private const GENERIC_ERROR_DOCUMENT = '"#/components/schemas/ErrorDocument"';

    public function __construct(
        public ?string $title = null,
        public ?string $version = null,
        public ?string $serverUrl = null,
    ) {}

    /**
     * The merged document as JSON.
     *
     * @param array<string, string> $documents each document's JSON, keyed by the name errors
     *                                         give it, such as its file
     *
     * @throws DocumentMergeFailed
     */
    public function merge(array $documents, bool $pretty = false): string
    {
        if ($documents === []) {
            throw new DocumentMergeInputInvalid('Give at least one document to merge.', '');
        }

        $decoded = [];
        foreach ($documents as $source => $json) {
            $decoded[(string) $source] = self::decode((string) $source, $json);
        }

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

        return \json_encode($merged, $pretty ? self::JSON_FLAGS | \JSON_PRETTY_PRINT : self::JSON_FLAGS);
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

            return $kept;
        }

        [$ownerSource, $kept] = $owned[0];
        foreach (\array_slice($owned, 1) as [$source, $component]) {
            if (self::normalised($section, $component) === self::normalised($section, $kept)) {
                continue;
            }
            $kept = self::catalogueUnion($section, $name, $kept, $component)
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
     * Two servers' copies of an error catalogue component merged, or `null` when they
     * differ in more than the catalogue.
     */
    private static function catalogueUnion(string $section, string $name, mixed $kept, mixed $other): mixed
    {
        if ($section === 'responses') {
            return self::narrowestErrorResponse($kept, $other);
        }
        if ($section !== 'schemas') {
            return null;
        }

        return match (true) {
            \preg_match('/^ErrorDocument(\d{3})?$/', $name) === 1 => self::unionLists($kept, $other, [['properties', 'errors', 'items', 'anyOf']], false),
            \preg_match('/^Error\d{3}/', $name) === 1 => self::unionLists($kept, $other, [['allOf', 1, 'properties', 'code', 'anyOf']], false),
            $name === 'JsonApi' => self::unionLists($kept, $other, [['properties', 'ext', 'items', 'enum'], ['properties', 'profile', 'items', 'enum']], true),
            default => null,
        };
    }

    /**
     * Of two copies of an error response that differ only in referencing the generic
     * `ErrorDocument` or the status's narrowing, the one with the narrowing. The narrowing
     * leads with the generic `Error`, so it still describes the other server's errors.
     */
    private static function narrowestErrorResponse(mixed $kept, mixed $other): mixed
    {
        $generic = static fn(string $json): string => \preg_replace('~"#/components/schemas/ErrorDocument\d{3}"~', self::GENERIC_ERROR_DOCUMENT, $json) ?? $json;
        $keptJson = self::canonical($kept);
        $otherJson = self::canonical($other);
        if ($generic($keptJson) !== $generic($otherJson)) {
            return null;
        }

        $keptIsGeneric = \str_contains($keptJson, self::GENERIC_ERROR_DOCUMENT);
        if ($keptIsGeneric === \str_contains($otherJson, self::GENERIC_ERROR_DOCUMENT)) {
            return null;
        }

        return $keptIsGeneric ? $other : $kept;
    }

    /**
     * `$kept` with the list at each of `$paths` widened by `$other`'s, or `null` when the
     * two differ anywhere else. With `$absentIsOpen`, a list one copy lacks (an enum that
     * doesn't restrict) leaves the merged copy without it.
     *
     * @param list<list<string|int>> $paths
     */
    private static function unionLists(mixed $kept, mixed $other, array $paths, bool $absentIsOpen): mixed
    {
        $keptRest = $kept;
        $otherRest = $other;
        $lists = [];
        foreach ($paths as $path) {
            [$keptRest, $keptList] = self::take($keptRest, $path);
            [$otherRest, $otherList] = self::take($otherRest, $path);
            $lists[] = [$keptList, $otherList];
        }
        if (self::normalised('schemas', $keptRest) !== self::normalised('schemas', $otherRest)) {
            return null;
        }

        $merged = $kept;
        foreach ($lists as $index => [$keptList, $otherList]) {
            if ($keptList === null || $otherList === null) {
                if (!$absentIsOpen) {
                    return null;
                }
                $merged = self::put($merged, $paths[$index], null);

                continue;
            }

            $seen = \array_map(self::canonical(...), $keptList);
            foreach ($otherList as $item) {
                if (!\in_array(self::canonical($item), $seen, true)) {
                    $keptList[] = $item;
                    $seen[] = self::canonical($item);
                }
            }
            $merged = self::put($merged, $paths[$index], $keptList);
        }

        return $merged;
    }

    /**
     * `$value` without the list at `$path`, and that list, or `null` when there is none.
     *
     * @param list<string|int> $path
     *
     * @return array{mixed, list<mixed>|null}
     */
    private static function take(mixed $value, array $path): array
    {
        $key = $path[0];
        $child = self::child($value, $key);
        if (\count($path) > 1) {
            [$rest, $list] = self::take($child, \array_slice($path, 1));

            return $list === null ? [$value, null] : [self::put($value, [$key], $rest), $list];
        }

        if (!\is_array($child) || !\array_is_list($child)) {
            return [$value, null];
        }

        return [self::put($value, [$key], null), $child];
    }

    private static function child(mixed $value, string|int $key): mixed
    {
        if ($value instanceof \stdClass && \is_string($key)) {
            return $value->{$key} ?? null;
        }
        if (\is_array($value)) {
            return $value[$key] ?? null;
        }

        return null;
    }

    /**
     * A copy of `$value` with the member at `$path` set to `$replacement`, or removed when
     * it is `null`. Only the containers along the path are copied.
     *
     * @param list<string|int> $path
     */
    private static function put(mixed $value, array $path, mixed $replacement): mixed
    {
        $key = $path[0];
        if (\count($path) > 1) {
            $replacement = self::put(self::child($value, $key), \array_slice($path, 1), $replacement);
        }

        if ($value instanceof \stdClass && \is_string($key)) {
            $copy = clone $value;
            if ($replacement === null) {
                unset($copy->{$key});
            } else {
                $copy->{$key} = $replacement;
            }

            return $copy;
        }
        if (\is_array($value)) {
            if ($replacement === null) {
                unset($value[$key]);
            } else {
                $value[$key] = $replacement;
            }
        }

        return $value;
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
