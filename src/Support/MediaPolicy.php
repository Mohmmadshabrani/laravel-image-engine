<?php

namespace Shabrani\ImageEngine\Support;

use Shabrani\ImageEngine\Enums\MediaType;

/**
 * The upload rules of one purpose.
 */
final readonly class MediaPolicy
{
    public string $disk;

    /**
     * @param  string  $uploadPermission  Ability the user needs, checked with `$user->can()`.
     * @param  list<MediaType>  $types
     * @param  string  $disk  Replaced by `image-engine.disk` when that is set.
     * @param  int|null  $clientMaxEdge  Longest edge the browser shrinks to before uploading.
     * @param  list<MediaVariant>  $variants
     */
    public function __construct(
        public string $uploadPermission,
        public array $types,
        public int $maxBytes,
        public int $maxPerOwner,
        string $disk,
        public string $directory,
        public ?int $clientMaxEdge,
        public array $variants,
    ) {
        $this->disk = config('image-engine.disk') ?: $disk;
    }

    public function allows(MediaType $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function allowsExtension(string $extension): bool
    {
        foreach ($this->types as $type) {
            if (in_array(strtolower($extension), $type->extensions(), true)) {
                return true;
            }
        }

        return false;
    }
}
