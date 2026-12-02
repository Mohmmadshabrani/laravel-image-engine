<?php

namespace Shabrani\ImageEngine\Support;

use Intervention\Image\Format;

final readonly class MediaVariant
{
    public function __construct(
        public string $name,
        public int $maxEdge,
        public Format $format = Format::WEBP,
        public int $quality = 80,
        public bool $watermark = false,
    ) {}

    public function extension(): string
    {
        return $this->format === Format::JPEG ? 'jpg' : strtolower($this->format->name);
    }

    public function mime(): string
    {
        return $this->format === Format::JPEG ? 'image/jpeg' : 'image/'.$this->extension();
    }
}
