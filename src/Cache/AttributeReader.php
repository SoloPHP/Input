<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;
use Solo\Input\Attributes\Cast;
use Solo\Input\Attributes\Caster;
use Solo\Input\Attributes\DateFormat;
use Solo\Input\Attributes\EmptyToNull;
use Solo\Input\Attributes\Exclude;
use Solo\Input\Attributes\Generator;
use Solo\Input\Attributes\Group;
use Solo\Input\Attributes\Input;
use Solo\Input\Attributes\Items;
use Solo\Input\Attributes\NoTrim;
use Solo\Input\Attributes\Normalize;
use Solo\Input\Attributes\PostProcess;
use Solo\Input\Attributes\Source\FromBody;
use Solo\Input\Attributes\Source\FromContext;
use Solo\Input\Attributes\Source\FromRoute;
use Solo\Input\Attributes\Validate;
use Solo\Input\Exceptions\ConfigurationException;
use Solo\Input\FieldSource;

/**
 * Reads Solo Input declarations. Foreign attributes are never instantiated.
 *
 * @phpstan-type Attributes array<class-string, ReflectionAttribute<object>>
 * @internal
 */
final class AttributeReader
{
    private const array SOURCES = [FromRoute::class, FromContext::class, FromBody::class];
    private const array CLASS_ATTRIBUTES = [Input::class, EmptyToNull::class, NoTrim::class];

    // The order also determines which attribute is named first in diagnostics.
    private const array INPUT_ATTRIBUTES = [
        ...self::SOURCES, Validate::class, Cast::class, Caster::class, DateFormat::class,
        EmptyToNull::class, NoTrim::class, Normalize::class, PostProcess::class, Items::class,
    ];
    private const array PROPERTY_ATTRIBUTES = [
        ...self::INPUT_ATTRIBUTES, Generator::class, Group::class, Exclude::class,
    ];
    private const string ATTRIBUTE_NAMESPACE = 'Solo\\Input\\Attributes\\';

    /** @var array<string, bool> */
    private static array $inputClasses = [];

    public readonly ?string $rules;
    public readonly ?Cast $cast;
    public readonly ?Caster $caster;
    public readonly ?DateFormat $format;
    public readonly ?Normalize $normalize;
    public readonly ?PostProcess $postProcess;
    public readonly ?Generator $generator;
    public readonly ?Items $items;
    public readonly ?Group $group;
    public readonly bool $exclude;
    public readonly bool $emptyToNull;
    public readonly bool $noTrim;
    public readonly ?FieldSource $source;
    public readonly string $sourceKey;

    /** @var Attributes */
    private readonly array $attributes;

    public function __construct(ReflectionProperty $property, ReflectionParameter $parameter)
    {
        if (!$parameter->isPromoted()) {
            self::checkParameter($parameter, $property);
        }
        $attributes = self::collect($property);
        $this->attributes = $attributes;
        $this->rules = self::get($attributes, Validate::class)?->rules;
        $this->cast = self::get($attributes, Cast::class);
        $this->caster = self::get($attributes, Caster::class);
        $this->format = self::get($attributes, DateFormat::class);
        $this->normalize = self::get($attributes, Normalize::class);
        $this->postProcess = self::get($attributes, PostProcess::class);
        $this->generator = self::get($attributes, Generator::class);
        $this->items = self::get($attributes, Items::class);
        $this->group = self::get($attributes, Group::class);
        $this->exclude = self::get($attributes, Exclude::class) !== null;
        $this->emptyToNull = self::get($attributes, EmptyToNull::class) !== null;
        $this->noTrim = self::get($attributes, NoTrim::class) !== null;
        [$this->source, $this->sourceKey] = $this->source($property);
    }

