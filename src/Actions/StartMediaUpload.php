<?php

namespace Shabrani\ImageEngine\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Requests\StartMediaUploadRequest;
use Shabrani\ImageEngine\Resources\MediaUploadPlanResource;
use Shabrani\ImageEngine\Support\MediaUploadPlans;
use Shabrani\ImageEngine\Targets\MediaUploadTargets;

/**
 * Creates the pending row and returns where to PUT the bytes. Sending the same client key
 * again returns the same upload, so a lost response is safe to retry.
 */
class StartMediaUpload
{
    public function __construct(
        private readonly MediaUploadTargets $targets,
        private readonly MediaUploadPlans $plans,
    ) {}

    public function __invoke(StartMediaUploadRequest $request): MediaUploadPlanResource
    {
        $media = $this->existing($request) ?? $this->create($request);

        return $this->plans->for($media);
    }

    private function existing(StartMediaUploadRequest $request): ?Media
    {
        return Media::query()->where('client_key', $request->validated('client_key'))->first();
    }

    private function create(StartMediaUploadRequest $request): Media
    {
        $purpose = $request->purpose();
        $policy = $purpose->policy();
        $type = $request->mediaType();
        $partSize = (int) config('image-engine.part_size');
        $size = (int) $request->validated('size');

        $media = new Media([
            'client_key' => $request->validated('client_key'),
            'purpose' => $purpose,
            'disk' => $policy->disk,
            'original_name' => mb_substr(basename((string) $request->validated('filename')), 0, 255),
            'mime' => $type->value,
            'size' => $size,
            'sha256' => $request->validated('sha256'),
            'parts' => array_map(fn (string $sha256, int $index) => [
                'number' => $index + 1,
                'size' => min($partSize, $size - $index * $partSize),
                'sha256' => $sha256,
            ], $request->validated('part_sha256'), array_keys($request->validated('part_sha256'))),
            'status' => MediaStatus::Pending,
            'created_by_id' => $request->user()->getAuthIdentifier(),
        ]);
        $media->id = $media->newUniqueId();
        $media->path = $policy->directory.'/'.now()->format('Y/m').'/'.strtolower($media->id).'.'.$type->extension();

        $this->targets->for($media)->begin($media);

        try {
            $media->save();
        } catch (UniqueConstraintViolationException) {
            $this->targets->for($media)->abort($media);

            return $this->existing($request);
        }

        return $media;
    }
}
