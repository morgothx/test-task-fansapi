<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\RefreshOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Recovery after the broken handler ran. In the new format it stores the NEW revision together with 0 likes, so a
 * correct refresh sees an equal revision and only confirms the damage. This command finds the profiles whose last
 * change to their data came from an attempt marked_success since the incident began, puts their revision back to the
 * last one the correct handler applied (none if there never was one) and queues a fresh refresh.
 *
 * A 429, a 500 or a 404 also zeroed the likes, but those responses carried no revision, so the revision is left alone.
 * Nothing is repaired without --since: the command will not guess where the incident began. --account limits the
 * repair to one account, which is how a repair can be done in steps and checked after the first one.
 */
#[Signature('profiles:repair {--since= : When the incident began (e.g. "2026-12-24 09:30"); only damage from then on is repaired} {--account= : Repair only the profiles of this account, so a repair can start with one account} {--dry-run : List the profiles and change nothing}')]
#[Description('Repair profiles whose data was overwritten by the broken handler and queue a fresh refresh for each')]
class RepairProfiles extends Command
{
    public function handle(): int
    {
        $since = $this->since();
        if ($since === null) {
            $this->error('--since is required and must be a date and time, e.g. --since="2026-12-24 09:30".');

            return self::FAILURE;
        }

        $account = $this->option('account');
        if ($account !== null && (! is_string($account) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $account) !== 1)) {
            $this->error('--account must be an account name: letters, digits, "_" and "-", up to 64 characters.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $repaired = 0;

        Profile::query()
            ->when($account !== null, fn ($query) => $query->where('account', $account))
            ->whereIn('id', RefreshAttempt::query()->where('outcome', RefreshOutcome::MarkedSuccess->value)->where('started_at', '>=', $since)->select('profile_id'))
            ->chunkById(200, function ($profiles) use ($since, $dryRun, &$repaired) {
                foreach ($profiles as $profile) {
                    $damage = $this->lastChange($profile, $since);
                    if ($damage === null) {
                        continue;
                    }

                    $revision = $damage->http_status === 200 ? $this->lastTrustedRevision($profile) : $profile->revision;
                    $this->line(sprintf('%s (%s): likes %s, revision %s -> %s', $profile->username, $profile->account, $profile->likes ?? 'none', $profile->revision ?? 'none', $revision ?? 'none'));
                    $repaired++;

                    if (! $dryRun) {
                        Profile::query()->whereKey($profile->getKey())->update(['revision' => $revision, 'refresh_queued_at' => null, 'updated_at' => now()]);
                        RefreshProfileJob::dispatch($profile->id);
                    }
                }
            });

        $this->info($dryRun
            ? "dry run: {$repaired} profile(s) would be repaired and refreshed. Nothing was changed."
            : "{$repaired} profile(s) repaired and queued for a fresh refresh.");

        return self::SUCCESS;
    }

    private function since(): ?CarbonImmutable
    {
        $value = $this->option('since');
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** The attempt that last changed this profile's data, when it was a marked_success since the incident began. */
    private function lastChange(Profile $profile, CarbonImmutable $since): ?RefreshAttempt
    {
        $last = $profile->attempts()
            ->whereIn('outcome', [RefreshOutcome::Applied->value, RefreshOutcome::MarkedSuccess->value])
            ->latest('id')
            ->first();

        return $last?->outcome === RefreshOutcome::MarkedSuccess->value && $last->started_at >= $since ? $last : null;
    }

    /** The revision of the last response the correct handler applied; null when it never applied one. */
    private function lastTrustedRevision(Profile $profile): ?int
    {
        $revision = $profile->attempts()->where('outcome', RefreshOutcome::Applied->value)->latest('id')->value('incoming_revision');

        return $revision === null ? null : (int) $revision;
    }
}
