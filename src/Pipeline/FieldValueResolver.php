<?php

declare(strict_types=1);

namespace Solo\Input\Pipeline;

use Solo\Input\Cache\CastMetadata;
use Solo\Input\Cache\InputMetadata;
use Solo\Input\Cache\PropertyMetadata;
use Solo\Input\Casters\BuiltInCaster;
use Solo\Input\Exceptions\FieldValidationException;
use Solo\Input\FieldSource;
use Solo\Input\InputBags;
use Solo\Input\ProcessContext;

/**
 * Decodes and checks field values, up to the constructor call that receives
 * them.
 *
 * Client input failures become field errors; invalid application values and
 * handler results raise exceptions. Tree traversal and stage order belong to
 * InputFactory, while scalar conversions belong to BuiltInCaster.
 *
 * @internal
 */
final class FieldValueResolver
{
    private readonly BuiltInCaster $builtInCaster;

    public function __construct(private readonly ProcessorRegistry $processors)
    {
        $this->builtInCaster = new BuiltInCaster();
    }

    /**
     * Run the property's normalizer on raw input. A field rejection sets
     * `$error`; the caller has checked that a normalizer is configured.
     *
     * @param array{rule: string, params?: list<string>}|null $error
     * @param-out array{rule: string, params?: list<string>}|null $error
     */
    public function normalize(PropertyMetadata $property, mixed $value, InputBags $bags, ?array &$error): mixed
    {
        $error = null;
        $normalizer = $property->normalizer;
        assert($normalizer !== null);
        try {
            return $this->processors->normalize(
                $normalizer,
                $value,
                new ProcessContext($property->normalizeConfig, $bags->route, $bags->context),
            );
        } catch (FieldValidationException $e) {
            $error = $this->fieldFailure($property, $e);
            return null;
        }
    }

    /**
     * Apply input absence policy once, then exactly one decoder.
     * A caster's result is checked, never decoded a second time.
     *
     * @param array{rule: string, params?: list<string>}|null $error
     * @param-out array{rule: string, params?: list<string>}|null $error
     */
    public function decode(PropertyMetadata $property, mixed $value, InputBags $bags, ?array &$error): mixed
    {
        $error = null;
        // A client's "" the type cannot hold is null by now; any other "" —
        // the application's too — is a value.
        if ($value === null) {
            return $this->nullValue($property, $error);
        }

        $caster = $property->cast->custom;
        if ($caster !== null) {
            try {
                $value = $this->processors->cast(
                    $caster,
                    $value,
                    new ProcessContext($property->cast->config, $bags->route, $bags->context),
                );
            } catch (FieldValidationException $e) {
                $error = $this->fieldFailure($property, $e);
                return null;
            }
            $this->assertResult($property, $value, 'Caster', $caster);
            return $value;
        }
        if ($property->appSupplied) {
            return $this->castTrusted($property, $value);
        }
        // Children are built later; their cast has no decoder and keeps the value.
        return $this->decodeBuiltIn($property->cast, $value, $error);
    }

    /**
     * @param array{rule: string, params?: list<string>}|null $error
     * @param-out array{rule: string, params?: list<string>}|null $error
     */
    private function decodeBuiltIn(CastMetadata $cast, mixed $value, ?array &$error): mixed
    {
        $caster = $this->builtInCaster;
        $decoded = match (true) {
            $cast->builtIn !== null => $caster->cast($cast->builtIn, $value),
            $cast->enumClass !== null => $caster->castEnum($cast->enumClass, $value),
            $cast->dateClass !== null => $caster->castDate($cast->dateClass, $cast->dateFormat, $value),
            $cast->memberGuard !== null => $caster->castToMembers($cast->memberGuard, $value),
            default => $value,
        };
        $error = $decoded === null ? $cast->failure : null;

        return $decoded;
    }

    /** Constructor defaults are already typed, including nested objects. */
    public function resolveDefault(PropertyMetadata $property): mixed
    {
        $value = $property->defaultValue();
        if ($property->items !== null) {
            $this->checkItems($property, $property->items, $value);
        }

        return $value;
    }

    /**
     * Run the property's post-processor on a decoded value and check what it
     * returned.
     */
    public function postProcess(PropertyMetadata $property, mixed $value, ResolvedInput $node): mixed
    {
        $handler = $property->postProcessor;
        assert($handler !== null);
        $value = $this->processors->postProcess(
            $handler,
            $value,
            new ProcessContext($property->postProcessConfig, $node->route, $node->context),
        );
        $this->assertResult($property, $value, 'PostProcess', $handler);

        return $value;
    }

    /**
     * Run the property's generator; its value is checked like any other the
     * application supplies.
     */
    public function generate(PropertyMetadata $property): mixed
    {
        $generator = $property->generator;
        assert($generator !== null);
        $value = $this->processors->runGenerator($generator, $property->generatorOptions);

        if ($value === null && $property->resetsOnNull()) {
            return $this->resolveDefault($property);
        }
        return $this->castTrusted($property, $value);
    }

    /**
     * Check what something other than a built-in decoder produced: a handler
     * — `#[$attribute($handler)]` — or the application.
     */
    private function assertResult(
        PropertyMetadata $property,
        mixed $value,
        ?string $attribute = null,
        ?string $handler = null,
    ): void {
        if ($property->cast->resultGuard?->accepts($value) === false) {
            throw $this->wrongType(
                $property,
                $value,
                $attribute === null ? null : "#[{$attribute}({$handler})] returned",
            );
        }
        if ($property->producedItems !== null) {
            $this->checkItems($property, $property->producedItems, $value);
        }
    }

