<?php

use Illuminate\Support\Facades\Route;
use Shabrani\ImageEngine\Actions\CancelMediaUpload;
use Shabrani\ImageEngine\Actions\StartMediaUpload;
use Shabrani\ImageEngine\Queries\GetMedia;
use Shabrani\ImageEngine\Queries\GetMediaPolicies;

Route::get('/policies', GetMediaPolicies::class);
Route::post('/', StartMediaUpload::class);
Route::get('/{media}', GetMedia::class)->whereUlid('media');
Route::delete('/{media}', CancelMediaUpload::class)->whereUlid('media');
