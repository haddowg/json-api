<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;

/**
 * An owner's answer to one {@see RemoteRequest}: its status and decoded body. Status `0`
 * means the owner didn't answer.
 *
 * Its resources share one {@see IncludedIndex} of everything the response carried, so a
 * relation's target is found there before it is loaded.
 */
final class RemoteDocument
{
    private ?IncludedIndex $index = null;

    /**
     * @param array<string, mixed>|null $body the decoded document, `null` when there was none
     */
    public function __construct(
        public readonly RemoteRequest $request,
        public readonly int $status,
        public readonly ?array $body = null,
    ) {}

    /**
     * The answer whose body is the JSON `$json`. A body that isn't a JSON object reads as
     * none.
     */
    public static function fromJson(RemoteRequest $request, int $status, string $json): self
    {
        try {
            $decoded = $json === '' ? null : \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }

        $body = null;
        if (\is_array($decoded) && !\array_is_list($decoded)) {
            $body = [];
            foreach ($decoded as $key => $value) {
                $body[(string) $key] = $value;
            }
        }

        return new self($request, $status, $body);
    }

    /**
     * Whether the owner answered with a success status.
     */
    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * This document when the owner answered with success. Otherwise the failure, mapped as
     * a federated read fails closed: no answer or a server error is a
     * {@see RemoteUnavailable}, a `401` an {@see AuthenticationRequired} for the caller to
     * answer as the owner did, and any other client error a {@see RemoteContractMismatch},
     * since the caller built the read from the owner's own descriptor.
     *
     * @throws RemoteUnavailable
     * @throws AuthenticationRequired
     * @throws RemoteContractMismatch
     */
    public function orFail(): self
    {
        if ($this->succeeded()) {
            return $this;
        }

        $include = $this->request->includePath;
        if ($this->status === 401) {
            throw new AuthenticationRequired();
        }
        if ($this->status >= 400 && $this->status < 500) {
            throw new RemoteContractMismatch($this->request->owner, $this->status, $include, $this->errors());
        }

        throw new RemoteUnavailable($this->request->owner, $include, $this->status === 0 ? null : $this->status);
    }

    /**
     * The primary data's resources, a single resource as a list of one.
     *
     * @return list<RemoteResourceObject>
     */
    public function resources(): array
    {
        $data = $this->body['data'] ?? null;
        $items = \is_array($data) && \array_is_list($data) ? $data : [$data];

        $resources = [];
        foreach ($items as $item) {
            $raw = self::resource($item);
            if ($raw !== null) {
                $resources[] = new RemoteResourceObject($raw, $this->index());
            }
        }

        return $resources;
    }

    /**
     * The index of every resource object the response carried.
     */
    public function index(): IncludedIndex
    {
        if ($this->index === null) {
            $data = $this->body['data'] ?? null;
            $included = $this->body['included'] ?? null;
            $raw = [];
            foreach ([...(\is_array($data) && \array_is_list($data) ? $data : [$data]), ...(\is_array($included) ? $included : [])] as $item) {
                $resource = self::resource($item);
                if ($resource !== null) {
                    $raw[] = $resource;
                }
            }
            $this->index = new IncludedIndex($raw);
        }

        return $this->index;
    }

    /**
     * The error objects the owner answered with.
     *
     * @return list<array<mixed>>
     */
    public function errors(): array
    {
        $errors = $this->body['errors'] ?? null;

        return \is_array($errors) ? \array_values(\array_filter($errors, \is_array(...))) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resource(mixed $item): ?array
    {
        if (!\is_array($item) || !\is_string($item['type'] ?? null) || (!\is_string($item['id'] ?? null) && !\is_int($item['id'] ?? null))) {
            return null;
        }

        $resource = [];
        foreach ($item as $key => $value) {
            $resource[(string) $key] = $value;
        }

        return $resource;
    }
}
