<?php

namespace App\Scheduling;

use App\Devices\DeviceAuthenticator;
use App\Outbox\Outbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Background work for hosts without cron. Each task has a minimum interval;
 * runDue() starts those whose last start is older than that, so it does not
 * matter how often, or how regularly, the pinger calls. scheduled_runs records
 * when each task last started and finished, and its last error.
 */
final class BackgroundTasks
{
    /** @return array<string, array{every_minutes: int, run: callable(): mixed}> */
    public function tasks(): array
    {
        return [
            'outbox.deliver' => ['every_minutes' => 5, 'run' => fn () => app(Outbox::class)->deliverPending()],
            'device-challenges.prune' => ['every_minutes' => 24 * 60, 'run' => fn () => DeviceAuthenticator::pruneBefore(now()->subDay())],
            'tokens.prune' => ['every_minutes' => 24 * 60, 'run' => fn () => Artisan::call('sanctum:prune-expired', ['--hours' => 24])],
        ];
    }

    /** @return array<string, string> task => ran | skipped | failed: message */
    public function runDue(): array
    {
        $results = [];
        foreach ($this->tasks() as $name => $task) {
            $results[$name] = $this->runIfDue($name, $task['every_minutes'], $task['run']);
        }

        return $results;
    }

    private function runIfDue(string $name, int $everyMinutes, callable $run): string
    {
        $now = now();
        // Claim the task atomically: only one caller starts it, even if two pings overlap.
        DB::table('scheduled_runs')->insertOrIgnore(['task' => $name, 'last_started_at' => null]);
        $claimed = DB::table('scheduled_runs')->where('task', $name)
            ->where(fn ($q) => $q->whereNull('last_started_at')->orWhere('last_started_at', '<=', $now->copy()->subMinutes($everyMinutes)))
            ->update(['last_started_at' => $now]);
        if ($claimed === 0) {
            return 'skipped';
        }
        try {
            $run();
            DB::table('scheduled_runs')->where('task', $name)->update(['last_finished_at' => now(), 'last_error' => null]);

            return 'ran';
        } catch (Throwable $e) {
            DB::table('scheduled_runs')->where('task', $name)->update(['last_finished_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            report($e);

            return 'failed: '.mb_substr($e->getMessage(), 0, 200);
        }
    }
}
