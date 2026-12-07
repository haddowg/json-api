<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\Exception\ErrorSourceShape;
use haddowg\JsonApi\OpenApi\Metadata\OperationKind;

/**
 * Merges the error catalogues of the documents {@see DocumentMerger} combines, so each
 * operation of the merged document advertises the codes its own server raises and no other.
 *
 * It runs on the decoded documents before their components are merged, and rewrites them
 * until every copy of a shared shape, `ErrorDocument<status>` narrowing and error response
 * matches:
 *
 * - A shape whose copies differ keeps the codes every copy has. A server whose copy has more
 *   gets a shape of its own for them, named as the projector names a scoped shape
 *   ({@see ErrorCatalogProjector::shapeName()}), and its error documents reference both. A
 *   shape no code is common to is left out.
 * - A narrowing whose copies differ keeps the branches every copy has.
 * - An error response keeps the narrowing when every copy references it, else the generic
 *   `ErrorDocument`, and keeps the examples of the codes it still offers.
 * - An operation answering through a shared response or narrowing that lost codes of its
 *   server answers inline with an error document of its own, named as the projector names
 *   one ({@see ErrorResponseProjector::operationDocument()}).
 *
 * The generic `ErrorDocument` and `JsonApi` are unioned instead ({@see union()}).
 *
 * @internal
 */
final class ErrorCatalogueMerge
{
    private const SCHEMA_REF = '#/components/schemas/';

    private const RESPONSE_REF = '#/components/responses/';

    private const GENERIC = 'ErrorDocument';

    private const SHAPE = '/^Error(\d{3})/';

    private const NARROWING = '/^ErrorDocument\d{3}$/';

    private const CODES = ['allOf', 1, 'properties', 'code', 'anyOf'];

    private const BRANCHES = ['properties', 'errors', 'items', 'anyOf'];

    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /**
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @throws DocumentMergeConflict
     */
    public static function apply(array $documents): void
    {
        $knownCodes = self::knownCodes($documents);
        $ownResponses = [];
        foreach ($documents as $source => $document) {
            foreach (self::members($document, 'responses') as $name => $response) {
                if ($response instanceof \stdClass && self::errorDocumentOf($response) !== null) {
                    $ownResponses[$source][$name] = self::copyObject($response);
                }
            }
        }

        self::splitShapes($documents);

        $ownNarrowings = [];
        foreach ($documents as $source => $document) {
            foreach (self::members($document, 'schemas') as $name => $schema) {
                if (\preg_match(self::NARROWING, $name) === 1) {
                    $ownNarrowings[$source][$name] = self::copy($schema);
                }
            }
        }

        self::intersectNarrowings($documents);
        self::mergeResponses($documents, $knownCodes);
        self::splitOperations($documents, $ownResponses, $ownNarrowings);
    }

    /**
     * Two copies of the generic `ErrorDocument` or of `JsonApi` merged, or `null` when they
     * differ in more than the lists the merge unions: the document's branches, and the
     * `ext` and `profile` enums.
     */
    public static function union(string $section, string $name, mixed $kept, mixed $other): mixed
    {
        if ($section !== 'schemas') {
            return null;
        }

        return match ($name) {
            self::GENERIC => self::unionLists($kept, $other, [self::BRANCHES], false),
            'JsonApi' => self::unionLists($kept, $other, [['properties', 'ext', 'items', 'enum'], ['properties', 'profile', 'items', 'enum']], true),
            default => null,
        };
    }

