<?php

declare(strict_types=1);

namespace Solo\Input\Cache;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use Solo\Input\Pipeline\TypeGuard;

/**
 * The decoder selected for one field, its blank policy and its validation error.
 * A result guard checks values supplied by the application or a handler.
 *
 * @internal
 */
final readonly class CastMetadata
{
    /**
     * @param bool $blankIsNoValue The type cannot hold `""`: from the client, it is no value,
     *                             read as null before validation.
     * @param array{rule: string, params?: list<string>}|null $failure
     * @param class-string<BackedEnum>|null $enumClass
     * @param class-string<DateTime|DateTimeImmutable>|null $dateClass
     * @param class-string|null $custom
     * @param array<string, mixed> $config
     */
    public function __construct(
        public ?TypeGuard $resultGuard,
        public bool $blankIsNoValue = false,
        public ?array $failure = null,
        public ?string $builtIn = null,
        public ?string $enumClass = null,
        public ?string $dateClass = null,
        public ?string $dateFormat = null,
        public ?TypeGuard $memberGuard = null,
        public ?string $custom = null,
        public array $config = [],
    ) {
    }
}
