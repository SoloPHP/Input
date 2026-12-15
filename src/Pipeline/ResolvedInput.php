<?php

declare(strict_types=1);

namespace Solo\Input\Pipeline;

use Solo\Input\Cache\InputMetadata;
use Solo\Input\Cache\PropertyMetadata;

/**
 * Normalized, validated and decoded input awaiting finalization.
 * Children are finalized into DTOs only after the entire tree is valid.
 *
 * @internal
 */
final readonly class ResolvedInput
{
    /**
     * @param array<string, mixed>                 $values   Present fields
     * @param list<PropertyMetadata>               $defaults Explicit resets to evaluate after validation
     * @param array<string, list<ResolvedInput>>   $children Per property, in input order
     * @param array<string, mixed>                 $route    Route available to this node's post-processors
     * @param array<string, mixed>                 $context  Application context passed through the tree
     */
    public function __construct(
        public InputMetadata $metadata,
        public array $values,
        public array $defaults,
        public array $children,
        public array $route,
        public array $context,
    ) {
    }
}
