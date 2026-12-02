<?php

namespace Shabrani\ImageEngine\Targets;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Shabrani\ImageEngine\Contracts\MediaUploadTarget;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaPartUrl;
use Shabrani\ImageEngine\Support\StoredMediaObject;

/**
 * Browsers PUT each part to Laravel, which keeps the parts on the `parts_disk` and writes the
 * joined file to the purpose's disk on finish. Used by tests, local dev, and non-S3 disks.
 */
final class ProxyMediaUploadTarget implements MediaUploadTarget
{
    public function name(): string
    {
        return 'proxy';
    }

    public function begin(Media $media): void {}

    public function partUrls(Media $media, array $numbers): array
    {
        $expires = now()->addMinutes((int) config('image-engine.signed_url_minutes'));

        return array_map(fn (int $number) => new MediaPartUrl(
            $number,
            URL::temporarySignedRoute('image-engine.part', $expires, ['media' => $media->id, 'part' => $number]),
            ['Content-Type' => 'application/octet-stream'],
        ), $numbers);
    }

    public function storePart(Media $media, int $number, string $bytes): void
    {
        if (! $this->partsDisk()->put($this->partPath($media, $number), $bytes)) {
            throw new \RuntimeException("Could not store part {$number} of media {$media->id}.");
        }
    }

    public function storedParts(Media $media): array
    {
        $numbers = array_map(
            fn (string $path) => (int) basename($path),
            $this->partsDisk()->files($this->partsDirectory($media)),
        );
        sort($numbers);

        return $numbers;
    }

    public function finish(Media $media): StoredMediaObject
    {
        $parts = $this->partsDisk();
        $joined = fopen('php://temp', 'w+b');

        foreach ($media->partNumbers() as $number) {
            $part = $parts->readStream($this->partPath($media, $number));
            stream_copy_to_stream($part, $joined);
            fclose($part);
        }

        $size = (int) ftell($joined);
        rewind($joined);
        $header = (string) fread($joined, (int) config('image-engine.header_bytes'));
        rewind($joined);

        $written = Storage::disk($media->disk)->writeStream($media->path, $joined);
        fclose($joined);

        if (! $written) {
            throw new \RuntimeException("Could not write media {$media->id} to disk {$media->disk}.");
        }

        $parts->deleteDirectory($this->partsDirectory($media));

        return new StoredMediaObject($size, $header);
    }

    public function abort(Media $media): void
    {
        $this->partsDisk()->deleteDirectory($this->partsDirectory($media));
    }

    private function partsDisk(): Filesystem
    {
        return Storage::disk(config('image-engine.parts_disk'));
    }

    private function partPath(Media $media, int $number): string
    {
        return $this->partsDirectory($media).'/'.$number;
    }

    private function partsDirectory(Media $media): string
    {
        return 'media-parts/'.$media->id;
    }
}
