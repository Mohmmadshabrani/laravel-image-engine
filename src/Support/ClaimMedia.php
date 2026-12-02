<?php

namespace Shabrani\ImageEngine\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Shabrani\ImageEngine\Contracts\Purpose;
use Shabrani\ImageEngine\Models\Media;

/**
 * Attaches uploaded media to the record that owns them. Call it inside the record's save
 * transaction so a failed save leaves the media unclaimed (and pruned later).
 */
final class ClaimMedia
{
    /**
     * @param  list<string>  $ids  In display order.
     * @return Collection<int, Media>
     */
    public function claim(Model $owner, Purpose $purpose, array $ids, Authenticatable $by, string $field = 'media_ids'): Collection
    {
        $media = Media::query()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
        $alreadyOwned = Media::query()->whereMorphedTo('owner', $owner)->where('purpose', $purpose)->count();

        $this->ensureClaimable($ids, $media, $purpose, $by, $field);

        if ($alreadyOwned + count($ids) > $purpose->policy()->maxPerOwner) {
            throw ValidationException::withMessages([
                $field => 'No more than '.$purpose->policy()->maxPerOwner.' files can be attached here.',
            ]);
        }

        foreach (array_values($ids) as $index => $id) {
            $media[$id]->owner()->associate($owner);
            $media[$id]->forceFill(['position' => $alreadyOwned + $index, 'claimed_at' => now()])->save();
        }

        return new Collection(array_map(fn (string $id) => $media[$id], array_values($ids)));
    }

    /**
     * @param  list<string>  $ids
     * @param  Collection<string, Media>  $media
     */
    private function ensureClaimable(array $ids, Collection $media, Purpose $purpose, Authenticatable $by, string $field): void
    {
        foreach ($ids as $id) {
            $item = $media->get($id);

            $problem = match (true) {
                $item === null => 'A file could not be found.',
                $item->purpose !== $purpose => 'A file was uploaded for a different place.',
                ! $item->isCreatedBy($by) => 'A file was uploaded by someone else.',
                $item->owner_id !== null => 'A file is already attached elsewhere.',
                ! $item->status->isClaimable() => 'A file has not finished uploading.',
                default => null,
            };

            if ($problem !== null) {
                throw ValidationException::withMessages([$field => $problem]);
            }
        }
    }
}
