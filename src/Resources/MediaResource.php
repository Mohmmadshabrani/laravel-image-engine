<?php

namespace Shabrani\ImageEngine\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaUrls;

/**
 * @mixin Media
 */
class MediaResource extends JsonResource
{
    /** The browser reads these answers unwrapped, whatever the application default is. */
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $urls = app(MediaUrls::class);

        return [
            'id' => $this->id,
            'purpose' => $this->purpose->value,
            'status' => $this->status->value,
            'failure_reason' => $this->failure_reason,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'url' => $urls->original($this->resource),
            'variants' => (object) $urls->variants($this->resource),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
