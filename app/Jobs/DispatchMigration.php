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
        \App\Support\RuntimeHealth::heartbeat('queue');
        // The runner owns the exclusive host lock, approval checks, leases,
        // token renewal and cancellation. Never serialize credentials in jobs.
        $process = new Process(['bash', base_path('worker/dispatch-test')], base_path());
        $process->setEnv([
            'ARCANE_WORKER_ROOT' => config('migrator.worker_root'),
            'ARCANE_WORKER_RUNTIME' => config('migrator.worker_runtime'),
            'ARCANE_IMAP_BATCHING' => config('migrator.imap_batching') ? '1' : '0',
        ]);
        $process->setTimeout(25230);
        $process->disableOutput();
        $exit = $process->run();
        if ($exit !== 0) {
            throw new \RuntimeException('Migration dispatcher exited with status '.$exit.'. Inspect the migration attempt and worker log.');
        }
    }
}
