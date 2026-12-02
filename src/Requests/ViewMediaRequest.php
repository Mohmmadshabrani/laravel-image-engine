<?php

namespace Shabrani\ImageEngine\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Shabrani\ImageEngine\Models\Media;

/** Until a domain claims it, a media row is visible only to the person who uploaded it. */
class ViewMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Media $media */
        $media = $this->route('media');

        return $media->isCreatedBy($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
