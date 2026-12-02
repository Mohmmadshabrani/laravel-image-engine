<?php

namespace Shabrani\ImageEngine\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Shabrani\ImageEngine\Models\Media;

/** Only the uploader cancels, and only before a domain has claimed the file. */
class CancelMediaUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Media $media */
        $media = $this->route('media');

        return $media->isCreatedBy($this->user()) && $media->owner_id === null;
    }

    public function rules(): array
    {
        return [];
    }
}
