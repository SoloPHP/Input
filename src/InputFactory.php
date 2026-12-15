<?php

declare(strict_types=1);

namespace Solo\Input;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Solo\Contracts\Validator\ValidatorInterface;
use Solo\Input\Cache\InputMetadata;
use Solo\Input\Cache\PropertyMetadata;
use Solo\Input\Cache\ReflectionCache;
use Solo\Input\Exceptions\ValidationException;
use Solo\Input\Pipeline\ErrorMapper;
use Solo\Input\Pipeline\FieldValueResolver;
use Solo\Input\Pipeline\ProcessorRegistry;
use Solo\Input\Pipeline\ProvidedFields;
use Solo\Input\Pipeline\ResolvedInput;
use Solo\Input\Schema\SchemaBuilder;

/**
 * Builds input DTOs — `#[Input]` classes — from HTTP requests and arrays.
 *
 * Each field's source (body / query / route / context) is decided by its
 * attributes (`#[FromRoute]`, `#[FromContext]`, `#[FromBody]`). Without a
 * source attribute, the default is determined by the method invoked:
 * `fromBody` / `fromArray` default to body; `fromQuery` defaults to query.
 * The whole input is validated and decoded before the DTO's constructor runs
 * with the field values as named arguments.
 *
 * Example:
 * ```php
 * $input = $inputs->fromBody(
 *     UpdateProductInput::class,
 *     $request,
 *     route:   ['id' => $productId],
 *     context: ['authenticatedUserId' => $auth->id()],
 * );
 * ```
 *
 * @phpstan-import-type ValidationErrors from ValidationException
 * @phpstan-import-type FieldSchema from SchemaBuilder
 */
final class InputFactory
{
    private readonly ReflectionCache $cache;
    private readonly FieldValueResolver $fieldValues;
    private readonly ProcessorRegistry $processors;

