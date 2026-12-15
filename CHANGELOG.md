# Changelog

## 1.2.0 — 2026-12-15

### Upgrading from 1.1

- The factory now throws `ConfigurationException` for Solo Input attributes on non-promoted constructor parameters. Move each attribute to the corresponding public property or promote the parameter.
- `schema()` now exports non-enum objects in defaults as `null`, including inside arrays. Use `hasDefault` to check whether a parameter declares a default.

See the [upgrade guide](https://solophp.github.io/Input/guide/upgrading#from-1-1-to-1-2) for examples.

### Fixes

- Explicit resets evaluate constructor defaults after validation. Each `new` expression creates a fresh instance. Nested DTO and item defaults retain their declared objects.
- `schema()` uses the first complete `required_if` rule even if an earlier one lacks arguments.
- The built-in date decoder reports invalid dates containing an embedded NUL byte as field errors.
- A failed recursive metadata build no longer leaves partially checked classes in the cache.

### Performance

- The factory reads only the PSR-7 sources used by the input class.
- Once the input has an error, the factory keeps no further resolved nested objects or list items while it collects the remaining errors. An invalid list item also releases the items resolved before it.
- The validation rule map and the list fields to type-check before construction are computed once per class instead of on every request.

## 1.1.0 — 2026-10-28

An empty input means one thing: `null`, and a `""` the field's type cannot hold, are no value. The factory reads such a `""` as `null` before validation, the validator checks a `null` like a missing field — by presence rules alone — and the field holds `null`, keeps its default or reports `required`. Values, absent fields and `schema()` are unchanged. See the [upgrade guide](https://solophp.github.io/Input/guide/upgrading).

### Fixes

- `#[EmptyToNull]` gives what it documents for a field with rules: `?q=` for `#[EmptyToNull] #[Validate('string|max:100')] public ?string $q` is `null`, where it failed `string` although the client sent a string.
- A rule matching the type is harmless for no value, as documented: `?done=` for `#[Validate('boolean')] public ?bool $done` is `null`, `?page=` for `#[Validate('integer')] public int $page = 1` is `1`.

### Behavior changes

- A nullable field takes `null` without `nullable` in its rules, so in a partial update a `null` clears it. Keep it from being cleared with `filled`: `#[Validate('filled|string|max:255')] public ?string $name = null`.
- A field with a default keeps it for no value — in a partial update a `null` resets it; one with neither reports `required` instead of the first rule it failed.
- A `""` for an `array` or `#[Items]` field, or for a custom caster's array type, is no value instead of `[]`. Only a `[]` the client sends is the empty list.
- Rules of your own run on no value only as presence rules: `#[Validate('accepted')] public bool $terms = false` takes `false` for `null`. Drop the default and write `required|accepted`.
- A `null` in `#[FromContext]` is no value too: `null`, the default, or `UnexpectedValueException`.
- The validator gets a `""` the type cannot hold as `null`; rule strings reach it as written, and a `nullable` you write keeps working.
- Requires `solophp/contracts` ^1.8: its `ValidatorInterface` checks a missing or `null` field by presence rules alone, and it conflicts with `solophp/validator` below 4.2, which does not.

Earlier releases are described in [GitHub Releases](https://github.com/SoloPHP/Input/releases).
