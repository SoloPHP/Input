---
layout: home

hero:
  name: Solo Input
  text: Typed, validated input DTOs
  tagline: Solo Input validates HTTP input and automatically casts values based on declared property types before calling your DTO’s constructor.
  image:
    src: /logo.svg
    alt: Solo Input
  actions:
    - theme: brand
      text: Get Started
      link: /guide/installation
    - theme: alt
      text: View on GitHub
      link: https://github.com/SoloPHP/Input

features:
  - icon: 🧱
    title: Plain, immutable classes
    details: 'An input DTO is a #[Input] class whose constructor parameters are its fields — a final readonly class, no base class to extend. The factory calls the constructor once the whole input is valid.'
  - icon: 🎯
    title: Explicit source binding
    details: 'The default source comes from the factory method (body / query). #[FromRoute], #[FromContext] and #[FromBody] override it per field. No implicit merging.'
  - icon: 🔄
    title: Automatic type casting
    details: 'An int property accepts "12" and rejects "12abc". Use #[Cast] to select a built-in conversion or #[Caster] to supply your own.'
  - icon: ✅
    title: All errors at once
    details: 'One ValidationException contains all errors, keyed by input path. A missing city in an address appears under address.city. An invalid quantity in the first item appears under items.0.quantity.'
  - icon: 🔧
    title: Processing stages
    details: 'Use attributes to normalize raw input before validation, post-process decoded values, or generate fields after validation succeeds.'
  - icon: 🪆
    title: Nested DTOs
    details: 'A field typed with an #[Input] class is a nested object; #[Items] makes a list of them.'
  - icon: 🩹
    title: PATCH-ready
    details: 'Inputs::provided() tells a field the client sent — even as null — from one left at its default; Inputs::toArray($input, onlyProvided: true) is the change set, and the default for a class marked #[Input(partial: true)].'
  - icon: 📐
    title: Schema export
    details: 'schema() describes each field by its input key and includes types, validation rules, defaults, date formats, enum cases and nested schemas.'
---

<style>
/* On .VPHome, not :root: the build puts the theme's own :root defaults after this rule */
.VPHome {
  --vp-home-hero-name-color: transparent;
  --vp-home-hero-name-background: linear-gradient(135deg, #10b981 0%, #3b82f6 100%);
  --vp-home-hero-image-background-image: linear-gradient(135deg, #10b98130 0%, #3b82f630 100%);
  --vp-home-hero-image-filter: blur(44px);
}

.VPHero .VPImage {
  max-width: 200px;
  max-height: 200px;
}
</style>

## Quick Example

```php
use Solo\Input\Attributes\{Generator, Input, Validate};
use Solo\Input\Attributes\Source\FromRoute;

#[Input]
final readonly class UpdateProductInput
{
    public function __construct(
        // PUT /products/{id}
        #[FromRoute]
        #[Validate('required|integer|exists:products,id')]
        public int $id,
        #[Validate('required|string|max:255')]
        public string $name,
        #[Validate('required|numeric|min_value:0')]
        public float $price,
        #[Generator(UuidGenerator::class)]
        public string $revision,
        #[Validate('integer|min_value:0')]
        public int $stock = 0,
    ) {
    }
}

$input = $factory->fromBody(UpdateProductInput::class, $request, route: ['id' => $productId]);

$input->id;        // int — from the URL path
$input->name;      // string — from the body
$input->price;     // float — "12.50" becomes 12.5
$input->revision;  // string — generated
$input->stock;     // int — 0 when the client left it out
```

## Installation

```bash
composer require solophp/input
```

**Requirements:** PHP 8.3+, a PSR-7 implementation, a validator implementing `Solo\Contracts\Validator\ValidatorInterface`.
