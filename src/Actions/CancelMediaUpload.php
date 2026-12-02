<?php

namespace Shabrani\ImageEngine\Actions;

use Illuminate\Http\Response;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Requests\CancelMediaUploadRequest;
use Shabrani\ImageEngine\Support\MediaFiles;

class CancelMediaUpload
{
    public function __construct(
        private readonly MediaFiles $files,
    ) {}

    public function __invoke(CancelMediaUploadRequest $request, Media $media): Response
    {
        $this->files->delete($media);
        $media->delete();

        return response()->noContent();
    }
}