    /**
     * Splits each shape whose copies differ into the codes every copy has, under its own
     * name, and each server's other codes, under a name of their own, and points that
     * server's error documents at both.
     *
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @throws DocumentMergeConflict
     */
    private static function splitShapes(array $documents): void
    {
        /** @var array<string, non-empty-list<array{string, \stdClass}>> $copies */
        $copies = [];
        foreach ($documents as $source => $document) {
            foreach (self::members($document, 'schemas') as $name => $schema) {
                if (\preg_match(self::SHAPE, $name) === 1 && $schema instanceof \stdClass && !isset($schema->{'x-remote'})) {
                    $copies[$name][] = [$source, $schema];
                }
            }
        }

        $kept = [];
        /** @var array<string, array<string, list<string>>> $replacements */
        $replacements = [];
        /** @var array<string, array{string, \stdClass}> $extras */
        $extras = [];
        foreach ($copies as $name => $copiesOfOne) {
            [$firstSource, $first] = $copiesOfOne[0];
            $same = true;
            foreach ($copiesOfOne as [, $copy]) {
                $same = $same && self::canonical($copy) === self::canonical($first);
            }
            if ($same) {
                continue;
            }

            $lists = [];
            $firstRest = self::canonical(self::put($first, self::CODES, null));
            foreach ($copiesOfOne as [$source, $copy]) {
                $list = self::at($copy, self::CODES);
                if (!\is_array($list) || self::canonical(self::put($copy, self::CODES, null)) !== $firstRest) {
                    throw DocumentMergeConflict::componentsDiffer('schemas', $name, $firstSource, $source);
                }
                $lists[$source] = \array_values($list);
            }

            $common = self::intersection(\array_values($lists));
            $kept[$name] = $common === [] ? null : self::put($first, self::CODES, $common);

            foreach ($copiesOfOne as [$source, $copy]) {
                $own = self::without($lists[$source], $common);
                $replacements[$source][$name] = $common === [] ? [] : [$name];
                if ($own === []) {
                    continue;
                }

                $firstCode = self::at($own[0], ['const']);
                $sourceMember = self::at($copy, ['allOf', 1, 'properties', 'source', 'required', 0]);
                $extraName = ErrorCatalogProjector::shapeName(
                    (int) \substr($name, \strlen('Error'), 3),
                    \is_string($sourceMember) ? ErrorSourceShape::tryFrom($sourceMember) : null,
                    \is_string($firstCode) ? $firstCode : 'Own',
                );
                $title = self::at($own[0], ['title']);
                $extra = self::put($copy, self::CODES, $own);
                if (\is_string($title)) {
                    $extra = self::put($extra, ['title'], $title);
                }
                \assert($extra instanceof \stdClass);

                if (isset($extras[$extraName]) && self::canonical($extras[$extraName][1]) !== self::canonical($extra)) {
                    throw DocumentMergeConflict::ownCodesClash($extraName, $extras[$extraName][0], $source);
                }
                $extras[$extraName] ??= [$source, $extra];
                $replacements[$source][$name][] = $extraName;
            }
        }

        foreach ($extras as $extraName => [$source]) {
            if (\array_key_exists($extraName, $kept)) {
                throw DocumentMergeConflict::ownCodesClash($extraName, $copies[$extraName][0][0], $source);
            }
        }

        foreach ($documents as $source => $document) {
            $schemas = self::section($document, 'schemas');
            foreach ($kept as $name => $merged) {
                if (!isset($schemas->{$name})) {
                    continue;
                }
                if ($merged === null) {
                    unset($schemas->{$name});
                } else {
                    $schemas->{$name} = self::copy($merged);
                }
            }
            foreach ($replacements[$source] ?? [] as $names) {
                foreach (\array_intersect($names, \array_keys($extras)) as $extraName) {
                    $extra = $extras[$extraName][1];
                    if (isset($schemas->{$extraName}) && self::canonical($schemas->{$extraName}) !== self::canonical($extra)) {
                        throw DocumentMergeConflict::ownCodesClash($extraName, $source, $extras[$extraName][0]);
                    }
                    $schemas->{$extraName} = self::copy($extra);
                }
            }

            $replace = $replacements[$source] ?? [];
            if ($replace === []) {
                continue;
            }
            foreach (\get_object_vars($schemas) as $name => $schema) {
                $branches = self::at($schema, self::BRANCHES);
                if (!\is_array($branches)) {
                    continue;
                }
                $rewritten = [];
                foreach ($branches as $branch) {
                    $shape = self::schemaName($branch);
                    foreach ($shape !== null && isset($replace[$shape]) ? $replace[$shape] : [null] as $replacement) {
                        $item = $replacement === null ? $branch : (object) ['$ref' => self::SCHEMA_REF . $replacement];
                        if (!\in_array(self::canonical($item), \array_map(self::canonical(...), $rewritten), true)) {
                            $rewritten[] = $item;
                        }
                    }
                }
                $schemas->{$name} = self::put($schema, self::BRANCHES, $rewritten);
            }
        }
    }

