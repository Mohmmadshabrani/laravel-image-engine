<?php

namespace Shabrani\ImageEngine\Support;

final readonly class StoredMediaObject
{
    public function __construct(
        public int $size,
        public string $header,
    ) {}
}
