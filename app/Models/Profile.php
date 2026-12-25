<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

#[UseFactory(ProfileFactory::class)]
class Profile extends Model
{
    use HasFactory, Searchable;

    /** The data fields. `id` and the timestamps Laravel manages are not mass-assignable. */
    protected $fillable = [
        'account', 'username', 'likes', 'revision', 'details',
        'last_attempt_at', 'refresh_queued_at', 'last_success_at', 'last_failure_at', 'last_failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'last_attempt_at' => 'datetime',
            'refresh_queued_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'details' => 'array',
        ];
    }

    /**
     * What Scout's database driver searches: real columns only. The driver matches these keys against the table, so a
     * field kept inside the `details` JSON (the display name) cannot be listed here.
     *
     * @return array{username: string, account: string}
     */
    public function toSearchableArray(): array
    {
        return ['username' => $this->username, 'account' => $this->account];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}
