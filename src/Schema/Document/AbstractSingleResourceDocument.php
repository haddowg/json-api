<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Document;

use haddowg\JsonApi\Schema\Data\DataInterface;
use haddowg\JsonApi\Schema\Data\SingleResourceData;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Transformer\ResourceDocumentTransformation;
use haddowg\JsonApi\Transformer\ResourceTransformation;
use haddowg\JsonApi\Transformer\ResourceTransformer;

/**
 * Base for documents whose primary data is a single resource.
 *
 * @internal
 *
 */
abstract class AbstractSingleResourceDocument extends AbstractResourceDocument
{
    public function __construct(protected SerializerInterface $resource) {}

    public function getResource(): SerializerInterface
    {
        return $this->resource;
    }

    /**
     * @internal
     */
    public function getData(ResourceDocumentTransformation $transformation, ResourceTransformer $transformer): DataInterface
    {
        $maxIncludeDepth = $this->resolveEffectiveMaxIncludeDepth($transformation, $this->getResource());

        $resourceTransformation = new ResourceTransformation(
            $this->getResource(),
            $transformation->object,
            '',
            $transformation->request,
            $transformation->basePath,
            $transformation->requestedRelationshipName,
            '',
            $transformation->baseUri,
            $maxIncludeDepth,
            $transformation->linkRendering,
            $transformation->scopes,
            $transformation->resolver,
        );
        $resourceTransformation->unionMembers = self::unionMembers($this->getResource());
        $data = new SingleResourceData();

        $resourceObject = $transformer->transformToResourceObject($resourceTransformation, $data);
        if ($resourceObject !== null) {
            $data->addPrimaryResource($resourceObject);
        }

        return $data;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function getRelationshipData(
        ResourceDocumentTransformation $transformation,
        ResourceTransformer $transformer,
        DataInterface $data,
    ): ?array {
        $maxIncludeDepth = $this->resolveEffectiveMaxIncludeDepth($transformation, $this->getResource());

        $resourceTransformation = new ResourceTransformation(
            $this->getResource(),
            $transformation->object,
            '',
            $transformation->request,
            $transformation->basePath,
            $transformation->requestedRelationshipName,
            $transformation->requestedRelationshipName,
            $transformation->baseUri,
            $maxIncludeDepth,
            $transformation->linkRendering,
            $transformation->scopes,
            $transformation->resolver,
        );

        return $transformer->transformToRelationshipObject($resourceTransformation, $data);
    }
}