    /**
     * Narrows each `ErrorDocument<status>` whose copies differ to the branches every copy has.
     *
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @throws DocumentMergeConflict
     */
    private static function intersectNarrowings(array $documents): void
    {
        $copies = [];
        foreach ($documents as $source => $document) {
            foreach (self::members($document, 'schemas') as $name => $schema) {
                if (\preg_match(self::NARROWING, $name) === 1) {
                    $copies[$name][] = [$source, $schema];
                }
            }
        }

        foreach ($copies as $name => $copiesOfOne) {
            [$firstSource, $first] = $copiesOfOne[0];
            $firstRest = self::canonical(self::put($first, self::BRANCHES, null));
            $lists = [];
            foreach ($copiesOfOne as [$source, $copy]) {
                $list = self::at($copy, self::BRANCHES);
                if (!\is_array($list) || self::canonical(self::put($copy, self::BRANCHES, null)) !== $firstRest) {
                    throw DocumentMergeConflict::componentsDiffer('schemas', $name, $firstSource, $source);
                }
                $lists[] = \array_values($list);
            }

            $merged = self::put($first, self::BRANCHES, self::intersection($lists));
            foreach ($documents as $document) {
                $schemas = self::section($document, 'schemas');
                if (isset($schemas->{$name})) {
                    $schemas->{$name} = self::copy($merged);
                }
            }
        }
    }

    /**
     * Gives each shared error response one form: the narrowing when every copy references
     * it, else the generic `ErrorDocument`, with the examples of the codes it still offers.
     *
     * @param non-empty-array<string, \stdClass> $documents
     * @param array<string, true>                $knownCodes
     *
     * @throws DocumentMergeConflict
     */
    private static function mergeResponses(array $documents, array $knownCodes): void
    {
        $copies = [];
        foreach ($documents as $source => $document) {
            foreach (self::members($document, 'responses') as $name => $response) {
                if ($response instanceof \stdClass && self::errorDocumentOf($response) !== null) {
                    $copies[$name][] = [$source, $response];
                }
            }
        }

        foreach ($copies as $name => $copiesOfOne) {
            [$firstSource, $first] = $copiesOfOne[0];
            $firstRest = self::canonical(self::bare($first));
            $documentNames = [];
            $examples = new \stdClass();
            foreach ($copiesOfOne as [$source, $copy]) {
                if (self::canonical(self::bare($copy)) !== $firstRest) {
                    throw DocumentMergeConflict::componentsDiffer('responses', $name, $firstSource, $source);
                }
                $documentNames[(string) self::errorDocumentOf($copy)] = $source;
                foreach (self::contents($copy) as $media) {
                    $own = $media->examples ?? null;
                    foreach ($own instanceof \stdClass ? \get_object_vars($own) : [] as $key => $example) {
                        $examples->{$key} ??= $example;
                    }
                }
            }

            $narrowings = \array_filter(\array_keys($documentNames), static fn(string $document): bool => $document !== self::GENERIC);
            if (\count($narrowings) > 1) {
                throw DocumentMergeConflict::componentsDiffer('responses', $name, $firstSource, $documentNames[$narrowings[\array_key_last($narrowings)]]);
            }
            $document = \count($documentNames) === 1 && $narrowings !== [] ? \reset($narrowings) : self::GENERIC;
            $offered = $document === self::GENERIC ? [] : self::codes($documents, self::branchesOf($documents, $document));

            $merged = self::copyObject($first);
            foreach (self::contents($merged) as $media) {
                $media->schema = (object) ['$ref' => self::SCHEMA_REF . $document];
                $kept = new \stdClass();
                foreach (\get_object_vars($examples) as $key => $example) {
                    if (!isset($knownCodes[$key]) || isset($offered[$key])) {
                        $kept->{$key} = $example;
                    }
                }
                if (\get_object_vars($kept) === []) {
                    unset($media->examples);
                } else {
                    $media->examples = $kept;
                }
            }

            foreach ($documents as $each) {
                $responses = self::section($each, 'responses');
                if (isset($responses->{$name})) {
                    $responses->{$name} = self::copy($merged);
                }
            }
        }
    }

