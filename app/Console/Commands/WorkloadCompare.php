<?php

namespace App\Console\Commands;

use App\Workload\WorkloadComparison;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('workload:compare {runs* : Data files (.json) of the runs, in the order they should appear} {--output=docs/evidence/workload-comparison.md}')]
#[Description('Write two or more workload runs side by side')]
class WorkloadCompare extends Command
{
    public function handle(WorkloadComparison $comparison): int
    {
        $files = array_map(fn (string $file) => base_path($file), $this->argument('runs'));

        if (count($files) < 2) {
            $this->error('Give at least two data files.');

            return self::FAILURE;
        }

        foreach ($files as $file) {
            if (! File::exists($file)) {
                $this->error("Missing data file: {$file}");

                return self::FAILURE;
            }
        }

        $runs = array_map(fn (string $file) => json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR), $files);
        File::put(base_path($this->option('output')), $comparison->markdown(...$runs));
        $this->info('Comparison written to '.$this->option('output'));

        return self::SUCCESS;
    }
}
