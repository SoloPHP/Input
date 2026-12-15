<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use ReflectionClass;
use Solo\Input\FieldSource;

/**
 * Cached metadata for an input class
 *
 * @internal
 */
final readonly class InputMetadata
{
    /**
     * Every property name, in declaration order — the set `provided()`
     * records for a DTO the request supplied in full.
     *
     * @var array<string, true>
     */
    public array $names;

    /** @var list<PropertyMetadata> */
    public array $generated;

    /** @var list<PropertyMetadata> */
    public array $postProcessed;

    /** @var array<string, list<PropertyMetadata>> */
    public array $groups;

    /** @var array<string, string> Original rule strings, including absent fields. */
    public array $validationRules;

    /** @var list<PropertyMetadata> Lists to recheck before construction. */
    public array $producedLists;

    public bool $usesDefaultSource;
    public bool $usesBody;

    /**
     * @param class-string $className
     * @param array<string, PropertyMetadata> $properties
     * @param ReflectionClass<covariant object> $reflection
     */
    public function __construct(
        public string $className,
        public array $properties,
        public ReflectionClass $reflection,
        public bool $partial,
    ) {
        $this->names = array_fill_keys(array_keys($properties), true);
        $rules = [];
        $lists = [];
        $generated = [];
        $postProcessed = [];
        $groups = [];
        $usesDefaultSource = false;
        $usesBody = false;
        foreach ($properties as $name => $property) {
            if ($property->generator !== null) {
                $generated[] = $property;
            } elseif ($property->source === null) {
                $usesDefaultSource = true;
            } elseif ($property->source === FieldSource::Body) {
                $usesBody = true;
            }
            if ($property->validationRules !== null) {
                $rules[$name] = $property->validationRules;
            }
            if ($property->producedItems !== null) {
                $lists[] = $property;
            }
            if ($property->postProcessor !== null) {
                $postProcessed[] = $property;
            }
            if ($property->group !== null) {
                $groups[$property->group][] = $property;
            }
        }

        $this->validationRules = $rules;
        $this->producedLists = $lists;
        $this->generated = $generated;
        $this->postProcessed = $postProcessed;
        $this->groups = $groups;
        $this->usesDefaultSource = $usesDefaultSource;
        $this->usesBody = $usesBody;
    }
}
