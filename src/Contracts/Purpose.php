<?php

namespace Shabrani\ImageEngine\Contracts;

use Shabrani\ImageEngine\Support\MediaPolicy;

/**
 * One case per place in your product that takes images. Implement it on a string-backed
 * enum and name that enum in `image-engine.purposes`.
 */
interface Purpose extends \BackedEnum
{
    public function policy(): MediaPolicy;
}