    /**
     * Points each operation whose shared error response or narrowing lost codes of its
     * server at an error document of its own, offering exactly what its server's did.
     *
     * @param non-empty-array<string, \stdClass>         $documents
     * @param array<string, array<string, \stdClass>>    $ownResponses  each server's error responses before the merge
     * @param array<string, array<string, mixed>>        $ownNarrowings each server's narrowings, its shapes split, before they were intersected
     *
     * @throws DocumentMergeConflict
     */
    private static function splitOperations(array $documents, array $ownResponses, array $ownNarrowings): void
    {
        $claimed = [];
        foreach ($documents as $source => $document) {
            foreach (\array_keys(self::members($document, 'schemas')) as $name) {
                $claimed[$name] ??= [$source, null];
            }
        }

        foreach ($documents as $source => $document) {
            foreach (self::operations($document) as [$path, $method, $operation]) {
                $responses = $operation->responses ?? null;
                if (!$responses instanceof \stdClass) {
                    continue;
                }
                foreach (\get_object_vars($responses) as $status => $response) {
                    $status = (string) $status;
                    if (\preg_match('/^[45]\d\d$/', $status) !== 1 || !$response instanceof \stdClass) {
                        continue;
                    }

                    $ref = $response->{'$ref'} ?? null;
                    if (\is_string($ref)) {
                        $own = \str_starts_with($ref, self::RESPONSE_REF) ? ($ownResponses[$source][\substr($ref, \strlen(self::RESPONSE_REF))] ?? null) : null;
                        $shared = $own === null ? null : (self::section($document, 'responses')->{\substr($ref, \strlen(self::RESPONSE_REF))} ?? null);
                        if ($own === null || !$shared instanceof \stdClass) {
                            continue;
                        }
                        $inline = self::copyObject($own);
                        $inline->description = \is_string($response->description ?? null) ? $response->description : ($own->description ?? '');
                    } else {
                        $own = $response;
                        $shared = $response;
                        $inline = $response;
                    }

                    $ownDocument = self::errorDocumentOf($own);
                    if ($ownDocument === null || \preg_match(self::NARROWING, $ownDocument) !== 1) {
                        continue;
                    }
                    $ownBranches = self::at($ownNarrowings[$source][$ownDocument] ?? null, self::BRANCHES);
                    $ownBranches = \is_array($ownBranches) ? \array_values($ownBranches) : [];
                    $mergedDocument = (string) self::errorDocumentOf($shared);
                    $mergedBranches = $mergedDocument === self::GENERIC ? [] : self::branchesOf($documents, $mergedDocument);
                    if (self::shapeSet($ownBranches) === self::shapeSet($mergedBranches)) {
                        continue;
                    }

                    $operationId = \is_string($operation->operationId ?? null) ? $operation->operationId : \strtoupper($method) . ' ' . $path;
                    $name = self::operationName($operation, $method, $path) . $status;
                    if (isset($claimed[$name])) {
                        throw DocumentMergeConflict::operationDocumentClaimed($name, $operationId, $claimed[$name][1], $claimed[$name][0], $source);
                    }
                    $claimed[$name] = [$source, $operationId];

                    $schema = self::copy($ownNarrowings[$source][$ownDocument]);
                    $schema = self::put($schema, ['properties', 'errors', 'items', 'description'], null);
                    self::section($document, 'schemas')->{$name} = self::put($schema, self::BRANCHES, $ownBranches);
                    foreach (self::contents($inline) as $media) {
                        $media->schema = (object) ['$ref' => self::SCHEMA_REF . $name];
                    }
                    $responses->{$status} = $inline;
                }
            }
        }
    }

    /**
     * What an operation's own components start with, as the projector names them
     * ({@see ComponentNaming::operation()}): read off an error document of its own when it
     * has one, else from its `operationId`, which the projector builds from the same type,
     * relation, action and kind. An `operationId` of another form is turned into PascalCase,
     * and an operation without one is named from its method and path.
     */
    private static function operationName(\stdClass $operation, string $method, string $path): string
    {
        foreach (\get_object_vars($operation->responses ?? new \stdClass()) as $status => $response) {
            $document = $response instanceof \stdClass && !isset($response->{'$ref'}) ? self::schemaName(self::firstContent($response)->schema ?? null) : null;
            if ($document !== null && \preg_match('/^(?!ErrorDocument)(.+)' . \preg_quote((string) $status, '/') . '$/', $document, $match) === 1 && \preg_match('/^[45]\d\d$/', (string) $status) === 1) {
                return $match[1];
            }
        }

        $id = $operation->operationId ?? null;
        if (!\is_string($id)) {
            return ComponentNaming::base($path) . ComponentNaming::base(\strtolower($method));
        }
        if ($id === 'atomic.operations') {
            return 'AtomicOperations';
        }
        if (\preg_match('/^action\.([^.]+)\.([^.]+)(?:\.([a-z]+))?$/', $id, $match) === 1) {
            return ComponentNaming::base($match[1]) . ComponentNaming::base($match[2]) . 'Action' . (isset($match[3]) ? ComponentNaming::base($match[3]) : '');
        }
        if (\preg_match('/^([A-Za-z]+)\.([^.]+)(?:\.([^.]+))?$/', $id, $match) === 1) {
            $kind = OperationKind::tryFrom($match[1]);
            if ($kind !== null && $kind !== OperationKind::Action && $kind !== OperationKind::Atomic) {
                return ComponentNaming::base($match[2]) . (isset($match[3]) ? ComponentNaming::base($match[3]) : '') . \ucfirst($kind->value);
            }
        }

        return ComponentNaming::base($id);
    }

