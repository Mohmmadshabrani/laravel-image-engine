<?php

namespace Shabrani\ImageEngine\Enums;

/**
 * File types the engine accepts, each recognised by its magic bytes.
 */
enum MediaType: string
{
    case Jpeg = 'image/jpeg';
    case Png = 'image/png';
    case Webp = 'image/webp';

    /**
     * @return list<string>
     */
    public function extensions(): array
    {
        return match ($this) {
            self::Jpeg => ['jpg', 'jpeg'],
            self::Png => ['png'],
            self::Webp => ['webp'],
        };
    }

    public function extension(): string
    {
        return $this->extensions()[0];
    }

    public static function sniff(string $header): ?self
    {
        foreach (self::cases() as $type) {
            if ($type->matches($header)) {
                return $type;
            }
        }

        return null;
    }

    private function matches(string $header): bool
    {
        return match ($this) {
            self::Jpeg => str_starts_with($header, "\xFF\xD8\xFF"),
            self::Png => str_starts_with($header, "\x89PNG\r\n\x1A\n"),
            self::Webp => str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WEBP',
        };
    }
}
