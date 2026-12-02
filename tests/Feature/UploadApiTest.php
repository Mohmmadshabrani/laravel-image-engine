<?php

namespace Shabrani\ImageEngine\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Tests\TestCase;

class UploadApiTest extends TestCase
{
    public function test_a_single_part_upload_is_verified_and_gets_its_variants(): void
    {
        $this->actingAs($this->uploader());
        $bytes = $this->jpeg(2400, 1200);

        $plan = $this->start($bytes)->assertCreated()->json();

        $this->assertSame('pending', $plan['media']['status']);
        $this->assertCount(1, $plan['parts']);
        $this->assertSame([], $plan['stored_parts']);

        $this->putParts($plan, $bytes);
        $media = $this->complete($plan)->assertOk()->json();

        $this->assertSame('ready', $media['status']);
        $this->assertSame([2400, 1200], [$media['width'], $media['height']]);
        $this->assertSame([320, 160], [$media['variants']['thumb']['width'], $media['variants']['thumb']['height']]);
        $this->assertSame(1600, $media['variants']['display']['width']);

        $row = Media::query()->findOrFail($media['id']);
        Storage::disk('s3')->assertExists([$row->path, $row->variants['thumb']['path'], $row->variants['display']['path']]);
        $this->assertSame($bytes, Storage::disk('s3')->get($row->path));
        $this->assertSame([], Storage::disk('local')->allFiles('media-parts'));
    }

    public function test_a_multipart_upload_resumes_from_the_parts_already_stored(): void
    {
        config(['image-engine.part_size' => 4096]);
        $this->actingAs($this->uploader());
        $bytes = $this->jpeg();

        $plan = $this->start($bytes)->assertCreated()->json();
        $partCount = (int) ceil(strlen($bytes) / 4096);
        $this->assertGreaterThan(2, $partCount);
        $this->assertCount($partCount, $plan['parts']);

        $this->putParts($plan, $bytes, [1, 2]);

        $this->complete($plan)->assertStatus(409)->assertJsonPath('missing_parts', range(3, $partCount));

        $resume = $this->getJson('/api/media-uploads/'.$plan['media']['id'].'/parts', ['X-Media-Token' => $plan['token']])
            ->assertOk()
            ->json();

        $this->assertSame([1, 2], $resume['stored_parts']);
        $this->assertSame(range(3, $partCount), array_column($resume['parts'], 'number'));

        $this->putParts($resume, $bytes);
        $this->complete($resume)->assertOk()->assertJsonPath('status', 'ready');

        $this->assertSame($bytes, Storage::disk('s3')->get(Media::query()->findOrFail($plan['media']['id'])->path));
    }

