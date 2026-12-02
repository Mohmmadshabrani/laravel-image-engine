<?php

namespace Shabrani\ImageEngine\Targets;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Shabrani\ImageEngine\Contracts\MediaUploadTarget;
use Shabrani\ImageEngine\Models\Media;

final class MediaUploadTargets
{
    public function __construct(
        private readonly S3MediaUploadTarget $s3,
        private readonly ProxyMediaUploadTarget $proxy,
    ) {}

    public function for(Media $media): MediaUploadTarget
    {
        return $this->forDisk($media->disk);
    }

    public function forDisk(string $disk): MediaUploadTarget
    {
        if (config('image-engine.upload_target') === 'proxy') {
            return $this->proxy;
        }

        return Storage::disk($disk) instanceof AwsS3V3Adapter ? $this->s3 : $this->proxy;
    }
}
