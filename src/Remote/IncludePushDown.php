<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Server\Server;

/**
 * Splits the include paths that continue past a boundary hop between the owner and the
 * caller.
 *
 * For `?include=contacts.organisation.owner` read from a server holding `contacts` as a
 * remote type, the remaining paths are `organisation.owner`. The owner is sent the longest
 * prefix of each that stays on it: segments whose related types the owner serves itself,
 * with a descriptor on the caller from the same owner. The first segment leading to a type
 * the owner doesn't serve stops the push-down, and the caller loads that segment from the
 * linkage the owner returned. So no owner calls back into the caller to finish a path.
 *
 * The caller's `fields[<type>]` for each type in the pushed part go along, widened by the
 * relations the paths walk from that type, so the linkage the caller needs comes back.
 */
final class IncludePushDown
{
    /**
     * @param \Closure(string): ?RemoteTypeDescriptor $descriptorOf the caller's descriptor of a type, `null` when it isn't a remote type
     */
    public function __construct(private readonly \Closure $descriptorOf) {}

    /**
     * A push-down over the remote types `$server` registers.
     */
    public static function forServer(Server $server): self
    {
        $resources = $server->resources();

        return new self(static fn(string $type): ?RemoteTypeDescriptor => $resources->remoteType($type));
    }

    /**
     * Splits `$paths`, include paths relative to a resource of `$root`, and selects the
     * fieldsets `$request` asks for along the pushed part.
     *
     * @param list<string> $paths
     */
    public function split(RemoteTypeDescriptor $root, array $paths, ?JsonApiRequestInterface $request = null): PushDown
    {
        $include = [];
        $kept = [];
        $types = [$root->type];
        /** @var array<string, list<string>> $walked type => the relations a path walks from it */
        $walked = [];

        foreach ($paths as $path) {
            $current = [$root];
            $pushed = [];
            $stopped = false;
            foreach (\explode('.', $path) as $segment) {
                $relatedTypes = [];
                $served = true;
                foreach ($current as $descriptor) {
                    $walked[$descriptor->type] ??= [];
                    if (!\in_array($segment, $walked[$descriptor->type], true)) {
                        $walked[$descriptor->type][] = $segment;
                    }
                    $relation = $descriptor->relation($segment);
                    if ($relation === null) {
                        continue;
                    }
                    foreach ($relation->relatedTypes as $relatedType) {
                        $relatedTypes[$relatedType] = true;
                        $served = $served && $relation->ownerServes($relatedType);
                    }
                }
                if ($relatedTypes === [] || !$served) {
                    $stopped = true;

                    break;
                }

                // The caller renders the owner's copy only of a type it holds as a remote
                // type of the same owner; it loads any other type itself.
                $next = [];
                foreach (\array_keys($relatedTypes) as $relatedType) {
                    $descriptor = ($this->descriptorOf)((string) $relatedType);
                    if ($descriptor === null || $descriptor->owner !== $root->owner) {
                        $next = null;

                        break;
                    }
                    $next[] = $descriptor;
                }
                if ($next === null) {
                    $stopped = true;

                    break;
                }

                $pushed[] = $segment;
                foreach ($next as $descriptor) {
                    if (!\in_array($descriptor->type, $types, true)) {
                        $types[] = $descriptor->type;
                    }
                }
                $current = $next;
            }

            if ($pushed !== []) {
                $prefix = \implode('.', $pushed);
                if (!\in_array($prefix, $include, true)) {
                    $include[] = $prefix;
                }
            }
            if ($stopped && \count($pushed) < \count(\explode('.', $path)) && !\in_array($path, $kept, true)) {
                $kept[] = $path;
            }
        }

        return new PushDown($include, $kept, $types, $request === null ? [] : self::fields($types, $walked, $request));
    }

    /**
     * The `fields[<type>]` the request names for each type, widened by the relations the
     * include paths walk from it.
     *
     * @param list<string>                $types
     * @param array<string, list<string>> $walked
     *
     * @return array<string, string>
     */
    private static function fields(array $types, array $walked, JsonApiRequestInterface $request): array
    {
        $requested = $request->requestedFieldsetTypes();
        $fields = [];
        foreach ($types as $type) {
            if (!\in_array($type, $requested, true)) {
                continue;
            }
            $members = \array_values(\array_filter($request->getIncludedFields($type), static fn(string $member): bool => $member !== ''));
            foreach ($walked[$type] ?? [] as $relation) {
                if (!\in_array($relation, $members, true)) {
                    $members[] = $relation;
                }
            }
            $fields[$type] = \implode(',', $members);
        }

        return $fields;
    }
}
