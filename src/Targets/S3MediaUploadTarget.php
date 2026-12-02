<?php

namespace Shabrani\ImageEngine\Targets;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Shabrani\ImageEngine\Contracts\MediaUploadTarget;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaPartUrl;
use Shabrani\ImageEngine\Support\StoredMediaObject;

/**
 * Browsers PUT straight to S3 with signed URLs. Every PUT carries its SHA-256, so S3 itself
 * refuses a part that changed on the way.
 */
final class S3MediaUploadTarget implements MediaUploadTarget
{
    public function name(): string
    {
        return 's3';
    }

    public function begin(Media $media): void
    {
        if (! $media->isMultipart()) {
            return;
        }

        $result = $this->client($media)->createMultipartUpload([
            ...$this->location($media),
            'ContentType' => $media->mime,
            'ChecksumAlgorithm' => 'SHA256',
        ]);

        $media->multipart_upload_id = $result['UploadId'];
    }

    public function partUrls(Media $media, array $numbers): array
    {
        $client = $this->client($media);
        $expires = '+'.config('image-engine.signed_url_minutes').' minutes';

        return array_map(function (int $number) use ($client, $media, $expires) {
            $command = $media->isMultipart()
                ? $client->getCommand('UploadPart', [
                    ...$this->location($media),
                    'UploadId' => $media->multipart_upload_id,
                    'PartNumber' => $number,
                    'ChecksumSHA256' => self::base64Checksum($media->part($number)['sha256']),
                ])
                : $client->getCommand('PutObject', [
                    ...$this->location($media),
                    'ContentType' => $media->mime,
                    'ChecksumSHA256' => self::base64Checksum($media->sha256),
                ]);

            $request = $client->createPresignedRequest($command, $expires);

            return new MediaPartUrl($number, (string) $request->getUri(), $this->browserHeaders($request->getHeaders(), $media));
        }, $numbers);
    }

    public function storedParts(Media $media): array
    {
        if (! $media->isMultipart()) {
            return $this->client($media)->doesObjectExistV2($this->bucket($media), $media->path) ? [1] : [];
        }

        return array_map(
            fn (array $part) => (int) $part['PartNumber'],
            $this->listParts($media),
        );
    }

    public function finish(Media $media): StoredMediaObject
    {
        $client = $this->client($media);

        if ($media->isMultipart()) {
            $client->completeMultipartUpload([
                ...$this->location($media),
                'UploadId' => $media->multipart_upload_id,
                'MultipartUpload' => [
                    'Parts' => array_map(fn (array $part) => [
                        'PartNumber' => $part['PartNumber'],
                        'ETag' => $part['ETag'],
                        'ChecksumSHA256' => $part['ChecksumSHA256'] ?? null,
                    ], $this->listParts($media)),
                ],
            ]);
        }

        $head = $client->headObject($this->location($media));
        $range = $client->getObject([
            ...$this->location($media),
            'Range' => 'bytes=0-'.(config('image-engine.header_bytes') - 1),
        ]);

        return new StoredMediaObject((int) $head['ContentLength'], (string) $range['Body']);
    }

    public function abort(Media $media): void
    {
        if ($media->multipart_upload_id === null) {
            return;
        }

        try {
            $this->client($media)->abortMultipartUpload([
                ...$this->location($media),
                'UploadId' => $media->multipart_upload_id,
            ]);
        } catch (S3Exception $exception) {
            if ($exception->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $exception;
            }
        }
    }

    /**
     * Abort multipart uploads under a directory that were started before the cut-off.
     */
    public function abortStaleMultipartUploads(string $disk, string $directory, \DateTimeInterface $before): int
    {
        $adapter = Storage::disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            return 0;
        }

        $client = $adapter->getClient();
        $bucket = $adapter->getConfig()['bucket'];
        $aborted = 0;

        $uploads = $client->getPaginator('ListMultipartUploads', ['Bucket' => $bucket, 'Prefix' => rtrim($directory, '/').'/']);
        foreach ($uploads->search('Uploads[]') as $upload) {
            if ($upload === null || $upload['Initiated'] >= $before) {
                continue;
            }

            $client->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $upload['Key'], 'UploadId' => $upload['UploadId']]);
            $aborted++;
        }

        return $aborted;
    }

    public static function base64Checksum(string $hexSha256): string
    {
        return base64_encode((string) hex2bin($hexSha256));
    }

    /**
     * @return list<array{PartNumber: int, ETag: string, ChecksumSHA256?: string}>
     */
    private function listParts(Media $media): array
    {
        $result = $this->client($media)->listParts([
            ...$this->location($media),
            'UploadId' => $media->multipart_upload_id,
            'MaxParts' => 1000,
        ]);

        return $result['Parts'] ?? [];
    }

    /**
     * Signed headers the browser must repeat, plus the content type. Browser-controlled
     * headers (host, user agent, length) are left to the browser.
     *
     * @param  array<string, list<string>>  $headers
     * @return array<string, string>
     */
    private function browserHeaders(array $headers, Media $media): array
    {
        $browser = ['Content-Type' => $media->mime];

        foreach ($headers as $name => $values) {
            if (str_starts_with(strtolower($name), 'x-amz-')) {
                $browser[strtolower($name)] = implode(',', $values);
            }
        }

        return $browser;
    }

    /**
     * @return array{Bucket: string, Key: string}
     */
    private function location(Media $media): array
    {
        return ['Bucket' => $this->bucket($media), 'Key' => $media->path];
    }

    private function bucket(Media $media): string
    {
        return $this->adapter($media)->getConfig()['bucket'];
    }

    private function client(Media $media): S3Client
    {
        return $this->adapter($media)->getClient();
    }

    private function adapter(Media $media): AwsS3V3Adapter
    {
        $adapter = Storage::disk($media->disk);

        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new \LogicException("Disk {$media->disk} is not an S3 disk.");
        }

        return $adapter;
    }
}
