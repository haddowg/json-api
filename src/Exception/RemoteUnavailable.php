<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * The server that owns a remote type this response reads didn't answer, or answered with a
 * server error, so the whole response fails rather than render without it.
 *
 * When an `?include` path is what needed the read, `meta.include` names it and
 * `source.parameter` is `include`. The exception keeps the owner's name and status for the
 * logs; neither reaches the error document.
 */
final class RemoteUnavailable extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param string          $owner       the owner's name
     * @param string|null     $include     the include path whose read failed
     * @param int|null        $ownerStatus the status the owner answered with, `null` when it didn't answer
     * @param \Throwable|null $previous    the transport failure this one translates
     */
    public function __construct(
        public readonly string $owner,
        public readonly ?string $include = null,
        public readonly ?int $ownerStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf('The owner "%s" %s.', $owner, $ownerStatus === null ? 'did not answer' : 'answered ' . $ownerStatus),
            self::describe()->status,
            $previous,
        );
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'REMOTE_UNAVAILABLE',
            status: 502,
            title: 'Remote resources unavailable',
            feature: ErrorFeature::RemoteTypes,
            exampleDetail: 'The service that serves the include path \'contacts\' did not answer.',
            description: 'The response needs resources another service owns, and that service did not answer or failed. Nothing is rendered without them. Retry later, or drop the `include` path named in `meta.include`.',
            meta: [
                Str::make('include')
                    ->describedAs('The `include` path whose resources could not be read, when an include is what needed them.')
                    ->example('contacts'),
            ],
        );
    }

    public function getErrors(): array
    {
        return [
            self::describe()->toError(
                detail: $this->include !== null
                    ? 'The service that serves the include path \'' . $this->include . '\' did not answer.'
                    : 'A service this response reads from did not answer.',
                source: $this->include !== null ? ErrorSource::fromParameter('include') : null,
                meta: $this->include !== null ? ['include' => $this->include] : [],
            ),
        ];
    }
}
