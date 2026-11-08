<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\Process\Process;

final class DispatchMigration implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 25300;
    public int $uniqueFor = 26000;
    public bool $failOnTimeout = true;

    public function handle(): void
    {
        // The runner owns the exclusive host lock, approval checks, leases,
        // token renewal and cancellation. Never serialize credentials in jobs.
        $process = new Process(['bash', base_path('worker/dispatch-test')], base_path());
        $process->setTimeout(25230);
        $process->disableOutput();
        if ($process->run() !== 0) {
            throw new \RuntimeException('Migration dispatcher failed; inspect attempt status.');
        }
    }
}
