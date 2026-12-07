<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

/**
 * {@see DocumentMerger} could not merge the documents it was given. Catch this to handle
 * both a conflict between documents and a document it can't read.
 *
 * It is a build error, raised while merging, never a JSON:API error document.
 */
abstract class DocumentMergeFailed extends \RuntimeException {}
