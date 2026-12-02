<?php

namespace Shabrani\ImageEngine\Console;

use Illuminate\Console\Command;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaFiles;
use Shabrani\ImageEngine\Support\Purposes;
use Shabrani\ImageEngine\Targets\S3MediaUploadTarget;

class PruneMedia extends Command
{
    protected $signature = 'media:prune';

    protected $description = 'Delete media that never finished uploading or were never attached, and abort abandoned S3 multipart uploads';

    public function handle(MediaFiles $files, S3MediaUploadTarget $s3): int
    {
        $before = now()->subHours((int) config('image-engine.unclaimed_hours'));
        $deleted = 0;

        Media::query()->abandoned($before)->eachById(function (Media $media) use ($files, &$deleted) {
            $files->delete($media);
            $media->delete();
            $deleted++;
        });

        $aborted = 0;

        foreach ($this->directories() as [$disk, $directory]) {
            $aborted += $s3->abortStaleMultipartUploads($disk, $directory, $before);
        }

        $this->info("Deleted {$deleted} media, aborted {$aborted} multipart uploads.");

        return self::SUCCESS;
    }

    /**
     * Each disk and directory a purpose stores under, once.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function directories(): array
    {
        $directories = [];

        foreach (Purposes::all() as $purpose) {
            $policy = $purpose->policy();
            $directories[$policy->disk.'|'.$policy->directory] = [$policy->disk, $policy->directory];
        }

        return array_values($directories);
    }
}
