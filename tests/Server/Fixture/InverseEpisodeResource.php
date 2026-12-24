<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Server\Fixture;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;

final class InverseEpisodeResource extends AbstractResource
{
    public static string $type = 'episodes';

    /**
     * @param list<FieldInterface|FieldBuilderInterface> $declared
     */
    public function __construct(private readonly array $declared) {}

    public function fields(): array
    {
        return $this->declared;
    }
}
