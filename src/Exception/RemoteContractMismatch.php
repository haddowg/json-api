<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Schema\Error\ErrorSource;

/**
 * The server that owns a remote type this response reads refused the read with a client
 * error other than `401`. The caller built the read from the owner's descriptor, so a
 * refusal means the descriptor no longer matches the owner: a bug to fix, not something
 * the client can change. Log it at error level.
 *
 * When an `?include` path is what needed the read, `meta.include` names it and
 * `source.parameter` is `include`. The exception keeps the owner's name, status and errors
 * for the logs; none of them reach the error document.
 */
final class RemoteContractMismatch extends AbstractJsonApiException implements DescribedErrorInterface
{
    /**
     * @param string             $owner       the owner's name
     * @param int                $ownerStatus the status the owner answered with
     * @param string|null        $include     the include path whose read failed
     * @param list<array<mixed>> $ownerErrors the error objects the owner answered with
     */
    public function __construct(
        public readonly string $owner,
        public readonly int $ownerStatus,
        public readonly ?string $include = null,
        public readonly array $ownerErrors = [],
    ) {
        parent::__construct(
            \sprintf('The owner "%s" refused a remote read with %d; its descriptor no longer matches it.', $owner, $ownerStatus),
            self::describe()->status,
        );
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'REMOTE_CONTRACT_MISMATCH',
            status: 502,
            title: 'Remote contract mismatch',
            feature: ErrorFeature::RemoteTypes,
            exampleDetail: 'The service that serves the include path \'contacts\' refused the read this server sent it.',
            description: 'The response needs resources another service owns, and that service refused the read this server sent it. The two services disagree about the other\'s API, which the server\'s operators have to fix; the request itself is not at fault.',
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
                    ? 'The service that serves the include path \'' . $this->include . '\' refused the read this server sent it.'
                    : 'A service this response reads from refused the read this server sent it.',
                source: $this->include !== null ? ErrorSource::fromParameter('include') : null,
                meta: $this->include !== null ? ['include' => $this->include] : [],
            ),
        ];
    }
}
