<?php

namespace Shabrani\ImageEngine\Support;

use Shabrani\ImageEngine\Contracts\Purpose;

/**
 * The application's purpose enum, as named in `image-engine.purposes`.
 */
final class Purposes
{
    /**
     * @return class-string<Purpose>
     */
    public static function enum(): string
    {
        $enum = config('image-engine.purposes');

        if (! is_string($enum) || ! is_subclass_of($enum, Purpose::class)) {
            throw new \LogicException('Set image-engine.purposes to a string-backed enum that implements '.Purpose::class.'.');
        }

        return $enum;
    }

    /**
     * @return list<Purpose>
     */
    public static function all(): array
    {
        return self::enum()::cases();
    }

    public static function tryFrom(mixed $value): ?Purpose
    {
        return is_string($value) ? self::enum()::tryFrom($value) : null;
    }
}
