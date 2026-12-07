<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

/**
 * Sends reads to the servers that own remote types.
 *
 * It takes a list and answers a list, one {@see RemoteDocument} per {@see RemoteRequest} in
 * the same order, so an implementation may send them concurrently. It maps each request's
 * owner name to that owner's base URI and sends the request's headers as given. It reports
 * a timeout or a refused connection as a document with status `0`, and never throws for
 * an owner's error status; {@see RemoteDocument::orFail()} turns those into errors.
 */
interface RemoteTransportInterface
{
    /**
     * @param list<RemoteRequest> $requests
     *
     * @return list<RemoteDocument>
     */
    public function send(array $requests): array;
}
