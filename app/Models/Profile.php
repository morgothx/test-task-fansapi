<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(ProfileFactory::class)]
class Profile extends Model
{
    use HasFactory;

    /** The data fields. `id` and the timestamps Laravel manages are not mass-assignable. */
    protected $fillable = [
        'account', 'username', 'likes', 'revision', 'details',
        'last_attempt_at', 'last_success_at', 'last_failure_at', 'last_failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'details' => 'array',
        ];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}
