<?php

namespace Shabrani\ImageEngine\Support;

use Illuminate\Support\Facades\DB;
use Shabrani\ImageEngine\Models\Media;
use Throwable;

/**
 * Removes media a record no longer uses: the row now, its stored files once the surrounding
 * transaction commits, so a rolled-back save never leaves a row pointing at deleted files. A
 * storage failure after the commit is reported, not thrown: the save already succeeded.
 */
final class DeleteMedia
{
    public function __construct(
        private readonly MediaFiles $files,
    ) {}

    public function delete(Media $media): void
    {
        $media->delete();

        DB::afterCommit(function () use ($media) {
            try {
                $this->files->delete($media);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
