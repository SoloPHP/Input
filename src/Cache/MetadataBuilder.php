<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;
use Solo\Input\Attributes\Cast;
use Solo\Input\Attributes\Caster;
use Solo\Input\Attributes\EmptyToNull;
use Solo\Input\Attributes\Input;
use Solo\Input\Attributes\NoTrim;
use Solo\Input\Contracts\CasterInterface;
use Solo\Input\Contracts\GeneratorInterface;
use Solo\Input\Contracts\NormalizerInterface;
use Solo\Input\Contracts\PostProcessorInterface;
use Solo\Input\Exceptions\ConfigurationException;
use Solo\Input\FieldSource;
use Solo\Input\RuleParser;

/**
 * Builds and validates reflection metadata for one input class.
 *
 * The class carries `#[Input]`, and its fields are its constructor
 * parameters, each held by the public property of the same name — promoted
 * by this constructor or a parent's, or declared: the attributes and type are
 * read from the property, the default from the parameter. Per-field behaviour is
 * composed from individual attributes. Source attributes (`#[FromRoute]`,
 * `#[FromContext]`, `#[FromBody]`) are optional — without one the field uses
 * the default source dictated by the `InputFactory::from*()` method invoked.
 *
 * @internal
 */
final class MetadataBuilder
{
    /**
     * @param \Closure(class-string): void $loadChild Loads a child's metadata at
     *        the point its property is checked, preserving eager validation and
     *        the order of configuration errors. It guards recursive references;
     *        this builder does not cache metadata.
     */
    public function __construct(private readonly \Closure $loadChild)
    {
    }

    /**
     * @param class-string $className
     */
    public function build(string $className): InputMetadata
    {
        $reflection = new ReflectionClass($className);
        $classAttributes = AttributeReader::forClass($reflection);
        $input = AttributeReader::get($classAttributes, Input::class);
        if ($input === null) {
            throw ConfigurationException::notAnInput($className);
        }
        if (!$reflection->isInstantiable()) {
            throw ConfigurationException::notInstantiable($className);
        }
        $emptyToNull = AttributeReader::get($classAttributes, EmptyToNull::class) !== null;
        $noTrim = AttributeReader::get($classAttributes, NoTrim::class) !== null;
        $properties = [];

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $property = $reflection->hasProperty($name) ? $reflection->getProperty($name) : null;
            if ($parameter->isVariadic() || $property === null || !$property->isPublic() || $property->isStatic()) {
                throw ConfigurationException::parameterWithoutField($className, $name);
            }

            $properties[$name] = $this->buildProperty($className, $property, $parameter, $emptyToNull, $noTrim);
        }

        $this->assertNoFieldAttributesElsewhere($reflection, $properties);

