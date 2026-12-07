<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote\Console;

use haddowg\JsonApi\Remote\RemoteDescriptorInvalid;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\RemoteTypeImporter;

/**
 * The `remote:import` and `remote:verify` commands `bin/json-api` runs.
 *
 * ```
 * json-api remote:import <openapi-url-or-file> --types=contacts,organisations --owner=crm --out=config/remote/
 * json-api remote:verify <openapi-url-or-file> <descriptor-file-or-directory>...
 * ```
 *
 * `remote:import` writes one `<type>.json` descriptor per type into `--out`.
 * `remote:verify` imports each given descriptor's type again from the owner's document and
 * fails when the result differs, which is how a consumer's CI catches an owner's contract
 * drifting. A URL is fetched with `file_get_contents()`.
 *
 * @internal
 */
final class RemoteCommands
{
    private const USAGE = <<<'TXT'
        Usage:
          json-api remote:import <openapi-url-or-file> --types=<type,...> --owner=<name> --out=<directory>
          json-api remote:verify <openapi-url-or-file> <descriptor-file-or-directory>...

        TXT;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private $stdout = \STDOUT,
        private $stderr = \STDERR,
        private readonly RemoteTypeImporter $importer = new RemoteTypeImporter(),
    ) {}

    /**
     * Runs the command `$arguments` names, without the script name, and answers its exit
     * code.
     *
     * @param list<string> $arguments
     */
    public function run(array $arguments): int
    {
        $command = \array_shift($arguments);

        try {
            return match ($command) {
                'remote:import' => $this->import($arguments),
                'remote:verify' => $this->verify($arguments),
                default => $this->usage($command === null ? 'Name a command.' : \sprintf('Unknown command "%s".', $command)),
            };
        } catch (RemoteDescriptorInvalid $exception) {
            \fwrite($this->stderr, $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @throws RemoteDescriptorInvalid
     */
    private function import(array $arguments): int
    {
        [$positional, $options] = self::parse($arguments);
        $source = $positional[0] ?? null;
        $types = \array_values(\array_filter(\explode(',', $options['types'] ?? ''), static fn(string $type): bool => $type !== ''));
        $owner = $options['owner'] ?? '';
        $out = $options['out'] ?? '';
        if ($source === null || $types === [] || $owner === '' || $out === '') {
            return $this->usage('remote:import needs the owner\'s document, --types, --owner and --out.');
        }

        if (!\is_dir($out) && !@\mkdir($out, 0o777, true) && !\is_dir($out)) {
            throw new RemoteDescriptorInvalid(\sprintf('Cannot create the directory "%s".', $out));
        }

        foreach ($this->importer->import(self::read($source), $types, $owner) as $descriptor) {
            $path = \rtrim($out, '/') . '/' . $descriptor->type . '.json';
            if (@\file_put_contents($path, $descriptor->toJson()) === false) {
                throw new RemoteDescriptorInvalid(\sprintf('Cannot write "%s".', $path));
            }
            \fwrite($this->stdout, \sprintf("Wrote the descriptor of %s to %s.\n", $descriptor->type, $path));
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     *
     * @throws RemoteDescriptorInvalid
     */
    private function verify(array $arguments): int
    {
        [$positional, ] = self::parse($arguments);
        $source = \array_shift($positional);
        if ($source === null || $positional === []) {
            return $this->usage('remote:verify needs the owner\'s document and at least one descriptor.');
        }

        $document = self::read($source);
        $failed = 0;
        foreach (self::descriptorFiles($positional) as $path) {
            $committed = RemoteTypeDescriptor::fromFile($path);
            try {
                [$current] = $this->importer->import($document, [$committed->type], $committed->owner);
            } catch (RemoteDescriptorInvalid $exception) {
                \fwrite($this->stderr, \sprintf("%s no longer imports: %s\n", $path, $exception->getMessage()));
                ++$failed;

                continue;
            }

            $changed = self::changedMembers($committed, $current);
            if ($changed === []) {
                \fwrite($this->stdout, \sprintf("%s matches its owner.\n", $path));

                continue;
            }

            \fwrite($this->stderr, \sprintf("%s no longer matches its owner: %s changed. Run remote:import again and review the change.\n", $path, \implode(', ', $changed)));
            ++$failed;
        }

        return $failed === 0 ? 0 : 1;
    }

    /**
     * The top-level members, and the components, whose content differs.
     *
     * @return list<string>
     */
    private static function changedMembers(RemoteTypeDescriptor $committed, RemoteTypeDescriptor $current): array
    {
        $before = \json_decode($committed->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $after = \json_decode($current->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($before) || !\is_array($after)) {
            return [];
        }

        $changed = [];
        foreach (\array_unique([...\array_keys($before), ...\array_keys($after)]) as $member) {
            if ($member === 'components') {
                continue;
            }
            if (($before[$member] ?? null) !== ($after[$member] ?? null)) {
                $changed[] = (string) $member;
            }
        }

        $beforeComponents = \is_array($before['components'] ?? null) ? $before['components'] : [];
        $afterComponents = \is_array($after['components'] ?? null) ? $after['components'] : [];
        foreach (\array_unique([...\array_keys($beforeComponents), ...\array_keys($afterComponents)]) as $name) {
            if (($beforeComponents[$name] ?? null) !== ($afterComponents[$name] ?? null)) {
                $changed[] = 'component ' . $name;
            }
        }

        return $changed;
    }

    /**
     * The descriptor files the arguments name, a directory standing for its `*.json` files.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function descriptorFiles(array $paths): array
    {
        $files = [];
        foreach ($paths as $path) {
            if (!\is_dir($path)) {
                $files[] = $path;

                continue;
            }
            $entries = \scandir($path);
            foreach ($entries === false ? [] : $entries as $entry) {
                if (\str_ends_with($entry, '.json')) {
                    $files[] = \rtrim($path, '/') . '/' . $entry;
                }
            }
        }

        return $files;
    }

    /**
     * The document at `$source`, a URL or a file.
     *
     * @throws RemoteDescriptorInvalid
     */
    private static function read(string $source): string
    {
        $remote = \preg_match('#^https?://#i', $source) === 1;
        $context = $remote
            ? \stream_context_create(['http' => ['method' => 'GET', 'header' => "Accept: application/vnd.oai.openapi+json, application/json\r\n", 'timeout' => 30, 'ignore_errors' => false]])
            : null;

        $contents = @\file_get_contents($source, false, $context);
        if ($contents === false) {
            throw new RemoteDescriptorInvalid(\sprintf('Cannot read the owner\'s OpenAPI document from "%s".', $source));
        }

        return $contents;
    }

    /**
     * The positional arguments and the `--name=value` options.
     *
     * @param list<string> $arguments
     *
     * @return array{list<string>, array<string, string>}
     */
    private static function parse(array $arguments): array
    {
        $positional = [];
        $options = [];
        foreach ($arguments as $argument) {
            if (\preg_match('/^--([a-z-]+)=(.*)$/', $argument, $match) === 1) {
                $options[$match[1]] = $match[2];
            } else {
                $positional[] = $argument;
            }
        }

        return [$positional, $options];
    }

    private function usage(string $problem): int
    {
        \fwrite($this->stderr, $problem . "\n\n" . self::USAGE);

        return 2;
    }
}
