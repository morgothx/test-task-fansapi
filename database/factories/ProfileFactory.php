<?php

namespace Database\Factories;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Profile> */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    public function definition(): array
    {
        return [
            'account' => 'acct_'.fake()->unique()->lexify('??????????'),
            'username' => fake()->unique()->userName(),
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => now(),
        ];
    }
}
