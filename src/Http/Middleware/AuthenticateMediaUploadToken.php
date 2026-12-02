<?php

namespace Shabrani\ImageEngine\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\MediaUploadToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token routes carry no session: the `X-Media-Token` header must be valid for the media in the URL.
 */
class AuthenticateMediaUploadToken
{
    public function __construct(
        private readonly MediaUploadToken $tokens,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $media = $request->route('media');

        abort_unless(
            $media instanceof Media && $this->tokens->allows($media, $request->header('X-Media-Token')),
            401,
            'The upload token is missing, expired or for another file.',
        );

        return $next($request);
    }
}
