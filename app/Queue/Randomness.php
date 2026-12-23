<?php

namespace App\Queue;

/** The only source of randomness for delays: tests replace it with a fixed value to check bounds exactly. */
interface Randomness
{
    public function between(float $min, float $max): float;
}
