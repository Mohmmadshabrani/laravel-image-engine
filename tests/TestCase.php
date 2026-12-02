<?php

namespace Shabrani\ImageEngine\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use Shabrani\ImageEngine\ImageEngineServiceProvider;
use Shabrani\ImageEngine\Tests\Fixtures\TestPurpose;
use Shabrani\ImageEngine\Tests\Fixtures\User;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        Storage::fake('local');

        foreach (['test.upload', 'stamped.upload'] as $ability) {
            Gate::define($ability, fn (User $user) => in_array($ability, $user->abilities, true));
        }
    }

    protected function getPackageProviders($app): array
    {
        return [ImageEngineServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('image-engine.purposes', TestPurpose::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /**
     * @param  list<string>  $abilities
     */
    protected function user(array $abilities = []): User
    {
        return User::query()->create(['abilities' => $abilities]);
    }

    protected function uploader(): User
    {
        return $this->user(['test.upload']);
    }

    protected function jpeg(int $width = 640, int $height = 480): string
    {
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), random_int(0, 0xFFFFFF));
        }

        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function start(string $bytes, string $filename = 'car.jpg', array $overrides = []): TestResponse
    {
        $partSize = (int) config('image-engine.part_size');

        return $this->postJson('/api/media', [
            'client_key' => (string) Str::uuid(),
            'purpose' => 'test',
            'filename' => $filename,
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'part_sha256' => array_map(fn (string $part) => hash('sha256', $part), str_split($bytes, $partSize)),
            'header' => base64_encode(substr($bytes, 0, (int) config('image-engine.header_bytes'))),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<int>|null  $only
     */
    protected function putParts(array $plan, string $bytes, ?array $only = null): void
    {
        $chunks = str_split($bytes, (int) $plan['part_size']);

        foreach ($plan['parts'] as $part) {
            if ($only !== null && ! in_array($part['number'], $only, true)) {
                continue;
            }

            $this->call('PUT', $part['url'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $chunks[$part['number'] - 1])
                ->assertOk();
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    protected function complete(array $plan): TestResponse
    {
        return $this->postJson('/api/media-uploads/'.$plan['media']['id'].'/complete', [], ['X-Media-Token' => $plan['token']]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function uploadToReady(string $bytes): array
    {
        $plan = $this->start($bytes)->assertSuccessful()->json();
        $this->putParts($plan, $bytes);

        return $this->complete($plan)->assertOk()->json();
    }
}
