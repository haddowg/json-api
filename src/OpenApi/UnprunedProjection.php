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
 * that schema, since the pass runs over the decorated document.
 */
final readonly class UnprunedProjection
{
    /**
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
     * was not changed, without the schema components nothing references.
     *
     * The diagnostics describe the server's metadata and the generated operations, so
     * they are the same whenever the pass runs.
     */
    public function prune(?OpenApi $decorated = null): Projection
    {
        return new Projection(
            UnreferencedSchemas::prune($decorated ?? $this->document, $this->roots),
            $this->missingExamples,
            $this->undeclaredScopes,
            $this->scopeScheme,
        );
    }
}
