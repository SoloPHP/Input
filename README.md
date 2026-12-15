# Solo Input

[![Latest Version on Packagist](https://img.shields.io/packagist/v/solophp/input.svg)](https://packagist.org/packages/solophp/input)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-8892BF.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

Typed, validated input DTOs for PHP 8.3+. Mark a class `#[Input]` and declare its fields in the constructor. The factory validates the request and automatically casts values based on the declared property types. It calls the constructor only when the entire input is valid.

Use `#[Cast]` to select a built-in conversion, `#[Caster]` to supply a custom caster, or `#[DateFormat]` to specify a date format.

## Installation

```bash
composer require solophp/input
```

Requires PHP 8.3+, a PSR-7 implementation and a validator implementing `Solo\Contracts\Validator\ValidatorInterface` that checks a missing or `null` field by presence rules only, as the interface says since solophp/contracts 1.8 — such as [solophp/validator](https://github.com/SoloPHP/Validator) 4.2 or later.

## Example

```php
use Solo\Input\Attributes\Input;
use Solo\Input\Attributes\Source\FromRoute;
use Solo\Input\Attributes\Validate;
use Solo\Input\InputFactory;

#[Input]
final readonly class UpdateProductInput
{
    public function __construct(
        #[FromRoute]
        #[Validate('required|integer')]
        public int $id,

        #[Validate('required|string|max:255')]
        public string $name,

        #[Validate('required|numeric|min_value:0')]
        public float $price,

        #[Validate('integer|min_value:0')]
        public int $stock = 0,
    ) {
    }
}

$factory = new InputFactory($validator);

// PUT /products/{id}
$input = $factory->fromBody(UpdateProductInput::class, $request, route: ['id' => $productId]);

$input->id;    // int, from the URL path
$input->name;  // string, from the body
$input->stock; // int, 0 when the client left it out or sent no value
```

If validation fails, the factory throws one `ValidationException` with all errors keyed by input path. For example, if the request omits `price`, the error key is still `price`.

## Documentation

**[Full Documentation](https://solophp.github.io/Input/)**

- [Installation](https://solophp.github.io/Input/guide/installation)
- [Quick Start](https://solophp.github.io/Input/guide/quick-start)
- [Configuration](https://solophp.github.io/Input/guide/configuration)
- [Upgrade guide](https://solophp.github.io/Input/guide/upgrading)
- [Attributes](https://solophp.github.io/Input/features/field-attribute)
- [Type Casting](https://solophp.github.io/Input/features/type-casting)
- [Processing Stages](https://solophp.github.io/Input/features/processors)
- [Generators](https://solophp.github.io/Input/features/generators)
- [Nested Objects & Items](https://solophp.github.io/Input/features/nested-items)
- [Field Grouping](https://solophp.github.io/Input/features/grouping)
- [Validation](https://solophp.github.io/Input/features/validation)
- [Schema Export](https://solophp.github.io/Input/features/schema)
- [API Reference](https://solophp.github.io/Input/api/input-factory)

## License

MIT. See [LICENSE](LICENSE).
