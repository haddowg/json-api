<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Exception;

use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\BeforeCommitValidationFailed;
use haddowg\JsonApi\Exception\CarriesResponseHeadersInterface;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Exception\PointsIntoBatchInterface;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BeforeCommitValidationFailedTest extends TestCase
{
    #[Test]
    public function prefixesEachPointerWithTheOperationThatWroteTheResource(): void
    {
        $failed = BeforeCommitValidationFailed::inBatch(
            $this->check(
                new Error(status: '422', code: 'A', source: ErrorSource::fromPointer('/data/relationships/entries')),
                new Error(status: '422', code: 'B'),
            ),
            new ResourceIdentifier('parents', id: '7'),
            writtenBy: 2,
            namedBy: 0,
        );

        self::assertInstanceOf(PointsIntoBatchInterface::class, $failed);
        self::assertSame(
            [
                ['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'A', 'source' => ['pointer' => '/atomic:operations/2/data/relationships/entries']],
                ['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'B', 'source' => ['pointer' => '/atomic:operations/2']],
            ],
            $this->transform($failed),
        );
    }

    #[Test]
    public function pointsAtTheNamingOperationAloneWhenNoOperationWroteTheResource(): void
    {
        $failed = BeforeCommitValidationFailed::inBatch(
            $this->check(
                new Error(status: '422', code: 'A', source: ErrorSource::fromPointer('/data/attributes/kind')),
                new Error(status: '422', code: 'B'),
            ),
            new ResourceIdentifier('parents', id: '7'),
            namedBy: 3,
        );

        self::assertSame(
            [
                ['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'A', 'source' => ['pointer' => '/atomic:operations/3']],
                ['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'B', 'source' => ['pointer' => '/atomic:operations/3']],
            ],
            $this->transform($failed),
        );
    }

    #[Test]
    public function dropsThePointerWhenNoOperationIsKnown(): void
    {
        $failed = BeforeCommitValidationFailed::inBatch(
            $this->check(new Error(status: '422', code: 'A', source: ErrorSource::fromPointer('/data/attributes/kind'))),
            new ResourceIdentifier('parents', id: '7'),
        );

        self::assertSame(
            [['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'A']],
            $this->transform($failed),
        );
    }

    #[Test]
    public function namesAResourceTheBatchCreatedByItsLid(): void
    {
        $failed = BeforeCommitValidationFailed::inBatch(
            $this->check(new Error(status: '422', code: 'A')),
            new ResourceIdentifier('parents', lid: 'new-parent'),
            writtenBy: 0,
        );

        self::assertSame(['resource' => ['type' => 'parents', 'lid' => 'new-parent']], $failed->getErrors()[0]->meta);
    }

    #[Test]
    public function keepsThePointerOfTheSingleWritesPrimaryResource(): void
    {
        $failed = BeforeCommitValidationFailed::inSingleWrite(
            $this->check(new Error(status: '422', code: 'A', source: ErrorSource::fromPointer('/data/attributes/kind'))),
            new ResourceIdentifier('parents', id: '7'),
            primary: true,
        );

        self::assertSame(
            [['meta' => ['resource' => ['type' => 'parents', 'id' => '7']], 'status' => '422', 'code' => 'A', 'source' => ['pointer' => '/data/attributes/kind']]],
            $this->transform($failed),
        );
    }

    #[Test]
    public function dropsThePointerOfAnotherResourceInASingleWrite(): void
    {
        $failed = BeforeCommitValidationFailed::inSingleWrite(
            $this->check(new Error(status: '422', code: 'A', source: ErrorSource::fromPointer('/data/attributes/kind'))),
            new ResourceIdentifier('entries', id: '9'),
            primary: false,
        );

        self::assertSame(
            [['meta' => ['resource' => ['type' => 'entries', 'id' => '9']], 'status' => '422', 'code' => 'A']],
            $this->transform($failed),
        );
    }

    #[Test]
    public function leavesParameterAndHeaderSourcesUnchangedUnderEveryRule(): void
    {
        $check = $this->check(
            new Error(status: '400', code: 'P', source: ErrorSource::fromParameter('include')),
            new Error(status: '400', code: 'H', source: ErrorSource::fromHeader('If-Match')),
        );
        $resource = new ResourceIdentifier('parents', id: '7');

        foreach ([
            BeforeCommitValidationFailed::inBatch($check, $resource, writtenBy: 1),
            BeforeCommitValidationFailed::inBatch($check, $resource, namedBy: 1),
            BeforeCommitValidationFailed::inBatch($check, $resource),
            BeforeCommitValidationFailed::inSingleWrite($check, $resource, primary: true),
            BeforeCommitValidationFailed::inSingleWrite($check, $resource, primary: false),
        ] as $failed) {
            $sources = \array_map(static fn(array $error): mixed => $error['source'] ?? null, $this->transform($failed));
            self::assertSame([['parameter' => 'include'], ['header' => 'If-Match']], $sources);
        }
    }

    #[Test]
    public function mergesTheResourceIntoTheErrorsOwnMeta(): void
    {
        $failed = BeforeCommitValidationFailed::inBatch(
            $this->check(
                new Error(status: '422', code: 'A', meta: ['limit' => 1]),
                new Error(status: '422', code: 'B', meta: ['resource' => 'chosen by the check']),
            ),
            new ResourceIdentifier('parents', id: '7'),
            writtenBy: 0,
        );

        self::assertSame(['limit' => 1, 'resource' => ['type' => 'parents', 'id' => '7']], $failed->getErrors()[0]->meta);
        self::assertSame(['resource' => 'chosen by the check'], $failed->getErrors()[1]->meta);
    }

    #[Test]
    public function takesItsStatusFromTheErrors(): void
    {
        $resource = new ResourceIdentifier('parents', id: '7');

        self::assertSame(422, BeforeCommitValidationFailed::inBatch($this->check(new Error(status: '422'), new Error(status: '422')), $resource)->getStatusCode());
        self::assertSame(409, BeforeCommitValidationFailed::inSingleWrite($this->check(new Error(status: '409')), $resource, primary: true)->getStatusCode());
        self::assertSame(400, BeforeCommitValidationFailed::inBatch($this->check(new Error(status: '409'), new Error(status: '422')), $resource)->getStatusCode());
    }

    #[Test]
    public function keepsTheChecksHeadersMessageAndException(): void
    {
        $check = new class ('Only one default entry.') extends AbstractJsonApiException implements CarriesResponseHeadersInterface {
            public function __construct(string $message)
            {
                parent::__construct($message, 422);
            }

            public function getErrors(): array
            {
                return [new Error(status: '422')];
            }

            public function responseHeaders(): array
            {
                return ['X-Check' => 'entries'];
            }
        };

        $failed = BeforeCommitValidationFailed::inBatch($check, new ResourceIdentifier('parents', id: '7'), writtenBy: 0);

        self::assertSame(['X-Check' => 'entries'], $failed->responseHeaders());
        self::assertSame('Only one default entry.', $failed->getMessage());
        self::assertSame($check, $failed->getPrevious());
    }

    #[Test]
    public function refusesACheckWithNoErrors(): void
    {
        $this->expectException(\LogicException::class);

        BeforeCommitValidationFailed::inBatch($this->check(), new ResourceIdentifier('parents', id: '7'));
    }

    private function check(Error ...$errors): JsonApiExceptionInterface
    {
        return new class (\array_values($errors)) extends AbstractJsonApiException {
            /**
             * @param list<Error> $errors
             */
            public function __construct(private readonly array $errors)
            {
                parent::__construct('The check failed.', 422);
            }

            public function getErrors(): array
            {
                return $this->errors;
            }
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function transform(BeforeCommitValidationFailed $failed): array
    {
        return \array_map(static fn(Error $error): array => $error->transform(), $failed->getErrors());
    }
}
