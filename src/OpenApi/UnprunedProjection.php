<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * A projected document that still carries every schema component the projector built,
 * for a caller that changes the document before it is final.
 *
 * {@see OpenApiProjector::projectUnpruned()} returns one. Decorate {@see $document}, then
 * pass the result to {@see prune()}, which drops the schemas nothing references and
 * returns the finished {@see Projection}. A decorator's `$ref` to a generated schema keeps
 * that schema, since the pass runs over the decorated document, and a schema a decorator
 * adds under a name of its own is never dropped.
 */
final readonly class UnprunedProjection
{
    /**
     * @internal the projector builds it
     *
     * @param list<string>          $roots            the schema components kept whether or not anything
     *                                                references them: `ErrorDocument`, and the
     *                                                `<Type>Resource` of each type with an operation of its own
     * @param list<MissingExample>  $missingExamples
     * @param list<UndeclaredScope> $undeclaredScopes
     */
    public function __construct(
        public OpenApi $document,
        public array $roots,
        public array $missingExamples = [],
        public array $undeclaredScopes = [],
        public ?ScopeSchemeNotOAuth2 $scopeScheme = null,
    ) {}

    /**
     * The finished projection: `$decorated`, or this projection's own document when it
     * was not changed, without the generated schema components nothing references.
     *
     * Only a schema the projector generated can be dropped. One `$decorated` carries under
     * a name this projection's document does not have is the decorator's, and stays with
     * whatever it references. A generated schema replaced under its own name is still
     * dropped when nothing references it.
     *
     * The diagnostics describe the server's metadata and the generated operations, so
     * they are the same whenever the pass runs.
     */
    public function prune(?OpenApi $decorated = null): Projection
    {
        $decorated ??= $this->document;
        $added = \array_keys(\array_diff_key($decorated->components->schemas, $this->document->components->schemas));

        return new Projection(
            UnreferencedSchemas::prune($decorated, [...$this->roots, ...$added]),
            $this->missingExamples,
            $this->undeclaredScopes,
            $this->scopeScheme,
        );
    }
}
