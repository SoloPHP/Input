<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use ReflectionParameter;
use ReflectionProperty;
use Solo\Input\Contracts\GeneratorInterface;
use Solo\Input\FieldSource;

/**
 * Validated settings for a single constructor field.
 * Only the resolved settings survive in the shared cache.
 *
 * @internal
 */
final readonly class PropertyMetadata
{
    public string $name;
    public bool $hasDefault;

    public ?FieldSource $source;
    public string $sourceKey;
    /** @var list<string>|null */
    public ?array $pathSegments;
    public ?string $validationRules;

    public ?string $normalizer;
    /** @var array<string, mixed> */
    public array $normalizeConfig;
    public ?string $postProcessor;
    /** @var array<string, mixed> */
    public array $postProcessConfig;
    /** @var class-string<GeneratorInterface>|null */
    public ?string $generator;
    /** @var array<string, mixed> */
    public array $generatorOptions;

    /** @var class-string|null The `#[Items]` class. */
    public ?string $items;
    /**
     * @var class-string|null The `#[Items]` class of a list something other than the factory
     *                        builds — context, a generator, a post-processor: its members are checked.
     */
    public ?string $producedItems;

    public ?string $group;
    public ?string $groupMapTo;
    public bool $exclude;

    /**
     * @param class-string      $inputClass  The input class the field belongs to: a subclass for an
     *                                       inherited field, whose `$reflection` names the declaring class.
     * @param bool              $appSupplied The application supplies the value — context or a
     *                                       generator — instead of the client.
     * @param class-string|null $nested
     * @param bool              $buildsChildren The factory builds DTOs from the value: a nested
     *                                          object or an `#[Items]` list.
     */
    public function __construct(
        public string $inputClass,
        public ReflectionProperty $reflection,
        private ?ReflectionParameter $defaultParameter,
        AttributeReader $field,
        public bool $appSupplied,
        public bool $emptyToNull,
        public bool $noTrim,
        public ?string $type,
        public bool $isNullable,
        public ?string $nested,
        public bool $buildsChildren,
        public CastMetadata $cast,
    ) {
        $this->name = $reflection->name;
        $this->hasDefault = $defaultParameter !== null;
        $this->source = $field->source;
        $this->sourceKey = $field->sourceKey;
        $this->pathSegments = $field->source === FieldSource::Body ? explode('.', $field->sourceKey) : null;
        $this->validationRules = $field->rules;
        $this->group = $field->group?->name;
        $this->groupMapTo = $field->group?->mapTo;
        $this->exclude = $field->exclude;

        $this->normalizer = $field->normalize?->class;
        $this->normalizeConfig = $field->normalize->config ?? [];
        $this->postProcessor = $field->postProcess?->class;
        $this->postProcessConfig = $field->postProcess->config ?? [];
        $this->generator = $field->generator?->class;
        $this->generatorOptions = $field->generator->options ?? [];

        $this->items = $field->items?->class;
        $this->producedItems = $appSupplied || $field->postProcess !== null ? $this->items : null;
    }

    public function resetsOnNull(): bool
    {
        return !$this->isNullable && $this->hasDefault;
    }

    /** Evaluate a constructor default afresh for each explicit reset. */
    public function defaultValue(): mixed
    {
        return $this->defaultParameter?->getDefaultValue();
    }
}
