<?php

namespace Shabrani\ImageEngine\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Validator;
use Shabrani\ImageEngine\Enums\MediaType;
use Shabrani\ImageEngine\Models\Media;

/**
 * Checks a start request before any byte is sent: extension, magic bytes of the header the
 * browser read from the file, size, part plan, and reuse of the client key.
 */
final class MediaUploadValidator
{
    public function validate(Validator $validator, Authenticatable $user): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $data = $validator->getData();
        $policy = Purposes::enum()::from($data['purpose'])->policy();

        $this->checkClientKey($validator, $data['client_key'], $user);
        $this->checkSize($validator, (int) $data['size'], count($data['part_sha256']), $policy);
        $this->checkContent($validator, (string) $data['filename'], (string) $data['header'], (int) $data['size'], $policy);
    }

    public static function decodedHeader(string $header): string
    {
        return (string) base64_decode($header, true);
    }

    private function checkClientKey(Validator $validator, string $clientKey, Authenticatable $user): void
    {
        $owner = Media::query()->where('client_key', $clientKey)->value('created_by_id');

        if ($owner !== null && (string) $owner !== (string) $user->getAuthIdentifier()) {
            $validator->errors()->add('client_key', 'This upload key belongs to another upload.');
        }
    }

    private function checkSize(Validator $validator, int $size, int $partCount, MediaPolicy $policy): void
    {
        if ($size > $policy->maxBytes) {
            $validator->errors()->add('size', 'The file must be '.self::megabytes($policy->maxBytes).' MB or smaller.');

            return;
        }

        if ($partCount !== (int) ceil($size / (int) config('image-engine.part_size'))) {
            $validator->errors()->add('part_sha256', 'The part checksums do not match the file size.');
        }
    }

    private function checkContent(Validator $validator, string $filename, string $header, int $size, MediaPolicy $policy): void
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowed = $this->allowedNames($policy);

        if (! $policy->allowsExtension($extension)) {
            $validator->errors()->add('filename', "Only {$allowed} files can be uploaded here.");

            return;
        }

        $bytes = base64_decode($header, true);
        $expectedLength = min($size, (int) config('image-engine.header_bytes'));

        if ($bytes === false || strlen($bytes) !== $expectedLength) {
            $validator->errors()->add('header', 'The file header is missing or the wrong length.');

            return;
        }

        $type = MediaType::sniff($bytes);

        if ($type === null || ! $policy->allows($type) || ! in_array($extension, $type->extensions(), true)) {
            $validator->errors()->add('filename', "The file content is not a valid {$allowed} file.");
        }
    }

    private function allowedNames(MediaPolicy $policy): string
    {
        return implode(', ', array_map(fn (MediaType $type) => strtoupper($type->extension()), $policy->types));
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1024 / 1024, 1), '0'), '.');
    }
}
