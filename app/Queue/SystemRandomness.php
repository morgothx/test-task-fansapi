<?php

namespace App\Queue;

class SystemRandomness implements Randomness
{
    public function between(float $min, float $max): float
    {
        return $min + ($max - $min) * (mt_rand() / mt_getrandmax());
    }
}
