<?php

namespace Shabrani\ImageEngine\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property list<string> $abilities
 */
class User extends Authenticatable
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['abilities' => 'array'];
    }
}
