<?php

namespace Shabrani\ImageEngine\Queries;

use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Resources\MediaUploadPlanResource;
use Shabrani\ImageEngine\Support\MediaUploadPlans;

/**
 * Resume point: parts already stored and fresh signed URLs for the rest.
 */
class GetMediaUploadParts
{
    public function __construct(
        private readonly MediaUploadPlans $plans,
    ) {}

    public function __invoke(Media $media): MediaUploadPlanResource
    {
        return $this->plans->for($media);
    }
}