    /**
     * @param ContainerInterface|null $container Resolves normalizer, caster,
     *        post-processor and generator classes by class name — for those
     *        with constructor dependencies. An instance passed to `register()` takes precedence.
     */
    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly bool $autoTrim = true,
        ?ContainerInterface $container = null,
    ) {
        $this->cache = ReflectionCache::shared();
        $this->processors = new ProcessorRegistry($container);
        $this->fieldValues = new FieldValueResolver($this->processors);
    }

    /**
     * Register a normalizer, caster, post-processor or generator instance for
     * dependency injection.
     * It takes precedence over the container's entry for the class.
     *
     * @param class-string $className
     */
    public function register(string $className, object $instance): self
    {
        $this->processors->register($className, $instance);
        return $this;
    }

    /**
     * Build an input DTO from the request body (POST/PUT/PATCH requests).
     *
     * @template T of object
     * @param class-string<T>      $className
     * @param array<string, mixed> $route   Consumed by #[FromRoute].
     * @param array<string, mixed> $context Consumed by #[FromContext].
     * @return T
     */
    public function fromBody(
        string $className,
        ServerRequestInterface $request,
        array $route = [],
        array $context = [],
    ): object {
        return $this->build($className, FieldSource::Body, $request, $route, $context);
    }

    /**
     * Build an input DTO from query parameters (GET requests).
     *
     * @template T of object
     * @param class-string<T>      $className
     * @param array<string, mixed> $route
     * @param array<string, mixed> $context
     * @return T
     */
    public function fromQuery(
        string $className,
        ServerRequestInterface $request,
        array $route = [],
        array $context = [],
    ): object {
        return $this->build($className, FieldSource::Query, $request, $route, $context);
    }

    /**
     * Build an input DTO from a raw array. The array plays the role of the
     * body; query is empty.
     *
     * @template T of object
     * @param class-string<T>      $className
     * @param array<string, mixed> $data
     * @param array<string, mixed> $route
     * @param array<string, mixed> $context
     * @return T
     */
    public function fromArray(
        string $className,
        array $data,
        array $route = [],
        array $context = [],
    ): object {
        return $this->build($className, FieldSource::Body, $data, $route, $context);
    }

    /**
     * Build the JSON-serializable input contract of an input class.
     *
     * One entry per field the client sends, keyed by its input key (the key
     * validation errors use): type, nullability, requiredness — including
     * conditional `required_if` — the normalized rule list, the default, and
     * where relevant the date format, enum cases and nested schemas, so a
     * frontend can treat the backend as the single source of truth. Generated
     * and `#[FromContext]` fields are not part of it. Read-only: it does not
     * process any HTTP input.
     *
     * @param  class-string $className
     * @return array<string, FieldSchema>
     */
    public function schema(string $className): array
    {
        return (new SchemaBuilder($this->cache))->build($this->cache->get($className));
    }

    /**
     * Resolve every input error before any post-processor, generator or
     * constructor runs. Finalize bottom-up so nested post-processors receive
     * complete DTOs.
     *
     * @template T of object
     * @param class-string<T> $className
     * @param ServerRequestInterface|array<string, mixed> $input
     * @param array<string, mixed> $route
     * @param array<string, mixed> $context
     * @return T
     */
    private function build(
        string $className,
        FieldSource $defaultSource,
        ServerRequestInterface|array $input,
        array $route,
        array $context,
    ): object {
        $metadata = $this->cache->get($className);
        $bags = is_array($input)
            ? new InputBags($input, $route, $context)
            : InputBags::fromRequest($input, $metadata, $defaultSource, $route, $context);
        $resolved = $this->resolve($metadata, $bags);
        if (is_array($resolved)) {
            throw new ValidationException($resolved);
        }

        /** @var T */
        return $this->finalize($resolved);
    }

    /**
     * Normalize all present fields, validate the normalized bag, then decode
     * values and children. A `""` the type cannot hold is no value, read as
     * null, so the validator checks it by presence rules alone. Pure custom
     * casters participate in this same error pass.
     * A field the input lacks and the constructor has no default for fails
     * `required`, unless the validator already reported it.
     *
     * @return ResolvedInput|ValidationErrors Only a valid subtree can be finalized.
     */
    private function resolve(InputMetadata $metadata, InputBags $bags): ResolvedInput|array
    {
        $validationRules = $metadata->validationRules;
        $values = [];
        $errors = [];
        $missing = [];

        foreach ($metadata->properties as $name => $property) {
            if ($property->generator !== null) {
                continue;
            }

            $present = false;
            $value = $bags->lookup($property, $present);
            if (!$present) {
                // Its rules go to the validator, but no value: the field stays
                // absent, and the validator decides whether it may be.
                if (!$property->hasDefault) {
                    $missing[$name] = $property;
                }
                continue;
            }

            if ($this->autoTrim && !$property->noTrim && is_string($value)) {
                $value = trim($value);
            }
            if ($property->normalizer !== null) {
                $value = $this->fieldValues->normalize($property, $value, $bags, $error);
                if ($error !== null) {
                    $errors[$name] = [$error];
                    unset($validationRules[$name]);
                    continue;
                }
            }
            if ($property->emptyToNull && is_string($value) && trim($value) === '') {
                $value = null;
            }
            // The application's "" is a value; only the client's can be none.
            if ($value === '' && $property->cast->blankIsNoValue && !$property->appSupplied) {
                $value = null;
            }

            $values[$name] = $value;
        }

        if ($validationRules !== []) {
            // Cross-field rules also see present fields without rules of their own.
            try {
                ErrorMapper::append($errors, $this->validator->validate($values, $validationRules));
            } catch (ValidationException $e) {
                ErrorMapper::append($errors, $e->getErrors());
            }
        }

        foreach ($missing as $name => $property) {
            if (!isset($errors[$name])) {
                $errors[$name] = [$this->fieldValues->missing($property)];
            }
        }

        $defaults = [];
        $children = [];
        $childErrors = [];
        foreach ($values as $name => $value) {
            if (isset($errors[$name])) {
                continue;
            }
            $property = $metadata->properties[$name];
            // A constructor default may create objects. Keep the key for provided()
            // and evaluate the expression only after the entire tree succeeds.
            if ($value === null && $property->resetsOnNull()) {
                $defaults[] = $property;
                continue;
            }
            $values[$name] = $value = $this->fieldValues->decode($property, $value, $bags, $error);
            if ($error !== null) {
                $errors[$name] = [$error];
            } elseif ($property->buildsChildren && $value !== null) {
                $pathErrors = [];
                $retain = $errors === [] && $childErrors === [];
                $children[$name] = $this->resolveChildren($property, $value, $bags->context, $retain, $pathErrors);
                if ($pathErrors !== []) {
                    $childErrors[$name] = $pathErrors;
                }
            }
        }

        if ($errors !== [] || $childErrors !== []) {
            return ErrorMapper::order($metadata, $errors, $childErrors);
        }

        return new ResolvedInput(
            metadata: $metadata,
            values: $values,
            defaults: $defaults,
            children: $children,
            route: $bags->route,
            context: $bags->context,
        );
    }

    private function finalize(ResolvedInput $resolved): object
    {
        $metadata = $resolved->metadata;
        $values = $resolved->values;
        foreach ($resolved->children as $name => $children) {
            $hydrated = [];
            foreach ($children as $child) {
                $hydrated[] = $this->finalize($child);
            }
            $values[$name] = $metadata->properties[$name]->nested !== null ? $hydrated[0] : $hydrated;
        }

        foreach ($resolved->defaults as $property) {
            $values[$property->name] = $this->fieldValues->resolveDefault($property);
        }

        foreach ($metadata->postProcessed as $property) {
            $name = $property->name;
            if (isset($values[$name])) {
                $values[$name] = $this->fieldValues->postProcess($property, $values[$name], $resolved);
            }
        }

        foreach ($metadata->generated as $property) {
            $values[$property->name] = $this->fieldValues->generate($property);
        }

        $instance = $this->fieldValues->instantiate($metadata, $values);
        // Absent keys never reach $values: what the constructor received is
        // what the request supplied.
        ProvidedFields::record($instance, $metadata, $values);

        return $instance;
    }

    /**
     * Resolve a single nested object or a list. Keep original keys for errors.
     * Valid children are collected in order only while the tree can still
     * succeed: `$retain` says whether it could when the call began, and the
     * first child error ends it and releases what was collected.
     *
     * @param array<string, mixed> $context
     * @param ValidationErrors $errors
     * @return list<ResolvedInput>
     */
    private function resolveChildren(
        PropertyMetadata $property,
        mixed $value,
        array $context,
        bool $retain,
        array &$errors,
    ): array {
        $path = $property->sourceKey;
        if (!is_array($value)) {
            $errors[$path] = [['rule' => 'array']];
            return [];
        }

        $class = $property->nested ?? $property->items;
        assert($class !== null);
        $metadata = $this->cache->get($class);
        $single = $property->nested !== null;
        $children = [];
        foreach ($single ? [$value] : $value as $index => $data) {
            $child = is_array($data) ? $this->resolve($metadata, new InputBags($data, context: $context)) : null;
            if ($child instanceof ResolvedInput) {
                if ($retain) {
                    $children[] = $child;
                }
                continue;
            }

            // Only a list item can be a non-array: a nested object was checked above.
            $prefix = $single ? $path : "{$path}.{$index}";
            if ($child === null) {
                $errors[$prefix][] = ['rule' => 'array'];
            } else {
                ErrorMapper::append($errors, $child, $prefix . '.');
            }
            $retain = false;
            $children = [];
        }

        return $children;
    }
}
