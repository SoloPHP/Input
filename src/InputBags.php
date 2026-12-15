<?php

declare(strict_types=1);

namespace Solo\Input;

use Psr\Http\Message\ServerRequestInterface;
use Solo\Input\Cache\InputMetadata;
use Solo\Input\Cache\PropertyMetadata;

/**
 * Sources available to a single DTO. Only root DTOs can read query and route
 * parameters. A child receives its own body and the application context.
 *
 * @internal
 */
final readonly class InputBags
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $route
     * @param array<string, mixed> $context
     * @param array<string, mixed> $query
     */
    public function __construct(
        private array $body,
        public array $route = [],
        public array $context = [],
        private array $query = [],
        private FieldSource $defaultSource = FieldSource::Body,
    ) {
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, mixed> $context
     */
    public static function fromRequest(
        ServerRequestInterface $request,
        InputMetadata $metadata,
        FieldSource $defaultSource,
        array $route,
        array $context,
    ): self {
        $readBody = $metadata->usesBody || ($metadata->usesDefaultSource && $defaultSource === FieldSource::Body);
        $readQuery = $metadata->usesDefaultSource && $defaultSource === FieldSource::Query;

        return new self(
            body: $readBody ? self::normaliseBody($request->getParsedBody()) : [],
            route: $route,
            context: $context,
            query: $readQuery ? $request->getQueryParams() : [],
            defaultSource: $defaultSource,
        );
    }

    /**
     * PSR-7 can return an object. A JSON round-trip also converts nested
     * stdClass instances and respects JsonSerializable implementations.
     *
     * @return array<string, mixed>
     */
    private static function normaliseBody(mixed $body): array
    {
        if (is_object($body)) {
            $body = json_decode(json_encode($body, JSON_THROW_ON_ERROR), true);
        }
        return is_array($body) ? $body : [];
    }

    /** Distinguish a supplied null from a missing key, including in a body path. */
    public function lookup(PropertyMetadata $property, bool &$present): mixed
    {
        $bag = match ($property->source ?? $this->defaultSource) {
            FieldSource::Body => $this->body,
            FieldSource::Query => $this->query,
            FieldSource::Route => $this->route,
            FieldSource::Context => $this->context,
        };

        if ($property->pathSegments === null) {
            $key = $property->sourceKey;
            $present = array_key_exists($key, $bag);
            return $present ? $bag[$key] : null;
        }

        foreach ($property->pathSegments as $segment) {
            if (!is_array($bag) || !array_key_exists($segment, $bag)) {
                $present = false;
                return null;
            }
            $bag = $bag[$segment];
        }
        $present = true;
        return $bag;
    }
}