    /**
     * The nearest declaration wins independently for each class attribute.
     *
     * @param ReflectionClass<object> $class
     * @return Attributes
     */
    public static function forClass(ReflectionClass $class): array
    {
        $found = [];
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            $found += self::collect($current);
        }
        return $found;
    }

    /**
     * @param ReflectionClass<object>|ReflectionProperty $target
     * @return Attributes
     */
    private static function collect(ReflectionClass|ReflectionProperty $target): array
    {
        $owner = $target instanceof ReflectionProperty ? $target->class : $target->name;
        $property = $target instanceof ReflectionProperty ? $target->name : null;
        $found = [];
        foreach ($target->getAttributes() as $attribute) {
            $known = self::knownAttribute($attribute->getName(), $owner, $property);
            if ($known !== null) {
                $found[$known] ??= $attribute;
            }
        }
        return $found;
    }

    private static function checkParameter(ReflectionParameter $parameter, ReflectionProperty $property): void
    {
        $owner = $parameter->getDeclaringClass()->name ?? $property->class;
        foreach ($parameter->getAttributes() as $attribute) {
            $known = self::knownAttribute($attribute->getName(), $owner, $property->name);
            if ($known !== null) {
                throw ConfigurationException::attributeOnParameter($owner, $property->name, self::shortName($known));
            }
        }
    }

    /**
     * @template T of object
     * @param Attributes $attributes
     * @param class-string<T> $class
     * @return T|null
     */
    public static function get(array $attributes, string $class): ?object
    {
        if (!isset($attributes[$class])) {
            return null;
        }
        $instance = $attributes[$class]->newInstance();
        assert($instance instanceof $class);
        return $instance;
    }

    public static function firstOnProperty(ReflectionProperty $property): ?string
    {
        return self::firstPresent(self::collect($property), self::PROPERTY_ATTRIBUTES);
    }

    public function firstInputAttribute(): ?string
    {
        return $this->firstOf(...self::INPUT_ATTRIBUTES);
    }

    /** The short name of the first of `$classes` the field carries. */
    public function firstOf(string ...$classes): ?string
    {
        return self::firstPresent($this->attributes, $classes);
    }

    /**
     * @param Attributes $attributes
     * @param array<string> $classes
     */
    private static function firstPresent(array $attributes, array $classes): ?string
    {
        foreach ($classes as $class) {
            if (isset($attributes[$class])) {
                return self::shortName($class);
            }
        }
        return null;
    }

    /** @return array{?FieldSource, string} */
    private function source(ReflectionProperty $property): array
    {
        $declared = [];
        foreach (self::SOURCES as $source) {
            if (isset($this->attributes[$source])) {
                $declared[] = $source;
            }
        }
        if ($declared === []) {
            return [null, $property->name];
        }
        if (count($declared) > 1) {
            $names = array_map(self::shortName(...), $declared);
            throw ConfigurationException::multipleSources($property->class, $property->name, $names);
        }

        $attribute = self::get($this->attributes, $declared[0]);
        if ($attribute instanceof FromRoute) {
            return [FieldSource::Route, $attribute->key ?? $property->name];
        }
        if ($attribute instanceof FromContext) {
            return [FieldSource::Context, $attribute->key];
        }
        assert($attribute instanceof FromBody);
        return [FieldSource::Body, $attribute->path];
    }

    /** Check only the marker. Probing a type must not instantiate its attributes. */
    public static function isInputClass(string $class): bool
    {
        if (isset(self::$inputClasses[$class])) {
            return self::$inputClasses[$class];
        }
        if (class_exists($class)) {
            for ($current = new ReflectionClass($class); $current !== false; $current = $current->getParentClass()) {
                if ($current->getAttributes(Input::class) !== []) {
                    return self::$inputClasses[$class] = true;
                }
            }
        }
        return self::$inputClasses[$class] = false;
    }

    /** @return class-string|null */
    private static function knownAttribute(string $name, string $owner, ?string $property): ?string
    {
        $known = $property === null ? self::CLASS_ATTRIBUTES : self::PROPERTY_ATTRIBUTES;
        if (in_array($name, $known, true)) {
            return $name;
        }
        if (strncasecmp($name, self::ATTRIBUTE_NAMESPACE, strlen(self::ATTRIBUTE_NAMESPACE)) !== 0) {
            return null;
        }

        // PHP class names are case-insensitive. A misplaced attribute may
        // also have a valid short name under a different namespace.
        $short = self::shortName($name);
        $suggestion = null;
        foreach ($known as $class) {
            if (strcasecmp($name, $class) === 0) {
                return $class;
            }
            if (strcasecmp($short, self::shortName($class)) === 0) {
                $suggestion = $class;
            }
        }
        throw ConfigurationException::unknownAttribute($owner, $property, $name, $suggestion);
    }

    private static function shortName(string $class): string
    {
        return substr((string) strrchr($class, '\\'), 1);
    }
}
