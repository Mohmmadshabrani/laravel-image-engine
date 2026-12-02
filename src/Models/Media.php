<?php

namespace Shabrani\ImageEngine\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Shabrani\ImageEngine\Contracts\Purpose;
use Shabrani\ImageEngine\Enums\MediaStatus;
use Shabrani\ImageEngine\Support\Purposes;

/**
 * @property string $id
 * @property string $client_key
 * @property Purpose $purpose
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property list<array{number: int, size: int, sha256: string}> $parts
 * @property string|null $multipart_upload_id
 * @property int|null $width
 * @property int|null $height
 * @property MediaStatus $status
 * @property string|null $failure_reason
 * @property array<string, array{path: string, mime: string, size: int, width: int, height: int}>|null $variants
 * @property int|string $created_by_id
 */
class Media extends Model
{
    use HasUlids;

    protected $fillable = [
        'client_key',
        'purpose',
        'disk',
        'path',
        'original_name',
        'mime',
        'size',
        'sha256',
        'parts',
        'multipart_upload_id',
        'width',
        'height',
        'status',
        'failure_reason',
        'variants',
        'position',
        'created_by_id',
        'claimed_at',
    ];

    public function getTable(): string
    {
        return config('image-engine.table', 'media');
    }

    protected function casts(): array
    {
        return [
            'purpose' => Purposes::enum(),
            'status' => MediaStatus::class,
            'parts' => 'array',
            'variants' => 'array',
            'size' => 'integer',
            'claimed_at' => 'datetime',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'created_by_id');
    }

    public function isCreatedBy(Authenticatable $user): bool
    {
        return (string) $this->created_by_id === (string) $user->getAuthIdentifier();
    }

    public function isMultipart(): bool
    {
        return count($this->parts) > 1;
    }

    /**
     * @return list<int>
     */
    public function partNumbers(): array
    {
        return array_column($this->parts, 'number');
    }

    /**
     * @return array{number: int, size: int, sha256: string}
     */
    public function part(int $number): array
    {
        foreach ($this->parts as $part) {
            if ($part['number'] === $number) {
                return $part;
            }
        }

        throw new \OutOfRangeException("Media {$this->id} has no part {$number}.");
    }

    /**
     * Pending or never claimed, and older than the cut-off.
     */
    public function scopeAbandoned(Builder $query, \DateTimeInterface $before): void
    {
        $query->where('created_at', '<', $before)
            ->where(fn (Builder $inner) => $inner
                ->where('status', MediaStatus::Pending)
                ->orWhereNull('owner_id'));
    }
}
