<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Constraint;

use haddowg\JsonApi\OpenApi\Schema;

/**
 * Value must NOT be one of an enumerated set (JSON Schema `not: { enum }`).
 *
 * @template T
 */
final readonly class NotIn implements ProvidesJsonSchema
{
    /**
     * @var list<T>
     */
    public array $values;

    /**
     * @param list<T> $values
     */
    public function __construct(
        array $values,
        public Context $context = new Context(),
    ) {
        $this->values = $values;
    }

    public function context(): Context
    {
        return $this->context;
    }

    /**
     * A `not` an earlier `NotIn` set takes these values too, since a value must avoid both lists.
     */
    public function contribute(Schema $schema): Schema
    {
        $not = $schema->get('not');
        $excluded = $not instanceof Schema && \array_keys($not->keywords()) === ['enum'] ? $not->get('enum') : null;
        if (\is_array($excluded)) {
            $added = \array_filter($this->values, static fn(mixed $value): bool => !\in_array($value, $excluded, true));

            return $schema->withNot(Schema::create()->withEnum([...\array_values($excluded), ...\array_values($added)]));
        }

        return $schema->withAlso(Schema::create()->withNot(Schema::create()->withEnum($this->values)));
    }
}
