<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Solo\Input\Attributes\Cast;
use Solo\Input\Attributes\Caster;
use Solo\Input\Attributes\DateFormat;
use Solo\Input\Attributes\Items;
use Solo\Input\Casters\BuiltInCaster;
use Solo\Input\Exceptions\ConfigurationException;
use Solo\Input\Pipeline\TypeGuard;

/**
 * Resolves relative names in the declaring class and chooses a decoder once,
 * when the property's metadata is built.
 *
 * @internal
 */
final readonly class TypeResolver
{
    /**
     * `#[Cast]` type → acceptable PHP types for the target property. An int
     * result widens losslessly into a float property, a float result does not
     * narrow into an int one; `mixed` accepts every cast.
     */
    private const array CAST_COMPATIBILITY = [
        'int'     => ['int', 'float'],
        'float'   => ['float'],
        'bool'    => ['bool'],
        'string'  => ['string'],
        'array'   => ['array', 'iterable'],
        'json'    => ['string'],
        'decimal' => ['string'],
    ];

    /**
     * Type → the validator rule a value that is not of it fails, widest first
     * (a string accepts any scalar, a float any number): a union reports the
     * first of its members.
     */
    private const array TYPE_RULES = [
        'string'   => 'string',
        'float'    => 'numeric',
        'int'      => 'integer',
        'bool'     => 'boolean',
        'true'     => 'boolean',
        'false'    => 'boolean',
        'array'    => 'array',
        'iterable' => 'array',
    ];

    /**
     * Date type (lower-case) → the class a date property is built as.
     * `DateTimeInterface` gets the immutable implementation.
     */
    private const array DATETIME_TYPES = [
        'datetimeimmutable' => DateTimeImmutable::class,
        'datetime'          => DateTime::class,
        'datetimeinterface' => DateTimeImmutable::class,
    ];

    public ?string $type;
    public bool $nullable;
    private ?string $classType;

    private ?Caster $caster;
    private ?DateFormat $format;
    private ?string $explicitCast;
    /** @var class-string<DateTime|DateTimeImmutable>|null */
    private ?string $dateClass;

    public function __construct(private ReflectionProperty $property, AttributeReader $field)
    {
        $type = $property->getType();
        $this->nullable = $type?->allowsNull() ?? true;
        $this->type = $type instanceof ReflectionNamedType ? $type->getName() : $type?->__toString();
        $this->caster = $field->caster;
        $this->format = $field->format;

        // Unions and intersections never probe the autoloader.
        $this->classType = $type instanceof ReflectionNamedType && !$type->isBuiltin()
            ? TypeGuard::resolveName($type->getName(), $property->class)
            : null;

        $this->explicitCast = $field->cast !== null ? $this->validateCast($field->cast) : null;
        if ($field->format !== null) {
            $conflict = $field->firstOf(Cast::class, Caster::class, Items::class);
            if ($conflict !== null) {
                throw ConfigurationException::dateFormatConflict($property->class, $property->name, $conflict);
            }
        }
        $this->dateClass = $field->cast === null && $field->caster === null ? $this->resolveDateClass() : null;
    }

    /** @return list<string> Named alternatives only. An intersection cannot accept a scalar. */
    private function members(): array
    {
        $type = $this->property->getType();
        if ($type instanceof ReflectionNamedType) {
            return [$type->getName()];
        }
        $names = [];
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType) {
                    $names[] = $member->getName();
                }
            }
        }
        return $names;
    }

    private function validateCast(Cast $cast): string
    {
        $type = strtolower($cast->type);
        $class = $this->property->class;
        $name = $this->property->name;
        if (!BuiltInCaster::isBuiltIn($type)) {
            if (class_exists($cast->type)) {
                throw ConfigurationException::castExpectsBuiltInType($class, $name, $cast->type);
            }
            throw ConfigurationException::unknownCastType($class, $name, $cast->type);
        }
        $compatible = [...self::CAST_COMPATIBILITY[$type], 'mixed'];
        if ($this->type !== null && array_intersect($this->members(), $compatible) === []) {
            throw ConfigurationException::castTypeMismatch($class, $name, $cast->type, $this->type);
        }

        return $type;
    }

    /** @return class-string<DateTime|DateTimeImmutable>|null */
    private function resolveDateClass(): ?string
    {
        $date = self::DATETIME_TYPES[strtolower($this->classType ?? '')] ?? null;
        if ($this->format === null || $date !== null) {
            return $date;
        }
        if ($this->type !== null && $this->type !== 'mixed') {
            throw ConfigurationException::dateFormatRequiresDateType(
                $this->property->class,
                $this->property->name,
                $this->type,
            );
        }
        return DateTimeImmutable::class;
    }

    /** @return class-string|null A nested DTO the factory must construct. */
    public function nestedClass(): ?string
    {
        $class = $this->classType;
        if ($class === null || $this->caster !== null || !AttributeReader::isInputClass($class)) {
            return null;
        }

        /** @var class-string $class Checked by isInputClass(). */
        return $class;
    }

    /**
     * `blankIsNoValue` says what the type holds. Whether a `""` comes from
     * the client, where the rule applies, is the factory's concern.
     */
    public function resolve(bool $appSupplied, bool $postProcessed, bool $buildsChildren): CastMetadata
    {
        $caster = $this->caster;
        $guard = $caster !== null || $appSupplied || $postProcessed ? $this->guard() : null;
        if ($caster !== null) {
            return new CastMetadata(
                $guard,
                blankIsNoValue: $guard?->accepts('') === false,
                custom: $caster->class,
                config: $caster->config,
            );
        }
        if ($buildsChildren) {
            return new CastMetadata($guard, blankIsNoValue: true);
        }
        if ($this->dateClass !== null) {
            $format = $this->format?->format;
            return new CastMetadata(
                $guard,
                blankIsNoValue: true,
                failure: $format === null ? ['rule' => 'date'] : ['rule' => 'date_format', 'params' => [$format]],
                dateClass: $this->dateClass,
                dateFormat: $format,
            );
        }

        // A class named json or decimal is not an explicit cast.
        $cast = $this->explicitCast ?? match ($this->type) {
            'int', 'float', 'bool', 'string', 'array', 'iterable' => $this->type,
            default => null,
        };
        if ($cast !== null) {
            $failure = match ($cast) {
                'array', 'iterable' => null,
                'json' => ['rule' => 'json'],
                'decimal' => ['rule' => 'numeric'],
                default => ['rule' => self::TYPE_RULES[$cast]],
            };
            return new CastMetadata(
                $guard,
                blankIsNoValue: BuiltInCaster::BLANK[$cast] !== '',
                failure: $failure,
                builtIn: $cast,
            );
        }
        $enum = $this->classType;
        if ($enum !== null && is_subclass_of($enum, BackedEnum::class)) {
            $cases = array_column($enum::cases(), 'value');
            return new CastMetadata(
                $guard,
                blankIsNoValue: !in_array('', $cases, true),
                failure: ['rule' => 'in', 'params' => array_map('strval', $cases)],
                enumClass: $enum,
            );
        }

        if ($this->type === null || $this->type === 'mixed') {
            return new CastMetadata($guard);
        }

        // Union members and literal booleans use the widest accepted type's error.
        $members = $this->members();
        $rule = current(array_intersect_key(self::TYPE_RULES, array_flip($members)));
        if ($rule === false) {
            if (!$appSupplied) {
                throw ConfigurationException::unproducibleType(
                    $this->property->class,
                    $this->property->name,
                    $this->type,
                );
            }
            return new CastMetadata($guard);
        }

        $guard ??= $this->guard();
        return new CastMetadata(
            $guard,
            blankIsNoValue: $guard?->accepts('') === false,
            failure: ['rule' => $rule],
            memberGuard: $guard,
        );
    }

    private function guard(): ?TypeGuard
    {
        return TypeGuard::fromType($this->property->getType(), $this->property->class);
    }
}