    public function test_starting_twice_with_the_same_client_key_returns_the_same_upload(): void
    {
        $this->actingAs($this->uploader());
        $bytes = $this->jpeg();
        $key = (string) Str::uuid();

        $first = $this->start($bytes, overrides: ['client_key' => $key])->assertCreated()->json('media.id');
        $second = $this->start($bytes, overrides: ['client_key' => $key])->assertOk()->json('media.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Media::query()->count());
    }

    public function test_complete_called_again_returns_the_current_state(): void
    {
        $this->actingAs($this->uploader());
        $bytes = $this->jpeg();
        $plan = $this->start($bytes)->json();
        $this->putParts($plan, $bytes);

        $this->complete($plan)->assertOk()->assertJsonPath('status', 'ready');
        $this->complete($plan)->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_start_refuses_files_the_purpose_does_not_take(): void
    {
        $this->actingAs($this->uploader());
        $jpeg = $this->jpeg();

        $this->start($jpeg, 'car.gif')->assertUnprocessable()->assertJsonValidationErrors('filename');
        $this->start('plain text pretending to be a photo', 'car.jpg')->assertUnprocessable()->assertJsonValidationErrors('filename');
        $this->start($jpeg, 'car.png')->assertUnprocessable()->assertJsonValidationErrors('filename');
        $this->start($jpeg, overrides: ['size' => 26 * 1024 * 1024])->assertUnprocessable()->assertJsonValidationErrors('size');
        $this->start($jpeg, overrides: ['header' => base64_encode('xx')])->assertUnprocessable()->assertJsonValidationErrors('header');
        $this->start($jpeg, overrides: ['part_sha256' => [hash('sha256', 'a'), hash('sha256', 'b')]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('part_sha256');
        $this->start($jpeg, overrides: ['purpose' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('purpose');
        $this->start($jpeg, overrides: ['purpose' => ['test']])->assertUnprocessable()->assertJsonValidationErrors('purpose');

        $this->assertSame(0, Media::query()->count());
    }

    public function test_start_needs_a_signed_in_user_with_the_purpose_permission_and_a_client_key_of_their_own(): void
    {
        $bytes = $this->jpeg();
        $key = (string) Str::uuid();

        $this->start($bytes)->assertUnauthorized();

        $this->actingAs($this->user());
        $this->start($bytes)->assertForbidden();

        $this->actingAs($this->uploader());
        $this->start($bytes, overrides: ['client_key' => $key])->assertCreated();

        $this->actingAs($this->uploader());
        $this->start($bytes, overrides: ['client_key' => $key])->assertUnprocessable()->assertJsonValidationErrors('client_key');
    }

    public function test_a_part_that_does_not_match_its_checksum_is_refused(): void
    {
        $this->actingAs($this->uploader());
        $bytes = $this->jpeg();
        $plan = $this->start($bytes)->json();

        $tampered = substr_replace($bytes, 'XX', 100, 2);
        $this->call('PUT', $plan['parts'][0]['url'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $tampered)
            ->assertStatus(400);

        $this->assertSame([], Storage::disk('local')->allFiles('media-parts'));
    }

    public function test_a_body_that_is_not_what_its_header_claimed_is_rejected_and_deleted(): void
    {
        $this->actingAs($this->uploader());
        $jpegHeader = str_pad(substr($this->jpeg(), 0, 4096), 4096, "\0");
        $body = str_repeat('A', 5000);

        $plan = $this->start($body, overrides: [
            'header' => base64_encode($jpegHeader),
        ])->assertCreated()->json();
        $this->putParts($plan, $body);

        $this->complete($plan)
            ->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('failure_reason', 'The file content does not match its type.');

        Storage::disk('s3')->assertMissing(Media::query()->findOrFail($plan['media']['id'])->path);
    }

    public function test_an_image_that_cannot_be_decoded_is_rejected_by_the_variant_job(): void
    {
        $this->actingAs($this->uploader());
        $bytes = "\xFF\xD8\xFF\xE0".str_repeat('not really a jpeg ', 200);

        $plan = $this->start($bytes)->assertCreated()->json();
        $this->putParts($plan, $bytes);
        $this->complete($plan)->assertOk();

        $media = Media::query()->findOrFail($plan['media']['id']);
        $this->assertSame(MediaStatus::Rejected, $media->status);
        $this->assertSame('Could not read this image.', $media->failure_reason);
        Storage::disk('s3')->assertMissing($media->path);
    }

    public function test_the_upload_token_only_opens_its_own_media(): void
    {
        $this->actingAs($this->uploader());
        $first = $this->start($this->jpeg())->json();
        $second = $this->start($this->jpeg())->json();

        $this->postJson('/api/media-uploads/'.$second['media']['id'].'/complete', [], ['X-Media-Token' => $first['token']])
            ->assertUnauthorized();
        $this->getJson('/api/media-uploads/'.$second['media']['id'].'/parts')->assertUnauthorized();
        $this->getJson('/api/media-uploads/'.$second['media']['id'].'/parts', ['X-Media-Token' => '1.forged'])
            ->assertUnauthorized();
    }

    public function test_a_part_url_without_a_valid_signature_is_refused(): void
    {
        $this->actingAs($this->uploader());
        $plan = $this->start($this->jpeg())->json();

        $this->call('PUT', '/api/media-uploads/'.$plan['media']['id'].'/parts/1', [], [], [], [], 'bytes')
            ->assertForbidden();
    }

    public function test_only_the_uploader_can_read_or_cancel_an_unclaimed_upload(): void
    {
        $owner = $this->uploader();
        $this->actingAs($owner);
        $media = $this->uploadToReady($this->jpeg());
        $row = Media::query()->findOrFail($media['id']);

        $this->actingAs($this->uploader());
        $this->getJson('/api/media/'.$media['id'])->assertForbidden();
        $this->deleteJson('/api/media/'.$media['id'])->assertForbidden();

        $this->actingAs($owner);
        $this->getJson('/api/media/'.$media['id'])->assertOk()->assertJsonPath('status', 'ready');
        $this->deleteJson('/api/media/'.$media['id'])->assertNoContent();

        $this->assertNull(Media::query()->find($media['id']));
        Storage::disk('s3')->assertMissing([$row->path, $row->variants['thumb']['path']]);
    }

    public function test_policies_list_only_the_purposes_the_user_can_upload_to(): void
    {
        $this->actingAs($this->user());
        $this->getJson('/api/media/policies')->assertOk()->assertJsonPath('data', []);

        $this->actingAs($this->uploader());
        $this->getJson('/api/media/policies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.purpose', 'test')
            ->assertJsonPath('data.0.extensions', ['jpg', 'jpeg', 'png', 'webp'])
            ->assertJsonPath('part_size', 5 * 1024 * 1024);
    }

    public function test_the_disk_setting_replaces_every_purpose_disk(): void
    {
        Storage::fake('elsewhere');
        config(['image-engine.disk' => 'elsewhere']);
        $this->actingAs($this->uploader());

        $media = $this->uploadToReady($this->jpeg());

        $row = Media::query()->findOrFail($media['id']);
        $this->assertSame('elsewhere', $row->disk);
        Storage::disk('elsewhere')->assertExists($row->path);
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_a_watermarked_variant_carries_the_configured_image_and_the_others_stay_clean(): void
    {
        $logo = tempnam(sys_get_temp_dir(), 'logo').'.png';
        imagepng(imagecreatetruecolor(100, 30), $logo);
        config(['image-engine.watermark.path' => $logo]);
        $this->actingAs($this->user(['stamped.upload']));
        $bytes = $this->whiteJpeg(1600, 1200);

        $plan = $this->start($bytes, overrides: ['purpose' => 'stamped'])->assertCreated()->json();
        $this->putParts($plan, $bytes);
        $this->complete($plan)->assertOk()->assertJsonPath('status', 'ready');
        unlink($logo);

        $media = Media::query()->findOrFail($plan['media']['id']);
        $this->assertSame([1280, 960], [$media->variants['display']['width'], $media->variants['display']['height']]);
        $this->assertTrue($this->isDark($media->variants['display']['path'], 1280 - 70, 960 - 35), 'The display variant shows the watermark.');
        $this->assertFalse($this->isDark($media->variants['display']['path'], 1280 - 10, 960 - 10), 'The watermark sits 20 px in from the corner.');
        $this->assertFalse($this->isDark($media->variants['thumb']['path'], 320 - 30, 240 - 25), 'The thumb variant has no watermark.');
        $this->assertSame($bytes, Storage::disk('s3')->get($media->path), 'The original is stored untouched.');
    }

    public function test_a_watermarked_variant_without_a_configured_image_fails_and_keeps_the_original(): void
    {
        $this->actingAs($this->user(['stamped.upload']));
        $bytes = $this->whiteJpeg(800, 600);

        $plan = $this->start($bytes, overrides: ['purpose' => 'stamped'])->assertCreated()->json();
        $this->putParts($plan, $bytes);

        try {
            $this->withoutExceptionHandling()->complete($plan);
            $this->fail('The variant job should have failed.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('image-engine.watermark.path', $exception->getMessage());
        }

        Storage::disk('s3')->assertExists(Media::query()->findOrFail($plan['media']['id'])->path);
    }

    private function whiteJpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, 0xFFFFFF);

        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    private function isDark(string $path, int $x, int $y): bool
    {
        $image = imagecreatefromstring(Storage::disk('s3')->get($path));

        return (imagecolorat($image, $x, $y) >> 16 & 0xFF) < 100;
    }
}