    /**
     * Every code a shape in any document offers, before the merge.
     *
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @return array<string, true>
     */
    private static function knownCodes(array $documents): array
    {
        $codes = [];
        foreach ($documents as $document) {
            foreach (self::members($document, 'schemas') as $name => $schema) {
                if (\preg_match(self::SHAPE, $name) !== 1) {
                    continue;
                }
                $branches = self::at($schema, self::CODES);
                foreach (\is_array($branches) ? $branches : [] as $branch) {
                    $code = self::at($branch, ['const']);
                    if (\is_string($code)) {
                        $codes[$code] = true;
                    }
                }
            }
        }

        return $codes;
    }

    /**
     * The codes the shapes `$branches` references offer, read from whichever document holds
     * each shape.
     *
     * @param non-empty-array<string, \stdClass> $documents
     * @param list<mixed>                        $branches
     *
     * @return array<string, true>
     */
    private static function codes(array $documents, array $branches): array
    {
        $codes = [];
        foreach ($branches as $branch) {
            $shape = self::schemaName($branch);
            foreach ($documents as $document) {
                $codeBranches = $shape === null ? null : self::at(self::section($document, 'schemas')->{$shape} ?? null, self::CODES);
                if (!\is_array($codeBranches)) {
                    continue;
                }
                foreach ($codeBranches as $codeBranch) {
                    $code = self::at($codeBranch, ['const']);
                    if (\is_string($code)) {
                        $codes[$code] = true;
                    }
                }

                break;
            }
        }

        return $codes;
    }

    /**
     * The branches of the merged error document `$name`.
     *
     * @param non-empty-array<string, \stdClass> $documents
     *
     * @return list<mixed>
     */
    private static function branchesOf(array $documents, string $name): array
    {
        foreach ($documents as $document) {
            $branches = self::at(self::section($document, 'schemas')->{$name} ?? null, self::BRANCHES);
            if (\is_array($branches)) {
                return \array_values($branches);
            }
        }

        return [];
    }

    /**
     * The shapes a list of branches references, other than the generic `Error`, sorted.
     *
     * @param list<mixed> $branches
     *
     * @return list<string>
     */
    private static function shapeSet(array $branches): array
    {
        $shapes = \array_values(\array_filter(\array_map(self::schemaName(...), $branches), static fn(?string $name): bool => $name !== null && $name !== 'Error'));
        \sort($shapes);

        return \array_values(\array_unique($shapes));
    }

    /**
     * The items of the first list found in every other, in the first list's order.
     *
     * @param non-empty-list<list<mixed>> $lists
     *
     * @return list<mixed>
     */
    private static function intersection(array $lists): array
    {
        $common = [];
        foreach ($lists[0] as $item) {
            $key = self::canonical($item);
            foreach (\array_slice($lists, 1) as $list) {
                if (!\in_array($key, \array_map(self::canonical(...), $list), true)) {
                    continue 2;
                }
            }
            $common[] = $item;
        }

        return $common;
    }

    /**
     * @param list<mixed> $list
     * @param list<mixed> $remove
     *
     * @return list<mixed>
     */
    private static function without(array $list, array $remove): array
    {
        $removed = \array_map(self::canonical(...), $remove);

        return \array_values(\array_filter($list, static fn(mixed $item): bool => !\in_array(self::canonical($item), $removed, true)));
    }

    /**
     * The error document a response's content references, `ErrorDocument` or a narrowing
     * of it, or for an inline response any schema component; `null` when it references none
     * of these.
     */
    private static function errorDocumentOf(mixed $response): ?string
    {
        if (!$response instanceof \stdClass) {
            return null;
        }
        $name = self::schemaName(self::firstContent($response)->schema ?? null);

        return $name !== null && ($name === self::GENERIC || \preg_match(self::NARROWING, $name) === 1) ? $name : null;
    }

    private static function firstContent(\stdClass $response): ?\stdClass
    {
        foreach (self::contents($response) as $media) {
            return $media;
        }

        return null;
    }

