<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The `default()` declaration of an attribute's builder. The `Id`, relations and an
 * `additionalProperties` entry have none, so their builders leave it out.
 */
trait DeclaresDefault
{
    /**
     * The value a create stores when the request leaves the attribute out, as the request
     * would send it: a date is its string, an enum its case or backing value. It is
     * validated, cast and stored as a sent value is, and the create schema documents it as
     * `default`. An explicit `null` is a sent value, so it is not replaced, and an update
     * never takes the default. Inside an {@see Obj} or {@see Map} it applies when the
     * request, or the parent's own default, supplies the parent.
     *
     * A default that varies per request, such as the current time, belongs in the storage
     * layer or a hook, since the document can only state a fixed one.
     *
     * @return static
     */
    public function default(mixed $value): static
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }
}
