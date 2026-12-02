<?php

namespace Shabrani\ImageEngine\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Shabrani\ImageEngine\Models\Media;
use Shabrani\ImageEngine\Support\ClaimMedia;
use Shabrani\ImageEngine\Support\DeleteMedia;
use Shabrani\ImageEngine\Tests\Fixtures\TestPurpose;
use Shabrani\ImageEngine\Tests\TestCase;

class ClaimAndPruneTest extends TestCase
{
    public function test_claim_attaches_media_in_order_to_its_owner(): void
    {
        $uploader = $this->uploader();
        $this->actingAs($uploader);
        $first = $this->uploadToReady($this->jpeg())['id'];
        $second = $this->uploadToReady($this->jpeg())['id'];
        $owner = $this->user();

        app(ClaimMedia::class)->claim($owner, TestPurpose::Test, [$second, $first], $uploader);

        $this->assertSame(
            [$second, $first],
            Media::query()->whereMorphedTo('owner', $owner)->orderBy('position')->pluck('id')->all(),
        );
        $this->assertNotNull(Media::query()->findOrFail($first)->claimed_at);
    }

    public function test_claim_refuses_media_that_is_not_the_users_finished_and_free(): void
    {
        $uploader = $this->uploader();
        $this->actingAs($uploader);
        $ready = $this->uploadToReady($this->jpeg())['id'];
        $pending = $this->start($this->jpeg())->json('media.id');
        $owner = $this->user();
        $claim = app(ClaimMedia::class);

        $this->assertClaimFails(fn () => $claim->claim($owner, TestPurpose::Test, [$ready], $this->uploader()), 'A file was uploaded by someone else.');
        $this->assertClaimFails(fn () => $claim->claim($owner, TestPurpose::Stamped, [$ready], $uploader), 'A file was uploaded for a different place.');
        $this->assertClaimFails(fn () => $claim->claim($owner, TestPurpose::Test, [$pending], $uploader), 'A file has not finished uploading.');
        $this->assertClaimFails(fn () => $claim->claim($owner, TestPurpose::Test, ['01JMISSING0000000000000000'], $uploader), 'A file could not be found.');

        $claim->claim($owner, TestPurpose::Test, [$ready], $uploader);
        $this->assertClaimFails(fn () => $claim->claim($this->user(), TestPurpose::Test, [$ready], $uploader), 'A file is already attached elsewhere.');
    }

    public function test_claim_respects_the_purpose_limit_per_owner(): void
    {
        $uploader = $this->uploader();
        $owner = $this->user();
        $ids = [];
        for ($i = 0; $i < 21; $i++) {
            $ids[] = Media::query()->create([
                'client_key' => (string) Str::uuid(),
                'purpose' => TestPurpose::Test,
                'disk' => 's3',
                'path' => "media/test/{$i}.jpg",
                'original_name' => "{$i}.jpg",
                'mime' => 'image/jpeg',
                'size' => 10,
                'sha256' => str_repeat('a', 64),
                'parts' => [['number' => 1, 'size' => 10, 'sha256' => str_repeat('a', 64)]],
                'status' => 'ready',
                'created_by_id' => $uploader->id,
            ])->id;
        }

        $this->assertClaimFails(
            fn () => app(ClaimMedia::class)->claim($owner, TestPurpose::Test, $ids, $uploader),
            'No more than 20 files can be attached here.',
        );
    }

    public function test_a_failed_save_leaves_the_media_unclaimed(): void
    {
        $uploader = $this->uploader();
        $this->actingAs($uploader);
        $id = $this->uploadToReady($this->jpeg())['id'];
        $owner = $this->user();

        try {
            DB::transaction(function () use ($owner, $id, $uploader) {
                app(ClaimMedia::class)->claim($owner, TestPurpose::Test, [$id], $uploader);

                throw new \RuntimeException('The owner save failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull(Media::query()->findOrFail($id)->owner_id);
    }

    public function test_delete_removes_the_row_and_every_stored_file(): void
    {
        $this->actingAs($this->uploader());
        $media = Media::query()->findOrFail($this->uploadToReady($this->jpeg())['id']);

        app(DeleteMedia::class)->delete($media);

        $this->assertNull(Media::query()->find($media->id));
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_prune_deletes_old_unclaimed_and_pending_media_and_keeps_the_rest(): void
    {
        $uploader = $this->uploader();
        $this->actingAs($uploader);
        $claimed = $this->uploadToReady($this->jpeg())['id'];
        $unclaimed = $this->uploadToReady($this->jpeg())['id'];
        $pending = $this->start($this->jpeg())->json('media.id');
        app(ClaimMedia::class)->claim($this->user(), TestPurpose::Test, [$claimed], $uploader);
        $unclaimedPath = Media::query()->findOrFail($unclaimed)->path;

        $this->travel(23)->hours();
        $this->artisan('media:prune')->assertSuccessful();
        $this->assertSame(3, Media::query()->count());

        $fresh = $this->uploadToReady($this->jpeg())['id'];

        $this->travel(2)->hours();
        $this->artisan('media:prune')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$claimed, $fresh], Media::query()->pluck('id')->all());
        $this->assertNull(Media::query()->find($pending));
        Storage::disk('s3')->assertMissing($unclaimedPath);
    }

    private function assertClaimFails(\Closure $claim, string $message): void
    {
        try {
            $claim();
            $this->fail('The claim should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame($message, $exception->errors()['media_ids'][0]);
        }
    }
}
