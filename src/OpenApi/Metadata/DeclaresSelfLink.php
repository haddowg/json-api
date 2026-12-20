<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Type metadata that says whether the type's resource objects carry the by-convention
 * `self` link. A type that opts out gets a `<Type>ResourceLinks` of its own listing no
 * `self`, and its generated examples show none.
 *
 * A separate, opt-in contract rather than a method on {@see TypeMetadataInterface}, so an
 * existing implementation keeps compiling, and metadata that does not implement it emits
 * the link. An adapter fills it from the resource's
 * {@see \haddowg\JsonApi\Serializer\SelfLinkAwareInterface::emitsSelfLink()}. A
 * related-only type ({@see DeclaresRelatedOnly}) and a type whose operations leave out
 * fetch-one carry no `self` whatever this says.
 */
interface DeclaresSelfLink extends TypeMetadataInterface
{
    public function emitsSelfLink(): bool;
}
