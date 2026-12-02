<?php

namespace Shabrani\ImageEngine\Support;

use Illuminate\Support\Facades\Storage;
use Shabrani\ImageEngine\Models\Media;

final class MediaUrls
{
    private const SIGNED_HOURS = 1;

    public function original(Media $media): ?string
    {
        return $media->status->isClaimable() ? $this->url($media->disk, $media->path) : null;
    }

    /**
     * @return array<string, array{url: string, width: int, height: int}>
     */
    public function variants(Media $media): array
    {
        $urls = [];

        foreach ($media->variants ?? [] as $name => $variant) {
            $urls[$name] = [
                'url' => $this->url($media->disk, $variant['path']),
                'width' => $variant['width'],
                'height' => $variant['height'],
            ];
        }

        return $urls;
    }

    private function url(string $disk, string $path): string
    {
        if (config("filesystems.disks.{$disk}.visibility") === 'public') {
            return Storage::disk($disk)->url($path);
        }

        return Storage::disk($disk)->temporaryUrl($path, now()->addHours(self::SIGNED_HOURS));
    }
}
