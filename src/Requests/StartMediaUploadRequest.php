<?php

namespace Shabrani\ImageEngine\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Shabrani\ImageEngine\Contracts\Purpose;
use Shabrani\ImageEngine\Enums\MediaType;
use Shabrani\ImageEngine\Support\MediaUploadValidator;
use Shabrani\ImageEngine\Support\Purposes;

class StartMediaUploadRequest extends FormRequest
{
    private const SHA256 = 'regex:/^[a-f0-9]{64}$/';

    /** The upload permission belongs to the purpose in the body, which the route cannot see. */
    public function authorize(): bool
    {
        $purpose = Purposes::tryFrom($this->input('purpose'));

        return $purpose === null || $this->user()->can($purpose->policy()->uploadPermission);
    }

    public function rules(): array
    {
        return [
            'client_key' => ['required', 'uuid'],
            'purpose' => ['required', Rule::enum(Purposes::enum())],
            'filename' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            'sha256' => ['required', 'string', self::SHA256],
            'part_sha256' => ['required', 'array', 'min:1', 'max:10000'],
            'part_sha256.*' => ['required', 'string', self::SHA256],
            'header' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => app(MediaUploadValidator::class)->validate($validator, $this->user()));
    }

    public function purpose(): Purpose
    {
        return Purposes::enum()::from($this->validated('purpose'));
    }

    public function mediaType(): MediaType
    {
        return MediaType::sniff(MediaUploadValidator::decodedHeader($this->validated('header')))
            ?? throw new \LogicException('A validated header always has a known type.');
    }
}
