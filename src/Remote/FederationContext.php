<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The inbound headers one request forwards to every owner it reads from: the caller's
 * `Authorization`, the W3C trace context (`traceparent`, `tracestate`) and
 * `Accept-Language`.
 *
 * A remote read always carries the caller's own credentials, never a service's, so the
 * owner applies its own access rules to the caller and returns exactly what the caller
 * could read directly. An adapter captures it once per request and hands it to the
 * transport, which also covers reads that receive no request.
 */
final readonly class FederationContext
{
    /**
     * The headers a context forwards, in the case they are sent.
     */
    public const FORWARDED = ['Authorization', 'traceparent', 'tracestate', 'Accept-Language'];

    /**
     * @param array<string, string> $headers header name => value, only {@see FORWARDED} ones
     */
    private function __construct(public array $headers) {}

    /**
     * The forwardable headers `$request` carries.
     */
    public static function fromRequest(ServerRequestInterface $request): self
    {
        $headers = [];
        foreach (self::FORWARDED as $name) {
            if ($request->hasHeader($name)) {
                $headers[$name] = $request->getHeaderLine($name);
            }
        }

        return new self($headers);
    }

    /**
     * A context that forwards nothing, for a read made outside any request.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * A context forwarding `$headers`, keeping only the {@see FORWARDED} ones.
     *
     * @param array<string, string> $headers
     */
    public static function of(array $headers): self
    {
        $kept = [];
        foreach (self::FORWARDED as $name) {
            foreach ($headers as $header => $value) {
                if (\strcasecmp($header, $name) === 0) {
                    $kept[$name] = $value;
                }
            }
        }

        return new self($kept);
    }
}