        return new InputMetadata($className, $properties, $reflection, $input->partial);
    }

    /** @param class-string $inputClass */
    private function buildProperty(
        string $inputClass,
        ReflectionProperty $property,
        ReflectionParameter $parameter,
        bool $classEmptyToNull,
        bool $classNoTrim,
    ): PropertyMetadata {
        $field = new AttributeReader($property, $parameter);
        if ($field->cast !== null && $field->caster !== null) {
            throw ConfigurationException::castAndCasterConflict($property->class, $property->name);
        }
        // Generator conflicts take precedence over rule diagnostics.
        if ($field->generator !== null) {
            $this->validateHandler($property, $field->generator->class, GeneratorInterface::class, 'Generator');
            $conflict = $field->firstInputAttribute();
            if ($conflict !== null) {
                throw ConfigurationException::generatorConflict($property->class, $property->name, $conflict);
            }
        }
        $hasDefault = $parameter->isDefaultValueAvailable();
        if ($field->rules !== null) {
            $this->validateRules($property, $field->rules, $hasDefault);
        }

        $type = new TypeResolver($property, $field);
        $this->validateHandler($property, $field->caster?->class, CasterInterface::class, 'Caster');
        $this->validateHandler($property, $field->normalize?->class, NormalizerInterface::class, 'Normalize');
        $this->validateHandler($property, $field->postProcess?->class, PostProcessorInterface::class, 'PostProcess');

        if ($field->items !== null) {
            // Check the child before reporting an incompatible list declaration.
            $this->validateChildClass($property, $field->items->class, 'Items');
            if ($type->type !== null && $type->type !== 'array') {
                throw ConfigurationException::itemsRequiresArrayType($property->class, $property->name, $type->type);
            }
            $conflict = $field->firstOf(Cast::class, Caster::class);
            if ($conflict !== null) {
                throw ConfigurationException::itemsCastConflict($property->class, $property->name, $conflict);
            }
        }
        $appSupplied = $field->generator !== null || $field->source === FieldSource::Context;
        $nested = $appSupplied ? null : $type->nestedClass();
        if ($nested !== null) {
            $this->validateChildClass($property, $nested, 'nested');
        }

        // The factory builds a nested object, and a list unless the application supplies it.
        $buildsChildren = $nested !== null || (!$appSupplied && $field->items !== null);
        $cast = $type->resolve($appSupplied, $field->postProcess !== null, $buildsChildren);

        return new PropertyMetadata(
            inputClass: $inputClass,
            reflection: $property,
            defaultParameter: $hasDefault ? $parameter : null,
            field: $field,
            appSupplied: $appSupplied,
            emptyToNull: $field->emptyToNull || ($classEmptyToNull && !$appSupplied),
            noTrim: $field->noTrim || $classNoTrim || $appSupplied,
            type: $type->type,
            isNullable: $type->nullable,
            nested: $nested,
            buildsChildren: $buildsChildren,
            cast: $cast,
        );
    }

    private function validateRules(ReflectionProperty $property, string $rules, bool $hasDefault): void
    {
        $names = array_column(RuleParser::parse($rules), 'name');
        $type = $property->getType();
        if (in_array('nullable', $names, true) && $type?->allowsNull() === false) {
            throw ConfigurationException::nullableRuleWithNonNullableType(
                $property->class,
                $property->name,
                (string) $type,
            );
        }
        if ($hasDefault && in_array('required', $names, true)) {
            throw ConfigurationException::requiredWithDefault($property->class, $property->name);
        }
    }

    /** @param class-string $interface */
    private function validateHandler(
        ReflectionProperty $property,
        ?string $handler,
        string $interface,
        string $attribute,
    ): void {
        if ($handler !== null && !is_a($handler, $interface, true)) {
            throw ConfigurationException::invalidHandler(
                $property->class,
                $property->name,
                $attribute,
                $handler,
                $interface,
            );
        }
    }

    /**
     * A field attribute on a property no constructor parameter names would
     * never run: only constructor parameters are fields. Surface that as a
     * build-time failure.
     *
     * @param ReflectionClass<object>         $class
     * @param array<string, PropertyMetadata> $fields
     */
    private function assertNoFieldAttributesElsewhere(ReflectionClass $class, array $fields): void
    {
        foreach ($class->getProperties() as $property) {
            if (isset($fields[$property->getName()])) {
                continue;
            }
            $attribute = AttributeReader::firstOnProperty($property);
            if ($attribute !== null) {
                throw ConfigurationException::notAField($class->getName(), $property->getName(), $attribute);
            }
        }
    }

    /**
     * Validate the input class of an `#[Items]` list or a nested DTO, and
     * build its metadata now — otherwise its misconfiguration surfaces only
     * when a request first carries it. The loader handles caching and skips
     * classes already being built to allow recursive references.
     */
    private function validateChildClass(ReflectionProperty $property, string $child, string $kind): void
    {
        $className = $property->class;
        $propertyName = $property->name;
        if (!class_exists($child)) {
            throw ConfigurationException::invalidItems($className, $propertyName, $child, 'class does not exist');
        }

        if (!AttributeReader::isInputClass($child)) {
            throw ConfigurationException::invalidItems($className, $propertyName, $child, 'must be marked #[Input]');
        }

        if (!(new ReflectionClass($child))->isInstantiable()) {
            throw ConfigurationException::abstractClass($className, $propertyName, $kind, $child);
        }

        ($this->loadChild)($child);
    }
}
