<?php

use App\Queue\Randomness;
use App\Queue\SystemRandomness;

it('is the default random source', function () {
    expect(app(Randomness::class))->toBeInstanceOf(SystemRandomness::class);
});

it('draws values within the given range, both ends allowed', function () {
    $random = new SystemRandomness;

    $values = array_map(fn () => $random->between(2.0, 5.0), range(1, 200));

    expect(min($values))->toBeGreaterThanOrEqual(2.0)->and(max($values))->toBeLessThanOrEqual(5.0)
        ->and($random->between(3.0, 3.0))->toBe(3.0);
});

it('can be replaced by a fixed sequence in tests', function () {
    app()->instance(Randomness::class, new class implements Randomness
    {
        public function between(float $min, float $max): float
        {
            return $max;
        }
    });

    expect(app(Randomness::class)->between(1.0, 9.0))->toBe(9.0);
});
