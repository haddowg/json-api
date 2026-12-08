<?php

declare(strict_types=1);

/*
 * Fails a pull request that changes the projector's emitted structure without moving
 * `OpenApi\GeneratorContract::CONTRACT` past the value the last release shipped.
 *
 * The contract is **release-scoped**, like the package version: it names the document
 * shape a release emits, so it moves at most once per release cycle. That makes the last
 * release tag the comparison point, never the pull request's base. Unreleased commits
 * accumulate; the first one in a cycle to change the structure moves the contract, and
 * every later one leaves it exactly where that first one put it. Comparing against the
 * base instead bumps once per pull request, which is how a single unreleased cycle once
 * reached contract 5 for a document no consumer had seen more than once.
 *
 * Structure comes from the witness bin/export-contract-witness.php writes from the working
 * tree, compared against the one the last release published as `@haddowg/json-api-witness`.
 * The released witness is read from `--released <dir>` when CI has unpacked that package
 * there, and otherwise from the tag itself, where releases from before the package committed
 * it. The contract number comes from the constant itself, read at the tag and in the
 * working tree.
 *
 * Prose is not structure, and neither are example values. `description` and `summary`
 * string values and every `example` value are stripped before the comparison, so rewording
 * a generated sentence or improving a sample costs no bump: a generator is never too old
 * for a changed one. Whether a media type carries an example at all is structure, though,
 * because a generator reads an operation's request and response examples: a media type's
 * `example` is kept as `true`, and its named `examples` as their names, so one appearing or
 * disappearing still counts. A schema's `examples` list is kept as `true` the same way. Everything else counts: a member added, renamed or removed,
 * a rewired $ref, a changed const/enum/required set, a new status code, a new vendor
 * extension. Inside a map keyed by names rather than keywords (a schema's `properties`, a
 * discriminator `mapping`, `paths`, the `components` sections) a name is never mistaken
 * for a keyword, so an attribute literally named `example` or `description` still counts.
 *
 * A bump can be scoped: GeneratorContract::BASELINE is the contract a document using none
 * of the scoped structures carries, and a second witness,
 * contract-witness-baseline.json, projects the server without them.
 * When that baseline structure moves, BASELINE must move up to CONTRACT; when it does not,
 * BASELINE stays at the tag's value. A tag from before the baseline witness had every
 * document at its CONTRACT, so its main witness stands in as the released baseline.
 *
 * The four verdicts on the main witness:
 *
 *   structure moved, contract still at the tag's value  → fail, naming the bump to make
 *   structure moved, contract already ahead             → pass, an earlier PR bumped
 *   structure unchanged, contract at the tag's value    → pass
 *   structure unchanged, contract moved anyway          → fail, the bump announces nothing
 *
 * Usage:  php bin/contract-guard.php [--head <dir>] [--released <dir>]
 *
 * Each directory holds contract-witness.json and, optionally, contract-witness-baseline.json.
 * `--head` defaults to build/contract-witness.
 *
 * Exit 0 = pass, 1 = fail, 2 = the guard could not run.
 *
 * Passing cases with no baseline: no release tag at all, or a tag that predates the
 * witness. v1.0.0 is exactly that — it shipped before both the witness and the constant
 * existed, which is why an absent `info.x-generator` denotes contract 1 rather than
 * "unknown".
 */

const WITNESS = 'contract-witness.json';
const BASELINE_WITNESS = 'contract-witness-baseline.json';

/**
 * Where a release from before `@haddowg/json-api-witness` committed its witness.
 */
const TAG_WITNESS_DIRECTORY = 'tests/OpenApi/Fixture';
const CONTRACT_SOURCE = 'src/OpenApi/GeneratorContract.php';

/**
 * The contract a document carrying no `info.x-generator` was emitted under: v1.0.0 shipped
 * before the field existed, so its shape is contract 1 rather than an unknown.
 */
const ABSENT_CONTRACT = 1;

