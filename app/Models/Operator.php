<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class Operator extends Authenticatable
{
    protected $hidden = ['password', 'session_version'];
    protected function casts(): array
    {
        return ['password' => 'hashed', 'enabled' => 'boolean', 'preferences' => 'array'];
    }
}
