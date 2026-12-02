<?php

namespace Shabrani\ImageEngine\Contracts;

use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaPartUrl;
use Shabrani\ImageEngine\Support\StoredMediaObject;

/**
 * Where browsers PUT bytes for one media row, and how the parts become one stored object.
 */
interface MediaUploadTarget
{
    /** `s3` (browsers PUT straight to the bucket) or `proxy` (through Laravel). */
    public function name(): string;

    /** Prepare storage before the first part arrives. */
    public function begin(Media $media): void;

    /**
     * @param  list<int>  $numbers
     * @return list<MediaPartUrl>
     */
    public function partUrls(Media $media, array $numbers): array;

    /**
     * @return list<int>
     */
    public function storedParts(Media $media): array;

    /** Join the parts into the object at `$media->path` and report what was stored. */
    public function finish(Media $media): StoredMediaObject;

    /** Drop unfinished parts. Safe to call more than once. */
    public function abort(Media $media): void;
}
