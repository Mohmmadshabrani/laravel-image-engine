<?php

namespace Shabrani\ImageEngine\Support;

use Shabrani\ImageEngine\Models\Media;

/**
 * Capability for one media row: lets the page or the service worker list parts and complete
 * the upload without a session or CSRF token. It opens nothing else.
 */
final class MediaUploadToken
{
    public function issue(Media $media): string
    {
        $expires = now()->addMinutes((int) config('image-engine.token_minutes'))->getTimestamp();

        return $expires.'.'.$this->signature($media->id, $expires);
    }

    public function allows(Media $media, ?string $token): bool
    {
        if ($token === null || ! str_contains($token, '.')) {
            return false;
        }

        [$expires, $signature] = explode('.', $token, 2);

        return ctype_digit($expires)
            && (int) $expires >= now()->getTimestamp()
            && hash_equals($this->signature($media->id, (int) $expires), $signature);
    }

    private function signature(string $mediaId, int $expires): string
    {
        return hash_hmac('sha256', 'media-upload|'.$mediaId.'|'.$expires, (string) config('app.key'));
    }
}