    /**
     * Each media type of a response that has a schema.
     *
     * @return list<\stdClass>
     */
    private static function contents(\stdClass $response): array
    {
        $content = $response->content ?? null;
        if (!$content instanceof \stdClass) {
            return [];
        }

        return \array_values(\array_filter(\get_object_vars($content), static fn(mixed $media): bool => $media instanceof \stdClass && isset($media->schema)));
    }

    /**
     * A response without its schemas and examples: what two copies of a shared error
     * response must agree on.
     */
    private static function bare(\stdClass $response): \stdClass
    {
        $bare = self::copyObject($response);
        foreach (self::contents($bare) as $media) {
            unset($media->schema, $media->examples);
        }

        return $bare;
    }

    private static function schemaName(mixed $reference): ?string
    {
        $ref = $reference instanceof \stdClass ? ($reference->{'$ref'} ?? null) : null;

        return \is_string($ref) && \str_starts_with($ref, self::SCHEMA_REF) ? \substr($ref, \strlen(self::SCHEMA_REF)) : null;
    }

    /**
     * @return \Generator<int, array{string, string, \stdClass}> path, method and operation
     */
    private static function operations(\stdClass $document): \Generator
    {
        $paths = $document->paths ?? null;
        if (!$paths instanceof \stdClass) {
            return;
        }
        foreach (\get_object_vars($paths) as $path => $item) {
            if (!$item instanceof \stdClass) {
                continue;
            }
            foreach (self::METHODS as $method) {
                $operation = $item->{$method} ?? null;
                if ($operation instanceof \stdClass) {
                    yield [(string) $path, $method, $operation];
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function members(\stdClass $document, string $section): array
    {
        $components = $document->components ?? null;
        $members = $components instanceof \stdClass ? ($components->{$section} ?? null) : null;
        if (!$members instanceof \stdClass) {
            return [];
        }

        $byName = [];
        foreach (\get_object_vars($members) as $name => $member) {
            $byName[(string) $name] = $member;
        }

        return $byName;
    }

    /**
     * A document's `components.<section>`, created when it has none.
     */
    private static function section(\stdClass $document, string $section): \stdClass
    {
        if (!($document->components ?? null) instanceof \stdClass) {
            $document->components = new \stdClass();
        }
        if (!($document->components->{$section} ?? null) instanceof \stdClass) {
            $document->components->{$section} = new \stdClass();
        }

        return $document->components->{$section};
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
            $lists[] = [self::at($keptRest, $path), self::at($otherRest, $path)];
            $keptRest = self::put($keptRest, $path, null);
            $otherRest = self::put($otherRest, $path, null);
        }
        if (self::canonical($keptRest) !== self::canonical($otherRest)) {
            return null;
        }

        $merged = $kept;
        foreach ($lists as $index => [$keptList, $otherList]) {
            if (!\is_array($keptList) || !\is_array($otherList)) {
                if (!$absentIsOpen) {
                    return null;
                }
                $merged = self::put($merged, $paths[$index], null);

                continue;
            }

            $keptList = \array_values($keptList);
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
     * The member of `$value` at `$path`, or `null` when there is none.
     *
     * @param list<string|int> $path
     */
    private static function at(mixed $value, array $path): mixed
    {
        foreach ($path as $key) {
            $value = match (true) {
                $value instanceof \stdClass && \is_string($key) => $value->{$key} ?? null,
                \is_array($value) => $value[$key] ?? null,
                default => null,
            };
        }

        return $value;
    }

    /**
     * A copy of `$value` with the member at `$path` set to `$replacement`, or removed when
     * it is `null`. Only the containers along the path are copied, and a path that doesn't
     * exist leaves `$value` as it is.
     *
     * @param list<string|int> $path
     */
    private static function put(mixed $value, array $path, mixed $replacement): mixed
    {
        $key = $path[0];
        if (\count($path) > 1) {
            $child = self::at($value, [$key]);
            if ($child === null) {
                return $value;
            }
            $replacement = self::put($child, \array_slice($path, 1), $replacement);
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

    private static function copy(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \stdClass => self::copyObject($value),
            \is_array($value) => \array_map(self::copy(...), $value),
            default => $value,
        };
    }

    private static function copyObject(\stdClass $value): \stdClass
    {
        $copy = new \stdClass();
        foreach (\get_object_vars($value) as $name => $member) {
            $copy->{$name} = self::copy($member);
        }

        return $copy;
    }

    private static function canonical(mixed $value): string
    {
        return DocumentMerger::normalised('', $value);
    }
}
