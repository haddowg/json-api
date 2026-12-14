<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\OpenApi\Fixture;

use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorDescriptor;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A contributed error whose declared `meta` uses a backed enum and a named shape.
 */
final class ArticleLocked extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct()
    {
        parent::__construct('The article is locked.', self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'ARTICLE_LOCKED',
            status: 409,
            title: 'Article locked',
            meta: [
                Str::make('reason')->enum(Status::class)->required(),
                Obj::make('lock')->component('LockDetails')->fields(Str::make('by')->required()->guaranteed()),
            ],
        );
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(detail: $this->getMessage())];
    }
}
