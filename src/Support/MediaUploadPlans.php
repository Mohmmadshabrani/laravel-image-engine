<?php

namespace Shabrani\ImageEngine\Support;

use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Resources\MediaUploadPlanResource;
use Shabrani\ImageEngine\Targets\MediaUploadTargets;

final class MediaUploadPlans
{
    public function __construct(
        private readonly MediaUploadTargets $targets,
        private readonly MediaUploadToken $tokens,
    ) {}

    public function for(Media $media): MediaUploadPlanResource
    {
        if ($media->status !== MediaStatus::Pending) {
            return new MediaUploadPlanResource($media, $this->tokens->issue($media), $media->partNumbers(), []);
        }

        $target = $this->targets->for($media);
        $stored = $target->storedParts($media);
        $missing = array_values(array_diff($media->partNumbers(), $stored));

        return new MediaUploadPlanResource($media, $this->tokens->issue($media), $stored, $target->partUrls($media, $missing));
    }
}
