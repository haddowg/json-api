<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Operation\Target;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A transport that hands each read to the owner's own {@see \haddowg\JsonApi\Server\Server}
 * in the same process, with no network. Tests, the example applications and the
 * byte-compatibility witnesses use it.
 *
 * A read built from a descriptor names its type and id, which become the request's
 * {@see Target} attribute, whatever path the owner serves them at. Any other read is
 * routed as a host routes by type: `/{type}`, `/{type}/{id}`, `/{type}/{id}/{relation}`
 * and `/{type}/{id}/relationships/{relation}`. An owner that throws a JSON:API error answers with that error's
 * status; anything else it throws answers `500`.
 */
final class InProcessTransport implements RemoteTransportInterface
{
    /**
     * @param array<string, RequestHandlerInterface> $owners owner name => the server that owns its types
     */
    public function __construct(
        private readonly array $owners,
        private readonly ServerRequestFactoryInterface $requests,
    ) {}

    public function send(array $requests): array
    {
        $documents = [];
        foreach ($requests as $request) {
            $documents[] = $this->sendOne($request);
        }

        return $documents;
    }

    private function sendOne(RemoteRequest $request): RemoteDocument
    {
        $owner = $this->owners[$request->owner] ?? throw new \LogicException(\sprintf('No server is registered for the owner "%s".', $request->owner));

        \parse_str(\http_build_query($request->query), $query);
        $psr = $this->requests->createServerRequest('GET', $request->uri())
            ->withQueryParams($query)
            ->withAttribute(Target::class, $request->type !== null ? new Target($request->type, $request->id) : self::target($request->path));
        $psr = $psr->withHeader('Accept', 'application/vnd.api+json');
        foreach ($request->headers as $name => $value) {
            $psr = $psr->withHeader($name, $value);
        }

        try {
            $response = $owner->handle($psr);
        } catch (JsonApiExceptionInterface $exception) {
            return new RemoteDocument($request, $exception->getStatusCode());
        } catch (\Throwable) {
            return new RemoteDocument($request, 500);
        }

        return RemoteDocument::fromJson($request, $response->getStatusCode(), (string) $response->getBody());
    }

    private static function target(string $path): Target
    {
        $segments = \array_map(\rawurldecode(...), \array_values(\array_filter(\explode('/', $path), static fn(string $segment): bool => $segment !== '')));

        return match (\count($segments)) {
            0 => throw new \LogicException('A remote read needs a type in its path.'),
            1 => new Target($segments[0]),
            2 => new Target($segments[0], $segments[1]),
            3 => new Target($segments[0], $segments[1], $segments[2]),
            default => new Target($segments[0], $segments[1], $segments[3], $segments[2] === 'relationships'),
        };
    }
}
