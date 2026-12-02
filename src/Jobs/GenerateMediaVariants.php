<?php

namespace Shabrani\ImageEngine\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\Exceptions\ImageDecoderException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaFiles;
use Shabrani\ImageEngine\Support\MediaVariant;

/**
 * Reads the whole original once: re-checks its SHA-256, decodes it (EXIF orientation applied,
 * metadata stripped) and writes the purpose's variants. The original is never changed.
 */
class GenerateMediaVariants implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $mediaId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(MediaFiles $files): void
    {
        $media = Media::query()->find($this->mediaId);

        if ($media === null || $media->status !== MediaStatus::Uploaded) {
            return;
        }

        $local = tempnam(sys_get_temp_dir(), 'media');

        try {
            if ($this->download($media, $local) !== $media->sha256) {
                $files->reject($media, 'The stored file does not match its checksum.');

                return;
            }

            $image = $this->decode($local);

            if ($image === null) {
                $files->reject($media, 'Could not read this image.');

                return;
            }

            $variants = $this->writeVariants($media, $image);

            if (! Media::query()->whereKey($media->id)->exists()) {
                Storage::disk($media->disk)->delete(array_column($variants, 'path'));

                return;
            }

            $media->forceFill([
                'width' => $image->width(),
                'height' => $image->height(),
                'variants' => $variants,
                'status' => MediaStatus::Ready,
            ])->save();
        } finally {
            @unlink($local);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Media::query()
            ->whereKey($this->mediaId)
            ->where('status', MediaStatus::Uploaded)
            ->update([
                'status' => MediaStatus::Failed,
                'failure_reason' => 'Could not make the smaller sizes. The original is kept.',
            ]);
    }

    /** Copies the original to a local file and returns its SHA-256. */
    private function download(Media $media, string $local): string
    {
        $source = Storage::disk($media->disk)->readStream($media->path)
            ?? throw new \RuntimeException("Media {$media->id} has no stored object.");
        $target = fopen($local, 'wb');
        $hash = hash_init('sha256');

        while (! feof($source)) {
            $chunk = (string) fread($source, 1024 * 1024);
            hash_update($hash, $chunk);
            fwrite($target, $chunk);
        }

        fclose($source);
        fclose($target);

        return hash_final($hash);
    }

    private function decode(string $local): ?ImageInterface
    {
        try {
            return (new ImageManager(new Driver, autoOrientation: true, strip: true))->decodePath($local);
        } catch (DecoderException|ImageDecoderException) {
            return null;
        }
    }

    /**
     * @return array<string, array{path: string, mime: string, size: int, width: int, height: int}>
     */
    private function writeVariants(Media $media, ImageInterface $image): array
    {
        $variants = [];

        foreach ($media->purpose->policy()->variants as $variant) {
            $resized = (clone $image)->scaleDown($variant->maxEdge, $variant->maxEdge);

            if ($variant->watermark) {
                $this->stamp($resized);
            }

            $bytes = (string) $resized->encodeUsingFormat($variant->format, quality: $variant->quality);
            $path = $this->variantPath($media, $variant);

            if (! Storage::disk($media->disk)->put($path, $bytes)) {
                throw new \RuntimeException("Could not write the {$variant->name} variant of media {$media->id}.");
            }

            $variants[$variant->name] = [
                'path' => $path,
                'mime' => $variant->mime(),
                'size' => strlen($bytes),
                'width' => $resized->width(),
                'height' => $resized->height(),
            ];
        }

        return $variants;
    }

    private function stamp(ImageInterface $image): void
    {
        $watermark = config('image-engine.watermark');

        if (empty($watermark['path'])) {
            throw new \LogicException('A variant asks for a watermark, but image-engine.watermark.path is not set.');
        }

        $image->insert($watermark['path'], $watermark['offset'], $watermark['offset'], $watermark['position']);
    }

    private function variantPath(Media $media, MediaVariant $variant): string
    {
        return preg_replace('/\.[^.\/]+$/', '', $media->path).'-'.$variant->name.'.'.$variant->extension();
    }
}
