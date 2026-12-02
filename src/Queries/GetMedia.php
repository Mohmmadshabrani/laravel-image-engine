<?php

namespace Shabrani\ImageEngine\Queries;

use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Requests\ViewMediaRequest;
use Shabrani\ImageEngine\Resources\MediaResource;

class GetMedia
{
    public function __invoke(ViewMediaRequest $request, Media $media): MediaResource
    {
        return new MediaResource($media);
    }
}