$repoRoot = \dirname(__DIR__);
$options = \getopt('', ['head:', 'released:']);
$headDirectory = \is_string($options['head'] ?? null) ? $options['head'] : $repoRoot . '/build/contract-witness';
$releasedDirectory = \is_string($options['released'] ?? null) ? $options['released'] : null;
$witnessPath = $headDirectory . '/' . WITNESS;

/**
 * A released witness document: from the unpacked package when it carries the file,
 * otherwise from the tag.
 */
function releasedWitness(string $repoRoot, ?string $releasedDirectory, string $tag, string $file): ?string
{
    if ($releasedDirectory !== null && \is_file($releasedDirectory . '/' . $file)) {
        $contents = \file_get_contents($releasedDirectory . '/' . $file);

        return \is_string($contents) ? $contents : null;
    }

    return git($repoRoot, 'show', $tag . ':' . TAG_WITNESS_DIRECTORY . '/' . $file);
}

function fail(string $message): never
{
    \fwrite(\STDERR, "\n[contract-guard] FAIL: {$message}\n");
    exit(1);
}

function pass(string $message): never
{
    \fwrite(\STDOUT, "[contract-guard] {$message}\n");
    exit(0);
}

function abort(string $message): never
{
    \fwrite(\STDERR, "[contract-guard] {$message}\n");
    exit(2);
}

/**
 * Runs a git command in the repository, or returns null when git exits non-zero (an
 * unknown revision, a path absent at that revision).
 */
function git(string $repoRoot, string ...$args): ?string
{
    $command = 'git -C ' . \escapeshellarg($repoRoot);
    foreach ($args as $arg) {
        $command .= ' ' . \escapeshellarg($arg);
    }

    $output = [];
    $status = 0;
    \exec($command . ' 2>/dev/null', $output, $status);

    return $status === 0 ? \implode("\n", $output) : null;
}

/**
 * The most recent release tag, or null when the repository has none.
 *
 * Only plain `X.Y.Z` / `vX.Y.Z` tags count: a prerelease is not a release, and git's
 * version sort orders prerelease suffixes by configuration rather than by semver.
 */
function latestReleaseTag(string $repoRoot): ?string
{
    $tags = git($repoRoot, 'tag', '--sort=-v:refname');
    if ($tags === null) {
        abort('git tag failed — is this a git checkout with its tags fetched?');
    }

    foreach (\explode("\n", $tags) as $tag) {
        $tag = \trim($tag);
        if (\preg_match('/^v?\d+\.\d+\.\d+$/', $tag) === 1) {
            return $tag;
        }
    }

    return null;
}

/**
 * The value of an integer constant (`CONTRACT` unless named) declared in a copy of the
 * constant's source file, or null when the file does not declare it.
 */
function contractIn(string $source, string $constant = 'CONTRACT'): ?int
{
    $matches = [];
    if (\preg_match('/const\s+' . $constant . '\s*=\s*(\d+)/', $source, $matches) !== 1) {
        return null;
    }

    return (int) $matches[1];
}

/**
 * @return array<mixed>
 */
function decodeWitness(string $raw, string $label): array
{
    $decoded = \json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    if (!\is_array($decoded)) {
        fail("the {$label} witness is not a JSON object.");
    }

    return $decoded;
}

/**
 * Members whose value is a map keyed by names (a property, a type, a path, a component)
 * rather than by keywords.
 */
const NAMED_MAPS = [
    'properties', 'patternProperties', 'dependentSchemas', '$defs', 'mapping',
    'paths', 'webhooks', 'schemas', 'responses', 'parameters', 'examples', 'requestBodies',
    'headers', 'securitySchemes', 'links', 'callbacks', 'pathItems', 'content', 'encoding',
    'variables',
];

/**
 * Drops the prose members, the example values and the generator stamp, so what remains is
 * the structure a code generator reads. `$named` marks a map keyed by names, whose keys are
 * never stripped, and `$mediaTypes` a `content` map, whose entries are media types.
 */
