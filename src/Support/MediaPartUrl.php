<?php

namespace Shabrani\ImageEngine\Support;

final readonly class MediaPartUrl
{
    /**
     * @param  array<string, string>  $headers  Headers the browser must send with the PUT.
     */
    public function __construct(
        public int $number,
        public string $url,
        public array $headers,
    ) {}
}
