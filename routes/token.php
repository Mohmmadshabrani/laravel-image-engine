<?php

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Shabrani\ImageEngine\Actions\CompleteMediaUpload;
use Shabrani\ImageEngine\Actions\ReceiveMediaUploadPart;
use Shabrani\ImageEngine\Http\Middleware\AuthenticateMediaUploadToken;
use Shabrani\ImageEngine\Queries\GetMediaUploadParts;

Route::middleware(SubstituteBindings::class)->group(function () {
    Route::middleware(AuthenticateMediaUploadToken::class)->group(function () {
        Route::get('/{media}/parts', GetMediaUploadParts::class);
        Route::post('/{media}/complete', CompleteMediaUpload::class);
    });

    Route::put('/{media}/parts/{part}', ReceiveMediaUploadPart::class)
        ->whereNumber('part')
        ->middleware('signed')
        ->name('image-engine.part');
});
