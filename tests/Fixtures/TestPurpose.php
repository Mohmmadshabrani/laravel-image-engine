<?php

namespace Shabrani\ImageEngine\Tests\Fixtures;

use Shabrani\ImageEngine\Contracts\Purpose;
use Shabrani\ImageEngine\Enums\MediaType;
use Shabrani\ImageEngine\Support\MediaPolicy;
use Shabrani\ImageEngine\Support\MediaVariant;

enum TestPurpose: string implements Purpose
{
    case Test = 'test';
    case Stamped = 'stamped';

    public function policy(): MediaPolicy
    {
        return match ($this) {
            self::Test => new MediaPolicy(
                uploadPermission: 'test.upload',
                types: [MediaType::Jpeg, MediaType::Png, MediaType::Webp],
                maxBytes: 25 * 1024 * 1024,
                maxPerOwner: 20,
                disk: 's3',
                directory: 'media/test',
                clientMaxEdge: null,
                variants: [
                    new MediaVariant('thumb', 320),
                    new MediaVariant('display', 1600, quality: 82),
                ],
            ),
            self::Stamped => new MediaPolicy(
                uploadPermission: 'stamped.upload',
                types: [MediaType::Jpeg],
                maxBytes: 25 * 1024 * 1024,
                maxPerOwner: 6,
                disk: 's3',
                directory: 'media/stamped',
                clientMaxEdge: 1600,
                variants: [
                    new MediaVariant('thumb', 320),
                    new MediaVariant('display', 1280, watermark: true),
                ],
            ),
        };
    }
}
