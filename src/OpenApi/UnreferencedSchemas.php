<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * Drops the schema components of a finished document that nothing reaches.
 *
 * A schema is reached from everything outside `components.schemas`, and from the schemas
 * named in `$keep`, following `$ref`s, discriminator `mapping` values and any component a
 * vendor extension names. The walk starts at those roots, so a chain goes together and two
 * schemas that reference only each other do not keep each other. Running it again on its
 * own result changes nothing.
 *
 * The projector runs it at the end of {@see OpenApiProjector::project()}. A caller that
 * decorates the document first projects with {@see OpenApiProjector::projectUnpruned()} and
 * finishes through {@see UnprunedProjection::prune()}, which passes the projection's roots
 * here.
 */
final class UnreferencedSchemas
{
    private const string PREFIX = '#/components/schemas/';

    /**
     * @param list<string> $keep schema components a consumer finds by name, kept with whatever they
     *                           reference: {@see UnprunedProjection::$roots} for a projected document
     */
    public static function prune(OpenApi $document, array $keep = []): OpenApi
    {
        $schemas = $document->components->schemas;
        if ($schemas === []) {
            return $document;
        }

        $tree = \get_object_vars($document->toJson());
        $components = $tree['components'] instanceof \stdClass ? \get_object_vars($tree['components']) : [];
        $bodies = ($components['schemas'] ?? null) instanceof \stdClass ? \get_object_vars($components['schemas']) : [];
        unset($tree['components'], $components['schemas']);

        $reached = [];
        $queue = [];
        foreach ($keep as $name) {
            self::reach($name, $bodies, $reached, $queue);
        }
        self::collect($tree, $bodies, $reached, $queue, false);
        self::collect($components, $bodies, $reached, $queue, false);
        while ($queue !== []) {
            self::collect($bodies[\array_pop($queue)], $bodies, $reached, $queue, false);
        }

        if (\count($reached) === \count($schemas)) {
            return $document;
        }

        $current = $document->components;

        return $document->withComponents(new Components(
            \array_intersect_key($schemas, $reached),
            $current->responses,
            $current->parameters,
            $current->requestBodies,
            $current->headers,
            $current->securitySchemes,
            $current->examples,
        ));
    }

    /**
     * @param array<mixed>        $bodies  the serialized schema components, by name
     * @param array<string, true> $reached
     * @param list<string>        $queue
     * @param bool                $named   whether a bare string may name a component, as inside a vendor extension
     */
    private static function collect(mixed $node, array $bodies, array &$reached, array &$queue, bool $named): void
    {
        if ($node instanceof \stdClass) {
            $node = \get_object_vars($node);
        }
        if (!\is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            $key = (string) $key;
            $naming = $named || $key === 'mapping' || \str_starts_with($key, 'x-');
            if (!\is_string($value)) {
                self::collect($value, $bodies, $reached, $queue, $naming);

                continue;
            }
            if (\str_starts_with($value, self::PREFIX)) {
                if ($key === '$ref' || $naming) {
                    [$segment] = \explode('/', \substr($value, \strlen(self::PREFIX)), 2);
                    self::reach(\str_replace(['~1', '~0'], ['/', '~'], $segment), $bodies, $reached, $queue);
                }
            } elseif ($naming) {
                self::reach($value, $bodies, $reached, $queue);
            }
        }
    }

    /**
     * @param array<mixed>        $bodies
     * @param array<string, true> $reached
     * @param list<string>        $queue
     */
    private static function reach(string $name, array $bodies, array &$reached, array &$queue): void
    {
        if (isset($reached[$name]) || !\array_key_exists($name, $bodies)) {
            return;
        }

        $reached[$name] = true;
        $queue[] = $name;
    }
}
