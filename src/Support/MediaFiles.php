<?php

namespace Shabrani\ImageEngine\Support;

use Illuminate\Support\Facades\Storage;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Targets\MediaUploadTargets;

/**
 * Removes everything a media row put in storage: unfinished parts, the original and its variants.
 */
final class MediaFiles
{
    public function __construct(
        private readonly MediaUploadTargets $targets,
    ) {}

    public function delete(Media $media): void
    {
        $this->targets->for($media)->abort($media);

        $paths = [$media->path, ...array_column($media->variants ?? [], 'path')];
        Storage::disk($media->disk)->delete($paths);
    }

    public function reject(Media $media, string $reason): void
    {
        $this->delete($media);

        $media->forceFill([
            'status' => MediaStatus::Rejected,
            'failure_reason' => $reason,
            'variants' => null,
        ])->save();
    }
}