function structure(mixed $value, bool $named = false, bool $mediaTypes = false): mixed
{
    if (!\is_array($value)) {
        return $value;
    }

    $out = [];
    foreach ($value as $key => $item) {
        if ($mediaTypes) {
            $out[$key] = mediaTypeStructure($item);

            continue;
        }
        if (!$named && (($key === 'description' || $key === 'summary') && \is_string($item) || $key === 'example')) {
            continue;
        }
        if ($key === 'x-generator') {
            continue;
        }
        // A schema's `examples` list: that it has one is structure, what it says is not.
        if (!$named && $key === 'examples' && \is_array($item) && \array_is_list($item)) {
            $out[$key] = true;

            continue;
        }
        // Named Example Objects, such as `components.examples`: which exist is structure,
        // what they say is not.
        if (!$named && $key === 'examples' && \is_array($item) && !\array_is_list($item)) {
            $out[$key] = \array_fill_keys(\array_keys($item), true);

            continue;
        }
        $out[$key] = structure($item, !$named && \in_array($key, NAMED_MAPS, true), !$named && $key === 'content');
    }

    return $out;
}

/**
 * A media type's structure: its example's value is not structure, but whether it has one
 * is, so the example is kept as `true` and each named example by its name alone.
 */
function mediaTypeStructure(mixed $media): mixed
{
    if (!\is_array($media)) {
        return $media;
    }

    $out = structure($media);
    if (\is_array($out) && \array_key_exists('example', $media)) {
        $out['example'] = true;
    }
    if (\is_array($out) && \is_array($media['examples'] ?? null)) {
        $out['examples'] = \array_fill_keys(\array_keys($media['examples']), true);
    }

    return $out;
}

$tag = latestReleaseTag($repoRoot);
if ($tag === null) {
    pass('no release tag yet — the first release will set the baseline this guard compares against.');
}

$releasedWitness = releasedWitness($repoRoot, $releasedDirectory, $tag, WITNESS);
if ($releasedWitness === null || \trim($releasedWitness) === '') {
    pass("{$tag} predates the contract witness, so there is no released structure to compare against.");
}

$headWitness = \is_file($witnessPath) ? \file_get_contents($witnessPath) : false;
if (!\is_string($headWitness) || \trim($headWitness) === '') {
    fail("the witness is missing or empty at {$witnessPath}; export it with php bin/export-contract-witness.php.");
}

$headSource = \file_get_contents($repoRoot . '/' . CONTRACT_SOURCE);
if (!\is_string($headSource)) {
    abort('cannot read ' . CONTRACT_SOURCE . '.');
}

$headContract = contractIn($headSource);
if ($headContract === null) {
    fail(CONTRACT_SOURCE . ' declares no integer CONTRACT constant.');
}

// A tag from before the constant existed emitted documents with no `x-generator` at all,
// and an absent stamp denotes contract 1.
$releasedSource = git($repoRoot, 'show', $tag . ':' . CONTRACT_SOURCE);
$releasedContract = \is_string($releasedSource) ? contractIn($releasedSource) : null;
$releasedContract ??= ABSENT_CONTRACT;

