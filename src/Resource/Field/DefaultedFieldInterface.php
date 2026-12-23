<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * A field that may declare the value a create stores when the request leaves the
 * attribute out. Every core attribute field implements it; a separate interface keeps a
 * hand-written {@see FieldInterface} implementation compiling, and such a field has no
 * default.
 */
interface DefaultedFieldInterface extends FieldInterface
{
    /**
     * Whether the field declares a default, `null` included.
     */
    public function hasDefault(): bool;

    /**
     * The declared default in the form a request would send it, or `null` when there is
     * none ({@see hasDefault()} tells the two apart).
     */
    public function defaultValue(): mixed;
}
