<?php

namespace Shabrani\ImageEngine\Actions;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Targets\ProxyMediaUploadTarget;

/**
 * Stand-in for an S3 part PUT when bytes go through Laravel: the body must have the size and
 * SHA-256 the start call declared for that part.
 */
class ReceiveMediaUploadPart
{
    public function __construct(
        private readonly ProxyMediaUploadTarget $proxy,
    ) {}

    public function __invoke(Request $request, Media $media, int $part): Response
    {
        abort_if($media->status !== MediaStatus::Pending, 409, 'This upload is already finished.');
        abort_unless(in_array($part, $media->partNumbers(), true), 404);

        $expected = $media->part($part);
        $bytes = $request->getContent();

        abort_if(
            strlen($bytes) !== $expected['size'] || ! hash_equals($expected['sha256'], hash('sha256', $bytes)),
            400,
            'The part does not match its checksum.',
        );

        $this->proxy->storePart($media, $part, $bytes);

        return response()->noContent(200);
    }
}
