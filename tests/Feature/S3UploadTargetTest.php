<?php

namespace Shabrani\ImageEngine\Tests\Feature;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Support\Facades\Storage;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Targets\MediaUploadTargets;
use Shabrani\ImageEngine\Targets\S3MediaUploadTarget;
use Shabrani\ImageEngine\Tests\Fixtures\TestPurpose;
use Shabrani\ImageEngine\Tests\TestCase;

class S3UploadTargetTest extends TestCase
{
    private MockHandler $aws;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aws = new MockHandler;
        Storage::set('s3', Storage::build([
            'driver' => 's3',
            'key' => 'AKIDEXAMPLE',
            'secret' => 'example-secret',
            'region' => 'ap-south-1',
            'bucket' => 'media-bucket',
            'handler' => $this->aws,
        ]));
    }

    public function test_s3_disks_use_the_direct_target_unless_proxy_is_forced(): void
    {
        $media = $this->media(1);

        $this->assertInstanceOf(S3MediaUploadTarget::class, app(MediaUploadTargets::class)->for($media));

        config(['image-engine.upload_target' => 'proxy']);
        $this->assertNotInstanceOf(S3MediaUploadTarget::class, app(MediaUploadTargets::class)->for($media));
    }

    public function test_a_single_file_gets_a_signed_put_that_s3_checks_against_its_sha256(): void
    {
        $media = $this->media(1);

        [$url] = app(S3MediaUploadTarget::class)->partUrls($media, [1]);

        $this->assertStringContainsString('media-bucket', $url->url);
        $this->assertStringContainsString('media/test/file.jpg', $url->url);
        $this->assertStringContainsString('X-Amz-SignedHeaders=host%3Bx-amz-checksum-sha256', $url->url);
        $this->assertSame([
            'Content-Type' => 'image/jpeg',
            'x-amz-checksum-sha256' => S3MediaUploadTarget::base64Checksum($media->sha256),
        ], $url->headers);
    }

    public function test_a_large_file_starts_a_sha256_multipart_upload_and_signs_each_part(): void
    {
        $media = $this->media(3);
        $this->aws->append(function (CommandInterface $command) {
            $this->assertSame('CreateMultipartUpload', $command->getName());
            $this->assertSame('SHA256', $command['ChecksumAlgorithm']);

            return new Result(['UploadId' => 'upload-1']);
        });

        $target = app(S3MediaUploadTarget::class);
        $target->begin($media);
        $urls = $target->partUrls($media, [2, 3]);

        $this->assertSame('upload-1', $media->multipart_upload_id);
        $this->assertSame([2, 3], array_map(fn ($url) => $url->number, $urls));
        $this->assertStringContainsString('partNumber=2', $urls[0]->url);
        $this->assertStringContainsString('uploadId=upload-1', $urls[0]->url);
        $this->assertSame(S3MediaUploadTarget::base64Checksum($media->part(3)['sha256']), $urls[1]->headers['x-amz-checksum-sha256']);
    }

    public function test_finish_completes_with_the_parts_s3_reports_and_reads_back_size_and_header(): void
    {
        $media = $this->media(2);
        $media->multipart_upload_id = 'upload-1';
        $this->aws->append(
            new Result(['Parts' => [
                ['PartNumber' => 1, 'ETag' => '"a"', 'ChecksumSHA256' => 'c1'],
                ['PartNumber' => 2, 'ETag' => '"b"', 'ChecksumSHA256' => 'c2'],
            ]]),
            function (CommandInterface $command) {
                $this->assertSame('CompleteMultipartUpload', $command->getName());
                $this->assertSame([
                    ['PartNumber' => 1, 'ETag' => '"a"', 'ChecksumSHA256' => 'c1'],
                    ['PartNumber' => 2, 'ETag' => '"b"', 'ChecksumSHA256' => 'c2'],
                ], $command['MultipartUpload']['Parts']);

                return new Result([]);
            },
            new Result(['ContentLength' => 6000000]),
            function (CommandInterface $command) {
                $this->assertSame('bytes=0-4095', $command['Range']);

                return new Result(['Body' => "\xFF\xD8\xFF"]);
            },
        );

        $stored = app(S3MediaUploadTarget::class)->finish($media);

        $this->assertSame(6000000, $stored->size);
        $this->assertSame("\xFF\xD8\xFF", $stored->header);
    }

    public function test_stale_multipart_uploads_under_a_directory_are_aborted_and_fresh_ones_kept(): void
    {
        $before = new \DateTimeImmutable('-24 hours');
        $aborted = [];
        $this->aws->append(
            function (CommandInterface $command) {
                $this->assertSame('ListMultipartUploads', $command->getName());
                $this->assertSame('media/test/', $command['Prefix']);

                return new Result(['Uploads' => [
                    ['Key' => 'media/test/old.jpg', 'UploadId' => 'old', 'Initiated' => new \DateTimeImmutable('-2 days')],
                    ['Key' => 'media/test/new.jpg', 'UploadId' => 'new', 'Initiated' => new \DateTimeImmutable('-1 hour')],
                ]]);
            },
            function (CommandInterface $command) use (&$aborted) {
                $this->assertSame('AbortMultipartUpload', $command->getName());
                $aborted[] = $command['UploadId'];

                return new Result([]);
            },
        );

        $count = app(S3MediaUploadTarget::class)->abortStaleMultipartUploads('s3', 'media/test', $before);

        $this->assertSame(1, $count);
        $this->assertSame(['old'], $aborted);
    }

    private function media(int $parts): Media
    {
        $media = new Media([
            'purpose' => TestPurpose::Test,
            'disk' => 's3',
            'mime' => 'image/jpeg',
            'size' => $parts * 10,
            'sha256' => hash('sha256', 'whole'),
            'parts' => array_map(fn (int $number) => [
                'number' => $number,
                'size' => 10,
                'sha256' => hash('sha256', "part {$number}"),
            ], range(1, $parts)),
            'status' => MediaStatus::Pending,
        ]);
        $media->id = $media->newUniqueId();
        $media->path = 'media/test/file.jpg';

        return $media;
    }
}