    /**
     * Cast a value the application supplied (context, generator). One that
     * does not fit the declared type is a programming error, not a client
     * mistake, so it raises instead of becoming a validation error. A
     * context value is checked in the resolve pass — after the
     * normalizers, before any post-processor or generator runs —
     * a generated one as its generator returns.
     */
    private function castTrusted(PropertyMetadata $property, mixed $value): mixed
    {
        if ($value === null) {
            return $this->nullValue($property, $error);
        }
        $cast = $this->decodeBuiltIn($property->cast, $value, $error);
        if ($error !== null) {
            throw $this->doesNotFit($property, $error['rule']);
        }
        $this->assertResult($property, $cast);

        return $cast;
    }

    /**
     * Call the constructor with the decoded values as named arguments; a
     * field the input lacked takes its default. A list something other than
     * the factory built is checked again: its members may be references
     * another handler changed after the first check.
     *
     * @param array<string, mixed> $values
     */
    public function instantiate(InputMetadata $metadata, array $values): object
    {
        foreach ($metadata->producedLists as $property) {
            if (isset($values[$property->name])) {
                assert($property->producedItems !== null);
                $this->checkItems($property, $property->producedItems, $values[$property->name]);
            }
        }

        return $metadata->reflection->newInstanceArgs($values);
    }

    /**
     * What a field the input lacks and the constructor has no default for
     * means: `required` for the client — or, where the application supplies
     * the value, a programming error.
     *
     * @return array{rule: string}
     */
    public function missing(PropertyMetadata $property): array
    {
        if ($property->appSupplied) {
            throw new \UnexpectedValueException(sprintf(
                "%s is missing, but %s::\$%s has no default.",
                $this->describeValue($property),
                $property->inputClass,
                $property->name,
            ));
        }

        return ['rule' => 'required'];
    }

    /**
     * Null without a pending reset: null itself or — where
     * the application supplies the value — an exception. A client's null
     * otherwise fails `required`.
     *
     * @param array{rule: string, params?: list<string>}|null $error
     * @param-out array{rule: string, params?: list<string>}|null $error
     */
    private function nullValue(PropertyMetadata $property, ?array &$error): mixed
    {
        if ($property->isNullable) {
            return null;
        }
        if ($property->appSupplied) {
            throw $this->emptyValue($property);
        }
        $error = ['rule' => 'required'];

        return null;
    }

    /**
     * A handler's field rejection: the client's error, or — for a value the
     * application supplied — a programming error.
     *
     * @return array{rule: string, params?: list<string>}
     */
    private function fieldFailure(PropertyMetadata $property, FieldValidationException $error): array
    {
        if ($property->appSupplied) {
            throw $this->doesNotFit($property, $error->rule, $error);
        }
        return $error->error();
    }

    private function emptyValue(PropertyMetadata $property): \UnexpectedValueException
    {
        return new \UnexpectedValueException(sprintf(
            "%s is empty, but %s::\$%s is neither nullable nor has a default.",
            $this->describeValue($property),
            $property->inputClass,
            $property->name,
        ));
    }

    private function doesNotFit(
        PropertyMetadata $property,
        string $rule,
        ?\Throwable $previous = null,
    ): \UnexpectedValueException {
        return new \UnexpectedValueException(sprintf(
            "%s does not fit %s::\$%s (%s).",
            $this->describeValue($property),
            $property->inputClass,
            $property->name,
            $rule,
        ), 0, $previous);
    }

    /**
     * @param string|null $subject What produced the value, with its verb;
     *                             by default the value's origin and "is".
     */
    private function wrongType(
        PropertyMetadata $property,
        mixed $value,
        ?string $subject = null,
    ): \UnexpectedValueException {
        return new \UnexpectedValueException(sprintf(
            "%s %s, which does not fit %s::\$%s (%s).",
            $subject ?? $this->describeValue($property) . ' is',
            get_debug_type($value),
            $property->inputClass,
            $property->name,
            (string) $property->type,
        ));
    }

    /**
     * Where a value that does not fit its property came from — for the
     * exception: its generator, the context, or the input.
     */
    private function describeValue(PropertyMetadata $property): string
    {
        return match (true) {
            $property->generator !== null => "Value generated by {$property->generator}",
            $property->source === FieldSource::Context => "Context value '{$property->sourceKey}'",
            default => "Value of '{$property->sourceKey}'",
        };
    }

    /**
     * `#[Items]` on a list something other than the factory built — context,
     * a generator, a post-processor — names the class of its members: each
     * element is checked, none is built from an array.
     *
     * @param class-string $itemClass
     */
    private function checkItems(PropertyMetadata $property, string $itemClass, mixed $value): void
    {
        // A nullable list may be null.
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (!$item instanceof $itemClass) {
                    throw new \UnexpectedValueException(sprintf(
                        "%s holds %s at key %s, but %s::\$%s lists %s.",
                        $this->describeValue($property),
                        get_debug_type($item),
                        $key,
                        $property->inputClass,
                        $property->name,
                        $itemClass,
                    ));
                }
            }
        }
    }
}
