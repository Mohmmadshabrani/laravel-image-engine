<?php

namespace Shabrani\ImageEngine\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaPartUrl;

/**
 * What the browser needs to send or resume one upload: the token for the token routes,
 * the parts already stored, and signed URLs for the parts still missing.
 */
class MediaUploadPlanResource extends JsonResource
{
    /** The browser reads these answers unwrapped, whatever the application default is. */
    public static $wrap = null;

    /**
     * @param  list<int>  $storedParts
     * @param  list<MediaPartUrl>  $missingParts
     */
    public function __construct(
        Media $media,
        private readonly string $token,
        private readonly array $storedParts,
        private readonly array $missingParts,
    ) {
        parent::__construct($media);
    }

    public function toArray(Request $request): array
    {
        return [
            'media' => new MediaResource($this->resource),
            'token' => $this->token,
            'part_size' => (int) config('image-engine.part_size'),
            'stored_parts' => $this->storedParts,
            'parts' => array_map(fn (MediaPartUrl $part) => [
                'number' => $part->number,
                'url' => $part->url,
                'headers' => (object) $part->headers,
            ], $this->missingParts),
        ];
    }
}
