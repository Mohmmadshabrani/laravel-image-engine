<?php

namespace Shabrani\ImageEngine\Actions;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Enums\MediaType;
use Shabrani\ImageEngine\Jobs\GenerateMediaVariants;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Resources\MediaResource;
use Shabrani\ImageEngine\Support\MediaFiles;
use Shabrani\ImageEngine\Support\StoredMediaObject;
use Shabrani\ImageEngine\Targets\MediaUploadTargets;

/**
 * Joins the parts, then checks the stored object itself: the size and the magic bytes must
 * match what the start call declared. Calling it again returns the current state.
 */
class CompleteMediaUpload
{
    public function __construct(
        private readonly MediaUploadTargets $targets,
        private readonly MediaFiles $files,
    ) {}

    public function __invoke(Media $media): MediaResource
    {
        $media = DB::transaction(function () use ($media) {
            $media = Media::query()->lockForUpdate()->findOrFail($media->id);

            if ($media->status !== MediaStatus::Pending) {
                return $media;
            }

            $target = $this->targets->for($media);
            $this->ensureAllPartsStored($media, $target->storedParts($media));

            $problem = $this->problemWith($media, $target->finish($media));

            if ($problem !== null) {
                $this->files->reject($media, $problem);

                return $media;
            }

            $media->status = MediaStatus::Uploaded;
            $media->save();

            GenerateMediaVariants::dispatch($media->id)->afterCommit();

            return $media;
        });

        return new MediaResource($media->refresh());
    }

    /**
     * @param  list<int>  $stored
     */
    private function ensureAllPartsStored(Media $media, array $stored): void
    {
        $missing = array_values(array_diff($media->partNumbers(), $stored));

        if ($missing !== []) {
            throw new HttpResponseException(response()->json([
                'message' => 'Some parts have not been uploaded yet.',
                'missing_parts' => $missing,
            ], 409));
        }
    }

    private function problemWith(Media $media, StoredMediaObject $stored): ?string
    {
        if ($stored->size !== $media->size) {
            return 'The uploaded file size does not match.';
        }

        if (MediaType::sniff($stored->header)?->value !== $media->mime) {
            return 'The file content does not match its type.';
        }

        return null;
    }
}