// A bump can be scoped to a structure only some documents use (GeneratorContract::BASELINE
// against CONTRACT). The baseline witness projects the server without the scoped
// structures, so it holds BASELINE to the shape every document shares: when that moves,
// BASELINE moves to CONTRACT with it. A tag from before the baseline existed had every
// document at its CONTRACT, so its main witness is the released baseline.
$headBaselinePath = $headDirectory . '/' . BASELINE_WITNESS;
if (\is_file($headBaselinePath)) {
    $headBaselineWitness = \file_get_contents($headBaselinePath);
    if (!\is_string($headBaselineWitness) || \trim($headBaselineWitness) === '') {
        fail("the baseline witness at {$headBaselinePath} is empty; export it with php bin/export-contract-witness.php.");
    }
    $releasedBaselineWitness = releasedWitness($repoRoot, $releasedDirectory, $tag, BASELINE_WITNESS);
    if ($releasedBaselineWitness === null || \trim($releasedBaselineWitness) === '') {
        $releasedBaselineWitness = $releasedWitness;
    }

    $headBaseline = contractIn($headSource, 'BASELINE') ?? $headContract;
    $releasedBaseline = (\is_string($releasedSource) ? (contractIn($releasedSource, 'BASELINE') ?? contractIn($releasedSource)) : null) ?? ABSENT_CONTRACT;
    $baselineMoved = structure(decodeWitness($releasedBaselineWitness, $tag . ' baseline'))
        !== structure(decodeWitness($headBaselineWitness, 'working tree baseline'));

    if ($headBaseline < $releasedBaseline) {
        fail("GeneratorContract::BASELINE is {$headBaseline}, behind the {$releasedBaseline} that {$tag} shipped.");
    }
    if ($baselineMoved && ($headBaseline === $releasedBaseline || $headBaseline !== $headContract)) {
        fail(
            "the structure every projected document shares has changed since {$tag}, so the bump cannot be scoped.\n"
            . "  A document using no scoped structure still carries GeneratorContract::BASELINE ({$headBaseline}), and a\n"
            . "  generator reading it would miss the change. Raise BASELINE to CONTRACT, bumping CONTRACT first if\n"
            . "  it is still at the value {$tag} shipped, and export the witness again.",
        );
    }
    if (!$baselineMoved && $headBaseline !== $releasedBaseline) {
        fail(
            "GeneratorContract::BASELINE moved {$releasedBaseline} → {$headBaseline}, but the structure every document\n"
            . "  shares is unchanged since {$tag}. Reset BASELINE to {$releasedBaseline}; a scoped structure moves CONTRACT alone.",
        );
    }
}

$moved = structure(decodeWitness($releasedWitness, $tag)) !== structure(decodeWitness($headWitness, 'working tree'));

if ($headContract < $releasedContract) {
    fail(
        "GeneratorContract::CONTRACT is {$headContract}, behind the {$releasedContract} that {$tag} shipped.\n"
        . '  The contract only ever moves forward — a generator that read a document from '
        . "{$tag} would take this\n  server for the older one.",
    );
}

if (!$moved && $headContract === $releasedContract) {
    pass("the emitted structure is unchanged since {$tag} (contract {$headContract}).");
}

if (!$moved) {
    fail(
        "GeneratorContract::CONTRACT moved {$releasedContract} → {$headContract}, but the emitted structure is\n"
        . "  unchanged since {$tag}.\n"
        . "  The contract is release-scoped: it names the document shape a release emits, so a cycle that\n"
        . "  changes nothing a generator reads ships the integer the last release shipped. A bump here\n"
        . "  announces a difference that is not there, and every generator that supports {$releasedContract} warns for\n"
        . "  nothing.\n"
        . "  Reset GeneratorContract::CONTRACT to {$releasedContract} and regenerate the witness, or land the\n"
        . '  structural change the bump was meant to announce. (Reworded description/summary prose and '
        . "changed example values are not structure.)",
    );
}

if ($headContract > $releasedContract) {
    pass(
        "the emitted structure changed since {$tag} and the contract is already at {$headContract} "
        . "(that release shipped {$releasedContract}).",
    );
}

fail(
    "the projected OpenAPI structure has changed since {$tag}, but GeneratorContract::CONTRACT is still\n"
    . "  {$headContract} — the value that release shipped.\n"
    . "  A code generator keys on that integer to decide whether it is too old to read this server's\n"
    . "  document. Leaving it where the last release left it means a generator built against contract\n"
    . "  {$headContract} quietly skips whatever this cycle added, and emits a client missing it.\n"
    . '  Bump GeneratorContract::CONTRACT to ' . ($releasedContract + 1) . " and export the witness again\n"
    . "  (php bin/export-contract-witness.php).\n"
    . '  Only the first pull request of a release cycle does this; once the contract is ahead of '
    . "{$releasedContract},\n  later ones leave it alone.",
);
